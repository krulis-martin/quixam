"""Data of a parsed question."""

from dataclasses import dataclass, field

from quixam_client.helpers import LocalizedText


@dataclass
class ParsedItem:
    """An item of an ordered multi-choice question (the `@item` section)."""

    text: LocalizedText
    """Text of the item."""

    correct_order: int | None = None
    """Position of the item in the correct answer; None if the item must not be selected."""

    mandatory: bool = False
    """Whether the item is always offered (the `!` flag)."""

    preselected: bool = False
    """Whether the item is placed in the initial answer (the `+` flag)."""

    group: str | None = None
    """ID of the group of items that are offered together; None if the item has no group."""


@dataclass
class ParsedQuestion:
    """A structure that holds all data of a question as they were parsed from a file.

    The data are not verified: the structure may hold sections that the type of the question does not allow.
    """

    type: str = ""
    """Type of the question (the first argument of the `@question` tag)."""

    parameters: list[str] = field(default_factory=list)
    """Remaining arguments of the `@question` tag."""

    title: LocalizedText = field(default_factory=LocalizedText)
    """Name of the question (the `@title` section)."""

    text: LocalizedText = field(default_factory=LocalizedText)
    """Text of the question (the `@text` section)."""

    answers: list[LocalizedText] = field(default_factory=list)
    """All answer options (the `@correct` and `@wrong` sections) in the order of their appearance."""

    correct: list[int] = field(default_factory=list)
    """Indices of the correct answers (in `answers`)."""

    exclusive_answers: list[tuple[int, int]] = field(default_factory=list)
    """Pairs of mutually exclusive correct and wrong answers (as indices in `answers`)."""

    code_lines: list[str] = field(default_factory=list)
    """Lines of the code that generates a dynamic question (the `@code` section)."""

    items: list[ParsedItem] = field(default_factory=list)
    """Items of an ordered multi-choice question (the `@item` sections)."""

    def set_type(self, type: str, parameters: list[str]) -> None:
        """Set the type of the question and its parameters."""
        self.type = type
        self.parameters = parameters

    def append_correct(self, answer: LocalizedText) -> None:
        """Append a correct answer."""
        self.correct.append(len(self.answers))
        self.answers.append(answer)

    def append_wrong(self, answer: LocalizedText) -> None:
        """Append a wrong answer."""
        self.answers.append(answer)

    def append_correct_wrong(self, correct: LocalizedText, wrong: LocalizedText) -> None:
        """Append a pair of mutually exclusive correct and wrong answers."""
        index = len(self.answers)
        self.exclusive_answers.append((index, index + 1))
        self.append_correct(correct)
        self.append_wrong(wrong)

    def append_item(self, item: ParsedItem) -> None:
        """Append an item of an ordered multi-choice question."""
        self.items.append(item)

    def append_code(self, line: str) -> None:
        """Append a line of the code."""
        self.code_lines.append(line)

    @property
    def code(self) -> str:
        """The code that generates a dynamic question."""
        return "\n".join(self.code_lines)
