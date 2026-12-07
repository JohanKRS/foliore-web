# Devices

A reading device keeps a copy of an account's library and reads it offline,
with the place it was left, the ratings and the reading time in step with the
web. The first is [Foliore for Kindle](https://github.com/JohanKRS/foliore-kindle),
an app for jailbroken Kindles built on KOReader.

## Connect a device

In **Settings → Devices**, **Connect a device** shows the server's address and
a six-digit code. On the device, type the address and the code. The code works
once, for ten minutes, and the page shows the device as soon as it is in.

A device can also sign in with the account's user name and password, typed on
the device once; it keeps neither. An account whose password an administrator
chose signs in on the web first, to choose its own.

The device then has a token of its own. Like a browser's session, the server
keeps only its SHA-256 and the library key sealed with it. Unlike a browser's,
it does not run out and **Sign out other browsers** leaves it: it lasts until it
is disconnected in **Settings → Devices**, where each device shows when it was
last used. An explicit disconnect returns HTTP 401 with the error code
`device_revoked`. Only that response authorizes removal of the offline copy.
Other authentication failures lock the library until the same account signs in again.

The code is not kept either. The database has an HMAC of it, with the key in
`config.php`, to find it, and the library key sealed with another HMAC of it,
which only the device that types the code can open. Each wrong code typed
anywhere while one is valid counts against it: after ten it stops working and
Settings makes another. Wrong codes also count toward the same wait as wrong
passwords on the sign-in page.

## What a device can do

A device reads the library and its covers, keeps the reading in step (the place,
how far, read or abandoned, the time read, bookmarks), rates books and talks with
the AI about the library and about a book. It changes no book and no setting:
the server answers any other request from a device's token with
`403 not_for_devices`.

## API

Every request sends `X-Foliore-Request: 1`, a POST also a JSON body, as the
page does. A device's requests carry its token in
`Authorization: Bearer fdev_<64 hex digits>` (or in `X-Foliore-Device`, for a
host that drops the `Authorization` header) and need no CSRF token: no other
site can make a browser send that header.

- `POST auth/device { code, name }` or `{ username, password, name }`: the
  device's `token`, its `device` (`id`, `name`) and the `account`
  (`id`, `username`, `avatar`). `name` is how Settings lists it, up to 64
  characters, such as "Kindle Colorsoft". Errors: `wrong_device_code`,
  `wrong_password`, `sign_in_on_web_first` (409), `too_many_attempts` (429,
  with `retryAfter`).
- `GET device/library`: the account and every book in the library (not in the
  Trash), each with what `GET books` gives plus `description` (the About text,
  simple HTML), `reading` (`fraction`, `lastReadAt`, `finishedAt`, `readOn`,
  `abandonedAt`, or null), `position` (the web reader's `locator`, with its
  `clock`, or null), `file`, the version of its EPUB, and `contentHash`, the
  text its `position` is in. With `If-None-Match` and the last `ETag`, an
  unchanged library answers `304`.
- `GET device/file?id=`: the book's prepared EPUB (the one Foliore exports,
  with the details and cover as edited), made current first, with `file` as
  its `ETag`. A device sends `If-None-Match` and gets `304` when its copy is
  current. The version follows only the book's text and cover, which is what a
  reader shows of it: editing the details changes the list, not the file.
  When the book's file is replaced or cleaned (Replace EPUB, Clean EPUB),
  `file` and `contentHash` change: the device downloads it again and, since
  its own notes of the old text no longer fit, opens it at `position`, which
  the server found again in the new text.
- Covers: `GET books/cover?id=&size=full&v=<coverFull>`, with an `ETag` too.
- The reading: `POST reading/position { id, locator, fraction, at, seconds, contentHash }`,
  where `at` is when a place read offline was taken (epoch milliseconds: a
  newer place saved since keeps its place), `seconds` the time read since
  the last report and `contentHash` the text it was read in (the list's
  `contentHash` when the device downloaded the file): a place in a file the
  book no longer has is not kept, only its time. A device can send a stable `reportId` (32 lowercase hex digits)
  with a report. Retries with the same book and ID return the original answer
  and count the time once. Clients without this field continue to work.
  Other routes include `POST reading/status`, `reading/finished`,
  `reading/read-on`, `reading/bookmark`, `reading/bookmark-delete`,
  `GET stats`. Ratings: `POST books/rating { ids, rating }`.
- The AI, when the account has a key (`GET ai`: `ai.hasApiKey`): the
  conversations, as the page has them (`GET ai/conversations`,
  `POST ai/conversations/get`, `find` and `seen`). In the one about the
  library a device only asks and stops (`POST ai/conversations/act` with
  `action` `ask` or `stop`), and follows the answer with
  `ai/conversations/get`, starting `ai/conversation-run` for what the answer
  names in `kick`. About a book, it runs the AI's tools on the book itself and
  asks `POST ai/book-chat`, then keeps the conversation with `action` `save`.
  The long requests go in the background (`X-Foliore-Background: 1`, then
  `POST jobs/result { id }`). A device applies nothing a conversation
  proposes: any other action answers `403 not_for_devices`.
- `POST auth/logout` disconnects the device itself.

In Settings, a browser's session uses `GET devices`, `POST devices/code`,
`POST devices/code-cancel`, `POST devices/rename { id, name }` (the name
Settings shows, up to 64 characters) and `POST devices/sign-out { id }`.
