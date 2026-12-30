"""Helper classes and functions shared by the other modules of the package."""

import json
import logging
import os
from collections.abc import Iterator, Mapping, MutableMapping
from pathlib import Path
from typing import Any

_logger = logging.getLogger(__name__)


class LocalizedText(MutableMapping[str, str]):
    """A text in several languages: a mutable mapping of locales (`en`, `cs`, ...) to the translations.

    The object is used like a dictionary::

        note = LocalizedText(en="Early term", cs="Předtermín")
        note["en"] = "The first term"
        czech = note.get("cs")
    """

    def __init__(self, texts: Mapping[str, str] | None = None, /, **translations: str) -> None:
        """
        :param texts: Initial translations indexed by the locales.
        :param translations: Additional translations; the names of the arguments are the locales.
        """
        self._texts: dict[str, str] = {}
        self.update(texts or {}, **translations)

    def __getitem__(self, locale: str) -> str:
        return self._texts[locale]

    def __setitem__(self, locale: str, text: str) -> None:
        if not isinstance(locale, str) or not isinstance(text, str):
            raise TypeError("Both the locale and the text must be strings.")
        self._texts[locale] = text

    def __delitem__(self, locale: str) -> None:
        del self._texts[locale]

    def __iter__(self) -> Iterator[str]:
        return iter(self._texts)

    def __len__(self) -> int:
        return len(self._texts)

    def __repr__(self) -> str:
        return f"{type(self).__name__}({self._texts!r})"

    def to_json(self) -> dict[str, str]:
        """Convert the object to JSON data for the API (a dictionary of the translations indexed by the locales)."""
        return dict(self._texts)

    @classmethod
    def from_json(cls, data: Mapping[str, str] | None) -> "LocalizedText":
        """Create the object from JSON data (see `to_json`). None, which the API uses for a missing text,
        yields an object without translations.
        """
        return cls(data)


class FileError(Exception):
    """A file cannot be read or written, or its content is not valid. The message always refers to the file."""


def verify_output_file(path: Path) -> None:
    """Verify that a file can be written. The file is neither created nor modified.

    If the file already exists, a warning is logged, since its current content is going to be lost.

    :param path: Path to the output file.
    :raises FileError: If the file cannot be written.
    """
    try:
        if path.is_dir():
            raise FileError(f"{path}: the output file cannot be written, since it is a directory.")
        if path.exists():
            with path.open("r+b"):
                pass  # opening the file for writing is the most reliable test and it does not change the content
            _logger.warning("%s: the output file already exists, its content will be overwritten.", path)
        elif not path.parent.is_dir():
            raise FileError(f"{path}: the output file cannot be written, since its directory does not exist.")
        elif not os.access(path.parent, os.W_OK | os.X_OK):  # it does not reveal all problems on Windows
            raise FileError(f"{path}: the output file cannot be written, since its directory is not writable.")
    except OSError as error:
        raise FileError(f"{path}: the output file cannot be written: {error.strerror}") from error


def load_json(path: Path) -> Any:
    """Load data from a JSON file in the UTF-8 encoding (the byte order mark is optional).

    :param path: Path to the JSON file.
    :return: The decoded data.
    :raises FileError: If the file cannot be read or it is not a valid JSON file.
    """
    try:
        return json.loads(path.read_text(encoding="utf-8-sig"))
    except OSError as error:
        raise FileError(f"{path}: the file cannot be read: {error.strerror}") from error
    except UnicodeError:
        raise FileError(f"{path}: the file is not a text file in the UTF-8 encoding.") from None
    except json.JSONDecodeError as error:
        raise FileError(f"{path}:{error.lineno}: the file is not a valid JSON file: {error.msg}.") from error
    except (ValueError, RecursionError) as error:  # the limits of Python: too long numbers or too many nested levels
        raise FileError(f"{path}: the JSON file cannot be processed: {error}.") from error


def save_json(path: Path, data: Any) -> None:
    """Save data to a JSON file in the UTF-8 encoding. The current content of the file (if any) is replaced.

    The data are encoded before the file is opened, so the file is not changed if they cannot be encoded.

    :param path: Path to the JSON file.
    :param data: Plain JSON data (dictionaries, lists, strings, numbers, ...).
    :raises FileError: If the file cannot be written or the data hold a text that cannot be encoded.
    :raises TypeError: If the data hold an object that cannot be represented in JSON.
    """
    try:
        path.write_bytes((json.dumps(data, indent=4, ensure_ascii=False) + "\n").encode("utf-8"))
    except OSError as error:
        raise FileError(f"{path}: the file cannot be written: {error.strerror}") from error
    except UnicodeError as error:
        raise FileError(f"{path}: the data cannot be saved in the UTF-8 encoding: {error}.") from error
