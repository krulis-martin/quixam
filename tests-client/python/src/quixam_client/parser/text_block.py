"""A block of text lines, which may hold nested blocks."""

from collections.abc import Iterator
from pathlib import Path
from typing import NamedTuple

from quixam_client.parser.error import Location, ParserError


class TextLine(NamedTuple):
    """One line of a text with the description of its origin."""

    text: str
    locations: tuple[Location, ...]
    """Where the line is, followed by the locations of the directives that included it (see `ParserError`)."""


class TextBlock:
    """A block of text represented as a list of lines.

    A line is a string, a nested text block (e.g., an included file), or None (a line removed by
    the preprocessor). The block is read sequentially by its reading position, which goes through
    the lines of the block and of all nested blocks as if they formed one continuous text.
    """

    def __init__(self, lines: "list[str | TextBlock | None]", path: Path, offset: int = 0) -> None:
        """
        :param lines: Lines of the block.
        :param path: Path to the file that holds the block.
        :param offset: Number of lines that precede the block in the file.
        """
        self.lines = lines
        self.path = path
        self.offset = offset
        self._text: list[TextLine] = []  # all lines (including the nested ones) prepared for reading
        self._position = 0  # index of the current line in the prepared text

    def _location(self, index: int) -> Location:
        """Get the location of the line with the given index."""
        return Location(self.path, self.offset + index + 1)

    def _read(self, outer: tuple[Location, ...] = ()) -> Iterator[TextLine]:
        """Go through all lines of the block, including the lines of the nested blocks.

        :param outer: Locations of the directives that included this block.
        """
        for index, line in enumerate(self.lines):
            locations = (self._location(index), *outer)
            if isinstance(line, TextBlock):
                yield from line._read(locations)
            elif line is not None:
                yield TextLine(line, locations)

    #
    # Sequential reading
    #

    def rewind(self) -> None:
        """Move the reading position to the first line. It must be called before the block is read."""
        self._text = list(self._read())
        self._position = 0

    @property
    def at_end(self) -> bool:
        """Whether all lines have been read (i.e., there is no current line)."""
        return self._position >= len(self._text)

    @property
    def current(self) -> str:
        """Text of the current line."""
        return self._text[self._position].text

    @property
    def current_locations(self) -> tuple[Location, ...]:
        """Locations of the current line (see `TextLine`); the file as a whole if there is no current line."""
        return (Location(self.path),) if self.at_end else self._text[self._position].locations

    def advance(self) -> None:
        """Move the reading position to the next line."""
        if not self.at_end:
            self._position += 1

    def error(self, message: str) -> ParserError:
        """Create an error that refers to the current line (or to the whole file if there is no current line)."""
        return ParserError(message, self.current_locations)
