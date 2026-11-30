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
- The library: covers in a grid, search by title, author or series, status and series filters, the app's sort orders, 2 to 6 columns or automatic, and a choice of title, author and series under each cover. Several books can be selected to edit together (including numbering a series) or to delete.
- The book page: cover, description, details, technical information about the EPUB and the original files.
- Editing metadata (a language typed by name is saved as its standard code), replacing the cover or going back to the EPUB's own, and downloading an EPUB prepared like the app does, with the metadata and cover shown in the library.

### Changed

- The installer checks `post_max_size` instead of `upload_max_filesize`, since books now go up in parts.
