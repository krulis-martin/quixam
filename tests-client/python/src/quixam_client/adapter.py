"""Adaptation of the parsed questions to the format of the Quixam REST API."""

import re
from collections.abc import Collection, Mapping
from typing import Any

from quixam_client.parser import ParsedQuestion

# Formats of the numbers in numeric questions as known by the API, with their patterns and bases.
# If more formats are used equally often in a question, the first of them is preferred.
_NUMBER_FORMATS = {
    "dec": (re.compile(r"[+-]?[0-9]+"), 10),
    "hex": (re.compile(r"0[xX][0-9a-fA-F]+"), 16),
    "bin": (re.compile(r"0[bB][01]+"), 2),
}

# The highest number of values in the answer to a numeric question (the default limit of the API).
_MAX_NUMBERS = 10

# The highest length limit of the answer to a text question that the API accepts.
_MAX_TEXT_LENGTH = 65000


class AdapterError(Exception):
    """A question cannot be converted, since its parameters or sections do not match its type."""


def _parse_number(value: str) -> tuple[int, str]:
    """Parse an integer in any of the supported formats.

    :return: The number and the name of its format (a key of `_NUMBER_FORMATS`).
    :raises AdapterError: If the value is not a valid number.
    """
    for name, (pattern, base) in _NUMBER_FORMATS.items():
        if pattern.fullmatch(value):
            return int(value, base), name
    raise AdapterError(f"'{value}' is not a valid decimal, hexadecimal (0x), or binary (0b) integer.")


def _parse_positive_int(value: str, description: str) -> int:
    """Parse a parameter of a question that must be a positive decimal integer.

    :param value: The parameter.
    :param description: What the parameter means (used in the error message).
    :raises AdapterError: If the value is not a positive integer.
    """
    if not value.isdecimal() or int(value) < 1:
        raise AdapterError(f"The {description} must be a positive integer, but '{value}' was given.")
    return int(value)


def _check_sections(question: ParsedQuestion, allowed: Collection[str]) -> None:
    """Verify that a question has no other sections than the allowed ones (and `@title` and `@text`).

    :raises AdapterError: If there is a section that is not allowed.
    """
    present = {
        "correct": bool(question.correct),
        "wrong": len(question.answers) > len(question.correct),
        "item": bool(question.items),
        "code": bool(question.code_lines),
    }
    for section, is_present in present.items():
        if is_present and section not in allowed:
            raise AdapterError(f"The @{section} section is not allowed in a question of type '{question.type}'.")


#
# Preparation of the data specific for the individual types of questions
#


def _prepare_choice(question: ParsedQuestion) -> dict[str, Any]:
    """Prepare the data of a `single` or `multi` question. The parameter is the number of offered answers."""
    if len(question.parameters) != 1:
        raise AdapterError(
            f"A question of type '{question.type}' requires exactly one parameter (the number of offered answers)."
        )
    if question.type == "single" and len(question.correct) != 1:
        raise AdapterError(
            f"A question of type 'single' must have exactly one correct answer, but it has {len(question.correct)}."
        )
    count = _parse_positive_int(question.parameters[0], "number of offered answers")
    available = len(question.answers) - len(question.exclusive_answers)  # only one answer of a pair can be offered
    if count > available:
        raise AdapterError(
            f"The question cannot offer {count} answers, since only {available} are available "
            "(a pair of mutually exclusive answers counts as one)."
        )

    return {
        "count": count,
        "answers": question.answers,
        "correct": question.correct[0] if question.type == "single" else question.correct,
        "exclusive": question.exclusive_answers,
    }


def _prepare_numeric(question: ParsedQuestion) -> dict[str, Any]:
    """Prepare the data of a `num` or `nums` question. The parameters are the correct numbers."""
    max_count = 1 if question.type == "num" else _MAX_NUMBERS
    if not 1 <= len(question.parameters) <= max_count:
        expected = "exactly one number" if max_count == 1 else f"1 to {max_count} numbers"
        raise AdapterError(
            f"A question of type '{question.type}' requires {expected} as its parameters, "
            f"but it has {len(question.parameters)}."
        )

    numbers = [_parse_number(parameter) for parameter in question.parameters]
    formats = [number_format for _, number_format in numbers]
    data: dict[str, Any] = {"correct": [number for number, _ in numbers], "correctInOrder": True, "minCount": 1}
    if question.type == "num":
        data["maxCount"] = 1  # otherwise, the default limit applies, so the student does not know the exact count
    data["bestFormat"] = max(_NUMBER_FORMATS, key=formats.count)
    return data


def _prepare_order(question: ParsedQuestion) -> dict[str, Any]:
    """Prepare the data of an `order` question. The parameters are the limits of the number of offered items."""
    if len(question.parameters) != 2:
        raise AdapterError(
            "A question of type 'order' requires exactly two parameters (the minimal and maximal number of items)."
        )
    min_count = _parse_positive_int(question.parameters[0], "minimal number of items")
    max_count = _parse_positive_int(question.parameters[1], "maximal number of items")
    if not min_count <= max_count <= len(question.items):
        raise AdapterError(
            f"Invalid limits of the number of items ({min_count} to {max_count}): "
            f"they must be in ascending order and must not exceed the number of @item sections ({len(question.items)})."
        )
    mandatory = sum(item.mandatory for item in question.items)
    if mandatory > max_count:
        raise AdapterError(f"At most {max_count} items may be offered, but {mandatory} items are mandatory.")

    return {
        "minCount": min_count,
        "maxCount": max_count,
        "items": [
            {
                "text": item.text,
                "correctOrder": item.correct_order,
                "mandatory": item.mandatory,
                "preselected": item.preselected,
                "group": item.group,
            }
            for item in question.items
        ],
    }


def _prepare_text(question: ParsedQuestion) -> dict[str, Any]:
    """Prepare the data of a `text` question.

    The optional parameters are the maximal length of the answer and a regular expression the answer must match.
    The optional correct answer is only a sample for the teachers.
    """
    if len(question.parameters) > 2:
        raise AdapterError(
            "A question of type 'text' accepts at most two parameters "
            "(the maximal length and a regular expression without spaces)."
        )
    if len(question.correct) > 1:
        raise AdapterError("A question of type 'text' must not have more than one correct answer.")

    data: dict[str, Any] = {}
    if question.parameters:
        max_length = _parse_positive_int(question.parameters[0], "maximal length of the answer")
        if max_length > _MAX_TEXT_LENGTH:
            raise AdapterError(
                f"The maximal length of the answer must not exceed {_MAX_TEXT_LENGTH}, but {max_length} was given."
            )
        data["maxLength"] = max_length
    if len(question.parameters) == 2:
        data["regex"] = question.parameters[1]  # the PCRE syntax can be verified only by Quixam
    if question.answers and question.answers[0]:
        data["correct"] = question.answers[0]
    return data


def _prepare_dynamic(question: ParsedQuestion) -> dict[str, Any]:
    """Prepare the data of a `dynamic` question, which is generated by its code."""
    code = question.code.strip()
    if not code:
        raise AdapterError("A question of type 'dynamic' must have a non-empty @code section.")
    return {"code": code}


# Supported types of questions: the corresponding type in the API (it is empty for dynamic questions, since their type
# is set by their code), the function that prepares the data, and the names of the allowed sections.
_QUESTION_TYPES = {
    "single": ("single", _prepare_choice, ("correct", "wrong")),
    "multi": ("multi", _prepare_choice, ("correct", "wrong")),
    "num": ("numeric", _prepare_numeric, ()),
    "nums": ("numeric", _prepare_numeric, ()),
    "order": ("order", _prepare_order, ("item",)),
    "text": ("text", _prepare_text, ("correct",)),
    "dynamic": ("", _prepare_dynamic, ("code",)),
}


def prepare_question_data(question: ParsedQuestion) -> Mapping[str, Any]:
    """Convert a parsed question to the data accepted by the API.

    The parser does not verify that the parameters and sections of a question match its type, so it is done here.

    :param question: The question as returned by the parser.
    :return: Content of the question for the `data` argument of `ApiClient.add_question`. The localized texts
        are kept as `LocalizedText` objects, which the API client converts to JSON.
    :raises AdapterError: If the type of the question is not supported or the question is not valid.
    """
    if question.type not in _QUESTION_TYPES:
        raise AdapterError(f"Questions of type '{question.type}' are not supported.")
    _, prepare, allowed_sections = _QUESTION_TYPES[question.type]
    _check_sections(question, allowed_sections)
    if not question.text and question.type != "dynamic":  # the text of a dynamic question may be set by its code
        raise AdapterError("The @text section is missing or empty.")
    return {"text": question.text, **prepare(question)}


def question_type_to_api_type(question_type: str) -> str:
    """Convert the type of a question from the parser to the type accepted by the API.

    :param question_type: The type of the question as returned by the parser.
    :return: The type of the question as accepted by the API.
    :raises AdapterError: If the type of the question is not supported.
    """
    if question_type not in _QUESTION_TYPES:
        raise AdapterError(f"Questions of type '{question_type}' are not supported.")
    api_type, _, _ = _QUESTION_TYPES[question_type]
    return api_type
