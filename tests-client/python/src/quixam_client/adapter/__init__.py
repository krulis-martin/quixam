"""Adapter between the local files (test templates, test terms, students, and answers) and the Quixam REST API.

A test template is loaded from its YAML file by `Test.load`, its questions are checked by `Test.verify`,
and `Test.upload` synchronizes everything with Quixam::

    test = Test.load("startrek/config.yaml")
    test.verify()
    test.upload(api, dry_run=False)

All these steps raise `TestError` if the local files are not valid.

The terms of a test are loaded from a CSV file and verified by `Term.load_terms`, and `sync_terms`
synchronizes them with Quixam::

    terms = Term.load_terms(Path("terms.csv"), config.timezone)
    sync_terms(api, "startrek", terms)

Both steps raise `TermError` if they fail.

The students are loaded from a CSV file and verified by `Student.load_students`, and `register_students`
registers them for a term::

    students = Student.load_students(Path("students.csv"))
    register_students(api, "startrek", "t1234", students, config.timezone)

Both steps raise `StudentError` if they fail.

The answers to the open-text questions of a finished term are downloaded by `download_answers`, and they can be
saved to a JSON file by `save_json` from the `helpers` module::

    answers = download_answers(api, "startrek", "t1234")
    save_json(Path("answers.json"), [answer.to_json() for answer in answers])

Once the grading is added to the file, it is loaded and verified by `GradedAnswer.load_answers`, and `grade_answers`
uploads it to Quixam::

    graded_answers = GradedAnswer.load_answers(Path("answers.json"))
    grade_answers(api, graded_answers)

All these steps raise `AnswerError` if they fail (except for `save_json`, which raises `FileError`).

All functions that communicate with Quixam also raise `ApiError` if a request fails. The exceptions are the requests
of `sync_terms` that change individual terms and those of `grade_answers` that are refused by Quixam, which are covered
by `TermError` and `AnswerError`.
"""

from quixam_client.adapter.answers import AnswerError, GradedAnswer, download_answers, grade_answers
from quixam_client.adapter.question import AdapterError, prepare_question_data, question_type_to_api_type
from quixam_client.adapter.students import Student, StudentError, register_students
from quixam_client.adapter.terms import Term, TermError, sync_terms
from quixam_client.adapter.test import Group, Test, TestError, find_questions, load_question

__all__ = [
    "AdapterError",
    "AnswerError",
    "GradedAnswer",
    "Group",
    "Student",
    "StudentError",
    "Term",
    "TermError",
    "Test",
    "TestError",
    "download_answers",
    "find_questions",
    "grade_answers",
    "load_question",
    "prepare_question_data",
    "question_type_to_api_type",
    "register_students",
    "sync_terms",
]
