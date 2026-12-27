"""Command-line interface (the `quixam` command) built on top of the library."""

import argparse
import logging
from collections.abc import Sequence
from pathlib import Path

from rich.console import Console

from quixam_client import __version__

PROG = "quixam"

_logger = logging.getLogger(__name__)

# Values of the common options when they are not given on the command line. None means "not given",
# so the value from the config file (or the built-in default) is used later.
_COMMON_DEFAULTS: dict[str, object] = {
    "config": None,
    "check_only": False,
    "dry_run": False,
    "quiet": False,
    "verbose": False,
    "url": None,
    "login": None,
    "token_file": None,
    "timezone": None,
}


def _separator(value: str) -> str:
    """Argument type of the CSV cell separator."""
    if len(value) != 1:
        raise argparse.ArgumentTypeError("the separator must be a single character")
    return value


def _add_common_options(parser: argparse.ArgumentParser) -> None:
    """Add the options shared by all commands to the given parser.

    The options are added both to the main parser and to the parser of every command, so they can be
    written before or after the command name. All of them use `argparse.SUPPRESS` as the default;
    otherwise, the defaults of a command parser would overwrite the values parsed by the main parser.
    The real defaults (see `_COMMON_DEFAULTS`) are filled in by `parse_args`.
    """
    common = parser.add_argument_group("common options")
    common.add_argument(
        "-c",
        "--config",
        metavar="<PATH>",
        type=Path,
        default=argparse.SUPPRESS,
        help="path to the config file (default: ./config.yaml)",
    )
    mode = common.add_mutually_exclusive_group()
    mode.add_argument(
        "--check-only",
        action="store_true",
        default=argparse.SUPPRESS,
        help="only verify the inputs; do not connect to Quixam REST API",
    )
    mode.add_argument(
        "--dry-run",
        action="store_true",
        default=argparse.SUPPRESS,
        help="show what would be done without changing anything",
    )
    verbosity = common.add_mutually_exclusive_group()
    verbosity.add_argument(
        "-q",
        "--quiet",
        action="store_true",
        default=argparse.SUPPRESS,
        help="print only errors and warnings",
    )
    verbosity.add_argument(
        "-v",
        "--verbose",
        action="store_true",
        default=argparse.SUPPRESS,
        help="print much more detailed output",
    )
    common.add_argument(
        "-V",
        "--version",
        action="version",
        version=f"{PROG} {__version__}",
        help="show the version of the client and exit",
    )

    overrides = parser.add_argument_group(
        "configuration options", "These options override the values from the config file."
    )
    overrides.add_argument(
        "--url",
        metavar="<URL>",
        default=argparse.SUPPRESS,
        help="base URL of the Quixam instance",
    )
    overrides.add_argument(
        "--login",
        metavar="<NAME>",
        default=argparse.SUPPRESS,
        help="local login name used by the login command",
    )
    overrides.add_argument(
        "--token-file",
        metavar="<PATH>",
        type=Path,
        default=argparse.SUPPRESS,
        help="file where the authentication token is stored",
    )
    overrides.add_argument(
        "--timezone",
        metavar="<NAME>",
        default=argparse.SUPPRESS,
        help="time zone (IANA name) for dates without one and for printed dates",
    )


def _add_separator_option(parser: argparse.ArgumentParser) -> None:
    """Add the option that sets the cell separator of the input CSV file."""
    parser.add_argument(
        "--separator",
        metavar="<SEP>",
        type=_separator,
        default=",",
        help="cell separator of the CSV file (default: comma)",
    )


def build_parser() -> argparse.ArgumentParser:
    """Create the parser of the `quixam` command with all its commands."""
    parser = argparse.ArgumentParser(
        prog=PROG,
        description="Command-line client that manages tests in a Quixam instance over its REST API.",
        allow_abbrev=False,
    )
    _add_common_options(parser)

    commands = parser.add_subparsers(title="commands", dest="command", metavar="<COMMAND>", required=True)

    def add_command(name: str, summary: str) -> argparse.ArgumentParser:
        command = commands.add_parser(name, help=summary, description=summary, allow_abbrev=False)
        _add_common_options(command)
        return command

    add_command("login", "Obtain an authentication token and save it to the token file.")

    upload_template = add_command(
        "upload-template",
        "Upload a test template from the local files and overwrite the one stored in Quixam.",
    )
    upload_template.add_argument(
        "template_yaml", metavar="<TEMPLATE_YAML>", type=Path, help="YAML file of the test template"
    )

    sync_terms = add_command(
        "sync-terms", "Create and update the terms of a test template according to a CSV file."
    )
    sync_terms.add_argument(
        "--remove-missing",
        action="store_true",
        help="also remove the terms that exist in Quixam but not in the file",
    )
    _add_separator_option(sync_terms)
    sync_terms.add_argument("test_id", metavar="<TEST_ID>", help="external ID of the test template")
    sync_terms.add_argument("terms_csv", metavar="<TERMS_CSV>", type=Path, help="CSV file with the terms")

    register_students = add_command("register-students", "Register students for a term from a CSV file.")
    _add_separator_option(register_students)
    register_students.add_argument("test_id", metavar="<TEST_ID>", help="external ID of the test template")
    register_students.add_argument("term_id", metavar="<TERM_ID>", help="external ID of the term")
    register_students.add_argument(
        "students_csv", metavar="<STUDENTS_CSV>", type=Path, help="CSV file with the students"
    )

    download_answers = add_command(
        "download-answers", "Download the answers to open-text questions of a finished term to a JSON file."
    )
    download_answers.add_argument("test_id", metavar="<TEST_ID>", help="external ID of the test template")
    download_answers.add_argument("term_id", metavar="<TERM_ID>", help="external ID of the term")
    download_answers.add_argument(
        "output_json", metavar="<OUTPUT_JSON>", type=Path, help="JSON file where the answers are saved"
    )

    grade_answers = add_command("grade-answers", "Upload the grading of open-text answers from a JSON file.")
    grade_answers.add_argument(
        "answers_json", metavar="<ANSWERS_JSON>", type=Path, help="JSON file with the graded answers"
    )

    return parser


def parse_args(argv: Sequence[str] | None = None) -> argparse.Namespace:
    """Parse the command-line arguments.

    The result always holds the name of the command (`command`), all common options (see
    `_COMMON_DEFAULTS`), and the arguments and options of the selected command. Invalid arguments
    terminate the process with exit code 2 (the standard behavior of argparse).

    :param argv: Command-line arguments (without the program name); `sys.argv[1:]` is used if None.
    :return: The parsed arguments.
    """
    parser = build_parser()
    args = parser.parse_args(argv)

    for name, default in _COMMON_DEFAULTS.items():
        if not hasattr(args, name):
            setattr(args, name, default)

    # argparse checks exclusive options only within one parser, so it does not detect a conflict when
    # one option is written before the command name and the other one after it
    if args.check_only and args.dry_run:
        parser.error("argument --dry-run: not allowed with argument --check-only")
    if args.quiet and args.verbose:
        parser.error("argument -v/--verbose: not allowed with argument -q/--quiet")

    return args


# Styles of the rich console in which the messages are printed (info messages have the regular style).
_STYLE_DEBUG = "grey50"
_STYLE_SUCCESS = "green"
_STYLE_WARNING = "yellow"
_STYLE_ERROR = "red"


class _ConsoleHandler(logging.Handler):
    """A logging handler that prints the messages to the console in colors.

    Errors of all kinds are red, warnings are yellow, and debug messages are gray. Info messages have
    the regular color, unless they are logged with `extra={"success": True}`, which makes them green.
    Errors and warnings also get the `Error:` and `Warning:` prefixes, so they can be recognized when
    the colors are not available (e.g., when the output is redirected to a file).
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


def _setup_logging(quiet: bool, verbose: bool) -> None:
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

    logger = logging.getLogger(__package__)  # the common ancestor of the loggers of all modules of the package
    logger.setLevel(level)
    if not any(isinstance(handler, _ConsoleHandler) for handler in logger.handlers):
        logger.addHandler(_ConsoleHandler())


def main(argv: Sequence[str] | None = None) -> int:
    """Entry point of the `quixam` command.

    :param argv: Command-line arguments (without the program name); `sys.argv[1:]` is used if None.
    :return: The process exit code.
    """
    args = parse_args(argv)
    _setup_logging(args.quiet, args.verbose)
    _logger.error("The '%s' command is not implemented yet.", args.command)
    return 1
