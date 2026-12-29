"""Adapter between the local files (test templates and test terms) and the Quixam REST API.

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

Both steps raise `TermError` if they fail. The upload of a test and the synchronization of the terms also
raise `ApiError` if a request to Quixam fails (except for the requests that change individual terms,
which are covered by `TermError`).
"""

from quixam_client.adapter.question import AdapterError, prepare_question_data, question_type_to_api_type
from quixam_client.adapter.terms import Term, TermError, sync_terms
from quixam_client.adapter.test import Group, Test, TestError, find_questions, load_question

__all__ = [
    "AdapterError",
    "Group",
    "Term",
    "TermError",
    "Test",
    "TestError",
    "find_questions",
    "load_question",
    "prepare_question_data",
    "question_type_to_api_type",
    "sync_terms",
]
