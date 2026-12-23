"""Errors reported by the parser and the locations they refer to."""

from collections.abc import Sequence
from dataclasses import dataclass
from pathlib import Path


@dataclass(frozen=True)
class Location:
    """A place in a parsed file."""

    path: Path
    """Path to the file."""

    line: int | None = None
    """Number of the line (the first line has number 1); None if the location is the file as a whole."""

    snippet: str | None = None
    """ID of the snippet, if the line is inside a declaration of a snippet."""

    def __str__(self) -> str:
        text = str(self.path) if self.line is None else f"{self.path}:{self.line}"
        return text if self.snippet is None else f"{text} (snippet '{self.snippet}')"


class ParserError(Exception):
    """A file cannot be loaded or parsed."""

    def __init__(self, message: str, locations: Sequence[Location] = ()) -> None:
        """
        :param message: Description of the problem.
        :param locations: Where the problem is. The first location is the place of the problem itself.
            If that place is in an included file or in a pasted snippet, the locations of the directives
            that brought it in follow (starting with the innermost one).
        """
        super().__init__(message)
        self.message = message
        self.locations = tuple(locations)

    def __str__(self) -> str:
        if not self.locations:
            return self.message
        included = "".join(f" (included from {location})" for location in self.locations[1:])
        return f"{self.locations[0]}: {self.message}{included}"
