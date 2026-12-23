"""Helper classes shared by the other modules of the package (the API client and the parser)."""

from collections.abc import Iterator, Mapping, MutableMapping


class LocalizedText(MutableMapping[str, str]):
    """A text in several languages: a mutable mapping of locales (`en`, `cs`, ...) to the translations.

    The object is used like a dictionary::

        note = LocalizedText(en="Early term", cs="Předtermín")
        note["en"] = "The first term"
        czech = note.get("cs")
    """

    def __init__(self, texts: Mapping[str, str] | None = None, /, **translations: str) -> None:
        """
        :param texts: Initial translations indexed by the locales.
        :param translations: Additional translations; the names of the arguments are the locales.
        """
        self._texts: dict[str, str] = {}
        self.update(texts or {}, **translations)

    def __getitem__(self, locale: str) -> str:
        return self._texts[locale]

    def __setitem__(self, locale: str, text: str) -> None:
        if not isinstance(locale, str) or not isinstance(text, str):
            raise TypeError("Both the locale and the text must be strings.")
        self._texts[locale] = text

    def __delitem__(self, locale: str) -> None:
        del self._texts[locale]

    def __iter__(self) -> Iterator[str]:
        return iter(self._texts)

    def __len__(self) -> int:
        return len(self._texts)

    def __repr__(self) -> str:
        return f"{type(self).__name__}({self._texts!r})"

    def to_json(self) -> dict[str, str]:
        """Convert the object to JSON data for the API (a dictionary of the translations indexed by the locales)."""
        return dict(self._texts)

    @classmethod
    def from_json(cls, data: Mapping[str, str] | None) -> "LocalizedText":
        """Create the object from JSON data (see `to_json`). None, which the API uses for a missing text,
        yields an object without translations.
        """
        return cls(data)
