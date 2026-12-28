"""Console output of the CLI: the messages of the logging module are printed in colors."""

import logging

from rich.console import Console

# The `extra` argument of the info messages that report a success (they are printed in green).
SUCCESS = {"success": True}

# Styles of the rich console in which the messages are printed (info messages have the regular style).
_STYLE_DEBUG = "grey50"
_STYLE_SUCCESS = "green"
_STYLE_WARNING = "yellow"
_STYLE_ERROR = "red"


class ConsoleHandler(logging.Handler):
    """A logging handler that prints the messages to the console in colors.

    Errors of all kinds are red, warnings are yellow, and debug messages are gray. Info messages have
    the regular color, unless they are logged with `extra={"success": True}` (see `SUCCESS`), which makes
    them green. Errors and warnings also get the `Error:` and `Warning:` prefixes, so they can be recognized
    when the colors are not available (e.g., when the output is redirected to a file).
    Warnings and errors are printed to the standard error output, the other messages to the standard output.
    """

    def __init__(self) -> None:
        super().__init__()
        # The messages are printed as they are, so the features of the console that would alter them are
        # turned off: the markup (square brackets), the emoji codes (e.g., `:100:`), the highlighting of
        # numbers and paths, and the insertion of line breaks into the lines longer than the console.
        options = {"markup": False, "emoji": False, "highlight": False, "soft_wrap": True}
        self._stdout = Console(**options)
        self._stderr = Console(stderr=True, **options)

    def emit(self, record: logging.LogRecord) -> None:
        prefix = ""
        if record.levelno >= logging.ERROR:
            style, prefix = _STYLE_ERROR, "Error: "
        elif record.levelno >= logging.WARNING:
            style, prefix = _STYLE_WARNING, "Warning: "
        elif record.levelno >= logging.INFO:
            style = _STYLE_SUCCESS if getattr(record, "success", False) else None
        else:
            style = _STYLE_DEBUG

        console = self._stderr if record.levelno >= logging.WARNING else self._stdout
        try:
            console.print(prefix + self.format(record), style=style)
        except Exception:
            self.handleError(record)


def setup_logging(quiet: bool, verbose: bool) -> None:
    """Set up the logging of the whole package, so the messages are printed to the console.

    Debug messages are printed only in the verbose mode. In the quiet mode, only warnings and errors are printed.

    :param quiet: Whether the quiet mode is on (the `--quiet` option).
    :param verbose: Whether the verbose mode is on (the `--verbose` option).
    """
    if quiet:
        level = logging.WARNING
    elif verbose:
        level = logging.DEBUG
    else:
        level = logging.INFO

    logger = logging.getLogger("quixam_client")  # the common ancestor of the loggers of all modules of the package
    logger.setLevel(level)
    if not any(isinstance(handler, ConsoleHandler) for handler in logger.handlers):
        logger.addHandler(ConsoleHandler())
