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
