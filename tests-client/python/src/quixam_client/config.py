"""Client configuration (instance URL, login, time zone) and auth-token storage."""

import datetime
import os
from dataclasses import dataclass
from pathlib import Path
from zoneinfo import ZoneInfo

import yaml

DEFAULT_CONFIG_FILE = Path("config.yaml")
DEFAULT_TOKEN_FILE = Path(".auth-token")
DEFAULT_TIMEZONE = "UTC"

# Names of the parameters that may appear in the config file.
_PARAMETERS = ("url", "login", "token_file", "timezone")


class ConfigError(Exception):
    """The configuration is not valid, or the config file or the token file cannot be accessed."""


@dataclass(frozen=True)
class Config:
    """Configuration of the client (see `load_config`)."""

    url: str | None
    """Base URL of the Quixam web application; None if it is not configured."""

    login: str | None
    """Local login name; None if it is not configured."""

    token_file: Path
    """File where the authentication token is stored (see `load_token` and `save_token`)."""

    timezone: datetime.tzinfo
    """Time zone for dates without one and for printed dates."""


def _read_config_file(path: Path, *, required: bool) -> dict[str, str]:
    """Read the parameters from a config file. Parameters without a value are left out.

    :param path: Path to the config file.
    :param required: Whether a missing file is an error; if not, a missing file yields no parameters.
    :raises ConfigError: If the file cannot be read or its content is not valid.
    """
    try:
        content = yaml.safe_load(path.read_text(encoding="utf-8"))
    except FileNotFoundError:
        if required:
            raise ConfigError(f"Config file '{path}' does not exist.") from None
        return {}
    except (OSError, UnicodeError) as error:
        raise ConfigError(f"Cannot read config file '{path}': {error}") from error
    except yaml.YAMLError as error:
        raise ConfigError(f"Config file '{path}' is not a valid YAML file: {error}") from error

    if content is None:
        return {}  # the file is empty
    if not isinstance(content, dict):
        raise ConfigError(f"Config file '{path}' must hold a mapping of parameters to their values.")

    values: dict[str, str] = {}
    for name, value in content.items():
        if name not in _PARAMETERS:
            raise ConfigError(f"Unknown parameter '{name}' in config file '{path}'.")
        if value is None:
            continue
        if not isinstance(value, str):
            raise ConfigError(f"Parameter '{name}' in config file '{path}' must be a string.")
        if value.strip():
            values[name] = value.strip()
    return values


def _get_timezone(name: str) -> datetime.tzinfo:
    """Get a time zone by its IANA name.

    :raises ConfigError: If the time zone is not known.
    """
    if name.upper() == "UTC":
        return datetime.timezone.utc  # UTC does not need the time zone database, which some systems lack
    try:
        return ZoneInfo(name)
    except (KeyError, ValueError, OSError) as error:
        raise ConfigError(f"Unknown time zone '{name}'.") from error


def load_config(
    config_file: Path | None = None,
    *,
    url: str | None = None,
    login: str | None = None,
    token_file: Path | None = None,
    timezone: str | None = None,
) -> Config:
    """Load the configuration of the client.

    Every parameter is taken from the first source that provides it: the argument of this function
    (i.e., a command-line option), the config file, and the default value.

    A relative path of the token file is resolved against the working directory if it is given by
    the argument. A path from the config file is resolved against the directory of the config file,
    and so is the default path.

    :param config_file: Path to the config file, which must exist. If None, `config.yaml` in the working
        directory is used, and it does not have to exist.
    :param url: Base URL of the Quixam web application.
    :param login: Local login name.
    :param token_file: File where the authentication token is stored.
    :param timezone: IANA name of the time zone.
    :return: The configuration.
    :raises ConfigError: If the config file cannot be read or a parameter is not valid.
    """
    path = config_file or DEFAULT_CONFIG_FILE
    values = _read_config_file(path, required=config_file is not None)

    url = url or values.get("url")
    if url and not url.lower().startswith(("http://", "https://")):
        raise ConfigError(f"Invalid URL '{url}': it must start with http:// or https://.")

    if token_file is None:
        token_file = path.parent / Path(values.get("token_file", DEFAULT_TOKEN_FILE)).expanduser()

    return Config(
        url=url or None,
        login=login or values.get("login"),
        token_file=token_file,
        timezone=_get_timezone(timezone or values.get("timezone") or DEFAULT_TIMEZONE),
    )


def load_token(token_file: Path) -> str | None:
    """Load the authentication token from the token file.

    :param token_file: Path to the token file.
    :return: The token; None if the file does not exist or is empty.
    :raises ConfigError: If the file cannot be read.
    """
    try:
        token = token_file.read_text(encoding="utf-8").strip()
    except FileNotFoundError:
        return None
    except (OSError, UnicodeError) as error:
        raise ConfigError(f"Cannot read token file '{token_file}': {error}") from error
    return token or None


def save_token(token_file: Path, token: str) -> None:
    """Save the authentication token to the token file. The current content of the file is replaced.

    :param token_file: Path to the token file.
    :param token: The token.
    :raises ConfigError: If the file cannot be written.
    """
    try:
        # the token is a credential, so a new file is made accessible only to its owner (where supported)
        descriptor = os.open(token_file, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
        with os.fdopen(descriptor, "w", encoding="utf-8") as file:
            file.write(token + "\n")
    except OSError as error:
        raise ConfigError(f"Cannot write token file '{token_file}': {error}") from error
