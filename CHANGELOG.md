# Changelog

All notable changes to Foliore Web are listed here. Versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- Installer that runs in the browser: checks the server, prepares a data folder and confirms from the browser that visitors cannot open it, then sets the password, language and theme.
- SQLite database with automatic, backed-up schema updates. The library tables mirror the Android app.
- Password sign-in with Argon2id, throttling of wrong passwords, 30-day sessions stored in the database, and signing out other browsers.
- Settings for theme, language and password, and an About section.
- Interface in the eight languages of the Android app: English, Português (Brasil), Español, Français, Deutsch, Italiano, 日本語 and 中文（简体）.
- Security headers with a strict Content Security Policy, CSRF protection and `.htaccess` rules for Apache.
- Tests on PHP 8.1 to 8.4, and a release ZIP built by GitHub Actions.
- Importing EPUB files from the browser, with a button or by dragging files or whole folders onto the page. Books go up in parts that fit any host's upload limit and resume after a lost connection. The same file twice is skipped; the same book content with other metadata or cover opens a review where you choose which copy stays, as in the app.
- Encrypted storage: originals, prepared EPUBs and covers are encrypted with keys that only the password or the recovery key can open. The recovery key is shown once at installation, and Settings can make a new one.
- The library: covers in a grid, search by title, author or series, status and series filters, the app's sort orders, a cover size on computers (the number of books per row follows the window) or 1 to 4 books per row on phones (2 by default), and a choice of title, author and series under each cover. Several books can be selected to edit together (including numbering a series) or to delete.
- The book page: cover, description, details, technical information about the EPUB and the original files.
- Editing metadata (a language typed by name is saved as its standard code), replacing the cover or going back to the EPUB's own, and downloading an EPUB prepared like the app does, with the metadata and cover shown in the library.
- Sync with the Foliore Android app through Google Drive, in the app's library format: books, edits, covers and deletions go both ways, the app's reading positions are kept, and deleting a book on either side deletes it on the other. Edits made on both sides are merged field by field, or both versions are kept, as in the app.
- Google sign-in from Settings with Foliore's own Google client, included in the release ZIP. The sign-in is sealed with the library key and is never revoked on disconnect, so the app stays signed in.
- The sync runs while the library is open: on opening it, shortly after changes, when the tab comes back into view and on request, a few seconds per request so it fits any host's time limit. Its progress shows on the line above the bottom bar, as in the app.
- If the Drive library was deleted or emptied elsewhere, the sync pauses until you choose to recreate it from this library, as in the app.
- The reader, the same as the app's: pages or scrolling (which runs on from one chapter into the next, and goes back to the end of the previous one with a pull or a turn of the wheel up at the top), paper, light and dark themes, the book's formatting or your own font, size, spacing and margins, the table of contents, search with highlights, bookmarks, notes and images in a box, links that ask before leaving, a full-screen mode, and fixed-layout books scaled to the window. Each chapter opens in a sandboxed frame without the book's scripts, and shows only once it is laid out in the reader's theme, so turning to another chapter does not flash.
- Reading positions and bookmarks in the app's records, carried by the full sync both ways.
- A light reading sync, shared with the app ([docs/reading-channel.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/reading-channel.md)): leaving a book or the tab sends a small file with this library's positions and bookmarks to Drive, and opening a book reads the other devices' files and offers a newer position from another device.
- Reading progress: a bar under each cover shows how far the book was read here, the book page offers **Continue reading**, and the library can sort by **Recently read**, as in the app.
- The look of the Android app: its ivory, ink and brass colours (and its dark theme), Cormorant titles, the ornamented top bar, a bottom bar with Library, Sync and Settings, the book page laid out like the app's **Edit book** screen (cover and title, about, metadata with icons, sync details, and Read or Save and Export in the action strip), and the two-pane layout on wide screens.
- Send to Kindle by e-mail, from a book's page or for books selected in the library, through your own SMTP sender, as in the app: the Kindle address and sender are set in Settings, the SMTP password is sealed with the library key, TLS is required and its certificate checked, several books go in as few e-mails as fit, and a send that broke midway is reported as not confirmed instead of being repeated.
- Settings that travel between installations through Drive ([docs/settings-sync.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/settings-sync.md)): the Kindle address and SMTP sender go with the library, and the SMTP password and OpenAI key only go encrypted (AES-256-GCM, key from a passphrase typed once on each installation). The passphrase can be changed for every installation, or replaced when it was forgotten.
- Optional AI with your own OpenAI API key, as in the app: an AI tab in **Search metadata** with a preview of the book's details checked on the web, and **Generate covers** on the book page to draw two new covers in different styles or find published ones. Found covers are downloaded by the server from public addresses only, and a drawn cover that is used becomes the visual reference for the next books of its series, shared with the app. The key is sealed with the library key and travels encrypted with the settings passphrase.
- MOBI and AZW3 import, as in the app: the browser converts the book to EPUB with libmobi compiled to WebAssembly and the app's markup clean-up, and the server keeps the Kindle file, encrypted, among the book's original files. Books with DRM are refused with their own message.
- Online metadata: **Search metadata** in the editor searches Open Library, Internet Archive and the BnF from the server, ranks the results like the app, completes the chosen one with its edition, series and cover, and applies only the ticked fields.
- About, as in the app: the metadata sources, the bundled libraries with their full licenses, typography and icons, the integrations, the terms of use and a privacy notice written for the web version.
- Support, as in the app, in Settings and in **Generate covers**: only the message goes, from the server, to Foliore's support service, and a message that does not arrive can go by e-mail instead.
- Links to public domain EPUBs in the empty library and at the end of Settings, chosen by language as in the app.
- An optional Docker image on `php:8.3-apache`, built from the unzipped release with `docker compose up -d`: the code is read-only, `config.php` and the library live in a volume, and `FOLIORE_TRUSTED_PROXIES` takes the visitor's address from a reverse proxy. The `FOLIORE_CONFIG_DIR` variable keeps `config.php` outside the code's folder on any server.
- A Trash, shared with the app through the sync (library format v5, [docs/trash.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/trash.md)): deleted books stay there for 30 days on every device, with **Undo** right after deleting, **Restore**, **Delete permanently** and **Empty Trash**. A move to the Trash or a restore travels without uploading the book again, and the 30 days end in a sync, so a restore made elsewhere in the meantime counts.

### Changed

- The installer checks `post_max_size` instead of `upload_max_filesize`, since books now go up in parts.
- Scripts, styles and translations are requested with a version stamp, so an update reaches browsers even through a host's cache.
- The book page opens the reader with **Read**; downloading the EPUB moves next to it.
- Deleting books, from the library or a book's page, moves them to the Trash instead of deleting them at once.
- Each release has two ZIPs. `foliore-web-<version>.zip` holds only what runs on the server, to upload as it is. `foliore-web-docker-<version>.zip` adds the Docker setup, the README, the changelog and libmobi's sources.
- The sync writes library format v5. Its first sync upgrades the Drive library, and versions of the app from before the Trash stop syncing with it until they are updated.
- The library's covers are whole and in their own proportions, as in the app: each row stands on one line under its tallest cover, and the titles start together under it.
- The move between the library and a book is the app's: the page slides in from the side while it fades, the bottom bar stays, and the book's actions rise into it on a phone or fade in beside Library, Sync and Settings on a larger screen.
- The empty library is laid out like the app's: the title in the system serif, the app's chips for **Import books**, **Set up sync** and **Set up Kindle**, then the public domain links.
- **About this book** shows a description that came as HTML as formatted text, as the app does, instead of its tags.
- The app's own icon (the Day launcher icon) beside the library's title, on the sign-in pages and as the site's icon.
