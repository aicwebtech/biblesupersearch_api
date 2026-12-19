# USFM importer fixtures

Short excerpts of real USFM files, used by `tests/Unit/Importers/UsfmFixtureTest.php`. Each
`<name>.usfm` has a `<name>.expected.json` holding the verses the importer must produce from it,
keyed `"<book> <chapter>:<verse>"`.

The tests also run each excerpt as CRLF, as UTF-16 (with and without a byte order mark), inside a
zip under an upper-case `.SFM` name, and all four as one multi-book file.

| File | Source | License | What it covers |
|---|---|---|---|
| `li_lit_REV.usfm` | Lithuanian Literal Translation, Revelation 2:1-7 | © 2022-2024 Believers' Bible Society, Inc. [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/) | `\fe` endnotes closed by `\f*`, inside `\wj`; `\+add` |
| `ug_uigara_GEN.usfm` | Uyghur Bible (Mukeddes Kalam), Genesis 10:1-2, 10:32 | © 2010 Mukeddes Kalam - Uyghur Bible Translation Committee. [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/) | USFM 3 `\fig` with attributes; non-breaking spaces around removed notes; `\c  10` with two spaces; `\r` heading |
| `ug_uigara_PSA.usfm` | as above, Psalm 34:1-2 | as above | Psalm title over several `\m` lines; Hebrew acrostic letters `\|א\|` that are verse text, not attributes |
| `web_DEU.usfm` | World English Bible, Deuteronomy 22:8-9 | Public domain | `\w` with Strong's numbers; Paratext `\id` line; introduction (`\imt`, `\is`, `\ip`) |

The excerpts are unchanged apart from being cut from their books, except `web_DEU.usfm`: its
`\id` line, introduction, footnote, endnote and two figures were added, to follow the markup of a
Paratext Luvale Bible project whose text can't be included here. Those figures use USFM 2
`\fig` syntax.

Downloaded from [eBible.org](https://ebible.org/). These excerpts are licensed under the
license of their source, not the project's.
