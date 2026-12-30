"""Parser of the question files (Markdown with additional tags) of the test templates.

A question file is converted to a `ParsedQuestion` by `Parser.parse_file`. The file is loaded by `TextFile.load`,
which also runs the preprocessor (comments, includes, and snippets)::

    question = Parser().parse_file("startrek/names/picard.md")

`ParserError` is raised if the file cannot be loaded or it is not valid. The other messages (e.g., warnings) are passed
to a `Reporter`. They are discarded by default; a `LoggerReporter` passes them to the `logging` module::

    question = Parser(reporter=LoggerReporter()).parse_file("startrek/names/picard.md")
"""

from quixam_client.parser.error import Location, ParserError
from quixam_client.parser.localized_text import LocalizedTextBuilder
from quixam_client.parser.parser import Parser
from quixam_client.parser.question import ParsedItem, ParsedQuestion
from quixam_client.parser.reporter import LoggerReporter, NullReporter, Reporter
from quixam_client.parser.text_block import TextBlock
from quixam_client.parser.text_file import TextFile
from quixam_client.parser.text_snippet import TextSnippet

__all__ = [
    "LocalizedTextBuilder",
    "Location",
    "LoggerReporter",
    "NullReporter",
    "ParsedItem",
    "ParsedQuestion",
    "Parser",
    "ParserError",
    "Reporter",
    "TextBlock",
    "TextFile",
    "TextSnippet",
]
