"""The `login` command of the CLI: it obtains an authentication token and saves it to the token file."""

import argparse
import getpass
import logging

from quixam_client.api import ApiClient, ApiError
from quixam_client.helpers import SUCCESS, Config, ConfigError, save_token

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


def ensure_login(config: Config, api: ApiClient, *, refresh: bool) -> None:
    """Make sure that a command has a token for its requests. All commands except for `login` use only the stored one.

    :param config: Configuration of the client.
    :param api: API client, which holds the stored token (if any).
    :param refresh: Whether to refresh the token and save the new one. Otherwise, only its presence is verified.
    :raises ApiError: If Quixam cannot be reached.
    :raises ConfigError: If the token cannot be saved.
    :raises LoginError: If no token is stored or Quixam does not accept it.
    """
    if api.token is None:
        raise LoginError(f"No token is stored in '{config.token_file}'; use `quixam login` first.")
    if not refresh:
        return
    try:
        token = api.refresh_token()
    except ApiError as error:
        if error.status is None:
            raise  # Quixam has not responded, so nothing is known about the token
        raise LoginError(f"Quixam does not accept the stored token ({error}); use `quixam login` first.") from error
    save_token(config.token_file, token)
    _logger.debug("The token was refreshed and saved to '%s'.", config.token_file)


def login(args: argparse.Namespace, config: Config, api: ApiClient | None) -> None:
    """Perform the `login` command: obtain an authentication token and save it to the token file.

    A stored token that Quixam still accepts is only refreshed; otherwise, the user is asked for the credentials.

    :param args: Parsed command-line arguments.
    :param config: Configuration of the client.
    :param api: API client of the configured Quixam instance, which holds the stored token (if any);
        it may be None if only the configuration is checked.
    :raises ApiError: If Quixam cannot be reached or it refuses the credentials.
    :raises ConfigError: If the URL of Quixam is not configured or the token cannot be saved.
    :raises LoginError: If the credentials are not provided.
    """
    # step 1: the configuration was verified when it was loaded, except for the URL, which is not always required
    if args.check_only or api is None:
        if not config.url:
            raise ConfigError("The URL of Quixam is not configured.")
        _logger.info("The configuration is valid (Quixam at %s, token file '%s').", config.url, config.token_file)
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
