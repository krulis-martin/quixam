"""A text file with the directives of the preprocessor (comments, includes, and snippets) resolved."""

import logging
import re
from pathlib import Path

from quixam_client.parser.error import Location, ParserError
from quixam_client.parser.text_block import TextBlock
from quixam_client.parser.text_snippet import TextSnippet

_logger = logging.getLogger(__name__)

# A directive of the preprocessor with its arguments (comments are handled separately).
_DIRECTIVE = re.compile(r"@(include|paste|snippet)(?:\s+(.*))?")


def _get_directive(line: str, locations: tuple[Location, ...]) -> tuple[str, str] | None:
    """Recognize a directive of the preprocessor on a line.

    :param line: The line.
    :param locations: Location of the line (used if an error is reported).
    :return: The name of the directive and its argument; None if the line is not a directive.
    :raises ParserError: If the directive does not have exactly one argument.
    """
    match = _DIRECTIVE.fullmatch(line)
    if match is None:
        return None
    arguments = (match[2] or "").split()
    if len(arguments) != 1:
        raise ParserError(f"The @{match[1]} directive requires exactly one argument.", locations)
    return match[1], arguments[0]


class TextFile(TextBlock):
    """A text file represented as a sequence of lines.

    When a file is loaded, the preprocessor resolves the following directives:

    - `@comment` ... `@/comment` -- the lines are removed (up to the end of the file if the comment
      is not closed),
    - `@include <path>` -- the line is replaced with the content of another file (a relative path is
      resolved against the directory of the including file),
    - `@snippet <id>` ... `@/snippet` -- the lines are removed and remembered as a snippet,
    - `@paste <id>` -- the line is replaced with a snippet that has been declared before.
    """

    def __init__(self, path: Path, lines: list[str | TextBlock | None]) -> None:
        super().__init__(lines, path)
        # the following attributes are used only by the root file (the one that is not included by any other)
        self._files: dict[Path, TextFile | None] = {}  # loaded files by their real paths (None = being loaded)
        self._snippets: dict[str, TextSnippet] = {}  # declared snippets by their IDs

    @classmethod
    def load(cls, path: Path | str) -> "TextFile":
        """Load a file and resolve all directives of the preprocessor (including those in the included files).

        :param path: Path to the file.
        :return: The loaded file.
        :raises ParserError: If a file cannot be loaded or a directive is not valid.
        """
        return cls._load(Path(path), None, ())

    @classmethod
    def _load(cls, path: Path, root: "TextFile | None", outer: tuple[Location, ...]) -> "TextFile":
        """Load a file; see `load`.

        :param path: Path to the file.
        :param root: The root file if an included file is being loaded.
        :param outer: Locations of the directives that included the file.
        """
        if not path.is_file():
            raise ParserError(f"File '{path}' does not exist.", outer)

        # every file is loaded only once, which also reveals cyclic includes
        real_path = path.resolve()
        if root is not None and real_path in root._files:
            loaded = root._files[real_path]
            if loaded is None:
                raise ParserError(f"File '{path}' includes itself (the @include directives form a cycle).", outer)
            return loaded

        try:
            text = path.read_text(encoding="utf-8-sig")
        except UnicodeError:
            raise ParserError(f"File '{path}' is not a text file in the UTF-8 encoding.", outer) from None
        except OSError as error:
            raise ParserError(f"Cannot read file '{path}': {error.strerror}", outer) from error

        lines: list[str | TextBlock | None] = [*text.split("\n")]
        if lines[-1] == "":
            lines.pop()  # the line break at the end of the text does not start another line

        file = cls(path, lines)
        if root is None:
            root = file
        root._files[real_path] = None
        file._preprocess(root, outer)
        root._files[real_path] = file
        return file

    def _preprocess(self, root: "TextFile", outer: tuple[Location, ...]) -> None:
        """Resolve the directives of the preprocessor in the lines of the file."""
        self._remove_comments()

        index = 0
        while index < len(self.lines):
            line = self.lines[index]
            locations = (self._location(index), *outer)
            index += 1
            directive = _get_directive(line, locations) if isinstance(line, str) else None
            if directive is None:
                continue

            name, argument = directive
            if name == "include":
                self.lines[index - 1] = self._load(self.path.parent / argument, root, locations)
            elif name == "paste":
                self.lines[index - 1] = root._get_snippet(argument, locations)
            else:
                self.lines[index - 1] = None
                index = self._load_snippet(root, argument, index, locations)

    def _remove_comments(self) -> None:
        """Remove the lines of all comments (including the lines with the tags)."""
        comment = False
        for index, line in enumerate(self.lines):
            if isinstance(line, str) and (comment or line.startswith("@comment")):
                comment = not line.startswith("@/comment")
                self.lines[index] = None

    def _load_snippet(self, root: "TextFile", snippet_id: str, start: int, locations: tuple[Location, ...]) -> int:
        """Load a declaration of a snippet and remove its lines from the file.

        :param root: The root file, which holds all declared snippets.
        :param snippet_id: ID of the snippet.
        :param start: Index of the first line of the snippet (the one after the `@snippet` directive).
        :param locations: Location of the `@snippet` directive.
        :return: Index of the first line after the declaration.
        """
        if snippet_id in root._snippets:
            _logger.warning("%s: Snippet '%s' is being redeclared.", locations[0], snippet_id)

        lines: list[str | TextBlock | None] = []
        for index in range(start, len(self.lines)):
            line = self.lines[index]
            self.lines[index] = None
            if isinstance(line, str):
                if line.startswith("@/snippet"):
                    root._snippets[snippet_id] = TextSnippet(lines, self.path, start, snippet_id)
                    return index + 1

                line_locations = (self._location(index), *locations[1:])
                directive = _get_directive(line, line_locations)
                if directive is not None:
                    name, argument = directive
                    if name != "paste":
                        raise ParserError(f"The @{name} directive is not allowed inside a snippet.", line_locations)
                    line = root._get_snippet(argument, line_locations)
            lines.append(line)  # removed lines are kept as well, so the lines retain their numbers

        raise ParserError(f"Snippet '{snippet_id}' is not closed (the @/snippet tag is missing).", locations)

    def _get_snippet(self, snippet_id: str, locations: tuple[Location, ...]) -> TextSnippet:
        """Get a declared snippet by its ID (the method must be called on the root file)."""
        snippet = self._snippets.get(snippet_id)
        if snippet is None:
            raise ParserError(
                f"Snippet '{snippet_id}' does not exist (it must be declared before it is used).", locations
            )
        return snippet
