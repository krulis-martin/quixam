"""Parser of the question files (Markdown with additional tags) of the test templates.

A question file is loaded by `TextFile.load`, which also runs the preprocessor (comments, includes,
and snippets), and then converted to a `ParsedQuestion` by `Parser.parse_file`::

    question = Parser().parse_file(TextFile.load("startrek/names/picard.md"))

Both steps raise `ParserError` if the file is not valid.
"""

from quixam_client.parser.error import Location, ParserError
from quixam_client.parser.localized_text import LOCALES, LocalizedTextBuilder
from quixam_client.parser.parser import Parser
from quixam_client.parser.question import ParsedItem, ParsedQuestion
from quixam_client.parser.text_block import TextBlock
from quixam_client.parser.text_file import TextFile
from quixam_client.parser.text_snippet import TextSnippet

__all__ = [
    "LOCALES",
    "LocalizedTextBuilder",
    "Location",
    "ParsedItem",
    "ParsedQuestion",
    "Parser",
    "ParserError",
    "TextBlock",
    "TextFile",
    "TextSnippet",
]
