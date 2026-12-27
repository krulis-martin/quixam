"""Reporting of the messages produced while the question files are loaded and parsed.

The parser does not print or log anything by itself. It passes its messages (debug messages, information,
and warnings) to a reporter, which decides what happens with them. Errors are not reported this way;
they are always raised as `ParserError` exceptions.
"""

import logging
from abc import ABC, abstractmethod
from collections.abc import Sequence

from quixam_client.parser.error import Location


class Reporter(ABC):
    """Interface of an object that receives the messages produced by the parser.

    Every method takes a message and the locations the message refers to. The locations have the same
    meaning as in `ParserError`: the first one is the place the message is about, and if that place is in
    an included file or in a pasted snippet, the locations of the directives that brought it in follow
    (starting with the innermost one). No locations are given if the message does not refer to any place.
    """

    @abstractmethod
    def debug(self, message: str, locations: Sequence[Location] = ()) -> None:
        """Report a detail of the processing (useful only when a problem is being investigated)."""

    @abstractmethod
    def info(self, message: str, locations: Sequence[Location] = ()) -> None:
        """Report the progress of the processing."""

    @abstractmethod
    def warning(self, message: str, locations: Sequence[Location] = ()) -> None:
        """Report a suspicious situation that does not prevent the file from being parsed."""


class NullReporter(Reporter):
    """A reporter that discards all messages."""

    def debug(self, message: str, locations: Sequence[Location] = ()) -> None:
        pass

    def info(self, message: str, locations: Sequence[Location] = ()) -> None:
        pass

    def warning(self, message: str, locations: Sequence[Location] = ()) -> None:
        pass


def _format(message: str, locations: Sequence[Location]) -> str:
    """Join a message with its locations into one text (in the same form as `ParserError` does)."""
    if not locations:
        return message
    included = "".join(f" (included from {location})" for location in locations[1:])
    return f"{locations[0]}: {message}{included}"


class LoggerReporter(Reporter):
    """A reporter that passes the messages to a logger of the standard `logging` module.

    Every method calls the method of the same name of the logger. The locations are made a part of
    the logged message, which has the same form as the errors (`<path>:<line>: <message>`).
    """

    def __init__(self, logger: logging.Logger | None = None) -> None:
        """
        :param logger: The logger to use; the logger of the parser package (`quixam_client.parser`) if not given.
        """
        self._logger = logger if logger is not None else logging.getLogger(__package__)

    def debug(self, message: str, locations: Sequence[Location] = ()) -> None:
        self._logger.debug(_format(message, locations))

    def info(self, message: str, locations: Sequence[Location] = ()) -> None:
        self._logger.info(_format(message, locations))

    def warning(self, message: str, locations: Sequence[Location] = ()) -> None:
        self._logger.warning(_format(message, locations))
