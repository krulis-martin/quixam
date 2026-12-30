"""Test templates in the local files (a YAML file with the configuration and a directory of questions for every group)
and their upload to Quixam."""

import json
import logging
import os
from collections.abc import Collection, Mapping
from dataclasses import dataclass, field
from itertools import pairwise
from pathlib import Path
from typing import Any

import yaml

from quixam_client.adapter.question import AdapterError, prepare_question_data, question_type_to_api_type
from quixam_client.api import ApiClient
from quixam_client.helpers import SUCCESS
from quixam_client.parser import Parser, ParserError
from quixam_client.parser.reporter import LoggerReporter

_logger = logging.getLogger(__name__)

# Known keys of the YAML file and of the configuration of a group in it.
_TEST_KEYS = ("id", "grading", "groups")
_GROUP_KEYS = ("count", "points", "pointsPerItem")


class TestError(Exception):
    """The configuration of a test or any of its questions is not valid, or its files cannot be accessed."""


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


def find_questions(base_dir: Path, group_id: str, where: str) -> list[Path]:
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


def load_question(path: Path) -> dict[str, Any]:
    """Parse a question file and convert the question to the form accepted by the API.

    :param path: Path to the question file.
    :return: The `type`, `caption`, and `data` arguments of `ApiClient.add_question`.
    :raises TestError: If the file cannot be loaded or the question is not valid.
    """
    try:
        question = Parser(reporter=LoggerReporter()).parse_file(path)
        if "en" not in question.title:
            raise AdapterError("The @title section is missing or it has no English text.")
        return {
            "type": question_type_to_api_type(question.type),
            "caption": question.title,
            "data": prepare_question_data(question),
        }
    except ParserError as error:
        raise TestError(str(error)) from error  # the message already refers to the file
    except AdapterError as error:
        raise TestError(f"{path}: {error}") from error


@dataclass(frozen=True)
class Group:
    """A group of questions, from which some are selected when a test is generated (see `Test`)."""

    id: str
    """External ID of the group; it is also the name of the directory with the questions."""

    ordering: int
    """Position of the group in the test (the first group has number 1)."""

    questions: list[Path]
    """Paths to the question files sorted by their names. The external ID of a question is the name of its file
    without the extension (i.e., the `stem` of the path)."""

    count: int
    """Number of questions selected from the group; it never exceeds the number of available questions."""

    points: int
    """Points for every question of the group (the base value if `points_per_item` is not zero)."""

    points_per_item: int
    """Points for every item of a question; 0 if the items are not graded."""

    _question_data: dict[Path, dict[str, Any]] = field(default_factory=dict, init=False, repr=False, compare=False)
    """Data of the questions that have already been parsed (see `_get_question_data`)."""

    @classmethod
    def load(cls, group_id: str, settings: Any, config_file: Path, ordering: int) -> "Group":
        """Verify the configuration of a group and find its questions. The question files are not opened.

        Parameters that are missing (or null) have default values: `count` is 1, `pointsPerItem` is 0, and `points`
        is 1 (or 0 if `pointsPerItem` is used). If there are fewer questions than `count`, a warning is logged and
        the count is reduced.

        :param group_id: ID of the group.
        :param settings: Configuration of the group from the YAML file (None if it is empty).
        :param config_file: Path to the YAML file; the directory of the group is searched for next to it.
        :param ordering: Position of the group in the test.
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

        questions = find_questions(config_file.parent, group_id, where)
        if not questions:
            raise TestError(f"{where}: there are no questions (*.md files) in the directory of the group.")
        _logger.debug("Questions found in group '%s': %s.", group_id, ", ".join(path.stem for path in questions))
        if count > len(questions):
            _logger.warning(
                "%s: %d questions should be selected, but only %d available; the count is reduced.",
                where,
                count,
                len(questions),
            )
            count = len(questions)

        return cls(
            id=group_id,
            ordering=ordering,
            questions=questions,
            count=count,
            points=points,
            points_per_item=points_per_item,
        )

    def _get_question_data(self, path: Path) -> dict[str, Any]:
        """Get the data of a question for the API (see `load_question`). The file is parsed only the first time.

        :param path: Path to the question file (one of `questions`).
        :raises TestError: If the file cannot be loaded or the question is not valid.
        """
        if path not in self._question_data:
            self._question_data[path] = load_question(path)
        return self._question_data[path]

    def verify(self) -> None:
        """Parse all questions of the group. Their data are kept, so `upload` does not parse them again.

        The errors of all invalid questions are logged; the exception raised at the end only summarizes them.

        :raises TestError: If any question is not valid.
        """
        invalid = 0
        for path in self.questions:
            try:
                self._get_question_data(path)
            except TestError as error:
                _logger.error("%s", error)
                invalid += 1
        if invalid:
            raise TestError(
                f"Verification of group '{self.id}' failed (invalid questions: {invalid} of {len(self.questions)})."
            )

    def questions_to_delete(self, existing_questions: set[str]) -> list[str]:
        """Find the questions that exist in Quixam but not in the local files.

        :param existing_questions: IDs of the questions that the group has in Quixam.
        :return: Sorted IDs of the questions to be deleted.
        """
        return sorted(existing_questions - {path.stem for path in self.questions})

    def upload(self, api: ApiClient, test_id: str, existing_questions: list[str] | None, dry_run: bool) -> None:
        """Create or update the group and all its questions. No questions are deleted (see `questions_to_delete`).

        Every question that has not been parsed yet (see `verify`) is parsed just before it is uploaded.

        :param api: API client of the Quixam instance.
        :param test_id: External ID of the test template.
        :param existing_questions: IDs of the questions that the group has in Quixam; None if the group does not exist.
        :param dry_run: If True, only log what would be done without actually changing anything.
        :raises ApiError: If an API request fails.
        :raises TestError: If a question is not valid (the questions before it have already been uploaded).
        """
        _logger.info("")  # extra line to separate the groups in the log
        _logger.info("===== %s group '%s':", "Creating" if existing_questions is None else "Updating", self.id)
        _logger.debug(
            "(%d of %d questions selected, points: %d, points per item: %d)",
            self.count,
            len(self.questions),
            self.points,
            self.points_per_item,
        )

        if not dry_run:
            api.add_group(
                test_id,
                self.id,
                points=self.points,
                points_per_item=self.points_per_item,
                count=self.count,
                ordering=self.ordering,
            )

        for question_id in self.questions_to_delete(set(existing_questions or ())):
            _logger.info("Deleting question '%s' of group '%s'.", question_id, self.id)
            if not dry_run:
                api.delete_question(test_id, self.id, question_id)

        for path in self.questions:
            action = "Updating" if path.stem in (existing_questions or ()) else "Creating"
            _logger.info("%s question '%s' of group '%s'.", action, path.stem, self.id)
            question = self._get_question_data(path)
            if not dry_run:
                api.add_question(test_id, self.id, path.stem, **question)

        if not dry_run:
            _logger.info("Group '%s' was uploaded.", self.id, extra=SUCCESS)
        _logger.info("=====")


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

        The question files are only listed; their content is neither loaded nor verified (see `verify`).

        :param test_file_path: Path to the YAML file.
        :return: The loaded test.
        :raises TestError: If a file or a directory cannot be read or the configuration is not valid.
        """
        path = Path(test_file_path)
        _logger.debug("Loading the configuration of the test from '%s'.", path)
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
                Group.load(_parse_name(name, f"{path}: the name of a group"), settings, path, ordering)
                for ordering, (name, settings) in enumerate(groups.items(), start=1)
            ],
        )

    def verify(self) -> None:
        """Parse all questions of the test and verify that they are valid. Quixam is not contacted.

        The data of the questions are kept in the groups, so `upload` does not parse them again. If this method is
        called before `upload`, an invalid question is revealed before anything is changed in Quixam.

        The errors of all invalid questions are logged; the exception raised at the end only summarizes them.

        :raises TestError: If any question is not valid.
        """
        failed_groups = []
        for group in self.groups:
            try:
                group.verify()
            except TestError:  # the individual errors have already been logged
                failed_groups.append(group.id)
        if failed_groups:
            raise TestError(
                f"Verification of test '{self.id}' failed (groups with invalid questions: {', '.join(failed_groups)})."
            )
        _logger.info("All questions of test '%s' are valid.", self.id)

    def groups_to_delete(self, existing_structure: dict[str, list[str]]) -> list[str]:
        """Find the groups that exist in Quixam but not in the local files.

        :param existing_structure: Structure of the test in Quixam (see `ApiClient.get_test_structure`).
        :return: IDs of the groups to be deleted.
        """
        local_groups = {group.id for group in self.groups}
        return [group_id for group_id in existing_structure if group_id not in local_groups]

    def upload(self, api: ApiClient, dry_run: bool) -> None:
        """Synchronize the loaded test template with the Quixam instance. Load structure from Quixam,
        create/update groups and their questions, delete groups/questions that are not present in the local files,
        and update the grading.

        Every question is parsed just before it is uploaded, so an invalid question interrupts the upload when some
        changes have already been made. Call `verify` first to prevent that.

        :param api: API client of the Quixam instance.
        :param dry_run: If True, only log what would be done without actually changing anything
        :raises ApiError: If the API request fails.
        :raises TestError: If any question is not valid.
        """
        question_count = sum(len(group.questions) for group in self.groups)
        _logger.info("Test '%s' has %d questions in %d groups.", self.id, question_count, len(self.groups))

        existing_structure = api.get_test_structure(self.id)
        _logger.debug("Current structure in Quixam: %s.", json.dumps(existing_structure, ensure_ascii=False))
        if dry_run:
            _logger.warning("Dry run: the following changes are only listed, nothing is modified in Quixam.")

        # Quixam ignores the case of the IDs when it searches for them, so everything must be deleted before the upload;
        # otherwise, if only the case of a name was changed, the newly uploaded item would be deleted
        self._delete_missing_groups(api, existing_structure, dry_run)
        for group in self.groups:
            group.upload(api, self.id, existing_structure.get(group.id), dry_run)
        _logger.info("")  # extra line to separate the groups in the log

        if self.grading is None:
            _logger.debug("The grading is not configured, so it is left unchanged in Quixam.")
        else:
            _logger.info("Setting the grading to %s.", json.dumps(self.grading, ensure_ascii=False))
            if not dry_run:
                api.set_grading(self.id, self.grading)
        if not dry_run:
            _logger.info("Test '%s' was uploaded.", self.id, extra=SUCCESS)

    def _delete_missing_groups(self, api: ApiClient, existing_structure: dict[str, list[str]], dry_run: bool) -> None:
        """Delete the groups and questions that exist in Quixam but not in the local files (see `upload`)."""
        for group_id in self.groups_to_delete(existing_structure):
            _logger.info("Deleting group '%s' and all its questions.", group_id)
            if not dry_run:
                api.delete_group(self.id, group_id)
