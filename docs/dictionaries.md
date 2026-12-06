# Dictionaries

The reader shows the definitions of a word from dictionaries kept on the
server. On a computer, a double click on a word opens a card under it; on a
phone or a tablet, a touch held on a word marks it and opens a sheet from the
bottom. The same dictionaries go to [Foliore for Kindle](https://github.com/JohanKRS/foliore-kindle),
where KOReader reads them as they are.

## Where they come from

The dictionaries are [Wiktionary](https://www.wiktionary.org)'s, in the
StarDict format, as [xxyzz/wiktionary_stardict](https://github.com/xxyzz/wiktionary_stardict)
builds them from Wiktionary every week or so (the ones KOReader lists too).
Each has the words of one language with definitions in another: `pt-pt`
(Portuguese words, defined in Portuguese), `fr-en`, `roa-gpm-pt`. Its codes are
Wiktionary's. Wiktionary's content is under CC BY-SA 4.0; the dictionaries are
GPL-3.0-or-later. Settings › About › Metadata sources credits them.

xxyzz publishes them as `.tar.zst`, which PHP cannot open on most hosts. The
**Dictionaries** workflow (`.github/workflows/dictionaries.yml`, monthly and by
hand) runs `tools/dictionaries/mirror.py`: it repacks each dictionary whose
definitions are in one of Foliore's languages (en, pt, es, fr, de, it, ja, zh)
as a ZIP with only its StarDict files and its `res/` pictures, and publishes
them with `catalog.json` on this repository's `dictionaries` release. That
release is a prerelease and never "latest", so neither the updater nor the
website take it for a version. The workflow does nothing when the catalog
already has xxyzz's newest release; **Run workflow** with *force* repacks
everything, and *only* repacks a few, for a trial.

`catalog.json`:

```json
{
  "format": 1,
  "source": { "repository": "xxyzz/wiktionary_stardict", "release": "20261128", "license": "…" },
  "updated": "2026-12-05",
  "dictionaries": [
    { "id": "pt-pt", "words": "pt", "definitions": "pt", "name": "Wikcionário Português-Português",
      "entries": 95988, "forms": 772547, "bytes": 30528439, "size": 15431536,
      "sha256": "…", "date": "2026-11-27" }
  ]
}
```

`bytes` is the dictionary's size on the server, `size` its ZIP's.

## On the server

In **Settings › Dictionaries**, an administrator adds the languages of the
words, and for each ticks the languages its definitions are in, with their
size. Adding French with definitions in Portuguese and English downloads
`fr-pt` and `fr-en`, one after the other, in the background. A language's line
("Definitions in Portuguese and English · 20.6 MB") opens the same boxes:
ticking one downloads that dictionary, unticking it takes it out (the last one
stays; Remove takes out the language). They serve every account. Members see
the list.

A language added starts with the definitions "chosen": at first the first
account's language and English. A language of definitions ticked joins them,
and one whose last dictionary is taken out leaves them (unless nothing would
be left), so a language added later, from Settings or from the reader's card,
brings the same ones; when it has none of them, English, or else its biggest.
They are also the order of the reader's tabs, after the book's language and
the reader's own.

Each goes to `data/dictionaries/<id>/` after its SHA-256 is checked against
the catalog and its ZIP's entries are checked (only the dictionary's own files
are unpacked), with `dictionary.json` (what the catalog said of it) and two
small indexes written once, `<id>.idx.at` and `<id>.syn.at`: where each entry
of the index and of the other forms starts, so a word is found by halves
without reading the whole index (`app/src/Dictionary/StarDict.php`). A lookup
takes a few milliseconds, even in the English dictionary (800 000 entries).
The catalog is asked for again after a day, and a dictionary with a newer
version shows **Update**.

A word is looked up as it is written, then in other letter cases, then
through the other forms (plurals, conjugations: *correndo* → *correr*), and
without an elided article (*l'homme*), a possessive (*Dickens's*) or a pronoun
after a hyphen (*disse-me*). The dictionaries of the book's language come
first (the language of the passage, when it has one, or the book's); the
others only when those have nothing. The definitions written in the book's
language come first (an English word explained in English), then those in the
reader's own language, then in the order of Settings. Their HTML keeps only text,
lists and tables, and links to other words, which open in the card.

## In the browser, for offline use

The dictionaries live on the server, and the reader asks it for each word.
Under each language, Settings › Dictionaries says where it is: **Only on the
server**, with **Keep for offline use**, or **Available offline**, with
**Remove**. Anyone can keep a language in their own browser: its dictionaries
are downloaded with `GET device/dictionaries` and `device/dictionary-file`
(the files a lookup needs: `.ifo`, `.idx`, `.syn` and `.dict.dz`), shown with
their progress, and kept in IndexedDB (`foliore-dictionaries`) in pieces of
8 MB, beside the same two indexes, worked out in the browser
(`assets/js/offline-dictionaries.js`). The browser is asked to keep them
(`navigator.storage.persist()`). When the server updates or removes a
dictionary, the copy here follows on the next visit to Settings ›
Dictionaries, or within six hours of opening Foliore.

The reader then looks words up in this copy when it holds the book's language
and has the word, and always when there is no connection; otherwise it asks
the server, which may have more. The lookup is the server's, rewritten for the
browser (`assets/js/stardict.js`, with the same tests in
`tests/reader/stardict.test.mjs`): the same words, forms, order and cleaned
definitions, in a few milliseconds. Signing out deletes the copy.

## API

- `GET dictionaries[&catalog=1[&refresh=1]]`: `installed` (each with `id`,
  `words`, `definitions`, `name`, `entries`, `bytes`, `date` and `update`),
  `definitions` (the languages chosen) and `admin`. With `catalog=1`, for an
  administrator, `catalog` (the dictionaries that can be added) or
  `catalogError`.
- `POST dictionaries/definitions { definitions }`, administrators: the
  languages of the definitions chosen, in order (install and remove keep
  them in step on their own).
- `POST dictionaries/install { id }`, administrators, in the background: downloads
  one dictionary (again, for a newer version).
- `POST dictionaries/remove { id }`, administrators.
- `GET dictionary/lookup?word=&lang=`: `word` (without the punctuation around
  it), `results` (each with `id`, `words`, `definitions` and `entries` of `word`
  and `html`) and `missing`: when the book's language (`lang`, BCP 47) has no
  dictionary here, `{ words, ids, size, admin }`, what could be added.

A device (docs/devices.md) may also use:

- `GET device/dictionaries`: `dictionaries`, each with `id`, `words`,
  `definitions`, `name`, `version` and `files` (`name`, `size`): the StarDict
  files and `res/` pictures, as KOReader reads them; and `definitions`, the
  order of the definitions for that account.
- `GET device/dictionary-file?id=&file=`: one of those files, with an `ETag`
  (send it back in `If-None-Match` for a `304`).

## Privacy

The server asks GitHub for the catalog and the dictionaries an administrator
adds; nothing from the library goes with them. Words looked up are read in the
dictionaries on the server, or in the copy kept in the browser, and go nowhere
else.
