"""The `login` command of the CLI: it obtains an authentication token and saves it to the token file."""

import argparse
import getpass
import logging

from quixam_client.api import ApiClient, ApiError
from quixam_client.config import Config, save_token
from quixam_client.console import SUCCESS

_logger = logging.getLogger(__name__)


class LoginError(Exception):
    """The login cannot be completed (e.g., the credentials were not provided)."""


def _ask_credentials(login_name: str | None) -> tuple[str, str]:
    """Ask the user for the credentials of a local account. The password is not echoed.

    :param login_name: The configured login name; the user is asked for it if it is not set.
    :return: The login name and the password.
    :raises LoginError: If the login name or the password is not provided.
    """
    try:
        login_name = login_name or input("Login: ").strip()
        if not login_name:
            raise LoginError("The login name must not be empty.")
        password = getpass.getpass(f"Password for '{login_name}': ")
    except EOFError:
        raise LoginError("The credentials were not provided (the input has ended).") from None
    if not password:
        raise LoginError("The password must not be empty.")
    return login_name, password


def login(args: argparse.Namespace, config: Config, api: ApiClient) -> None:
    """Perform the `login` command: obtain an authentication token and save it to the token file.

    A stored token that Quixam still accepts is only refreshed; otherwise, the user is asked for the credentials.

    :param args: Parsed command-line arguments.
    :param config: Configuration of the client.
    :param api: API client of the configured Quixam instance, which holds the stored token (if any).
    :raises ApiError: If Quixam cannot be reached or it refuses the credentials.
    :raises ConfigError: If the token cannot be saved.
    :raises LoginError: If the credentials are not provided.
    """
    # step 1: the configuration was verified when it was loaded and when the API client was created
    if args.check_only:
        _logger.info("The configuration is valid (Quixam at %s, token file '%s').", api.url, config.token_file)
        return

    # steps 2 and 3: find out whether Quixam accepts the stored token and refresh it
    if api.token is None:
        _logger.info("No token is stored in '%s'.", config.token_file)
    else:
        try:
            if args.dry_run:
                api.get_terms()  # a read-only request that reveals whether the token is accepted
                _logger.info("Quixam accepts the stored token; it would be refreshed.")
            else:
                save_token(config.token_file, api.refresh_token())
                _logger.info("The token was refreshed and saved to '%s'.", config.token_file, extra=SUCCESS)
            return
        except ApiError as error:
            if error.status is None:
                raise  # Quixam has not responded, so nothing is known about the token
            _logger.info("Quixam does not accept the stored token.")

    # step 3: log in using the credentials
    if args.dry_run:
        _logger.info("The login name and the password would be requested to obtain a new token.")
        return
    login_name, password = _ask_credentials(config.login)
    save_token(config.token_file, api.login(login_name, password))
    _logger.info("Logged in as '%s'; the token was saved to '%s'.", login_name, config.token_file, extra=SUCCESS)
