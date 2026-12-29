"""Terms of a test in a local CSV file and their synchronization to Quixam."""

import csv
import logging
import re
from collections.abc import Iterator, Mapping
from dataclasses import dataclass, field
from datetime import datetime, tzinfo
from pathlib import Path

from quixam_client.api import ApiClient, ApiError, UserRef
from quixam_client.api import Term as ApiTerm
from quixam_client.helpers import SUCCESS, LocalizedText

_logger = logging.getLogger(__name__)

# Known columns of the CSV file (only the external ID is required).
_COLUMNS = ("externalId", "location", "scheduledAt", "supervisors", "note_en", "note_cs")

# Supported formats of dates (a Unix timestamp with the `@` prefix is supported as well, see `_parse_date`).
_DATE_FORMATS = (
    "%Y-%m-%d %H:%M",
    "%Y-%m-%d %H:%M:%S",
    "%Y-%m-%dT%H:%M",
    "%Y-%m-%dT%H:%M:%S",
    "%d.%m.%Y %H:%M",
)

# A supervisor that matches this pattern is identified by the email, any other by the external ID.
_EMAIL_PATTERN = re.compile(r"[^@\s]+@[^@\s]+\.[^@\s]+")


class TermError(ValueError):
    """The CSV file with the terms is not valid or cannot be read, or the synchronization of some terms has failed."""


def _normalize_id(external_id: str) -> str:
    """Convert the external ID of a term to a form suitable for comparison (Quixam ignores the case of the IDs)."""
    return external_id.casefold()


def _read_csv(path: Path, separator: str) -> Iterator[tuple[int, dict[str, str]]]:
    """Read the rows of a CSV file with a header line. Empty rows are skipped.

    Unknown columns and cells that do not belong to any column are ignored, but a warning is logged.

    :param path: Path to the CSV file.
    :param separator: Separator of the cells.
    :return: The line number of every row and its cells indexed by the names of the columns. The cells are stripped of
        the surrounding white space; those missing at the end of the row are left out.
    :raises TermError: If the file cannot be read, it is not a valid CSV file, or its header is not valid.
    """
    line = 1  # where the current row starts (a row may take several lines, if there are line breaks in its cells)
    try:
        # the encoding covers also files that start with the byte order mark (e.g., those saved by Excel)
        with path.open(encoding="utf-8-sig", newline="") as file:
            # the strict mode is important: otherwise, an unclosed quote would silently swallow the following rows
            reader = csv.reader(file, delimiter=separator, strict=True)
            header = [name.strip() for name in next(reader, [])]
            if "externalId" not in header:
                raise TermError(
                    f"{path}:{line}: the required column 'externalId' is missing in the header "
                    f"(the names must match exactly and they must be separated by '{separator}')."
                )
            repeated = [f"'{name}'" for name in _COLUMNS if header.count(name) > 1]
            if repeated:
                raise TermError(f"{path}:{line}: repeated columns in the header: {', '.join(repeated)}.")
            unknown = [f"'{name}'" for name in header if name not in _COLUMNS]
            if unknown:
                _logger.warning("%s:%d: unknown columns are ignored: %s.", path, line, ", ".join(unknown))

            line = reader.line_num + 1
            for row in reader:
                cells = [cell.strip() for cell in row]
                if any(cells[len(header):]):
                    _logger.warning("%s:%d: the cells beyond the last column of the header are ignored.", path, line)
                if any(cells):
                    yield line, dict(zip(header, cells))
                line = reader.line_num + 1
    except UnicodeError:
        raise TermError(f"{path}: the file is not a text file in the UTF-8 encoding.") from None
    except OSError as error:
        raise TermError(f"{path}: the file cannot be read: {error.strerror}") from error
    except csv.Error as error:
        raise TermError(f"{path}:{line}: the row is not valid (are the quotes used properly?): {error}.") from error


def _parse_date(value: str, timezone: tzinfo) -> datetime:
    """Convert a date from the CSV file to a time-zone aware object.

    :param value: The date in one of the `_DATE_FORMATS`, or a Unix timestamp with the `@` prefix.
    :param timezone: Time zone in which the date is interpreted (a timestamp is only converted to it).
    :raises TermError: If the date is not valid.
    """
    if value.startswith("@"):
        try:
            return datetime.fromtimestamp(int(value[1:]), timezone)
        except (ValueError, OverflowError, OSError):
            pass  # not a number or out of range; none of the formats below matches such value
    for date_format in _DATE_FORMATS:
        try:
            return datetime.strptime(value, date_format).replace(tzinfo=timezone)
        except ValueError:
            continue
    raise TermError(
        f"invalid date '{value}' (use a format like '2026-03-25 13:42', '14.3.2026 15:00', or '@1774394280')."
    )


def _parse_supervisors(value: str) -> list[UserRef]:
    """Convert a space-separated list of emails and external IDs from the CSV file. Repeated items are left out."""
    return [
        UserRef(email=item) if _EMAIL_PATTERN.fullmatch(item) else UserRef(external_id=item)
        for item in dict.fromkeys(value.split())
    ]


@dataclass(frozen=True)
class Term:
    """A term of a test loaded from a CSV file (one row, see `load_terms`)."""

    external_id: str
    """External ID of the term."""

    location: str = ""
    """Where the term takes place; empty if it is not specified."""

    scheduled_at: datetime | None = None
    """When the term is scheduled (time-zone aware); None if it is not specified."""

    supervisors: list[UserRef] = field(default_factory=list)
    """Supervisors of the term. Each of them has either the email or the external ID set."""

    note: LocalizedText = field(default_factory=LocalizedText)
    """Note for the students; it holds only the translations that are not empty."""

    def __str__(self) -> str:
        """Describe the term in a log message."""
        text = f"term '{self.external_id}'"
        if self.scheduled_at is not None:
            text += f" scheduled at {self.scheduled_at:%Y-%m-%d %H:%M}"
        if self.location:
            text += f" in '{self.location}'"
        return text

    @classmethod
    def _from_row(cls, row: Mapping[str, str], timezone: tzinfo) -> "Term":
        """Create a term from the cells of one row (see `_read_csv`).

        :raises TermError: If the external ID is missing or the date is not valid.
        """
        external_id = row.get("externalId")
        if not external_id:
            raise TermError("the external ID of the term is missing.")
        scheduled_at = row.get("scheduledAt")
        return cls(
            external_id=external_id,
            location=row.get("location", ""),
            scheduled_at=_parse_date(scheduled_at, timezone) if scheduled_at else None,
            supervisors=_parse_supervisors(row.get("supervisors", "")),
            note=LocalizedText({locale: text for locale in ("en", "cs") if (text := row.get(f"note_{locale}"))}),
        )

    @classmethod
    def load_terms(cls, path: Path, timezone: tzinfo, separator: str = ",") -> list["Term"]:
        """Load the terms from a CSV file and verify their validity. Quixam is not contacted.

        The errors of all invalid rows are logged; the exception raised at the end only summarizes them.

        :param path: Path to the CSV file.
        :param timezone: Time zone of the dates in the file (see `Config.timezone`).
        :param separator: Separator of the cells.
        :return: The loaded terms in the same order as in the file.
        :raises TermError: If the file cannot be read, it is not a valid CSV file, or any of the terms is not valid.
        """
        terms: dict[str, Term] = {}  # indexed by the normalized external IDs
        invalid = 0
        for line, row in _read_csv(path, separator):
            try:
                term = cls._from_row(row, timezone)
                key = _normalize_id(term.external_id)
                if key in terms:
                    raise TermError(f"external ID '{term.external_id}' is already used by a previous term.")
                terms[key] = term
            except TermError as error:
                _logger.error("%s:%d: %s", path, line, error)
                invalid += 1
        if invalid:
            raise TermError(f"Verification of the terms in '{path}' failed (invalid rows: {invalid}).")

        if not terms:
            _logger.warning("%s: there are no terms in the file.", path)
        _logger.info("Terms loaded from '%s': %d.", path, len(terms))
        return list(terms.values())


def _get_lock_reason(term: ApiTerm) -> str | None:
    """Find out why a term must not be modified or removed.

    :return: The reason to be displayed to the user; None if the term can be modified.
    """
    if term.archived_at is not None:
        return "it was archived"
    if term.started_at is not None:
        return "it has already started"
    return None


def _save_term(api: ApiClient, test_id: str, term: Term, existing_term: ApiTerm | None, dry_run: bool) -> None:
    """Add a term to Quixam, or update it if it already exists. A term that must not be modified is skipped.

    :param api: API client of the Quixam instance.
    :param test_id: External ID of the test template.
    :param term: Term from the CSV file.
    :param existing_term: The corresponding term in Quixam; None if there is no such term.
    :param dry_run: If True, only log what would be done without actually changing anything.
    :raises ApiError: If the API request fails.
    """
    reason = _get_lock_reason(existing_term) if existing_term is not None else None
    if reason is not None:
        _logger.info("Skipping %s (%s).", term, reason)
        return

    _logger.info("%s %s.", "Adding" if existing_term is None else "Updating", term)
    if not dry_run:
        api.add_term(
            test_id,
            term.external_id,
            location=term.location,
            scheduled_at=term.scheduled_at,
            supervisors=term.supervisors,
            note=term.note or None,  # Quixam cannot display a term with a note that has no translations
        )


def _remove_term(api: ApiClient, term: ApiTerm, dry_run: bool) -> None:
    """Remove a term from Quixam. A term that cannot be removed is skipped.

    :param api: API client of the Quixam instance.
    :param term: Term in Quixam that is not in the CSV file.
    :param dry_run: If True, only log what would be done without actually changing anything.
    :raises ApiError: If the API request fails.
    """
    reason = _get_lock_reason(term)
    if reason is None and term.enrolled_count > 0:
        reason = "it has enrolled students"
    if reason is not None:
        _logger.info("Skipping term '%s', which is not in the CSV file (%s).", term.external_id, reason)
        return

    _logger.info("Removing term '%s', which is not in the CSV file.", term.external_id)
    if not dry_run:
        api.remove_term(term.id)


def sync_terms(
    api: ApiClient,
    test_id: str,
    csv_terms: list[Term],
    *,
    dry_run: bool = False,
    remove: bool = False,
) -> None:
    """Make sure the terms from the CSV file are present in Quixam (one way synchronization).
    If the remove flag is set, the terms that are present in Quixam but not in the CSV file are removed.

    The current terms of the test template are loaded from Quixam first (even if `dry_run` is set).
    Terms are identified by their external IDs. Those that have already started or were archived are skipped.
    If the request for one term fails, the error is logged and the remaining terms are still processed.

    :param api: API client of the Quixam instance.
    :param test_id: External ID of the test template.
    :param csv_terms: Terms loaded from the CSV file (see `Term.load_terms`).
    :param dry_run: If True, the changes are only listed, nothing is modified in Quixam.
    :param remove: If True, the terms that are present in Quixam but not in the CSV file are removed.
    :raises ApiError: If the current terms cannot be loaded from Quixam (nothing has been changed yet).
    :raises TermError: If the synchronization of any term has failed (raised after all terms are processed).
    """
    existing_terms: dict[str, ApiTerm] = {}  # indexed by the normalized external IDs
    for api_term in api.get_terms(test_id):
        if api_term.external_id:
            existing_terms[_normalize_id(api_term.external_id)] = api_term
        else:
            _logger.warning("The term with internal ID '%s' has no external ID, so it is ignored.", api_term.id)

    if dry_run:
        _logger.info("Dry run: the following changes are only listed, nothing is modified in Quixam.")

    # The removal goes first, since Quixam ignores also the accents in the external IDs. If only the accents of an ID
    # were changed in the file, Quixam would update the existing term, which would be removed right after that.
    failed = 0
    csv_ids = {_normalize_id(term.external_id) for term in csv_terms}
    for key, api_term in existing_terms.items():
        if key in csv_ids:
            continue
        if not remove:
            _logger.info("Keeping term '%s', which is not in the CSV file.", api_term.external_id)
            continue
        try:
            _remove_term(api, api_term, dry_run)
        except ApiError as error:
            _logger.error("Term '%s' was not removed: %s", api_term.external_id, error)
            failed += 1

    for term in csv_terms:
        try:
            _save_term(api, test_id, term, existing_terms.get(_normalize_id(term.external_id)), dry_run)
        except ApiError as error:
            _logger.error("Term '%s' was not saved: %s", term.external_id, error)
            failed += 1

    if failed:
        raise TermError(f"Synchronization of the terms of test '{test_id}' failed (failed terms: {failed}).")
    if not dry_run:
        _logger.info("The terms of test '%s' were synchronized.", test_id, extra=SUCCESS)
