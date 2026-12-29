"""Local files of a test template: a YAML file with the configuration and a directory of questions for every group."""

import logging
import os
from collections.abc import Collection, Mapping
from dataclasses import dataclass
from itertools import pairwise
from pathlib import Path
from typing import Any

import yaml

_logger = logging.getLogger(__name__)

# Known keys of the YAML file and of the configuration of a group in it.
_TEST_KEYS = ("id", "grading", "groups")
_GROUP_KEYS = ("count", "points", "pointsPerItem")


class TestError(Exception):
    """The configuration of a test is not valid, or its files cannot be accessed."""


def _read_yaml(path: Path) -> dict[Any, Any]:
    """Read a YAML file that holds a mapping.

    :raises TestError: If the file cannot be read or its content is not a mapping.
    """
    try:
        content = yaml.safe_load(path.read_text(encoding="utf-8"))
    except UnicodeError:
        raise TestError(f"{path}: the file is not a text file in the UTF-8 encoding.") from None
    except OSError as error:
        raise TestError(f"{path}: the file cannot be read: {error.strerror}") from error
    except yaml.YAMLError as error:
        raise TestError(f"{path}: the file is not a valid YAML file: {error}") from error
    if not isinstance(content, dict):
        raise TestError(f"{path}: the file must hold a mapping with the configuration of a test.")
    return content


def _warn_unknown_keys(data: Mapping[Any, Any], known: Collection[str], where: str) -> None:
    """Log a warning if there are any unknown keys (they are ignored, but they may be misspelled)."""
    unknown = [f"'{key}'" for key in data if key not in known]
    if unknown:
        _logger.warning("%s: unknown keys are ignored: %s.", where, ", ".join(unknown))


def _parse_name(value: Any, description: str) -> str:
    """Verify a name (the ID of a test, the name of a group, or a mark) and convert it to a string.

    Integers are accepted, since they are often used as names (especially as marks). Other types are refused:
    YAML converts some values without quotes (e.g., `no` or `1.10`), and their original form is not known.

    :param value: The value from the YAML file.
    :param description: What the name denotes (used in the error message).
    :raises TestError: If the value cannot be used as a name.
    """
    if isinstance(value, bool) or not isinstance(value, (str, int)) or not str(value).strip():
        raise TestError(f"{description} must be a non-empty string, but {value!r} was given (are quotes missing?).")
    return str(value)


def _parse_int(value: Any, description: str) -> int:
    """Verify that a value from the YAML file is an integer.

    :param value: The value from the YAML file.
    :param description: What the value means (used in the error message).
    :raises TestError: If the value is not an integer.
    """
    if isinstance(value, bool) or not isinstance(value, int):
        raise TestError(f"{description} must be an integer, but {value!r} was given.")
    return value


def _parse_grading(data: Any, where: str) -> dict[str, int | None]:
    """Verify the grading of a test (see `Test.grading`).

    :param data: The value from the YAML file.
    :param where: Prefix of the error messages.
    :raises TestError: If the grading is not valid.
    """
    if not isinstance(data, dict):
        raise TestError(f"{where}: a mapping of marks to their minimal points is expected.")

    grading: dict[str, int | None] = {}
    for key, value in data.items():
        mark = _parse_name(key, f"{where}: a mark")
        grading[mark] = None if value is None else _parse_int(value, f"{where}: the threshold of mark '{mark}'")

    for (mark, threshold), (next_mark, next_threshold) in pairwise(grading.items()):
        if threshold is None:
            raise TestError(f"{where}: only the last threshold may be null, but mark '{mark}' is not the last one.")
        if next_threshold is not None and next_threshold >= threshold:
            raise TestError(
                f"{where}: the thresholds must be in strictly descending order, "
                f"but mark '{next_mark}' ({next_threshold}) follows mark '{mark}' ({threshold})."
            )
    return grading


def _find_questions(base_dir: Path, group_id: str, where: str) -> list[Path]:
    """Find the question files of a group. Hidden files (starting with a dot) are ignored.

    :param base_dir: Directory where the directories of the groups are.
    :param group_id: ID of the group, which is also the name of its directory.
    :param where: Prefix of the error messages.
    :return: Paths to the files sorted by their names.
    :raises TestError: If the directory does not exist or cannot be read.
    """
    directory = base_dir / group_id
    try:
        # searching the list ensures that the name matches exactly (even if the file system is case-insensitive)
        # and that it is not a path to some other place (like `..`)
        if group_id not in os.listdir(base_dir) or not directory.is_dir():
            raise TestError(f"{where}: there is no directory with exactly this name in '{base_dir}'.")
        return sorted(
            path
            for path in directory.iterdir()
            if path.suffix == ".md" and not path.name.startswith(".") and path.is_file()
        )
    except OSError as error:
        raise TestError(f"{where}: directory '{directory}' cannot be read: {error.strerror}") from error


@dataclass(frozen=True)
class Group:
    """A group of questions, from which some are selected when a test is generated (see `Test`)."""

    id: str
    """External ID of the group; it is also the name of the directory with the questions."""

    questions: list[Path]
    """Paths to the question files sorted by their names. The external ID of a question is the name of its file
    without the extension (i.e., the `stem` of the path)."""

    count: int
    """Number of questions selected from the group; it never exceeds the number of available questions."""

    points: int
    """Points for every question of the group (the base value if `points_per_item` is not zero)."""

    points_per_item: int
    """Points for every item of a question; 0 if the items are not graded."""

    @classmethod
    def load(cls, group_id: str, settings: Any, config_file: Path) -> "Group":
        """Verify the configuration of a group and find its questions. The question files are not opened.

        Parameters that are missing (or null) have default values: `count` is 1, `pointsPerItem` is 0, and `points`
        is 1 (or 0 if `pointsPerItem` is used). If there are fewer questions than `count`, a warning is logged and
        the count is reduced.

        :param group_id: ID of the group.
        :param settings: Configuration of the group from the YAML file (None if it is empty).
        :param config_file: Path to the YAML file; the directory of the group is searched for next to it.
        :return: The loaded group.
        :raises TestError: If the configuration is not valid or the group has no questions.
        """
        where = f"{config_file}: group '{group_id}'"
        if settings is None:
            settings = {}
        if not isinstance(settings, dict):
            raise TestError(f"{where}: a mapping with the configuration of the group is expected.")
        _warn_unknown_keys(settings, _GROUP_KEYS, where)

        values = {
            key: _parse_int(settings[key], f"{where}: '{key}'") for key in _GROUP_KEYS if settings.get(key) is not None
        }
        points_per_item = values.get("pointsPerItem", 0)
        points = values.get("points", 0 if points_per_item else 1)
        count = values.get("count", 1)
        if count < 1:
            raise TestError(f"{where}: 'count' must be positive, but {count} was given.")

        questions = _find_questions(config_file.parent, group_id, where)
        if not questions:
            raise TestError(f"{where}: there are no questions (*.md files) in the directory of the group.")
        if count > len(questions):
            _logger.warning(
                "%s: %d questions should be selected, but only %d available; the count is reduced.",
                where,
                count,
                len(questions),
            )
            count = len(questions)

        return cls(id=group_id, questions=questions, count=count, points=points, points_per_item=points_per_item)


@dataclass(frozen=True)
class Test:
    """A test template loaded from the local files (see `load`)."""

    id: str
    """External ID of the test template."""

    grading: dict[str, int | None] | None
    """Minimal points of every mark, ordered from the best mark to the worst. Only the last threshold may be None
    (no lower limit). The whole grading is None if it is not configured."""

    base_dir: Path
    """Directory of the YAML file, which also holds the directories of the groups."""

    groups: list[Group]
    """Groups of questions in the order in which they appear in the test."""

    @classmethod
    def load(cls, test_file_path: Path | str) -> "Test":
        """Load the configuration of a test and find the questions of all its groups.

        The question files are only listed; their content is neither loaded nor verified.

        :param test_file_path: Path to the YAML file.
        :return: The loaded test.
        :raises TestError: If a file or a directory cannot be read or the configuration is not valid.
        """
        path = Path(test_file_path)
        data = _read_yaml(path)
        _warn_unknown_keys(data, _TEST_KEYS, str(path))
        for key in ("id", "groups"):
            if data.get(key) is None:
                raise TestError(f"{path}: the required key '{key}' is missing or empty.")

        test_id = _parse_name(data["id"], f"{path}: the ID of the test")
        grading = data.get("grading")
        if grading is not None:
            grading = _parse_grading(grading, f"{path}: grading")

        groups = data["groups"]
        if not isinstance(groups, dict) or not groups:
            raise TestError(f"{path}: 'groups' must be a non-empty mapping of group names to their configuration.")

        return cls(
            id=test_id,
            grading=grading,
            base_dir=path.parent,
            groups=[
                Group.load(_parse_name(name, f"{path}: the name of a group"), settings, path)
                for name, settings in groups.items()
            ],
        )
