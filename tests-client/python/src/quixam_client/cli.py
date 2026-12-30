"""Command-line interface (the `quixam` command) built on top of the library."""

import argparse
import logging
from collections.abc import Callable, Sequence
from pathlib import Path

from quixam_client import __version__, adapter
from quixam_client.adapter import AnswerError, GradedAnswer, Student, StudentError, Term, TermError, Test, TestError
from quixam_client.api import ApiClient, ApiError
from quixam_client.helpers import (
    SUCCESS,
    Config,
    ConfigError,
    FileError,
    load_config,
    load_token,
    save_json,
    setup_logging,
    verify_output_file,
)
from quixam_client.login import LoginError, ensure_login, login

PROG = "quixam"

_logger = logging.getLogger(__name__)

#
# Argument parsing and command dispatching
#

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


def _create_api(config: Config) -> ApiClient:
    """Create the API client of the configured Quixam instance. The client gets the stored token (if any).

    :raises ConfigError: If the URL of Quixam is not configured or the token file cannot be read.
    """
    if not config.url:
        raise ConfigError("The URL of Quixam is not configured (set `url` in the config file or use --url).")
    return ApiClient(config.url, load_token(config.token_file))

#
# Commands
#


def upload_template(args: argparse.Namespace, config: Config, api: ApiClient | None) -> None:
    """Perform the `upload-template` command: overwrite a test template in Quixam with the content of the local files.

    :param args: Parsed command-line arguments.
    :param config: Configuration of the client.
    :param api: API client, which holds the stored token (if any); it may be None if only the files are checked.
    :raises ApiError: If Quixam cannot be reached or it refuses a request.
    :raises ConfigError: If the token cannot be saved.
    :raises LoginError: If there is no valid token.
    :raises TestError: If the local files are not valid.
    """
    # step 1: verify the local files (the parsed questions are kept in the test, so they are not parsed again later)
    test = Test.load(args.template_yaml)
    test.verify()
    if args.check_only or api is None:
        return

    # steps 2 and 3: compare the test with the one in Quixam and make the changes (or only list them)
    ensure_login(config, api, refresh=not args.dry_run)
    test.upload(api, args.dry_run)


def sync_terms(args: argparse.Namespace, config: Config, api: ApiClient | None) -> None:
    """Perform the `sync-terms` command: create and update the terms of a test template according to a CSV file.

    :param args: Parsed command-line arguments.
    :param config: Configuration of the client.
    :param api: API client, which holds the stored token (if any); it may be None if only the file is checked.
    :raises ApiError: If Quixam cannot be reached or the current terms cannot be loaded from it.
    :raises ConfigError: If the token cannot be saved.
    :raises LoginError: If there is no valid token.
    :raises TermError: If the CSV file is not valid or the synchronization of any term has failed.
    """
    # step 1: load and verify the local file
    terms = Term.load_terms(args.terms_csv, config.timezone, args.separator)
    if args.check_only or api is None:
        return

    # steps 2 and 3: compare the terms with those in Quixam and make the changes (or only list them)
    ensure_login(config, api, refresh=not args.dry_run)
    adapter.sync_terms(api, args.test_id, terms, dry_run=args.dry_run, remove=args.remove_missing)


def register_students(args: argparse.Namespace, config: Config, api: ApiClient | None) -> None:
    """Perform the `register-students` command: register the students from a CSV file for a term.

    :param args: Parsed command-line arguments.
    :param config: Configuration of the client.
    :param api: API client, which holds the stored token (if any); it may be None if only the file is checked.
    :raises ApiError: If Quixam cannot be reached or it refuses a request.
    :raises ConfigError: If the token cannot be saved.
    :raises LoginError: If there is no valid token.
    :raises StudentError: If the CSV file is not valid or the students cannot be registered for the term.
    """
    # step 1: load and verify the local file
    students = Student.load_students(args.students_csv, args.separator)
    if args.check_only or api is None:
        return

    # steps 2 and 3: find the term and register the students (or only report what would be done)
    ensure_login(config, api, refresh=not args.dry_run)
    adapter.register_students(api, args.test_id, args.term_id, students, config.timezone, dry_run=args.dry_run)


def download_answers(args: argparse.Namespace, config: Config, api: ApiClient | None) -> None:
    """Perform the `download-answers` command: save the answers to open-text questions of a term to a JSON file.

    :param args: Parsed command-line arguments.
    :param config: Configuration of the client.
    :param api: API client, which holds the stored token (if any); it may be None if only the output file is checked.
    :raises AnswerError: If the term does not exist or it has not finished yet.
    :raises ApiError: If Quixam cannot be reached or it refuses a request.
    :raises ConfigError: If the token cannot be saved.
    :raises FileError: If the output file cannot be written.
    :raises LoginError: If there is no valid token.
    """
    # step 1: verify the output file (without writing it)
    verify_output_file(args.output_json)
    if args.check_only or api is None:
        return

    # step 2: find the term and download its answers
    ensure_login(config, api, refresh=not args.dry_run)
    answers = adapter.download_answers(api, args.test_id, args.term_id)
    if args.dry_run:
        _logger.info("Dry run: %d answers would be saved to '%s'.", len(answers), args.output_json)
        return

    # step 3: save the answers
    save_json(args.output_json, [answer.to_json() for answer in answers])
    _logger.info("%d answers were saved to '%s'.", len(answers), args.output_json, extra=SUCCESS)


def grade_answers(args: argparse.Namespace, config: Config, api: ApiClient | None) -> None:
    """Perform the `grade-answers` command: upload the grading of open-text answers from a JSON file.

    :param args: Parsed command-line arguments.
    :param config: Configuration of the client.
    :param api: API client, which holds the stored token (if any); it may be None if only the file is checked.
    :raises AnswerError: If the JSON file is not valid or the grading of any answer was refused.
    :raises ApiError: If Quixam cannot be reached or the user does not have access to it.
    :raises ConfigError: If the token cannot be saved.
    :raises LoginError: If there is no valid token.
    """
    # step 1: load and verify the local file
    answers = GradedAnswer.load_answers(args.answers_json)
    if args.check_only or api is None:
        return

    # steps 2 and 3: verify the access to Quixam and upload the grading (or only list the answers)
    ensure_login(config, api, refresh=not args.dry_run)
    adapter.grade_answers(api, answers, dry_run=args.dry_run)


# Functions that perform the commands (indexed by the names of the commands). The API client is None if only
# the inputs are checked (the `--check-only` option), since neither the URL nor the token is needed in such case.
_COMMANDS: dict[str, Callable[[argparse.Namespace, Config, ApiClient | None], None]] = {
    "login": login,
    "upload-template": upload_template,
    "sync-terms": sync_terms,
    "register-students": register_students,
    "download-answers": download_answers,
    "grade-answers": grade_answers,
}


def main(argv: Sequence[str] | None = None) -> int:
    """Entry point of the `quixam` command.

    :param argv: Command-line arguments (without the program name); `sys.argv[1:]` is used if None.
    :return: The process exit code.
    """
    args = parse_args(argv)
    setup_logging(args.quiet, args.verbose)

    command = _COMMANDS.get(args.command)
    if command is None:
        _logger.error("The '%s' command is not implemented yet.", args.command)
        return 1

    try:
        config = load_config(
            args.config, url=args.url, login=args.login, token_file=args.token_file, timezone=args.timezone
        )
        api = None if args.check_only else _create_api(config)
        command(args, config, api)
    except (AnswerError, ApiError, ConfigError, FileError, LoginError, StudentError, TermError, TestError) as error:
        _logger.error("%s", error)
        return 1
    except KeyboardInterrupt:
        _logger.error("Interrupted.")
        return 1
    return 0
