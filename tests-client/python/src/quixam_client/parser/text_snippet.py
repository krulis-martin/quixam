"""A snippet of text (a simple macro)."""

from pathlib import Path

from quixam_client.parser.error import Location
from quixam_client.parser.text_block import TextBlock


class TextSnippet(TextBlock):
    """A snippet: a block of lines declared by `@snippet`, which is pasted to other places by `@paste`."""

    def __init__(self, lines: list[str | TextBlock | None], path: Path, offset: int, id: str) -> None:
        """
        :param lines: Lines of the snippet.
        :param path: Path to the file where the snippet is declared.
        :param offset: Number of lines that precede the first line of the snippet in the file.
        :param id: ID of the snippet.
        """
        super().__init__(lines, path, offset)
        self.id = id

    def _location(self, index: int) -> Location:
        return Location(self.path, self.offset + index + 1, self.id)
