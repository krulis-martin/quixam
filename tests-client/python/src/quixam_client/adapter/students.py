"""Students in a local CSV file and their registration for a term in Quixam."""

import logging
from dataclasses import dataclass
from datetime import tzinfo
from pathlib import Path

from quixam_client.api import ApiClient, UserRef
from quixam_client.api import Term as ApiTerm
from quixam_client.helpers import SUCCESS, CsvError, read_csv

_logger = logging.getLogger(__name__)

# Columns of the CSV file that identify a student (both must be present, any other columns are ignored).
_COLUMNS = ("externalId", "email")


class StudentError(ValueError):
    """The CSV file with the students is not valid or cannot be read, or the students cannot be registered."""


@dataclass(frozen=True)
class Student:
    """A student loaded from a CSV file (one row, see `load_students`). At least one of the identifiers is set."""

    external_id: str | None = None
    """External ID of the student; None if it is not specified."""

    email: str | None = None
    """Email of the student; None if it is not specified."""

    @classmethod
    def load_students(cls, path: Path, separator: str = ",") -> list["Student"]:
        """Load the students from a CSV file and verify their validity. Quixam is not contacted.

        The errors of all invalid rows are logged; the exception raised at the end only summarizes them.

        :param path: Path to the CSV file.
        :param separator: Separator of the cells.
        :return: The loaded students (at least one) in the same order as in the file.
        :raises StudentError: If the file cannot be read, it is not a valid CSV file, any of the students is not valid,
            or there are no students in the file.
        """
        try:
            rows = read_csv(path, _COLUMNS, required=_COLUMNS, separator=separator, warn_unknown=False)
        except CsvError as error:
            raise StudentError(str(error)) from error  # the message already refers to the file

        students: list[Student] = []
        # Quixam does not detect students that are repeated in one request, so it must be done here. The identifiers
        # are compared the same way as in Quixam, which ignores their case.
        used: set[tuple[str, str]] = set()
        invalid = 0
        for line, identifiers in rows:
            try:
                if not identifiers:
                    raise StudentError("the student has neither an external ID nor an email.")
                for column, value in identifiers.items():
                    if (column, value.casefold()) in used:
                        raise StudentError(f"{column} '{value}' is already used by a previous student.")
                used.update((column, value.casefold()) for column, value in identifiers.items())
                students.append(cls(external_id=identifiers.get("externalId"), email=identifiers.get("email")))
            except StudentError as error:
                _logger.error("%s:%d: %s", path, line, error)
                invalid += 1
        if invalid:
            raise StudentError(f"Verification of the students in '{path}' failed (invalid rows: {invalid}).")
        if not students:
            raise StudentError(f"{path}: there are no students in the file.")

        _logger.info("Students loaded from '%s': %d.", path, len(students))
        return students


def _find_term(api: ApiClient, test_id: str, term_id: str) -> ApiTerm:
    """Find a term in Quixam and verify that students can be registered for it.

    :param api: API client of the Quixam instance.
    :param test_id: External ID of the test template.
    :param term_id: External ID of the term (its case is ignored, as in Quixam).
    :raises ApiError: If the API request fails.
    :raises StudentError: If there is no such term, it has already finished, or it was archived.
    """
    for term in api.get_terms(test_id):
        if term.external_id and term.external_id.casefold() == term_id.casefold():
            break
    else:
        # the API does not list the archived terms, so they cannot be told from those that do not exist
        raise StudentError(
            f"Term '{term_id}' of test '{test_id}' was not found "
            "(it does not exist, it was archived, or you do not have access to it)."
        )

    if term.archived_at is not None:
        raise StudentError(f"Students cannot be registered for term '{term.external_id}', since it was archived.")
    if term.finished_at is not None:
        raise StudentError(f"Students cannot be registered for term '{term.external_id}', since it has finished.")
    return term


def register_students(
    api: ApiClient,
    test_id: str,
    term_id: str,
    students: list[Student],
    timezone: tzinfo,
    *,
    dry_run: bool = False,
) -> None:
    """Register students for a term, so they can see it and enroll in it.

    The registration is incremental: existing registrations are updated and none are removed. Quixam skips the students
    who are already enrolled. All students are registered by one request, so either all of them are processed or none.

    :param api: API client of the Quixam instance.
    :param test_id: External ID of the test template.
    :param term_id: External ID of the term.
    :param students: Students loaded from the CSV file (see `Student.load_students`).
    :param timezone: Time zone in which the date of the term is printed (see `Config.timezone`).
    :param dry_run: If True, only log what would be done without actually changing anything.
    :raises ApiError: If an API request fails (the registration can be safely repeated).
    :raises StudentError: If the term does not exist, it has already finished, or it was archived.
    """
    term = _find_term(api, test_id, term_id)
    if dry_run:
        _logger.warning("Dry run: the following changes are only listed, nothing is modified in Quixam.")

    # the details of the term are printed, so the user can check that it is the right one
    details = f"term '{term.external_id}'"
    if term.scheduled_at is not None:
        details += f" scheduled at {term.scheduled_at.astimezone(timezone):%Y-%m-%d %H:%M}"
    if term.location:
        details += f" in '{term.location}'"
    _logger.info("Registering %d students for %s.", len(students), details)

    if not dry_run:
        api.register_users(term.id, [UserRef(external_id=item.external_id, email=item.email) for item in students])
        _logger.info("The students were registered for term '%s'.", term.external_id, extra=SUCCESS)
