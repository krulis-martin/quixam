"""Accumulation of a localized text that is being parsed from a file."""

from quixam_client.helpers import LocalizedText


class LocalizedTextBuilder:
    """A builder of a localized text, which accumulates the lines of the text as they are parsed."""

    def __init__(self, known_locales: set[str] = ('en', 'cs')) -> None:
        """Create a builder of a localized text.
        :param known_locales: The locales that are supported, currently only `en` and `cs`.
                              Left for future extensions/configurations.
        """
        self._lines: dict[str, list[str]] = {locale: [] for locale in known_locales}

    def append(self, locale: str | None, line: str) -> None:
        """Append a line to the text.

        :param locale: Locale of the line; None if the line is not localized (it is appended to all locales).
        :param line: The line.
        :raises ValueError: If the locale is not supported.
        """
        if locale is None:
            for lines in self._lines.values():
                lines.append(line)
        elif locale in self._lines:
            self._lines[locale].append(line)
        else:
            raise ValueError(f"Unsupported locale '{locale}'.")

    def build(self) -> LocalizedText:
        """Create the localized text from the accumulated lines. Locales without any text are left out."""
        text = LocalizedText()
        for locale, lines in self._lines.items():
            content = "\n".join(lines).strip()
            if content:
                text[locale] = content
        return text
