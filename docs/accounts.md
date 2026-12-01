# Accounts

Foliore Web can serve several people from one installation. Each account has a library of its own, locked with its own password, and its own Google Drive, Kindle, AI, language and theme settings.

## Roles

- **Administrator**: everything a user can do, plus **Settings → Accounts**: create accounts, rename them, reset a forgotten password, change roles and delete accounts.
- **User**: their own library and settings only.

There is always at least one administrator. Nobody can demote or delete their own account; another administrator has to.

## Where things are kept

The main database, `data/foliore.sqlite`, holds the accounts (`users`), the sign-in sessions and the wrong-password counter.

- The **first account** (the one made at installation, or the password of an installation from before accounts) keeps its library in the main database and in the data folder itself (`data/blobs`, `data/tmp`, `data/backups`). It cannot be deleted, but it can be renamed or made a user.
- Every **other account** gets a folder `data/users/<id>/` with its own `foliore.sqlite`, `blobs/`, `tmp/` and `backups/`. These databases run the same migrations; their `users` and `sessions` tables stay empty.

A request binds the signed-in account's library (`App::bindAccount`), and every library route works on that library only, so one account's books, sync state and settings never mix with another's.

## Passwords and encryption

Each library has its own key, locked with its account's password and with its own recovery key (see the README, *Your books are encrypted*). Administrators never learn it:

1. A new account is created with a **temporary password** chosen by an administrator. Its library has no key yet.
2. At the first sign-in the person must choose their own password (`auth/login` answers `409 password_change_required` until the request carries `newPassword`). Only then is the library key made, locked with that password, and the recovery key shown.
3. When an administrator **resets** a forgotten password, the account is signed out everywhere and gets a new temporary password. At the next sign-in the person chooses a new password and either types their **recovery key**, which opens the existing library, or chooses to **start over**: the library on this server is emptied (books, settings, Google sign-in) and gets a new key. Nothing is deleted from Google Drive, so connecting it again brings the books back.

## Upgrading from a single-password installation

Schema version 9 turns the existing password into the administrator **admin**, with the same password and library, and keeps every signed-in browser signed in. From then on the sign-in page asks for the user name and the password, so the first sign-in after updating takes **admin** (or the new name, after a rename). The page remembers the last user name signed in on that browser.

## Forgot the password

- Any account: an administrator resets it in **Settings → Accounts**.
- The first account, when no other administrator can help: delete `config.php` and open the address again (see the README). The installer resets the first account's name and password, keeps its library with its recovery key, and makes it an administrator again. Every browser is signed out; the other accounts keep their passwords and libraries, but their Google sign-in was also sealed with the previous installation's key, so they connect Google Drive again.

## Google Drive

All accounts use the same Google sign-in client (the one in the release ZIP, or the one in `config.php`). Each account signs in with its own Google account and only reaches that account's hidden Foliore folder. Two Foliore Web accounts connected to the same Google account share one library, like two devices of the same person.
