"""Answers to open-text questions: their download from Quixam and the upload of their grading from a JSON file."""

import logging
from dataclasses import dataclass
from pathlib import Path
from typing import Any

from quixam_client.api import Answer, ApiClient, ApiError, Term
from quixam_client.helpers import SUCCESS, FileError, load_json

_logger = logging.getLogger(__name__)

# Separator of the evaluations in different languages, which are saved together as one comment.
_EVALUATION_SEPARATOR = "\n\n-----\n\n"


class AnswerError(ValueError):
    """The JSON file with the answers is not valid or cannot be read, the answers cannot be downloaded,
    or the grading of some answers has failed."""


@dataclass(frozen=True)
class GradedAnswer:
    """The grading of one answer loaded from a JSON file (see `load_answers`).
    All its parts (except the ID) are optional."""

    id: str
    """Internal ID of the answered question (the `id` of an `Answer`)."""

    correctness: float | None = None
    """Correctness from 0.0 (completely wrong) to 1.0 (completely correct); None if it is not specified."""

    evaluation_en: str | None = None
    """English text of the evaluation; None if it is not specified."""

    evaluation_cs: str | None = None
    """Czech text of the evaluation; None if it is not specified."""

    @property
    def private_comment(self) -> str | None:
        """The evaluations in all languages joined to one comment for the teachers; None if there are none.

        If all the evaluations that are specified are empty, so is the comment (it erases the one in Quixam).
        """
        texts = [text for text in (self.evaluation_cs, self.evaluation_en) if text is not None]
        return _EVALUATION_SEPARATOR.join(text for text in texts if text) if texts else None

    @property
    def is_graded(self) -> bool:
        """Whether there is anything to be uploaded to Quixam."""
        return self.correctness is not None or self.private_comment is not None

    @classmethod
    def _from_json(cls, data: Any) -> "GradedAnswer":
        """Create the object from one item of the JSON file. Unknown keys are ignored, null means a missing value.

        :raises AnswerError: If the item is not an object, it has no ID, or its grading is not valid.
        """
        if not isinstance(data, dict):
            raise AnswerError("an object with an answer is expected.")
        answer_id = data.get("id")
        if not isinstance(answer_id, str) or not answer_id:
            raise AnswerError("the 'id' of the answer is missing or it is not a non-empty string.")

        correctness = data.get("correctness")
        if correctness is not None:
            is_number = isinstance(correctness, (int, float)) and not isinstance(correctness, bool)
            if not is_number or not 0 <= correctness <= 1:  # NaN, which Python accepts in JSON, is refused as well
                raise AnswerError(
                    f"'correctness' of answer '{answer_id}' must be a number from 0.0 to 1.0, "
                    f"but {correctness!r} was given."
                )
            correctness = float(correctness)

        for key in ("evaluationEn", "evaluationCs"):
            if data.get(key) is not None and not isinstance(data[key], str):
                raise AnswerError(f"'{key}' of answer '{answer_id}' must be a string, but {data[key]!r} was given.")

        return cls(
            id=answer_id,
            correctness=correctness,
            evaluation_en=data.get("evaluationEn"),
            evaluation_cs=data.get("evaluationCs"),
        )

    @classmethod
    def load_answers(cls, path: Path) -> list["GradedAnswer"]:
        """Load the grading of the answers from a JSON file and verify its validity. Quixam is not contacted.

        The file holds a list of the downloaded answers (see `Answer.to_json`) with the grading added to them.
        The errors of all invalid answers are logged; the exception raised at the end only summarizes them.

        :param path: Path to the JSON file.
        :return: All answers in the same order as in the file, including those without any grading (see `is_graded`).
        :raises AnswerError: If the file cannot be read, it is not a valid JSON file, or any of the answers is not
            valid.
        """
        try:
            content = load_json(path)
        except FileError as error:
            raise AnswerError(str(error)) from error  # the message already refers to the file
        if not isinstance(content, list):
            raise AnswerError(f"{path}: the file must hold a list of objects with the answers.")

        answers: dict[str, GradedAnswer] = {}  # indexed by the IDs
        invalid = 0
        for position, data in enumerate(content, start=1):
            try:
                answer = cls._from_json(data)
                if answer.id in answers:
                    raise AnswerError(f"ID '{answer.id}' is already used by a previous answer.")
                answers[answer.id] = answer
            except AnswerError as error:
                _logger.error("%s: item %d: %s", path, position, error)
                invalid += 1
        if invalid:
            raise AnswerError(f"Verification of the answers in '{path}' failed (invalid answers: {invalid}).")

        graded = sum(answer.is_graded for answer in answers.values())
        if not graded:
            _logger.warning("%s: there are no answers with grading in the file.", path)
        _logger.info("Answers loaded from '%s': %d (with grading: %d).", path, len(answers), graded)
        return list(answers.values())


def _find_finished_term(api: ApiClient, test_id: str, term_id: str) -> Term:
    """Find a term in Quixam and verify that its answers can be downloaded.

    :param api: API client of the Quixam instance.
    :param test_id: External ID of the test template.
    :param term_id: External ID of the term (its case is ignored, as in Quixam).
    :raises ApiError: If the API request fails.
    :raises AnswerError: If there is no such term or it has not finished yet.
    """
    for term in api.get_terms(test_id):
        if term.external_id and term.external_id.casefold() == term_id.casefold():
            break
    else:
        # the API does not list the archived terms, so they cannot be told from those that do not exist
        raise AnswerError(
            f"Term '{term_id}' of test '{test_id}' was not found "
            "(it does not exist, it was archived, or you do not have access to it)."
        )

    if term.finished_at is None:
        raise AnswerError(f"The answers of term '{term.external_id}' cannot be downloaded, since it has not finished.")
    return term


def download_answers(api: ApiClient, test_id: str, term_id: str) -> list[Answer]:
    """Download the answers to the open-text questions of a finished term. Nothing is modified in Quixam.

    :param api: API client of the Quixam instance.
    :param test_id: External ID of the test template.
    :param term_id: External ID of the term.
    :return: The answers (they can be converted to JSON data by `Answer.to_json`).
    :raises ApiError: If an API request fails.
    :raises AnswerError: If the term does not exist or it has not finished yet.
    """
    term = _find_finished_term(api, test_id, term_id)
    _logger.info("Downloading the answers of term '%s'.", term.external_id)
    answers = api.get_term_answers(term.id)
    if not answers:
        _logger.warning("There are no answers to open-text questions in term '%s'.", term.external_id)
    _logger.debug("Answers downloaded: %d.", len(answers))
    return answers


def grade_answers(api: ApiClient, answers: list[GradedAnswer], *, dry_run: bool = False) -> None:
    """Upload the grading of the answers to Quixam. The answers without any grading are skipped.

    Only the parts of the grading that are specified are changed; the points are never changed. If Quixam refuses
    the grading of one answer (e.g., its ID is not known), the error is logged and the remaining answers are still
    processed. The upload can be safely repeated.

    :param api: API client of the Quixam instance.
    :param answers: Answers loaded from the JSON file (see `GradedAnswer.load_answers`).
    :param dry_run: If True, only log what would be done without actually changing anything. The existence of the
        individual answers is not verified, since the API does not allow it.
    :raises ApiError: If the user does not have access to Quixam (nothing has been changed yet), or if Quixam stops
        responding (the remaining answers are not processed).
    :raises AnswerError: If the grading of any answer was refused (raised after all answers are processed).
    """
    api.get_terms()  # a read-only request that reveals whether the token is accepted and the user is a teacher
    if dry_run:
        _logger.warning("Dry run: the following changes are only listed, nothing is modified in Quixam.")

    failed = 0
    for answer in answers:
        if not answer.is_graded:
            _logger.debug("Skipping answer '%s' (it has no grading).", answer.id)
            continue
        if dry_run:
            _logger.info("Grading answer '%s'.", answer.id)
            continue
        try:
            changed = api.grade_answer(
                answer.id, private_comment=answer.private_comment, correctness=answer.correctness
            )
            result = "was changed" if changed else "is already the same"
            _logger.info("The grading of answer '%s' %s.", answer.id, result)
        except ApiError as error:
            if error.status is None:
                raise  # Quixam has not responded, so the other requests would most likely fail as well
            _logger.error("Answer '%s' was not graded: %s", answer.id, error)
            failed += 1

    if failed:
        raise AnswerError(f"Grading of the answers failed (failed answers: {failed}).")
    if not dry_run:
        _logger.info("The grading of the answers was uploaded.", extra=SUCCESS)
