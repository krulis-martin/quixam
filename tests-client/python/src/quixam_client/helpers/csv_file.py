"""Reading of CSV files with a header line."""

import csv
import logging
from collections.abc import Collection
from pathlib import Path

_logger = logging.getLogger(__name__)


class CsvError(Exception):
    """A CSV file cannot be read, or its content or its header is not valid."""


def read_csv(
    path: Path,
    columns: Collection[str],
    *,
    required: Collection[str],
    separator: str = ",",
    warn_unknown: bool = True,
) -> list[tuple[int, dict[str, str]]]:
    """Read the rows of a CSV file with a header line. Empty rows are skipped.

    Cells that do not belong to any column of the header are ignored, but a warning is logged.

    :param path: Path to the CSV file.
    :param columns: Names of the known columns; only their cells are returned. Their order in the file is not important.
    :param required: Names of the columns that must be present in the header (a subset of `columns`).
    :param separator: Separator of the cells.
    :param warn_unknown: Whether to log a warning if there are any other columns (they are ignored in any case).
    :return: The line number of every row and its cells indexed by the names of the columns. The cells are stripped of
        the surrounding white space; those that are empty or missing are left out.
    :raises CsvError: If the file cannot be read, it is not a valid CSV file, or its header is not valid.
    """
    rows: list[tuple[int, dict[str, str]]] = []
    line = 1  # where the current row starts (a row may take several lines, if there are line breaks in its cells)
    try:
        # the encoding covers also files that start with the byte order mark (e.g., those saved by Excel)
        with path.open(encoding="utf-8-sig", newline="") as file:
            # the strict mode is important: otherwise, an unclosed quote would silently swallow the following rows
            reader = csv.reader(file, delimiter=separator, strict=True)
            header = [name.strip() for name in next(reader, [])]
            missing = [f"'{name}'" for name in required if name not in header]
            if missing:
                raise CsvError(
                    f"{path}:{line}: required columns are missing in the header: {', '.join(missing)} "
                    f"(the names must match exactly and they must be separated by '{separator}')."
                )
            repeated = [f"'{name}'" for name in columns if header.count(name) > 1]
            if repeated:
                raise CsvError(f"{path}:{line}: repeated columns in the header: {', '.join(repeated)}.")
            unknown = [f"'{name}'" for name in header if name not in columns]
            if unknown and warn_unknown:
                _logger.warning("%s:%d: unknown columns are ignored: %s.", path, line, ", ".join(unknown))

            line = reader.line_num + 1
            for row in reader:
                cells = [cell.strip() for cell in row]
                if any(cells[len(header):]):
                    _logger.warning("%s:%d: the cells beyond the last column of the header are ignored.", path, line)
                if any(cells):
                    rows.append((line, {name: cell for name, cell in zip(header, cells) if name in columns and cell}))
                line = reader.line_num + 1
    except UnicodeError:
        raise CsvError(f"{path}: the file is not a text file in the UTF-8 encoding.") from None
    except OSError as error:
        raise CsvError(f"{path}: the file cannot be read: {error.strerror}") from error
    except csv.Error as error:
        raise CsvError(f"{path}:{line}: the row is not valid (are the quotes used properly?): {error}.") from error
    return rows
