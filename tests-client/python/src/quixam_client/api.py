"""Client for the Quixam REST API.

Besides the client itself (`ApiClient`), the module holds the data classes used in the arguments and
results of the API calls (`UserRef`, `Term`, and `Answer`). Texts in several languages are passed as
`LocalizedText` objects from the `helpers` module. Each of these classes can be converted to plain JSON
data by its `to_json` method and created from decoded JSON data by its `from_json` class method.
The names of the attributes follow the Python conventions (e.g., `external_id`), and the conversion
methods translate them to the keys used by the API (e.g., `externalId`).
"""

import http.client
import json
import urllib.error
import urllib.parse
import urllib.request
from collections.abc import Mapping, Sequence
from dataclasses import dataclass, field
from datetime import datetime, timezone
from typing import Any

from quixam_client import __version__
from quixam_client.helpers import LocalizedText

_USER_AGENT = f"quixam-client/{__version__}"

_API_PREFIX = "/rest"
"""Path of the REST API relative to the base URL of Quixam; it is the common prefix of all endpoints."""


def _json_default(value: Any) -> Any:
    """Convert an object to plain JSON data; it is used as the `default` hook of `json.dumps`.

    The hook allows placing the data classes of this module (and any other object with the `to_json`
    method) directly into the body of a request, even when they are nested in lists and dictionaries.
    """
    to_json = getattr(value, "to_json", None)
    if callable(to_json):
        return to_json()
    if isinstance(value, Mapping):
        return dict(value)
    raise TypeError(f"Object of type {type(value).__name__} is not JSON serializable")


def _to_dict(value: Any) -> dict[str, Any]:
    """Convert a collection returned by the API to a dictionary.

    The API encodes an associative array as a JSON list if the array is empty or if its keys happen
    to be 0, 1, 2, ... (a feature of PHP); such a list is converted back to a dictionary.
    """
    if isinstance(value, Mapping):
        return dict(value)
    if isinstance(value, list):
        return {str(index): item for index, item in enumerate(value)}
    return {}


def _quote(value: str) -> str:
    """Encode a value (e.g., an external ID) so it can be used as one segment of a URL path."""
    return urllib.parse.quote(value, safe="")


def _timestamp_to_datetime(timestamp: int | None) -> datetime | None:
    """Convert a Unix timestamp used by the API to a date-time in UTC (None is preserved)."""
    if timestamp is None:
        return None
    return datetime.fromtimestamp(timestamp, tz=timezone.utc)


def _datetime_to_timestamp(value: datetime | None) -> int | None:
    """Convert a date-time to the Unix timestamp used by the API (None is preserved).

    :raises ValueError: If the date-time is not time-zone aware.
    """
    if value is None:
        return None
    if value.tzinfo is None or value.utcoffset() is None:
        raise ValueError("The date-time must be time-zone aware.")
    return int(value.timestamp())


@dataclass
class UserRef:
    """Identification of a user (e.g., a supervisor or a student).

    A user can be identified by any of the three identifiers; those that are not known are None.
    """

    id: str | None = None
    """Internal ID of the user."""

    email: str | None = None
    """Email of the user."""

    external_id: str | None = None
    """External ID of the user."""

    def to_json(self) -> dict[str, str]:
        """Convert the object to JSON data for the API. Identifiers that are not set are left out."""
        data = {"id": self.id, "email": self.email, "externalId": self.external_id}
        return {key: value for key, value in data.items() if value}

    @classmethod
    def from_json(cls, data: Mapping[str, Any]) -> "UserRef":
        """Create the object from JSON data that describe a user. Keys other than the identifiers are ignored."""
        return cls(id=data.get("id"), email=data.get("email"), external_id=data.get("externalId"))


@dataclass
class Term:
    """A term of a test (see `ApiClient.get_terms`).

    All date-times are time-zone aware. Those loaded from the API are in UTC.
    """

    id: str
    """Internal ID of the term (required by the API calls that work with a term)."""

    external_id: str | None = None
    """External ID of the term."""

    template_id: str | None = None
    """Internal ID of the test template."""

    template_external_id: str | None = None
    """External ID of the test template."""

    supervisors: list[UserRef] = field(default_factory=list)
    """Supervisors of the term."""

    scheduled_at: datetime | None = None
    """When the term is scheduled; None if it is not scheduled."""

    started_at: datetime | None = None
    """When the term was started; None if it has not started yet."""

    finished_at: datetime | None = None
    """When the term was finished; None if it has not finished yet."""

    archived_at: datetime | None = None
    """When the term was archived; None if it has not been archived."""

    location: str = ""
    """Where the term takes place."""

    note: LocalizedText = field(default_factory=LocalizedText)
    """Note for the students."""

    enrolled_count: int = 0
    """Number of students enrolled in the term."""

    registration_count: int = 0
    """Number of students registered for the term."""

    grading: dict[str, int | None] = field(default_factory=dict)
    """Minimal points of every grade, ordered from the best grade to the worst (see `ApiClient.set_grading`)."""

    def to_json(self) -> dict[str, Any]:
        """Convert the object to JSON data in the same format as returned by the API.

        The supervisors are an exception: only their identifiers are included.
        """
        return {
            "id": self.id,
            "externalId": self.external_id,
            "templateId": self.template_id,
            "templateExternalId": self.template_external_id,
            "supervisors": [supervisor.to_json() for supervisor in self.supervisors],
            "scheduledAt": _datetime_to_timestamp(self.scheduled_at),
            "startedAt": _datetime_to_timestamp(self.started_at),
            "finishedAt": _datetime_to_timestamp(self.finished_at),
            "archivedAt": _datetime_to_timestamp(self.archived_at),
            "location": self.location,
            "note": self.note.to_json() or None,
            "enrolledCount": self.enrolled_count,
            "registrationCount": self.registration_count,
            "grading": dict(self.grading),
        }

    @classmethod
    def from_json(cls, data: Mapping[str, Any]) -> "Term":
        """Create the object from JSON data returned by the API. Unknown keys are ignored.

        :raises KeyError: If the `id` is missing.
        """
        # a collection with irregular keys is encoded as an object (see also `_to_dict`)
        supervisors = data.get("supervisors") or []
        if isinstance(supervisors, Mapping):
            supervisors = list(supervisors.values())

        return cls(
            id=data["id"],
            external_id=data.get("externalId"),
            template_id=data.get("templateId"),
            template_external_id=data.get("templateExternalId"),
            supervisors=[UserRef.from_json(supervisor) for supervisor in supervisors],
            scheduled_at=_timestamp_to_datetime(data.get("scheduledAt")),
            started_at=_timestamp_to_datetime(data.get("startedAt")),
            finished_at=_timestamp_to_datetime(data.get("finishedAt")),
            archived_at=_timestamp_to_datetime(data.get("archivedAt")),
            location=data.get("location") or "",
            note=LocalizedText.from_json(data.get("note") or None),
            enrolled_count=data.get("enrolledCount") or 0,
            registration_count=data.get("registrationCount") or 0,
            grading=_to_dict(data.get("grading")),
        )


@dataclass
class Answer:
    """An answer of a student to an open-text question (see `ApiClient.get_term_answers`)."""

    id: str
    """Internal ID of the answered question (required by `ApiClient.grade_answer`)."""

    user_id: str | None = None
    """External ID of the student."""

    question_template_id: str | None = None
    """External ID of the question in the test template."""

    question_en: str | None = None
    """English text of the question."""

    question_cs: str | None = None
    """Czech text of the question."""

    answer: str | None = None
    """The answer of the student."""

    reference_answer_en: str | None = None
    """English sample of a correct answer given by the author of the question."""

    reference_answer_cs: str | None = None
    """Czech sample of a correct answer given by the author of the question."""

    def to_json(self) -> dict[str, Any]:
        """Convert the object to JSON data in the same format as returned by the API."""
        return {
            "id": self.id,
            "userId": self.user_id,
            "questionTemplateId": self.question_template_id,
            "questionEn": self.question_en,
            "questionCs": self.question_cs,
            "answer": self.answer,
            "referenceAnswerEn": self.reference_answer_en,
            "referenceAnswerCs": self.reference_answer_cs,
        }

    @classmethod
    def from_json(cls, data: Mapping[str, Any]) -> "Answer":
        """Create the object from JSON data returned by the API. Unknown keys are ignored.

        :raises KeyError: If the `id` is missing.
        """
        return cls(
            id=data["id"],
            user_id=data.get("userId"),
            question_template_id=data.get("questionTemplateId"),
            question_en=data.get("questionEn"),
            question_cs=data.get("questionCs"),
            answer=data.get("answer"),
            reference_answer_en=data.get("referenceAnswerEn"),
            reference_answer_cs=data.get("referenceAnswerCs"),
        )


class ApiError(Exception):
    """An API call has failed.

    It is raised when the request cannot be sent, when the response is not a valid API response,
    and when the API reports a failure (e.g., invalid data, missing entity, or insufficient permissions).
    """

    def __init__(self, message: str, status: int | None = None) -> None:
        """
        :param message: Description of the failure (the message returned by the API, if available).
        :param status: HTTP status code of the response; None if no response was received.
        """
        super().__init__(message)
        self.status = status


class ApiClient:
    """A client that performs the calls of the Quixam REST API.

    The client holds the URL of the Quixam instance and the authentication token. It does not store
    the token anywhere: the caller reads and sets it using the `token` property. The client replaces
    the token by itself only when the API issues a new one (see `login` and `refresh_token`); the caller
    is responsible for saving the new token if it should outlive the client.

    All methods that perform an API call raise `ApiError` if the call fails. Unless stated otherwise,
    the calls require a valid token.
    """

    def __init__(self, url: str, token: str | None = None, *, timeout: float = 30.0) -> None:
        """
        :param url: Base URL of the Quixam web application (it must start with `http://` or `https://`).
        :param token: Authentication token; None if the user is not logged in yet.
        :param timeout: Time limit of one API call in seconds.
        :raises ValueError: If the URL is not valid.
        """
        if not url.lower().startswith(("http://", "https://")):
            raise ValueError(f"Invalid URL '{url}': it must start with http:// or https://.")
        self._url = url.rstrip("/")
        self._token = token
        self._timeout = timeout

    @property
    def url(self) -> str:
        """Base URL of the Quixam web application (without the trailing slash)."""
        return self._url

    @property
    def token(self) -> str | None:
        """The current authentication token; None if there is none.

        The value changes when it is set by the caller and when the API issues a new token.
        """
        return self._token

    @token.setter
    def token(self, token: str | None) -> None:
        self._token = token

    def _request(
        self,
        method: str,
        endpoint: str,
        *,
        query: Mapping[str, str] | None = None,
        body: Any = None,
    ) -> Any:
        """Perform one API call and return the payload of the response.

        The body is sent as JSON, and the token (if any) is sent in the `Authorization` header.
        The body may hold the data classes of this module at any depth; they are converted by their
        `to_json` methods when the body is encoded (see `_json_default`).

        The response is a JSON object with the `success` flag and the `payload`. The payload is returned
        as decoded JSON data; the calling method converts it by the `from_json` method of the particular
        data class where needed.

        :param method: HTTP method (GET, POST, or DELETE).
        :param endpoint: Path of the endpoint relative to the root of the REST API (e.g., `/terms`);
            the prefix of the API (`/rest`) is added automatically.
        :param query: Parameters of the query string.
        :param body: Data sent in the body of the request (not used by GET and DELETE).
        :return: The decoded payload of the response.
        :raises ApiError: If the call fails.
        """
        url = self._url + _API_PREFIX + endpoint
        if query:
            url += "?" + urllib.parse.urlencode(query)

        headers = {"Accept": "application/json", "User-Agent": _USER_AGENT}
        if self._token:
            headers["Authorization"] = f"Bearer {self._token}"
        data = None
        if body is not None:
            data = json.dumps(body, default=_json_default).encode("utf-8")
            headers["Content-Type"] = "application/json"

        request = urllib.request.Request(url, data=data, headers=headers, method=method)
        try:
            with urllib.request.urlopen(request, timeout=self._timeout) as response:
                status, reason, content = response.status, response.reason, response.read()
        except urllib.error.HTTPError as error:
            # the server has responded with an error status; the response may still describe the failure
            with error:
                status, reason, content = error.code, error.reason, error.read()
        except (OSError, http.client.HTTPException) as error:
            raise ApiError(f"{method} {url} failed: {getattr(error, 'reason', error)}") from error

        try:
            result = json.loads(content)
        except ValueError:
            result = None
        if isinstance(result, dict) and result.get("success") is True:
            return result.get("payload")

        # the API reports a failure as {"error": {"message": ...}}
        details = result.get("error") if isinstance(result, dict) else None
        message = details.get("message") if isinstance(details, dict) else None
        if not message:
            message = f"{method} {url} failed: unexpected response (HTTP {status} {reason})"
        raise ApiError(str(message), status)

    def _set_token(self, token: Any) -> str:
        """Verify a token issued by the API and make it the current token of the client."""
        if not isinstance(token, str) or not token:
            raise ApiError("The API has not issued a valid token.")
        self._token = token
        return token

    #
    # Authentication
    #

    def login(self, login: str, password: str, expiration: int | None = None) -> str:
        """Log in using local credentials. The issued token becomes the current token of the client.

        This call does not require a token. The current token (if any) is discarded before the call,
        since the API refuses any request with an invalid token; it is not restored if the login fails.

        :param login: Local login name (the email of the user).
        :param password: Local password.
        :param expiration: Requested validity of the token in seconds; None means the server default.
        :return: The issued token.
        """
        self._token = None
        body: dict[str, Any] = {"login": login, "password": password}
        if expiration is not None:
            body["expiration"] = expiration
        return self._set_token(self._request("POST", "/login", body=body))

    def refresh_token(self) -> str:
        """Exchange the current token for a new one. The new token becomes the current token of the client.

        The current token must be valid (it must not be expired).

        :return: The new token.
        """
        return self._set_token(self._request("POST", "/refresh"))

    #
    # Test templates
    #

    def get_test_structure(self, test_id: str) -> dict[str, list[str]]:
        """Get the groups and questions of a test template.

        :param test_id: External ID of the test template.
        :return: The external IDs of the questions of every group (indexed by the external IDs of the groups).
        """
        return _to_dict(self._request("GET", f"/templates/test/{_quote(test_id)}"))

    def set_grading(self, test_id: str, grading: Mapping[str, int | None]) -> None:
        """Set the grading of a test template.

        :param test_id: External ID of the test template.
        :param grading: Minimal points of every grade, ordered from the best grade to the worst.
            Only the last threshold may be None (no lower limit).
        """
        self._request("POST", f"/templates/test/{_quote(test_id)}/grading", body={"grading": grading})

    def add_group(
        self,
        test_id: str,
        group_id: str,
        *,
        points: int,
        points_per_item: int = 0,
        count: int = 1,
        ordering: int,
    ) -> None:
        """Create a question group, or update it if it already exists.

        :param test_id: External ID of the test template.
        :param group_id: External ID of the group.
        :param points: Points for every question of the group.
        :param points_per_item: Points for every item of a question (0 if the items are not graded).
        :param count: Number of questions selected from the group when a test is generated.
        :param ordering: Position of the group in the test.
        """
        endpoint = f"/templates/test/{_quote(test_id)}/group/{_quote(group_id)}"
        body = {"points": points, "pointsPerItem": points_per_item, "count": count, "ordering": ordering}
        self._request("POST", endpoint, body=body)

    def delete_group(self, test_id: str, group_id: str) -> None:
        """Delete a question group with all its questions.

        :param test_id: External ID of the test template.
        :param group_id: External ID of the group.
        """
        self._request("DELETE", f"/templates/test/{_quote(test_id)}/group/{_quote(group_id)}")

    def add_question(
        self,
        test_id: str,
        group_id: str,
        question_id: str,
        *,
        type: str,
        caption: LocalizedText,
        data: Mapping[str, Any],
    ) -> None:
        """Create a question, or overwrite it if it already exists.

        :param test_id: External ID of the test template.
        :param group_id: External ID of the group.
        :param question_id: External ID of the question.
        :param type: Type of the question as known by the API (`single`, `multi`, `numeric`, `order`,
            or `text`); an empty string for dynamic questions.
        :param caption: Caption of the question. The English caption is required; the API accepts
            only the `en` and `cs` locales.
        :param data: Content of the question; its structure depends on the type. The localized parts
            (e.g., the text of the question) may be given as `LocalizedText` objects.
        """
        endpoint = f"/templates/test/{_quote(test_id)}/group/{_quote(group_id)}/question/{_quote(question_id)}"
        body = {"type": type, "caption_en": caption.get("en"), "caption_cs": caption.get("cs"), "data": data}
        self._request("POST", endpoint, body=body)

    def delete_question(self, test_id: str, group_id: str, question_id: str) -> None:
        """Delete a question.

        :param test_id: External ID of the test template.
        :param group_id: External ID of the group.
        :param question_id: External ID of the question.
        """
        endpoint = f"/templates/test/{_quote(test_id)}/group/{_quote(group_id)}/question/{_quote(question_id)}"
        self._request("DELETE", endpoint)

    #
    # Test terms
    #

    def get_terms(self, test_id: str | None = None) -> list[Term]:
        """Get the terms that the user manages or supervises.

        :param test_id: External ID of a test template; if given, only its terms are returned.
        :return: The terms.
        """
        terms = self._request("GET", "/terms", query={"testId": test_id} if test_id else None)
        return [Term.from_json(term) for term in terms]

    def add_term(
        self,
        test_id: str,
        external_id: str,
        *,
        location: str | None = None,
        scheduled_at: datetime | None = None,
        supervisors: Sequence[UserRef] = (),
        note: LocalizedText | None = None,
    ) -> Term:
        """Create a term of a test template, or update it if a term with the same external ID exists.

        A term that has already started or was archived cannot be updated.

        :param test_id: External ID of the test template.
        :param external_id: External ID of the term.
        :param location: Where the term takes place.
        :param scheduled_at: When the term is scheduled (must be time-zone aware).
        :param supervisors: Supervisors of the term. The API requires that every supervisor has exactly
            one of the identifiers set. They replace the current supervisors of an updated term.
        :param note: Note for the students.
        :return: The created or updated term.
        :raises ValueError: If `scheduled_at` is not time-zone aware.
        """
        body = {
            "externalId": external_id,
            "location": location,
            "scheduledAt": _datetime_to_timestamp(scheduled_at),
            "supervisors": list(supervisors),
            "note": note,
        }
        return Term.from_json(self._request("POST", f"/terms/{_quote(test_id)}", body=body))

    def remove_term(self, term_id: str) -> None:
        """Remove a term. An archived term and a term with enrolled users cannot be removed.

        :param term_id: Internal ID of the term (the `id` of a `Term`).
        """
        self._request("DELETE", f"/term/{_quote(term_id)}")

    def register_users(self, term_id: str, users: Sequence[UserRef]) -> None:
        """Register users for a term, so they can enroll in it.

        Existing registrations are updated, and users who are already enrolled are skipped.
        Users cannot be registered for a term that has finished or was archived.

        :param term_id: Internal ID of the term (the `id` of a `Term`).
        :param users: Users to register. Every user must have at least one of the identifiers set;
            a user without an account must have the external ID or the email.
        """
        self._request("POST", f"/term/{_quote(term_id)}/users", body={"users": list(users)})

    #
    # Answers and their grading
    #

    def get_term_answers(self, term_id: str) -> list[Answer]:
        """Get the answers to the open-text questions of a finished term.

        :param term_id: Internal ID of the term (the `id` of a `Term`).
        :return: The answers.
        """
        answers = self._request("GET", f"/term/{_quote(term_id)}/answers")
        return [Answer.from_json(answer) for answer in answers]

    def grade_answer(
        self,
        question_id: str,
        *,
        public_comment: str | None = None,
        private_comment: str | None = None,
        points: int | None = None,
        correctness: float | None = None,
    ) -> bool:
        """Set the grading of the last answer to a question. Values that are None are not changed.

        :param question_id: Internal ID of the answered question (the `id` of an `Answer`).
        :param public_comment: Comment visible to the student.
        :param private_comment: Comment visible only to the teachers.
        :param points: Points awarded for the answer.
        :param correctness: Correctness from 0.0 (completely wrong) to 1.0 (completely correct).
        :return: True if the grading was changed, False if it was already the same.
        """
        values = {
            "publicComment": public_comment,
            "privateComment": private_comment,
            "points": points,
            "correctness": correctness,
        }
        body = {key: value for key, value in values.items() if value is not None}
        if not body:
            return False  # there is nothing to change, so the API is not called

        result = self._request("POST", f"/grade-answer/{_quote(question_id)}", body=body)
        return bool(_to_dict(result).get("changed"))
