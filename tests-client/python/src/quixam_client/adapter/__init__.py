"""Adapter between the local files of the test templates and the Quixam REST API.

A test template is loaded from its YAML file by `Test.load`, its questions are checked by `Test.verify`,
and `Test.upload` synchronizes everything with Quixam::

    test = Test.load("startrek/config.yaml")
    test.verify()
    test.upload(api, dry_run=False)

All these steps raise `TestError` if the local files are not valid. The upload also raises `ApiError`
if a request to Quixam fails.
"""

from quixam_client.adapter.question import AdapterError, prepare_question_data, question_type_to_api_type
from quixam_client.adapter.test import Group, Test, TestError, find_questions, load_question

__all__ = [
    "AdapterError",
    "Group",
    "Test",
    "TestError",
    "find_questions",
    "load_question",
    "prepare_question_data",
    "question_type_to_api_type",
]
