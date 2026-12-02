# Sharing

**Share**, on a book's page or on books selected in the library, sends books to
someone else. Where the browser's share menu takes EPUB files (Safari on an
iPhone, iPad or Mac), the files themselves go to it and the server is not
involved beyond handing over the EPUB, as **Export** does. Everywhere else the
server makes a **share link**, which this page describes. Chrome's share menu
takes only pictures, PDF, audio, video and text, whatever a file is called, so
on Android a book always goes as a link.

## The link

`index.php?share=<token>` opens a page with the book's cover, title, authors
and size and a button that downloads the EPUB; a link with several books lists
them, each with its own button. The page needs no account and runs no script.
It asks search engines not to index it and sends no referrer.

- A link works for **7 days** and holds from 1 to **50 books**. An account can
  have up to 100 links at a time.
- The copies are the books **as they were when the link was made**: the
  prepared EPUB, with the metadata and cover shown then. Editing a book or
  moving it to the Trash later does not change a link.
- **Deleting a book for good** (from the Trash, by emptying the Trash, or
  when its 30 days there run out) takes it out of the account's links and
  deletes its copies. A link left with no book ends; in a link with other
  books, the others stay. A book replaced by another file of itself on
  import passes its links to the file that stays.
- **Settings → Sharing** lists the account's links (the books, when each was
  made and until when it works) and ends any of them. Ending a link, its 7
  days running out, or the account being deleted removes its copies.
- A link that was never made, has ended or has expired, and a token that is
  not one, all answer the same "This link no longer works" page, with status
  404.

## What the server keeps

The token is 128 random bits, written as 22 URL-safe characters. Only the
link carries it; the server never stores it and cannot show a link again
after making it.

- The link's id is a fingerprint of the token: BLAKE2b, 16 bytes, of
  `foliore-share-id:<token>`. The main database's `share` table keeps the id,
  the account, and when the link was made and when it expires; `share_item`
  keeps, for each book, its place in the link, the book's id, title, authors,
  file name, size and whether it has a cover. Like the library's metadata,
  these stay readable in the database.
- The key is derived from the token too: BLAKE2b, 32 bytes, of
  `foliore-share-key:<token>`. The copies are in `data/shares/<id>/`,
  `<n>.book` and `<n>.cover`, encrypted with it: libsodium's secretstream
  (XChaCha20-Poly1305) in 64 KiB parts, the way the library's own files are.
  Each file is authenticated as a whole and bound to its link, its place in
  it and its kind, so a changed, cut or swapped file does not open.
- So the database and the data folder alone, or a backup of them, open
  nothing: only the link does.

## What to keep in mind

- **Whoever has the link can download the books** until it expires or is
  ended. Send it only to the people it is meant for.
- The token is part of the address, so the **web server's access log** may
  record it, as may anything else between the browser and the server. Use
  HTTPS, and end a link in Settings when it is no longer needed.
- Apps that show a preview of a link (WhatsApp, Telegram and others) fetch the
  page and the cover to draw it.
- Purchased EPUBs often may not be shared. What is shared, and with whom, is
  up to the person sharing.

## API

All three need a signed-in session, and `shares/create` and `shares/delete`
the CSRF header, like every other change.

- `GET index.php?api=shares` answers `{ "shares": [...], "days": 7 }`: the
  account's links, newest first, each with `id`, `createdAt`, `expiresAt`
  (seconds since 1970) and `books` (`id`, `title`, `authors`, `size`). The
  token is never in it.
- `POST index.php?api=shares/create` with `{ "ids": ["<book id>", ...] }`
  answers `{ "share": {...}, "url": "index.php?share=<token>" }`. This is the
  only time the address is given. Books in the Trash are refused
  (`409 book_in_trash`), as are more than 50 books (`400 invalid_field`) and a
  101st link (`409 too_many_shares`).
- `POST index.php?api=shares/delete` with `{ "id": "<link id>" }` ends a link
  of the account's own.
