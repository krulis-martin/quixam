"""Parser of the question files."""

import re
from collections.abc import Sequence
from pathlib import Path
from typing import NamedTuple

from quixam_client.parser.localized_text import LocalizedTextBuilder
from quixam_client.parser.question import ParsedItem, ParsedQuestion
from quixam_client.parser.reporter import NullReporter, Reporter
from quixam_client.parser.text_file import TextFile

# Opening tags of the top-level sections.
SECTION_TAGS = ("title", "text", "correct", "wrong", "code", "item")

# Flags of an item of an ordered multi-choice question (in all allowed combinations).
_ITEM_FLAGS = ("!", "+", "!+", "+!")

_TAG = re.compile(r"@(?P<closing>/?)(?P<name>[a-z]+)\s*(?P<params>.*)")


class _Tag(NamedTuple):
    """A tag: a line in the form `@name parameters` or `@/name`."""

    name: str
    closing: bool
    params: str


def _get_tag(file: TextFile) -> _Tag | None:
    """Get the tag on the current line of a file; None if the line is not a tag."""
    match = _TAG.fullmatch(file.current)
    if match is None:
        return None
    return _Tag(match["name"], bool(match["closing"]), match["params"].strip())


class Parser:
    """A parser that converts a question file to the structure with the data of the question.

    The parser is an object, so it may hold configuration parameters (the known locales and the reporter).
    """

    def __init__(self, known_locales: set[str] = ('en', 'cs'), reporter: Reporter | None = None) -> None:
        """Create a parser of question files.

        :param known_locales: The locales that are supported, currently only `en` and `cs`.
                              Left for future extensions/configurations.
        :param reporter: Receiver of the debug messages, information, and warnings produced during parsing.
                         A `NullReporter`, which discards them, is used if it is not given.
        """
        self._known_locales = known_locales
        self._reporter = reporter if reporter is not None else NullReporter()

    @property
    def reporter(self) -> Reporter:
        """Receiver of the messages produced during parsing (errors are raised as `ParserError` instead)."""
        return self._reporter

    @reporter.setter
    def reporter(self, reporter: Reporter | None = None) -> None:
        self._reporter = reporter if reporter is not None else NullReporter()

    def parse_file(self, path: Path | str) -> ParsedQuestion:
        """Load a question file and parse it into a new question structure.

        The file is loaded by `TextFile.load`, which also runs the preprocessor (comments, includes, and snippets).

        :param path: Path to the file to parse.
        :return: The parsed data.
        :raises ParserError: If a file cannot be loaded or the content is not valid.
        """
        self._reporter.info(f"Parsing file '{path}'.")
        file = TextFile.load(path, self._reporter)
        question = ParsedQuestion()
        texts = {"title": LocalizedTextBuilder(self._known_locales),
                 "text": LocalizedTextBuilder(self._known_locales)}
        seen: set[str] = set()  # names of the sections kept in `texts` that have already appeared in the file
        ignored = 0  # number of non-empty lines outside the sections
        first_ignored = ()  # locations of the first of them

        file.rewind()
        while not file.at_end:
            tag = _get_tag(file)
            if tag is None:
                # the lines outside the sections are ignored
                if file.current.strip():
                    if not ignored:
                        first_ignored = file.current_locations
                    ignored += 1
                file.advance()
                continue
            if tag.closing:
                raise file.error(f"Unexpected closing tag @/{tag.name}.")

            match tag.name:
                case "question":
                    self._process_tag_question(file, question, tag.params)
                case "title" | "text":
                    if tag.name in seen:
                        self._reporter.warning(
                            f"The @{tag.name} section is repeated; its content is appended to the previous one.",
                            file.current_locations,
                        )
                    seen.add(tag.name)
                    file.advance()
                    self._load_text(file, texts[tag.name], tag.name, SECTION_TAGS)
                case "correct":
                    self._process_tag_correct(file, question)
                case "wrong":
                    self._process_tag_wrong(file, question)
                case "code":
                    self._process_tag_code(file, question)
                case "item":
                    self._process_tag_item(file, question, tag.params)
                case _:
                    raise file.error(f"Unknown tag @{tag.name}.")

        if ignored:
            count = "1 non-empty line" if ignored == 1 else f"{ignored} non-empty lines"
            self._reporter.warning(f"Text outside the sections is ignored ({count} starting here).", first_ignored)
        if not question.type:
            raise file.error("The @question tag is missing.")
        question.title = texts["title"].build()
        question.text = texts["text"].build()
        self._report_question(question)
        return question

    def _report_question(self, question: ParsedQuestion) -> None:
        """Report a successfully parsed question on one line (its type, parameters, title, and sizes of its parts)."""
        parameters = " ".join(question.parameters) or "none"
        # the title is taken in the first locale it has; a title of several lines is joined into one
        title = " ".join(next(iter(question.title.values()), "").split())
        title = f"'{title}'" if title else "none"

        parts = [f"type '{question.type}'", f"parameters {parameters}", f"title {title}"]
        if question.answers:
            parts.append(f"answers {len(question.answers)} ({len(question.correct)} correct)")
        if question.items:
            parts.append(f"items {len(question.items)}")
        if question.code_lines:
            parts.append(f"code lines {len(question.code_lines)}")
        self._reporter.debug(f"Parsed question: {', '.join(parts)}.")

    def _load_text(
        self,
        file: TextFile,
        text: LocalizedTextBuilder,
        end_tag: str,
        implicit_end_tags: Sequence[str],
    ) -> bool:
        """Load the lines of a section with a localized text. The processed lines are consumed.

        :param file: The file being read (the opening tag of the section has already been consumed).
        :param text: Where the lines are appended.
        :param end_tag: Name of the tag that closes the section explicitly.
        :param implicit_end_tags: Names of the opening tags that close the section implicitly (they are not consumed).
        :return: True if the section was closed explicitly, False if it was closed implicitly.
        """
        locale = None
        while not file.at_end:
            tag = _get_tag(file)
            if tag is None:
                text.append(locale, file.current)
            elif tag.closing:
                if tag.name == locale:
                    locale = None  # the end of the text in a specific locale
                elif tag.name == end_tag:
                    file.advance()
                    return True
                else:
                    raise file.error(f"Unexpected closing tag @/{tag.name} in a section with a localized text.")
            elif tag.name in implicit_end_tags:
                return False
            elif tag.name in self._known_locales:
                locale = tag.name  # the start of the text in a specific locale
            else:
                raise file.error(f"Unexpected tag @{tag.name} in a section with a localized text.")
            file.advance()
        return False

    #
    # Processing of the individual tags (the current line of the file is the opening tag)
    #

    def _process_tag_question(self, file: TextFile, question: ParsedQuestion, params: str) -> None:
        if question.type:
            raise file.error("The @question tag must be in the file only once.")
        tokens = params.split()
        if not tokens:
            raise file.error("The @question tag requires the type of the question.")
        question.set_type(tokens[0], tokens[1:])
        file.advance()

    def _process_tag_correct(self, file: TextFile, question: ParsedQuestion) -> None:
        file.advance()
        correct = LocalizedTextBuilder(self._known_locales)
        closed = self._load_text(file, correct, "correct", ("else", *SECTION_TAGS))

        # a correct answer may continue with the @else tag followed by a mutually exclusive wrong answer
        tag = None if closed or file.at_end else _get_tag(file)
        if tag is not None and not tag.closing and tag.name == "else":
            file.advance()
            wrong = LocalizedTextBuilder(self._known_locales)
            self._load_text(file, wrong, "wrong", SECTION_TAGS)
            question.append_correct_wrong(correct.build(), wrong.build())
        else:
            question.append_correct(correct.build())

    def _process_tag_wrong(self, file: TextFile, question: ParsedQuestion) -> None:
        file.advance()
        wrong = LocalizedTextBuilder(self._known_locales)
        self._load_text(file, wrong, "wrong", SECTION_TAGS)
        question.append_wrong(wrong.build())

    def _process_tag_code(self, file: TextFile, question: ParsedQuestion) -> None:
        file.advance()
        while not file.at_end:
            tag = _get_tag(file)
            if tag is None:
                question.append_code(file.current)
            elif tag.closing and tag.name == "code":
                file.advance()
                return
            elif not tag.closing and tag.name in SECTION_TAGS:
                return  # the section is closed implicitly by the next one
            else:
                raise file.error(f"Unexpected tag @{'/' if tag.closing else ''}{tag.name} in a section with code.")
            file.advance()

    def _process_tag_item(self, file: TextFile, question: ParsedQuestion, params: str) -> None:
        # the parameters are [ <correct-order> [ <flags> ] [ <group> ] ]
        # the group name must not contain only flag characters, so we can distinguish them
        tokens = params.split()
        correct_order = None
        if tokens and tokens[0].lower() != "null":
            if not re.fullmatch(r"-?\d+", tokens[0]):
                raise file.error(f"Invalid order '{tokens[0]}' of an item (an integer or null is expected).")
            correct_order = int(tokens[0])

        tokens = tokens[1:]
        flags = tokens.pop(0) if tokens and tokens[0] in _ITEM_FLAGS else ""
        if len(tokens) > 1:
            raise file.error("The @item tag has too many parameters.")
        group = tokens[0] if tokens else None

        file.advance()
        text = LocalizedTextBuilder(self._known_locales)
        self._load_text(file, text, "item", SECTION_TAGS)
        question.append_item(ParsedItem(text.build(), correct_order, "!" in flags, "+" in flags, group))
