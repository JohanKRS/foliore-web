<p align="center">
  <img src="assets/img/icon-192.png" width="88" height="88" alt="">
</p>

<h1 align="center">Foliore</h1>

<p align="center">
  <strong>A good story deserves a place.</strong><br>
  Your EPUB library in the browser, on your own server.
</p>

<p align="center">
  <a href="https://github.com/JohanKRS/foliore-web/releases/latest"><img src="https://img.shields.io/github/v/release/JohanKRS/foliore-web?label=version&color=684216" alt="Latest version"></a>
  <img src="https://img.shields.io/badge/PHP-8.1%2B-684216" alt="PHP 8.1 or newer">
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-GPL--3.0-684216" alt="License: GPL-3.0"></a>
</p>

<p align="center">
  <a href="https://foliore.johankrs.com/en/">Website</a> ·
  <a href="#install">Install</a> ·
  <a href="https://foliore.johankrs.com/en/guide/">How to use</a> ·
  <a href="https://github.com/JohanKRS/foliore-web/releases/latest">Download</a> ·
  <a href="https://github.com/JohanKRS/foliore-kindle">Foliore for Kindle</a> ·
  <a href="#português">Leia em português</a>
</p>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/hero-en-dark.webp">
  <img src="docs/images/hero-en-light.webp" alt="The Foliore library on a computer and on a phone, with the book covers in a grid">
</picture>

Foliore is a book library for the browser. You install it on your own server, then organize and read your EPUBs on a computer, a tablet and a phone, with the same library on all of them.

It runs on almost any hosting plan with PHP. Upload a folder, open its address and the installer takes care of the rest: no database to set up, no command line, no subscription. Your books are encrypted with your password and stay on your server.

## Why Foliore exists

> I love [Calibre](https://calibre-ebook.com/), I used it for a long time and I admire the project a lot. But I wanted something else: a simple, beautiful place for my books that opens in the browser of any device and keeps everything together, from the book to the page where I stopped.
>
> Calibre is very powerful, but I didn’t need all of its features, only the ones I use every day, the way I like them. That is why Foliore was born.
>
> **Johan**, creator of Foliore

## What it does

### Every book, your way

Drag your EPUBs onto the page and Foliore takes care of the rest: it reads the covers and the details, groups the series and gets everything ready to read. DRM-free MOBI and AZW3 books become EPUB right in the browser.

- Large covers, search, filters, and sorting by title, author, series or recent reading.
- Details and covers looked up in open catalogs such as Open Library.
- Many books at once: select them and edit authors, tags and series together.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/book-en-dark.webp">
  <img src="docs/images/book-en-light.webp" alt="A book’s page on a computer and on a phone, with its cover, its About text and its details">
</picture>

### Read in the browser, even offline

Tap **Read** and the book opens right there. Your place in the book follows you to every device: start on the computer and carry on on your phone, on the same page.

- Pages or continuous scrolling, paper, light and dark themes, and the font you like.
- Contents, search in the book, bookmarks and notes.
- A word's meaning with a double click, or a touch held on a phone: dictionaries from Wiktionary, in every language it has.
- The last 20 books you opened stay on the device, to read without a connection.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/reader-en-dark.webp">
  <img src="docs/images/reader-en-light.webp" alt="The Foliore reader on a computer and on a phone, with the opening of Little Women">
</picture>

### Install it like an app

On a phone, a tablet or a computer, Foliore goes on the home screen with its own icon and opens in its own window, without the browser’s bar. No store and no download: the app is your server. On a phone, the bar at the bottom shows the cover of the book you are reading, so you can carry on with one tap.

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/images/phones-en-dark.webp">
    <img src="docs/images/phones-en-light.webp" width="680" alt="The library and a book’s page on a phone, with Kindle, Continue and Share in the bar at the bottom">
  </picture>
</p>

### On your Kindle too

Any Kindle gets your books through [Send to Kindle](#send-to-kindle), Amazon’s service, with no jailbreak. On a jailbroken Kindle, [Foliore for Kindle](https://github.com/JohanKRS/foliore-kindle) goes beyond what the Kindle does by itself:

- It opens your EPUBs as they are, with no conversion, with the covers, details, series and ratings you gave them in Foliore.
- Your place goes both ways, even if you read with Wi-Fi off: start a chapter on the Kindle at night and carry on on your phone the next day, on the same page.
- The pages you read on the Kindle count in the statistics, with the ratings, books read or abandoned and reading time in step with the web.
- Hold a finger on a word to see its meaning, from your server’s dictionaries, offline. With an AI key on your account, ask about the book only as far as you have read.

<p align="center">
  <img src="docs/images/kindle-en.webp" width="620" alt="Foliore for Kindle: the library with its covers on a Kindle, and a book open with a word’s definition">
</p>

Connect it in **Settings → Devices** with a six-digit code. The [install guide](https://github.com/JohanKRS/foliore-kindle/blob/main/docs/INSTALL.md) has the steps.

### Everything else a personal library needs

No ads, no subscription and nothing you didn’t ask for.

- **Send to Kindle.** One book or several, by email, from your own sender address.
- **Share a book.** Make a 7-day link for someone to download the book, with no account needed. On an iPhone, the file itself goes.
- **An account for each person.** Everyone at home has their own library and their own password. Not even an administrator can open someone else’s books.
- **Statistics.** What you read each year, the days and hours you read most, stars from 1 to 5, and the books you gave up on, marked **Abandoned** instead of left halfway forever.
- **AI, only if you want it.** With your own OpenAI or Google Gemini key (and an Anthropic one, if you like Claude’s writing), Foliore fills in the details of many books, writes the About text and draws covers for a whole series, or redraws the ones you have in a new style, changing them as you ask in a conversation. In the reader, it answers your questions about the book, in writing or aloud, without spoiling what comes next.
- **Covers and metadata.** Change the cover and fix the title, authors, series, language and tags, by hand or with a search in open catalogs.
- **A 30-day Trash.** Deleted something by mistake? Undo it right away, and the book waits in the Trash for 30 days.

### Your books stay with you

- **Encrypted with your password.** Every book stored on the server is encrypted. Only your password, or your recovery key, opens the files.
- **On your server.** The library lives on your hosting, in an SQLite database. Nothing goes to anyone’s cloud.
- **No tracking.** No ads and no usage analytics. Apart from a daily look at GitHub for new versions, which you can turn off, Foliore only talks to the internet when you ask it to, such as when looking up a book’s details.

## Requirements

- **PHP 8.1 or newer**, with `pdo_sqlite`, `sodium`, `zip`, `dom`, `mbstring` and `json`. Most hosts have them on. `sodium` encrypts the books: without it, Foliore doesn’t work.
- **Recommended:** `curl` and `openssl` (online metadata, Send to Kindle, AI and updates), `gd` (cover thumbnails), `fileinfo`, `intl`, and the command line PHP with `proc_open` (long AI requests, see [Hosting notes](#hosting-notes)).
- **A web server:** Apache, LiteSpeed, Nginx, Caddy or IIS. No database server, Composer, Node or command line needed.
- **Any upload size limit works:** books go up in parts of up to 8 MB (half of `post_max_size` when that is smaller), up to 256 MB per book.
- **HTTPS** on any address reachable from the internet. Installing the app and reading offline need it too (or `localhost`).

## Install

1. Download `foliore-web-<version>.zip` from [Releases](https://github.com/JohanKRS/foliore-web/releases) and unzip it. It holds only what runs on the server: nothing to build and nothing to remove.
2. Upload the `foliore-web` folder to your host by FTP or with the file manager (rename it if you like), for example to `public_html/books`.
3. Open its address, such as `https://example.com/books/`. The installer checks the server, prepares the data folder and creates your account.

The installer shows a **recovery key** at the end. Keep it somewhere safe: if you ever forget your password, it is the only way back to your books.

The installer won’t finish if the browser can open a test file inside the data folder. On Apache the included `.htaccess` blocks it. On other servers, either choose a data folder outside the public folder (for example `../foliore-data`) or block it:

```nginx
# Nginx: inside the server block that serves Foliore
location ^~ /books/data/   { deny all; }
location ^~ /books/app/    { deny all; }
location = /books/config.php { deny all; }
```

```caddyfile
# Caddy
@foliorePrivate path /books/data/* /books/app/* /books/config.php
respond @foliorePrivate 403
```

Then open Foliore on your phone and [install it as an app](#install-as-an-app).

## Hosting notes

- **AI requests run in the background.** An AI request can take a few minutes: the model checks the book on the web, and a cover takes long to draw. Many hosts stop every PHP process of the web server after a fixed time, whatever `max_execution_time` says. LiteSpeed's `LSAPI_MAX_PROCESS_TIME`, 120 seconds on Hostinger, is the usual one, and it can't be changed in the control panel. So Foliore answers the page at once and runs the request in a command line PHP process of its own, which the web server doesn't stop, and the page follows it until it ends. This needs `proc_open` and the command line PHP, ideally the same version as the site (Hostinger has both). Without them, the request goes on after the answer in the web server's own process (PHP-FPM and LiteSpeed), where such a limit can still cut a long one short; the page then says the server stopped it. If the separate process fails, the reason is in the PHP error log, and Foliore tries it again an hour later. `'separate_process' => false` in `config.php` turns it off.
- **PHP limits**: the included `.user.ini` (and `.htaccess`, for PHP inside Apache) asks for `max_execution_time = 300` and `memory_limit = 256M`. Nothing else needs to change: books go up in parts, and updates go in short steps.
- **CDN or proxy** in front of the site (Cloudflare, the host's own CDN): many cut a request that stays without an answer for 100 to 120 seconds (on Cloudflare, error 524). AI requests don't stay open, so this doesn't affect them. If requests still fail after about the same time, turn the CDN off for the site's address.
- **LiteSpeed**: the included `.htaccess` turns on `noabort` for the AI requests only, so one that runs in the web server isn't stopped as soon as the page has its answer.

## Update

**From Settings › Updates.** An administrator sees the versions on GitHub with what changes in each, and updates in place with one button. Foliore downloads the release ZIP, checks it against the SHA-256 GitHub publishes, keeps a copy of its code, `config.php` and every account's database, replaces its files, brings every database up to date and checks that each one opens. Anyone else using Foliore meanwhile sees "Updating" for a few seconds. If something fails once the files have changed, the update undoes itself.

- The copies are in `data/updates/backups/` (the last three are kept). Each one can be gone back to from the same page, and going back keeps a copy of the present first. The books aren't copied: they are linked where the disk allows, and an update never changes them.
- It needs PHP's `curl` and `zip` extensions and permission for PHP to write the Foliore folder. Without them, the page says what is missing and how to update by hand. In Docker, or in a Git clone, it says how to update those.
- Foliore asks GitHub (`api.github.com`) for the list only when an administrator checks, and once a day while "Look for new versions once a day" is on. `'updates' => false` in `config.php` turns all of it off.

**By hand.** Upload the new files over the old ones, keeping `config.php` and the data folder. The database is updated on the next visit, after a backup copy in `data/backups/`.

### Checking and fixing the installation

Settings › Updates › Installation compares Foliore's folders with the list of files of its release (`app/release.json`, with each file's SHA-256) and lists what doesn't match: release files missing or changed, files an older version left behind, scripts or web server rules where none belong (in the data folder above all), libraries, ZIPs and backups anyone could download, another copy of Foliore or its files in the wrong folder, the Docker or source package's files, and files any user of the server can change. It checks after each update and once a day when the page opens; it asks GitHub nothing.

"Fix what is ticked" works like an update to the same version: a copy first, the release downloaded again and its files put back, then what was ticked moves to the quarantine (`data/updates/quarantine/`, where it can be put back or deleted, one by one or all at once, from the same page) and the write permission nobody needs is taken away. Things that may belong to another site or to the host come unticked.

### If an update goes wrong

- If the new version doesn't even start, the page calls a script the old version left next to `index.php` (`foliore-rescue-<random>.php`), which puts the old code and databases back. It answers only the update's own token, works for an hour and deletes itself.
- If that fails too, put the copy back by hand. It is in `data/updates/backups/<date>-<version>/`: copy what is in its `code/` folder over the Foliore folder (replacing `app/` and `assets/` whole), copy each `db/<key>.sqlite` back (`main.sqlite` to `data/foliore.sqlite`, the others to `data/users/<key>/foliore.sqlite`, deleting the `-wal` and `-shm` files next to them), and delete `.foliore-updating` next to `config.php`.

## Docker (optional)

Each release also has `foliore-web-docker-<version>.zip`: the same files plus the Docker setup, this README, the changelog and libmobi's sources. It builds an image on the official `php:8.3-apache` image with every extension Foliore uses. From its unzipped folder:

```sh
cd foliore-web
docker compose up -d        # then open http://localhost:8080
```

- The code stays read-only in the image. `config.php` and the library live in the `foliore-web` volume, mounted at `/var/lib/foliore`; the installer offers `/var/lib/foliore/data` as the data folder.
- To update, put the new release's files in the folder and run `docker compose up -d --build`. The volume is kept. Settings › Updates shows the new versions and these steps.
- Forgot the password: `docker compose exec foliore-web rm /var/lib/foliore/config.php`, then follow [Forgot the password](#forgot-the-password).
- Put it behind a reverse proxy that serves HTTPS before reaching it from the internet. Set `FOLIORE_TRUSTED_PROXIES` to the proxy's addresses (for example `172.16.0.0/12` on a Docker network) so wrong passwords are slowed down per visitor; it is commented out in `compose.yaml`.
- Outside Docker, the `FOLIORE_CONFIG_DIR` environment variable does the same: it moves `config.php`, and the default data folder, out of the code's folder.

## Using Foliore

A closer look at each part. The [guide on the website](https://foliore.johankrs.com/en/guide/) walks through the same things with pictures.

### Accounts

Foliore can keep a library for everyone at home. The installer makes the first account, an administrator. In **Settings → Accounts**, an administrator can add accounts for other people, each with its own library, Kindle and AI settings. A new account starts with a temporary password; at the first sign-in the person chooses their own, which locks their books and gives them their own recovery key, so not even administrators can open someone else’s books.

Administrators can also rename accounts, make them administrators or users, reset a forgotten password and delete an account with its library. In **Settings → Profile**, each person can choose a photo for their account, shown in the menu and in the bar at the bottom in place of their initial. Signing in takes the user name and the password. The details are in [docs/accounts.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/accounts.md).

### Forgot the password

If there are other accounts, ask an administrator to reset it in **Settings → Accounts**. At the next sign-in you choose a new password and type your **recovery key** to keep your books, or start over with an empty library on this server.

For the first account, when no other administrator can help: delete `config.php` on the server and open the address again. Choose the same data folder and type the **recovery key** shown when you installed: the library is kept, its books open with the new password, and every browser is signed out. Without the recovery key the books can’t be opened again, so keep it somewhere safe. Settings can make a new one (the old one then stops working).

### MOBI and AZW3

Kindle books in MOBI or AZW3 come in too. They are converted to EPUB in your browser, before anything is sent, by [libmobi](https://github.com/bfabiszewski/libmobi) compiled to WebAssembly. The server checks the EPUB again and keeps the Kindle file, encrypted, in the book’s **Original files**. Books with DRM can’t be converted, and neither can print replica (AZW4) books.

### Read in the browser

**Read** on a book’s page opens the reader: pages or scrolling (the whole book as one scroll, with the chapters joined as you reach them), paper, light and dark themes (the dark one a little darker if you choose **Darker** under **Settings → Appearance**), the book’s own formatting or yours (font, size, spacing, margins), the table of contents, search, bookmarks, notes in a box, and fixed-layout books scaled to the window. The keyboard (see [Keyboard shortcuts](#keyboard-shortcuts)), the mouse wheel and taps on the page edges turn pages.

Your place and your bookmarks are kept in the library, so any browser opens the book where you left it: start on a phone and go on on a computer, or the other way round. A library or a book left open in another tab catches up when you come back to it. The library shows under each cover how far you read, and can sort by **Recently read**; the book you are reading now is one tap away in the phone's bottom bar (**Continue**) and in the middle of the strip at the bottom on a computer (**Continue reading**). A book read to its end is marked read, with a ✓ after its title, and any book can be marked read or not read on its page or many at once from the selection; **Not read** clears its progress, so it opens from the start. A book you gave up on can be marked **Abandoned** (**Mark as abandoned** on its page, or the mark after its title, which goes round unread, read and abandoned with the mouse): it keeps the place it was left at but leaves Continue, **Organize › Reading › Abandoned** finds it, and reading on takes the mark off. Any book can have a rating of 1 to 5 stars, given on its page; **Organize › Show › Rating** shows it at the end of the author's line in the library, where, on a computer, the stars on a cover's foot under the mouse give it too, and the library can sort by **Highest rated**.

**Statistics**, first in the account menu, shows the library in numbers: what you read each year as piles of spines in their covers' colours, your reading rhythm (streaks of days, a calendar of the year, the hours and days you read most, counted by the reader as you read), ratings, the books abandoned, authors, series, languages, genres and years of publication. A book you read to its end in the reader is read that day; for one marked read by hand, its ✓ on its page takes the day you read it, or none.

**Dictionaries:** a double click on a word (or a touch held on it on a phone or tablet) shows its definitions, found through its other forms, in the book's language first. An administrator chooses in **Settings → Dictionaries** the languages the definitions are in and adds the languages of the words; each dictionary is downloaded once to the server and serves every account and Foliore for Kindle. **Keep for offline use**, under each language, saves its dictionaries in that browser too, so words are found with no connection. They are [Wiktionary](https://www.wiktionary.org/)'s, built by [xxyzz/wiktionary_stardict](https://github.com/xxyzz/wiktionary_stardict) (see [docs/dictionaries.md](docs/dictionaries.md)).

With an OpenAI or Google Gemini key, you can also ask the AI about the book as you read, in writing or aloud (see [AI](#ai-optional)).

### Online metadata

**Search metadata** in the book editor looks the book up in three open catalogs: Open Library, Internet Archive and the Bibliothèque nationale de France (BnF). It uses the title, authors, ISBN and language in the editor.

- Choose a result, tick the fields you want and **Apply selected fields**: they go into the form, and nothing is kept until you save. The cover is only taken when ticked, and then replaces the book’s cover right away.
- The server does the searching, so the browser only talks to Foliore. The catalogs see the server’s address and the title, authors and ISBN being looked up. No account or key is needed.
- Answers are kept for 15 minutes, and Open Library requests are spaced at least a second apart, to stay within its limits.

### AI (optional)

Foliore works fully without AI. With your own OpenAI or Google Gemini API key, added in **Settings → Artificial intelligence** (each key opens in a small window from the list of keys), it can also lend a hand. An Anthropic API key can go beside them, for Claude to write instead (see **OpenAI, Gemini or Claude** below):

- **Search metadata** opens on an **AI** tab: a preview of the book’s details, filled in and checked on the web from what is in the editor, and from your notes (this can take a minute or two). The About comes in simple HTML (paragraphs, italics, rarely bold), which reading apps show too. To keep a series written one way, tick up to six books the library has of its series or by its author: the AI writes this one the way they are written (the series' name and numbering, the title pattern, tags, and the About's tone and length), without taking their facts. "Fill in with AI" in "Edit in batch" has the same choice. **Apply preview** puts them into the form, and nothing is kept until you save. The open catalogs stay on their own tab.
- **Generate covers** on the book page draws one to four new covers, finds covers already published for the book, or redraws the cover it has (**Redo the current one**). New covers start from what the AI knows about the book (it searches the web only for a book it doesn’t know well, such as a recent or obscure one), and from the style tags you mix (classic, retro, typographic and more) and your notes; each version starts from its own kind of idea, so they differ, and the book’s current cover is never used. For a book of a series, you can tick up to four covers the library has for its other books: the new covers keep their typography, layout, palette and numbering, as one more volume. Without them, a cover of one book has no volume number. **Redo the current one** works from the cover the book has: with nothing asked, it comes back sharper and cleaner, the same art, words and colours; with a small change written (a publisher’s logo or a price sticker to remove, for example), only that changes; with style tags or a request for another look ("more painterly"), it is redrawn in that style, with the same composition, imagery and words. It comes out at the cover’s own resolution or 1.5 or 2 times larger (GPT Image 2 and later, up to 3840 pixels on the longer side; a small cover comes out at least at the standard 1024 × 1536). Found covers are downloaded and checked by the server (only from public `https` addresses), and belong to their rights holders: use them only in your personal library. **Use cover** replaces the book’s cover right away. While the AI is still working, another cover can be asked for: it waits in line (**Add to queue**) and uses the same research.
- **Choose style** works across the eight interface languages. Try describing a mood, a material or the way the letters should meet the picture. Search runs locally, including your saved combinations. **Create combination with AI** sends your description and interface language to the configured text model and uses API credits. Edit the suggestion, use it once or save it. Creating the suggestion draws no cover.
- **AI covers** in "Edit in batch" draws a series in one to four sets, each with its own theme. The text model plans each set before drawing (the exact lettering, grid, palette, technique, and each cover’s words and motif), and every cover of a set is drawn from its first one. Any cover can be redone, the first one too: the others then offer to follow the new one. Keep the set you like best. **Redo the current ones** redraws the covers the series already has in a new style, with nothing researched, so it starts at once, the first cover guiding the others.
- **Every drawn cover is checked** by the text model before you see it: its words letter by letter, its typography, defects, and the set’s plan and look. A cover with a problem is drawn again from the start with what to get right (never edited, which loses quality), at most twice, and a short note under it says what was checked or what is still wrong.
- **Ask for changes in a conversation.** Once the covers, the preview of a book’s details or the books filled in by "Edit in batch" come, a column beside them (a tab on a phone) shows what the AI found, and you ask for changes in your own words: "version 2 in dark blue", "it’s the fifth of the series, and a shorter About", "in book 2, the volume larger". A clear request is done at once, and one that could be read two ways gets a question first. A cover is drawn again from the start, keeping what you didn’t ask to change, and checked again; a change to a series’ look becomes a new set. New covers and sets join the others, newest first, and any cover opens large. Changed details are marked, and nothing is applied until you apply it.
- **Reference images.** Paste, drop or pick up to four images in the cover notes or the conversation: a palette you like, lettering, a place. The AI takes what you ask from them, or their overall look, and never copies their words or the image whole. The server keeps them, sealed, for a few hours.
- **Ask the AI in the reader.** Select a passage and tap **Ask the AI**, or tap ✦ in the reader’s bar: the conversation opens beside the book (from the bottom on a phone), and the AI answers from the book itself. It searches the book, reads a chapter or looks at the contents, and its answers link to the passages they mean. **Up to where I am**, the default, keeps it to the furthest place you reached, its own knowledge of the book included, so nothing is spoiled; **Whole book** lets it see everything. The waves button starts a **voice conversation**: ask aloud and the AI answers aloud, in the same way, with what both of you say written in the conversation as you go.
- **A model for each use.** In **Settings → Artificial intelligence**, covers, metadata, chat about books and voice chat each have their own model and effort, the newest model on your key unless you choose one. Voice chat also has its own language, so the interface can be in English and the voice in Portuguese, and a choice of voices you can listen to first.
- **OpenAI, Gemini or Claude.** With more than one key, **Provider** chooses who writes the covers' research, themes, plans, prompts and checks, who fills in the details and who talks with you in the reader, aloud too, each with its own model (the newest on that key unless you choose one). **Image provider** chooses who draws the covers: OpenAI's image model or Gemini's (Nano Banana), which draws in 2:3, 3:4 and 1:1 but not in 5:8. Claude writes but doesn't draw or talk in the reader, so with only an Anthropic key the details and their conversation work, and Edit's Covers screen has no AI covers. When a model of Google's paid plan is the newest but your key is on the free tier, Foliore uses the newest one the key may use, unless you chose that model.
- **Google Search, with its suggestions.** Gemini looks things up with Google Search, and reads pages such as Open Library's by their address. Google's terms ask for its search suggestions to be shown with an answer that used them, so such an answer has a line of Google's suggestions under it, each opening that search in Google.
- The book’s details, the metadata prompt with your notes, the details of the books you tick as the style to keep, your cover tags, notes and reference images, what you write in the conversations, each drawn cover (for its check) and, in the reader, only the parts of the book the AI looks at go with your key to the provider chosen for that use (OpenAI, Google or Anthropic), and the usage is billed to that account. The conversations are sent the same way each time, with covers as small previews, so most of each request is read from the provider’s prompt cache, at a fraction of the price. The keys are sealed with the library key on the server and never come back to the browser: the server starts a voice conversation, and then the sound goes straight between the browser and OpenAI or Google (for Gemini, with a token the server makes for that one conversation).

### Connect an assistant (MCP)

Claude, or another assistant that speaks [MCP](https://modelcontextprotocol.io), can work on your library: find books, read and change their details and covers, and ask Foliore’s AI to fill in a book’s details or draw new covers, as the app’s buttons do. Make a token in **Settings → MCP connector** (each account has its own, shown once) and add the **connector address** in Claude under **Settings → Connectors → Add custom connector**; for Claude Code, copy the ready command. The connector shows Foliore’s icon. Covers drawn this way are in the book’s conversation and cover history, the AI usage goes to the account’s key as in the app, and **Revoke** ends the token at once. The tools and how a long request goes on are in [docs/mcp.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/mcp.md).

### Foliore for Kindle

[Foliore for Kindle](https://github.com/JohanKRS/foliore-kindle) is an app for jailbroken Kindles, built on KOReader, that keeps a copy of the whole library on the Kindle and reads it offline. In **Settings → Devices**, **Connect a device** shows the server’s address and a six-digit code, good once for ten minutes, to type on the Kindle. It can also sign in once with the user name and password, and keeps neither, only a token of its own.

The Kindle then downloads the covers, each book’s prepared EPUB (again only when its text or cover changes) and the dictionaries, and keeps the place, ratings, books read or abandoned and reading time in step with the web. With an AI key on the account, it talks with the AI about the library and about the book it reads, and applies nothing the AI proposes. It changes no book and no setting.

Each device is listed with when it was last used. **Rename** gives it a name of its own, to tell two Kindles apart, and **Disconnect** ends its sign-in and has it erase its copy of the library. The details are in [docs/devices.md](docs/devices.md), and the installation in [its guide](https://github.com/JohanKRS/foliore-kindle/blob/main/docs/INSTALL.md).

### Send to Kindle

**Kindle** on a book’s page, or on books selected in the library, emails the prepared EPUB to your Kindle. Set it up once in **Settings → Kindle**:

- Your `@kindle.com` address (on Amazon, under *Manage your content and devices → Preferences → Personal Document Settings*).
- An SMTP sender: its email address, the server, the port, the user name and the password. With Gmail that is `smtp.gmail.com`, port 587 and an [app password](https://myaccount.google.com/apppasswords). Add the same email address to Amazon’s approved senders.

Port 465 uses TLS from the start; any other port must offer STARTTLS. The server’s certificate is always checked, and the password is never sent over an unencrypted connection. The SMTP password is sealed with the library key, like the books. Several books go in as few emails as fit under 24 MB, and the first email that fails stops the rest. A send that broke midway is marked as not confirmed and is never repeated on its own: check your sent mail first. Some hosts block outgoing email from PHP; the error then says the SMTP server could not be reached.

### Share a book

**Share** on a book’s page, or on books selected in the library, sends them to someone else:

- On an Android phone or tablet, the system’s share menu opens with a **link**, to send by WhatsApp, email or a message. Whoever opens it sees the book’s cover, title and author and downloads the EPUB, without an account. Chrome’s share menu doesn’t take EPUB files, so the link is how a book gets there.
- On an iPhone, iPad or Mac, in Safari, the **EPUB itself** goes to the share menu (up to 10 books and 150 MB at a time); more than that goes as a link.
- On a computer, the link is shown to copy.

A link works for 7 days and holds up to 50 books. **Settings → Sharing** lists your links and ends any of them at once, and deleting a book for good ends its links too. For a link the server keeps a copy of the book as it was then, encrypted with a key that only the link carries, so the data folder alone opens nothing. Anyone who has the link can download the book, so send it only to the people it is meant for. The format is in [docs/sharing.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/sharing.md). **Export**, on the book’s page, still downloads the EPUB to your own device.

### On a tablet or a computer

On a computer, or a tablet turned sideways, 840 pixels wide or more, the header holds the navigation: Foliore and the page’s name on the left; **Library**, the page’s own buttons and your account on the right. The account’s menu opens **All covers** and **Settings**, installs the app (when the browser offers it) and signs out. A thin strip at the bottom holds the version and the **Trash** (with the number of books in it) on the left and, in the middle of the page, the cover of the book you are reading with **Continue reading** and how far you are; it also says when there is no connection.

On a tablet held upright, the bar at the bottom holds **Library** at one end and your account at the other, and the book’s page shows the cover on the left and its details on the right. On a phone, the bar at the bottom holds the same. Between the two stands the cover of the book you are reading, with the bar rising around it: tapping it goes on with the book (**Continue**), and the line along its foot shows how far you are. On a book’s page the middle holds the book’s actions: **Kindle**, **Read** (or **Save**, while there are changes) and **Share**; **Export** is with the file’s details. Your account, with your photo or initial and your name, opens **All covers**, **Settings**, the **Trash** (with the number of books in it), installs the app (when the browser offers it) and signs out.

### Keyboard shortcuts

On a computer, the keyboard goes around the library too, and **?** lists the shortcuts on any screen. None of them acts while you type in a box, and Esc closes a dialog before anything else.

- **Library:** the arrow keys move between the covers as they stand on the screen (Home and End to the first and the last), Enter opens the book, / searches, Ctrl+A (⌘A) selects every book shown, and Esc stops selecting, then closes the search.
- **A book’s page:** ← and → go to the book before or after it, in the library’s order (with its sort, filters and search); Esc goes back to the library, with that book in view; Enter opens the reader; Ctrl+S (⌘S) saves the changes. A book with unsaved changes asks first, as it does for a click.
- **Reader:** ← and →, Page Up and Page Down, and Space (Shift+Space back) turn the page; F hides the bars or shows them again; / searches the book; Esc shows the bars, then lets go of the passage selected, then closes the conversation, then goes back to the book’s page.
- **Trash and covers:** Esc goes back, to the book whose covers they are or to the library.

### Select several books

In the library, point at a cover and click the round marker that appears on it, or Ctrl-click (⌘-click) a book, to start selecting; on a phone, hold a finger on a book. Then click or tap books to add or remove them, Shift-click to select every book between two, press Ctrl+A (⌘A) for all the books shown, and Esc to stop. While you select, the header counts the books and has **Select all shown**; what to do with them is in the bar at the bottom on a phone or tablet, and in the header on a computer: edit them together (authors, tags, series and more), send them to the Kindle, share them or move them to the Trash.

### Trash

Deleting books, from the library or from a book’s page, moves them to the **Trash**, with **Undo** right after. They stay there for 30 days and are then deleted for good. In the Trash, **Restore** brings a book back, and **Delete permanently** and **Empty Trash** delete at once. The format is in [docs/trash.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/trash.md).

### Cover history

Every cover a book gets is kept: the one its EPUB came with, one sent from your computer or found in a catalog or on the web, and every cover the AI draws or improves, also the ones you don’t use. **All covers**, in your account’s menu, shows them by series and book, with where each came from, when, its size and the AI’s check of it; **Cover history** on a book’s page shows that book’s. Search by book, author or series, or show only one kind. Choose a cover to see it larger, **Use as cover** again, **Download** it or **Delete** it; the cover a book uses can’t be deleted. A book whose cover was changed before the history began can bring its EPUB’s own cover back into it. The book’s cover and the history share the same files, so nothing is kept twice, and a book deleted for good takes its covers with it.

### Install as an app

Foliore is a progressive web app: on a phone, a tablet or a computer the browser installs it with its icon, and it opens in its own window. In Chrome, Edge and other browsers that offer it, use **Install the app** in the empty library, in the account’s menu or in **Settings → App**, or the browser’s own install button. On an iPhone or iPad, open it in Safari and choose **Share → Add to Home Screen**. Installing needs HTTPS.

- Without a connection Foliore still opens: the browser keeps the page and its scripts for each version, and the library shows the last lists and covers it saw. A bar at the bottom says there is no connection.
- The last 20 books you opened are kept in that browser and open offline where you left them. The place you reach offline waits there and goes to the server when the connection is back; a newer place read in another browser meanwhile is kept. While offline, the books not kept are faded in the library.
- What the browser keeps belongs to the account signed in: signing out, or another account signing in, deletes it. **Settings → App** shows how many books are kept, deletes them, and can stop keeping books in that browser.
- On Android the installed app’s status bar is black where the browser paints it itself (Firefox, and Chrome for now). Where the browser draws the app under the status bar, the header’s glass reaches the top of the screen and the books pass behind the clock; Chrome does this today only with `chrome://flags/#web-app-short-edges-cutout-mode` set to the option that includes standalone apps. Firefox keeps the colour from when the app was added to the home screen: if the bar stays light after an update, close the app and open it again, or remove it from the home screen and add it once more.
- On the server nothing changes: the books stay encrypted there. The copies in the browser are protected like the rest of its data, by the device.
- A new version of Foliore is picked up the next time the app opens with a connection.

## Your books are encrypted

Purchased EPUBs often may not be shared, and a web server is easier to reach than a phone. So every book file Foliore keeps (the original, the prepared EPUB and the covers) is stored encrypted, and only your password or your recovery key can open them:

- Each file is encrypted with its own key (XChaCha20-Poly1305, 64 KB at a time, so damaged or swapped files are refused). File keys are sealed to the library’s key (X25519).
- The library key is locked twice: with your password (Argon2id) and with the recovery key. The server stores neither. While you are signed in, your session cookie opens a copy kept for that session only; signing out, or the session expiring, locks it again.
- Uploads are encrypted part by part as they arrive. A book is only decrypted in memory or in a short-lived temporary file while it is imported, prepared, downloaded or sent to your browser to read.
- A copied data folder, a backup or a direct link to a file shows only encrypted bytes. Titles, authors and the other metadata stay readable in the database, so the library can list and search them.
- Each account has its own library key, locked with its own password and recovery key, so administrators can’t open other accounts’ books.
- A share link is the one way a book leaves this: you make it, it works for 7 days, and its copy is encrypted with a key only the link carries (see [Share a book](#share-a-book)). An account’s photo is not a book and is not encrypted.
- It doesn’t protect against someone who knows your password, or who controls the server while you use it.

## Security

- The password is hashed with Argon2id (bcrypt where PHP lacks it). After 5 wrong passwords from one address, each new try waits 30 seconds, doubling up to 15 minutes.
- Sessions live in the database (only a hash of the cookie is stored), last 30 days from the last visit, and use `HttpOnly`, `SameSite=Strict` and `Secure` cookies. Settings shows how many browsers are signed in and can sign the others out.
- Every change needs a JSON request with a custom header and a per-session token, so other sites can’t act on your behalf.
- Pages send a strict Content Security Policy: no inline scripts, nothing loaded from other sites. Preact, htm and the MOBI converter are bundled in `assets/vendor`; the policy allows compiling WebAssembly (`'wasm-unsafe-eval'`), not `eval`.
- The reader takes the book’s own scripts out and shows the book in a sandboxed frame with its own policy (when scrolling, the chapters around the one you read join that same frame), so a book can’t run code or load anything from the internet. Its links to other sites open only after you confirm.
- A reading device has a token of its own instead of a session: the server keeps only its SHA-256, it lasts until the device is disconnected, and it can read the library and keep the reading in step, but change no book and no setting.
- The SMTP password and the AI API keys are sealed with the library’s key, like the books, so they work only while you are signed in.
- Only the reader’s page may use the microphone, for a voice conversation you start; every other page tells the browser to refuse it.
- The service worker only keeps copies of Foliore’s own files and answers; it sends nothing anywhere else.

## Help and free books

Settings ends with **About**: the version, the licenses of everything bundled, the metadata sources and integrations, the **Terms of use** and the **Privacy** notice. Need a hand, found a problem or have an idea? [Open an issue](https://github.com/JohanKRS/foliore-web/issues) in this repository.

Looking for something to read? An empty library and the end of Settings link to public domain EPUBs: Project Gutenberg in your language, plus Wikisource, Elejandría, Ebooks libres et gratuits or Liber Liber for some languages.

## Development

```sh
php -S 127.0.0.1:8000 tools/dev-router.php   # then open http://127.0.0.1:8000
php tests/run.php                            # PHP tests, including a real HTTP server
node tools/check-assets.mjs                  # scripts parse, translations match en.json
node --test tests/reader/*.test.mjs          # the reader's picture tones
tools/build-release.sh                       # dist/foliore-web-<version>.zip and foliore-web-docker-<version>.zip
tools/docker-smoke.sh                        # builds the Docker image and tries it
```

There is no build step: the browser loads the ES modules in `assets/js` directly. Interface text lives in `assets/i18n/<language>.json`, one file per language. The pictures in this README are the website’s, in `docs/images`.

The one compiled file is `assets/vendor/libmobi/mobi.wasm`, the MOBI and AZW3 converter. It is built from the unchanged libmobi sources in `third-party/libmobi` by `third-party/libmobi/foliore/build.sh` (clang and wasi-libc on Ubuntu 24.04), and CI checks that the committed file matches them.

A release is published by merging into `main` a new version in `app/src/Version.php` (without a suffix such as `-dev`) with its section in `CHANGELOG.md`. The release workflow then runs the tests, tags that commit `v<version>` and publishes both ZIPs.

## License

Foliore is free software under the [GNU General Public License version 3](LICENSE). Bundled: [Preact](https://preactjs.com/) (MIT), [htm](https://github.com/developit/htm) (Apache 2.0), Cormorant Garamond (SIL Open Font License), Material Icons (Apache 2.0) and [libmobi](https://github.com/bfabiszewski/libmobi) (LGPL 3.0 or later, with miniz in the public domain; sources in `third-party/libmobi`, also in the Docker ZIP of each release).

Not bundled, downloaded only when an administrator adds them: the reader's dictionaries, with the content of [Wiktionary](https://www.wiktionary.org/) by its contributors under [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/), as built by [xxyzz/wiktionary_stardict](https://github.com/xxyzz/wiktionary_stardict) (GPL-3.0 or later) and repacked, unchanged, on this repository's [dictionaries release](https://github.com/JohanKRS/foliore-web/releases/tag/dictionaries).

### Thanks

Foliore stands on open projects and the people who keep them: the libraries and fonts above; [Open Library](https://openlibrary.org), the [Internet Archive](https://archive.org) and the [BnF](https://catalogue.bnf.fr), whose catalogs fill in books' details; Wiktionary's contributors and xxyzz, for the dictionaries; and [KOReader](https://github.com/koreader/koreader), which [Foliore for Kindle](https://github.com/JohanKRS/foliore-kindle) is built on. Thank you.

---

## Português

<p align="center">
  <strong>Uma boa história merece um lugar.</strong><br>
  A sua biblioteca de EPUBs no navegador, no seu próprio servidor.
</p>

<p align="center">
  <a href="https://foliore.johankrs.com/">Site</a> ·
  <a href="#instalação">Instalar</a> ·
  <a href="https://foliore.johankrs.com/guide/">Como usar</a> ·
  <a href="https://github.com/JohanKRS/foliore-web/releases/latest">Baixar</a> ·
  <a href="https://github.com/JohanKRS/foliore-kindle">Foliore para Kindle</a>
</p>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/hero-pt-dark.webp">
  <img src="docs/images/hero-pt-light.webp" alt="A biblioteca do Foliore no computador e no celular, com as capas dos livros em uma grade">
</picture>

O Foliore é uma biblioteca de livros para o navegador. Você instala no seu próprio servidor, organiza e lê seus EPUBs no computador, no tablet e no celular, e a biblioteca é a mesma em todos eles.

Ele funciona em quase qualquer hospedagem com PHP. Envie uma pasta, abra o endereço e o instalador cuida do resto: sem banco de dados para configurar, sem linha de comando, sem assinatura. Seus livros ficam criptografados com a sua senha e não saem do seu servidor.

### Por que o Foliore existe

> Eu amo o [Calibre](https://calibre-ebook.com/), usei por muito tempo e admiro muito o projeto. Mas eu queria outra coisa: um lugar simples e bonito para os meus livros, que abrisse no navegador de qualquer aparelho e mantivesse tudo junto, do livro ao ponto em que parei.
>
> O Calibre é muito poderoso, mas eu não precisava de todas as funções dele, só das que uso no dia a dia, do jeito que eu gosto. Por isso nasceu o Foliore.
>
> **Johan**, criador do Foliore

### O que ele faz

#### Cada livro, do seu jeito

Arraste seus EPUBs para a página e o Foliore cuida do resto: lê as capas e os dados, organiza as séries e deixa tudo pronto para ler. Livros MOBI e AZW3 sem DRM viram EPUB no próprio navegador.

- Capas grandes, busca, filtros e ordem por título, autor, série ou leitura recente.
- Dados e capas buscados em catálogos abertos, como o Open Library.
- Vários livros de uma vez: selecione e edite autores, tags e série juntos.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/book-pt-dark.webp">
  <img src="docs/images/book-pt-light.webp" alt="A página de um livro no computador e no celular, com a capa, o Sobre e os metadados">
</picture>

#### Leia no navegador, até sem internet

Toque em **Ler** e o livro abre ali mesmo. O ponto de leitura vale em todos os aparelhos: comece no computador e continue no celular, na mesma página.

- Páginas ou rolagem contínua, temas papel, claro e escuro, e a fonte do seu gosto.
- Sumário, busca no livro, marcadores e notas.
- O significado de uma palavra com dois cliques, ou segurando o dedo no celular: dicionários do Wikcionário, em todos os idiomas que ele tem.
- Os últimos 20 livros abertos ficam guardados no aparelho para ler sem conexão.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/images/reader-pt-dark.webp">
  <img src="docs/images/reader-pt-light.webp" alt="O leitor do Foliore no computador e no celular, com o começo de Dom Casmurro">
</picture>

#### Instale como um app

No celular, no tablet ou no computador, o Foliore vai para a tela inicial com o próprio ícone e abre na própria janela, sem a barra do navegador. Sem loja e sem download: o app é o seu servidor. No celular, a barra de baixo traz a capa do livro que você está lendo, para continuar com um toque.

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/images/phones-pt-dark.webp">
    <img src="docs/images/phones-pt-light.webp" width="680" alt="A biblioteca e a página de um livro no celular, com Kindle, Continuar e Compartilhar na barra de baixo">
  </picture>
</p>

#### No seu Kindle também

Qualquer Kindle recebe os seus livros pelo [Enviar para o Kindle](#enviar-para-o-kindle), o serviço da Amazon, sem jailbreak. Num Kindle com jailbreak, o [Foliore para Kindle](https://github.com/JohanKRS/foliore-kindle) vai além do que o Kindle faz sozinho:

- Abre os seus EPUBs como eles são, sem conversão, com as capas, os dados, as séries e as notas que você deu no Foliore.
- O ponto de leitura vai e volta, mesmo se você lê com o Wi-Fi desligado: comece um capítulo no Kindle à noite e continue no celular no dia seguinte, na mesma página.
- As páginas lidas no Kindle contam nas estatísticas, com as notas, os livros lidos ou abandonados e o tempo de leitura em sintonia com a web.
- Segure o dedo numa palavra para ver o significado, com os dicionários do seu servidor, sem internet. Com uma chave de IA na conta, pergunte sobre o livro só até onde você leu.

<p align="center">
  <img src="docs/images/kindle-pt.webp" width="620" alt="O Foliore para Kindle: a biblioteca com as capas num Kindle, e um livro aberto com a definição de uma palavra">
</p>

Conecte em **Configurações → Aparelhos** com um código de seis dígitos. O [guia de instalação](https://github.com/JohanKRS/foliore-kindle/blob/main/docs/INSTALL.md) tem o passo a passo.

#### Tudo o que uma biblioteca pessoal precisa

Sem anúncios, sem assinatura e sem nada que você não pediu.

- **Envie para o Kindle.** Um livro ou vários, por e-mail, com o seu próprio remetente.
- **Compartilhe um livro.** Crie um link de 7 dias para alguém baixar o livro, sem precisar de conta. No iPhone, vai o próprio arquivo.
- **Uma conta para cada pessoa.** Cada pessoa da casa tem a própria biblioteca e a própria senha. Nem quem administra abre os livros dos outros.
- **Estatísticas.** O que você leu em cada ano, os dias e horários em que mais lê, notas de 1 a 5 estrelas e os livros de que você desistiu, marcados como **Abandonado** em vez de ficarem pela metade para sempre.
- **IA, só se você quiser.** Com a sua chave da OpenAI ou do Google Gemini (e uma da Anthropic, se você gosta de como o Claude escreve), o Foliore preenche os dados de vários livros, escreve o Sobre e desenha capas para uma série inteira, ou refaz as que você já tem num estilo novo, mudando o que você pedir numa conversa. No leitor, responde às suas perguntas sobre o livro, por escrito ou em voz alta, sem estragar o que vem depois.
- **Capas e metadados.** Troque a capa e ajuste título, autores, série, idioma e tags, à mão ou com uma busca nos catálogos abertos.
- **Lixeira de 30 dias.** Excluiu sem querer? Dá para desfazer na hora, e o livro fica na Lixeira por 30 dias.

#### Seus livros ficam com você

- **Criptografados com a sua senha.** Todo livro guardado no servidor fica criptografado. Só a sua senha, ou a sua chave de recuperação, abre os arquivos.
- **No seu servidor.** A biblioteca mora na sua hospedagem, num banco SQLite. Nada vai para a nuvem de ninguém.
- **Sem rastreamento.** Sem anúncios e sem análise de uso. Fora uma olhada por dia no GitHub atrás de versões novas, que dá para desligar, o Foliore só fala com a internet quando você pede, como ao buscar os dados de um livro.

### Requisitos

- **PHP 8.1 ou mais novo**, com `pdo_sqlite`, `sodium`, `zip`, `dom`, `mbstring` e `json`. A maioria das hospedagens já tem. O `sodium` criptografa os livros: sem ele, o Foliore não funciona.
- **Recomendado:** `curl` e `openssl` (metadados online, envio para o Kindle, IA e atualizações), `gd` (miniaturas das capas), `fileinfo`, `intl` e o PHP de linha de comando com `proc_open` (pedidos de IA longos, veja as [Observações de hospedagem](#observações-de-hospedagem)).
- **Um servidor web:** Apache, LiteSpeed, Nginx, Caddy ou IIS. Sem servidor de banco de dados, Composer, Node ou linha de comando.
- **Qualquer limite de envio funciona:** os livros sobem em partes de até 8 MB (metade do `post_max_size`, se for menor), até 256 MB por livro.
- **HTTPS** em qualquer endereço acessível pela internet. Instalar o app e ler sem conexão também exigem HTTPS (ou `localhost`).

### Instalação

1. Baixe o `foliore-web-<versão>.zip` em [Releases](https://github.com/JohanKRS/foliore-web/releases) e descompacte. Ele tem só o que roda no servidor: nada para compilar e nada para apagar.
2. Envie a pasta `foliore-web` para a hospedagem por FTP ou pelo gerenciador de arquivos (pode renomear), por exemplo para `public_html/livros`.
3. Abra o endereço, como `https://exemplo.com/livros/`. O instalador confere o servidor, prepara a pasta de dados e cria a sua conta.

No fim, o instalador mostra uma **chave de recuperação**. Guarde-a num lugar seguro: se um dia você esquecer a senha, ela é o único caminho de volta para os seus livros.

O instalador não termina se o navegador conseguir abrir um arquivo de teste dentro da pasta de dados. No Apache, o `.htaccess` incluído já bloqueia. Em outros servidores, escolha uma pasta de dados fora da pasta pública (por exemplo `../foliore-data`) ou bloqueie a pasta como nos exemplos de Nginx e Caddy [da parte em inglês](#install).

Depois, abra o Foliore no celular e [instale como app](#instalar-como-app).

### Observações de hospedagem

- **Os pedidos de IA rodam em segundo plano.** Um pedido de IA pode levar alguns minutos: o modelo confere o livro na web, e uma capa demora a ser desenhada. Muitas hospedagens encerram todo processo PHP do servidor web depois de um tempo fixo, seja qual for o `max_execution_time`. O mais comum é o `LSAPI_MAX_PROCESS_TIME` do LiteSpeed, de 120 segundos na Hostinger, que não muda pelo painel. Por isso o Foliore responde à página na hora e roda o pedido num processo PHP de linha de comando separado, que o servidor web não encerra, e a página acompanha até ele terminar. Isso precisa do `proc_open` e do PHP de linha de comando, de preferência na mesma versão do site (a Hostinger tem os dois). Sem eles, o pedido continua depois da resposta no próprio processo do servidor web (PHP-FPM e LiteSpeed), onde esse limite ainda pode cortar um pedido longo; a página então avisa que o servidor o interrompeu. Se o processo separado falhar, o motivo fica no log de erros do PHP, e o Foliore tenta de novo uma hora depois. `'separate_process' => false` no `config.php` desliga o processo separado.
- **Limites do PHP**: o `.user.ini` incluído (e o `.htaccess`, para o PHP dentro do Apache) pede `max_execution_time = 300` e `memory_limit = 256M`. Não precisa mudar mais nada: os livros sobem em partes, e as atualizações vão em passos curtos.
- **CDN ou proxy** na frente do site (Cloudflare, o CDN da própria hospedagem): muitos cortam um pedido que fica sem resposta por 100 a 120 segundos (na Cloudflare, erro 524). Os pedidos de IA não ficam abertos, então isso não os afeta. Se os pedidos ainda falharem sempre depois de mais ou menos o mesmo tempo, desligue o CDN para o endereço do site.
- **LiteSpeed**: o `.htaccess` incluído liga o `noabort` só para os pedidos de IA, para que um que rode no servidor web não seja encerrado assim que a página recebe a resposta.

### Atualização

**Em Configurações › Atualizações.** Um administrador vê as versões do GitHub com o que muda em cada uma e atualiza no lugar com um botão. O Foliore baixa o ZIP do release, confere com o SHA-256 que o GitHub publica, guarda uma cópia do código, do `config.php` e do banco de cada conta, troca os arquivos, atualiza todos os bancos e confere que cada um abre. Quem estiver usando o Foliore nessa hora vê "Atualizando" por alguns segundos. Se algo falhar depois que os arquivos mudaram, a atualização se desfaz sozinha.

- As cópias ficam em `data/updates/backups/` (as três últimas são mantidas). Dá para voltar a qualquer uma na mesma página, e voltar guarda antes uma cópia de agora. Os livros não são copiados: são ligados quando o disco permite, e uma atualização nunca mexe neles.
- Precisa das extensões `curl` e `zip` do PHP e de permissão para o PHP gravar na pasta do Foliore. Sem isso, a página diz o que falta e como atualizar à mão. No Docker, ou num clone do Git, ela diz como atualizar esses.
- O Foliore só pergunta a lista ao GitHub (`api.github.com`) quando um administrador manda verificar, e uma vez por dia enquanto "Procurar versões novas uma vez por dia" estiver ligado. `'updates' => false` no `config.php` desliga tudo isso.

**À mão.** Envie os arquivos novos por cima dos antigos, mantendo o `config.php` e a pasta de dados. O banco é atualizado na visita seguinte, depois de uma cópia de segurança em `data/backups/`.

#### Conferir e corrigir a instalação

Configurações › Atualizações › Instalação compara as pastas do Foliore com a lista de arquivos do release (`app/release.json`, com o SHA-256 de cada arquivo) e lista o que não bate: arquivos do release faltando ou alterados, arquivos que uma versão antiga deixou, scripts ou regras do servidor onde não deviam estar (sobretudo na pasta de dados), bibliotecas, ZIPs e backups que qualquer um pode baixar, outra cópia do Foliore ou arquivos dele na pasta errada, arquivos do pacote Docker ou do código-fonte, e arquivos que qualquer usuário do servidor pode mudar. Ela confere depois de cada atualização e uma vez por dia ao abrir a página; não pergunta nada ao GitHub.

"Corrigir o que está marcado" funciona como uma atualização para a mesma versão: uma cópia antes, o release baixado de novo e os arquivos dele repostos, depois o que foi marcado vai para a quarentena (`data/updates/quarantine/`, de onde dá para pôr de volta ou apagar, um por um ou tudo de uma vez, na mesma página) e a permissão de gravação que ninguém precisa é tirada. O que pode ser de outro site ou da hospedagem vem desmarcado.

#### Se uma atualização der errado

- Se a versão nova nem abrir, a página chama um script que a versão antiga deixou ao lado do `index.php` (`foliore-rescue-<aleatório>.php`), que põe de volta o código e os bancos antigos. Ele só responde ao token da própria atualização, vale por uma hora e se apaga.
- Se isso também falhar, ponha a cópia de volta à mão. Ela está em `data/updates/backups/<data>-<versão>/`: copie o que está na pasta `code/` por cima da pasta do Foliore (trocando `app/` e `assets/` inteiras), copie cada `db/<chave>.sqlite` de volta (`main.sqlite` para `data/foliore.sqlite`, os outros para `data/users/<chave>/foliore.sqlite`, apagando os arquivos `-wal` e `-shm` ao lado) e apague o `.foliore-updating` ao lado do `config.php`.

### Docker (opcional)

Cada release também traz o `foliore-web-docker-<versão>.zip`: os mesmos arquivos mais a configuração do Docker, este README, o changelog e o código do libmobi. Ele monta uma imagem sobre a imagem oficial `php:8.3-apache`, com todas as extensões que o Foliore usa. Na pasta descompactada:

```sh
cd foliore-web
docker compose up -d        # depois abra http://localhost:8080
```

- O código fica somente leitura na imagem. O `config.php` e a biblioteca ficam no volume `foliore-web`, montado em `/var/lib/foliore`; o instalador sugere `/var/lib/foliore/data` como pasta de dados.
- Para atualizar, coloque os arquivos do release novo na pasta e rode `docker compose up -d --build`. O volume é mantido. Configurações › Atualizações mostra as versões novas e estes passos.
- Esqueceu a senha: `docker compose exec foliore-web rm /var/lib/foliore/config.php` e siga [Esqueci a senha](#esqueci-a-senha).
- Antes de abrir para a internet, coloque um proxy reverso com HTTPS na frente. Defina `FOLIORE_TRUSTED_PROXIES` com os endereços do proxy (por exemplo `172.16.0.0/12` numa rede Docker) para que senhas erradas sejam freadas por visitante; a linha está comentada no `compose.yaml`.
- Fora do Docker, a variável de ambiente `FOLIORE_CONFIG_DIR` faz o mesmo: tira o `config.php`, e a pasta de dados padrão, da pasta do código.

### Usando o Foliore

Cada parte com mais detalhes. O [guia no site](https://foliore.johankrs.com/guide/) mostra as mesmas coisas com imagens.

#### Contas

O Foliore pode guardar uma biblioteca para cada pessoa da casa. O instalador cria a primeira conta, de administrador. Em **Configurações → Contas**, um administrador pode criar contas para outras pessoas, cada uma com a própria biblioteca, Kindle e IA. Uma conta nova começa com uma senha provisória; no primeiro acesso a pessoa escolhe a própria senha, que tranca os livros dela e gera a chave de recuperação dela, então nem os administradores conseguem abrir os livros dos outros.

Os administradores também podem renomear contas, tornar administrador ou usuário, redefinir uma senha esquecida e excluir uma conta com a biblioteca dela. Em **Configurações → Perfil**, cada pessoa pode escolher uma foto para a conta, que aparece no menu e na barra de baixo no lugar da inicial. Para entrar, digite o usuário e a senha. Os detalhes estão em [docs/accounts.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/accounts.md).

#### Esqueci a senha

Se houver outras contas, peça a um administrador para redefinir em **Configurações → Contas**. No próximo acesso você escolhe uma senha nova e digita a sua **chave de recuperação** para manter os livros, ou recomeça com a biblioteca vazia neste servidor.

Para a primeira conta, quando nenhum outro administrador puder ajudar: apague o `config.php` no servidor e abra o endereço de novo. Escolha a mesma pasta de dados e digite a **chave de recuperação** mostrada na instalação: a biblioteca é mantida, os livros abrem com a senha nova e todos os navegadores saem da conta. Sem a chave de recuperação, os livros não podem mais ser abertos, então guarde-a em um lugar seguro. Nas Configurações dá para criar uma nova (a anterior deixa de funcionar).

#### MOBI e AZW3

Livros do Kindle em MOBI ou AZW3 também entram. Eles são convertidos para EPUB no seu navegador, antes de qualquer envio, pela [libmobi](https://github.com/bfabiszewski/libmobi) compilada para WebAssembly. O servidor confere o EPUB de novo e guarda o arquivo do Kindle, criptografado, em **Arquivos originais** do livro. Livros com DRM não podem ser convertidos, nem livros de réplica impressa (AZW4).

#### Ler no navegador

**Ler**, na página do livro, abre o leitor: páginas ou rolagem (o livro inteiro numa rolagem só, com os capítulos se juntando conforme você chega neles), temas papel, claro e escuro (o escuro um pouco mais escuro se você escolher **Mais escuro** em **Configurações → Aparência**), a formatação do livro ou a sua (fonte, tamanho, espaçamento, margens), sumário, busca, marcadores, notas numa caixa e livros de layout fixo ajustados à janela. O teclado, a roda do mouse e toques nas bordas da página viram as páginas.

O ponto de leitura e os marcadores ficam na biblioteca, então qualquer navegador abre o livro onde você parou: comece no celular e continue no computador, ou ao contrário. Uma biblioteca ou um livro deixado aberto em outra aba se atualiza quando você volta para ele. A biblioteca mostra sob cada capa quanto você já leu e pode ordenar por **Lidos recentemente**; o livro que você está lendo fica a um toque na barra de baixo do celular (**Continuar**) e no meio da faixa de baixo no computador (**Continuar lendo**). Um livro lido até o fim fica marcado como lido, com um ✓ depois do título, e qualquer livro pode ser marcado como lido ou não lido na página dele ou vários de uma vez pela seleção; **Não lido** limpa o andamento, e o livro abre do começo. Um livro de que você desistiu pode ser marcado como **Abandonado** (**Marcar como abandonado** na página dele, ou a marca depois do título, que com o mouse gira entre não lido, lido e abandonado): ele guarda o ponto onde parou mas sai do Continuar, **Organizar › Leitura › Abandonados** encontra, e voltar a ler tira a marca. Qualquer livro pode ter uma nota de 1 a 5 estrelas, dada na página dele; **Organizar › Mostrar › Nota** mostra a nota no fim da linha do autor na biblioteca, onde, no computador, as estrelas no pé da capa com o mouse em cima também dão a nota, e a biblioteca pode ordenar por **Maior nota**.

**Estatísticas**, primeiro item do menu da conta, mostra a biblioteca em números: o que você leu em cada ano em pilhas de lombadas na cor das capas, o seu ritmo de leitura (sequências de dias, um calendário do ano, os horários e dias em que você mais lê, contados pelo leitor enquanto você lê), notas, os livros abandonados, autores, séries, idiomas, gêneros e anos de publicação. Um livro lido até o fim no leitor fica lido naquele dia; para um marcado como lido à mão, o ✓ na página dele recebe o dia em que você leu, ou nenhum.

**Dicionários:** dois cliques numa palavra (ou o dedo segurado nela no celular ou tablet) mostram as definições, encontradas também pelas outras formas da palavra, primeiro no idioma do livro. Um administrador escolhe em **Configurações → Dicionários** os idiomas das definições e adiciona os idiomas das palavras; cada dicionário é baixado uma vez para o servidor e serve todas as contas e o Foliore para Kindle. **Guardar para uso offline**, em cada idioma, guarda os dicionários dele também naquele navegador, para achar as palavras sem conexão. São do [Wikcionário](https://www.wiktionary.org/), montados pelo [xxyzz/wiktionary_stardict](https://github.com/xxyzz/wiktionary_stardict) (veja [docs/dictionaries.md](docs/dictionaries.md)).

Com uma chave da OpenAI ou do Google Gemini, você também pode perguntar à IA sobre o livro enquanto lê, por escrito ou em voz alta (veja [IA](#ia-opcional)).

#### Metadados online

**Buscar metadados**, no editor do livro, procura o livro em três catálogos abertos: Open Library, Internet Archive e Biblioteca Nacional da França (BnF). Usa o título, os autores, o ISBN e o idioma que estão no editor.

- Escolha um resultado, marque os campos que quiser e use **Aplicar selecionados**: eles vão para o formulário, e nada fica gravado até você salvar. A capa só é usada se for marcada, e aí substitui a capa do livro na hora.
- Quem faz a busca é o servidor, então o navegador só fala com o Foliore. Os catálogos veem o endereço do servidor e o título, os autores e o ISBN buscados. Não precisa de conta nem de chave.
- As respostas ficam guardadas por 15 minutos, e os pedidos ao Open Library ficam a pelo menos um segundo de distância, para respeitar os limites dele.

#### IA (opcional)

O Foliore funciona por completo sem IA. Com a sua própria chave de API da OpenAI ou do Google Gemini, adicionada em **Configurações → Inteligência artificial** (cada chave abre numa janelinha a partir da lista de chaves), ele também dá uma mão. Uma chave de API da Anthropic pode ficar ao lado, para o Claude escrever no lugar (veja **OpenAI, Gemini ou Claude** abaixo):

- **Buscar metadados** abre na aba **IA**: uma prévia dos dados do livro, preenchidos e conferidos na web a partir do que está no editor e das suas observações (pode levar um ou dois minutos). O Sobre vem em HTML simples (parágrafos, itálico e, raramente, negrito), que os apps de leitura também mostram. Para manter uma série escrita de um jeito só, marque até seis livros que a biblioteca tem da série ou do autor: a IA escreve este do jeito deles (o nome e a numeração da série, o padrão do título, as tags e o tom e o tamanho do Sobre), sem pegar os fatos deles. "Preencher com IA", em "Editar em lote", tem a mesma escolha. **Aplicar prévia** coloca os dados no formulário, e nada fica gravado até você salvar. Os catálogos abertos continuam na aba deles.
- **Gerar capas**, na página do livro, desenha de uma a quatro capas novas, encontra capas já publicadas do livro ou refaz a capa que ele tem (**Refazer a atual**). As capas novas partem do que a IA sabe sobre o livro (ela só pesquisa na web um livro que não conhece bem, como um recente ou pouco conhecido), das tags de estilo que você mistura (clássico, retrô, tipográfico e outras) e das suas observações; cada versão parte de um tipo de ideia, para que fiquem diferentes, e a capa atual do livro nunca é usada. Num livro de série, você pode marcar até quatro capas que a biblioteca tem dos outros livros dela: as novas seguem as letras, a composição, as cores e a numeração delas, como mais um volume. Sem elas, a capa de um livro só não leva número de volume. **Refazer a atual** parte da capa que o livro tem: sem nenhum pedido, ela volta mais nítida e limpa, com a mesma arte, as mesmas palavras e as mesmas cores; com uma mudança pequena escrita (tirar o logo da editora ou uma etiqueta de preço, por exemplo), só isso muda; com tags de estilo ou um pedido de outro visual ("mais pictórica"), ela é redesenhada nesse estilo, com a mesma composição, as mesmas imagens e as mesmas palavras. Ela sai na resolução da própria capa ou 1,5 ou 2 vezes maior (GPT Image 2 em diante, até 3840 pixels no lado maior; uma capa pequena sai no mínimo no padrão de 1024 × 1536). As capas encontradas são baixadas e conferidas pelo servidor (só de endereços `https` públicos) e pertencem aos seus titulares: use-as só na sua biblioteca pessoal. **Usar capa** troca a capa do livro na hora. Enquanto a IA ainda trabalha, dá para pedir outra capa: ela espera na fila (**Pôr na fila**) e usa a mesma pesquisa.
- **Escolher estilo** pesquisa nos oito idiomas do aplicativo e nas suas combinações salvas. Experimente descrever um clima, um material ou a relação das letras com a imagem. A busca roda no navegador. **Criar combinação com IA** envia a descrição e o idioma da interface ao modelo de texto configurado e consome créditos da API. Você pode editar a sugestão, usá-la uma vez ou salvá-la. Nenhuma capa é gerada nessa etapa.
- **Capas com IA**, em "Editar em lote", desenha uma série em um a quatro conjuntos, cada um com um tema. O modelo de texto planeja cada conjunto antes de desenhar (as letras exatas, a grade, as cores, a técnica e as palavras e o motivo de cada capa), e todas as capas de um conjunto partem da primeira. Qualquer capa pode ser refeita, a primeira também: as outras então se oferecem para seguir a nova. Fique com o conjunto de que mais gostar. **Refazer as atuais** redesenha as capas que a série já tem num estilo novo, sem pesquisa, então começa na hora, com a primeira capa guiando as outras.
- **Toda capa desenhada é conferida** pelo modelo de texto antes de você ver: as palavras letra por letra, a tipografia, defeitos e o plano e o visual do conjunto. Uma capa com problema é desenhada de novo do zero com o que acertar (nunca editada, o que perde qualidade), no máximo duas vezes, e uma nota curta embaixo dela diz o que foi conferido ou o que ainda está errado.
- **Peça mudanças numa conversa.** Quando chegam as capas, a prévia dos dados de um livro ou os livros preenchidos em "Editar em lote", uma coluna ao lado (uma aba no celular) mostra o que a IA encontrou, e você pede mudanças com as suas palavras: "a versão 2 em azul-escuro", "é o quinto da série, e um Sobre mais curto", "no livro 2, o volume maior". Um pedido claro é feito na hora, e um que pode ser lido de dois jeitos ganha uma pergunta antes. Uma capa é desenhada de novo do zero, mantendo o que você não pediu para mudar, e conferida de novo; uma mudança no visual de uma série vira um conjunto novo. As capas e os conjuntos novos entram junto dos outros, os mais novos primeiro, e qualquer capa abre grande. Os dados que mudaram ficam marcados, e nada é aplicado até você aplicar.
- **Imagens de referência.** Cole, arraste ou escolha até quatro imagens nas observações das capas ou na conversa: uma paleta de que você gosta, um letreiro, um lugar. A IA pega delas o que você pedir, ou o visual geral, e nunca copia as palavras nem a imagem inteira. O servidor guarda as imagens, seladas, por algumas horas.
- **Pergunte à IA no leitor.** Selecione um trecho e toque em **Perguntar à IA**, ou toque em ✦ na barra do leitor: a conversa abre ao lado do livro (de baixo para cima no celular), e a IA responde a partir do próprio livro. Ela busca no livro, lê um capítulo ou olha o sumário, e as respostas levam aos trechos de que falam. **Até onde li**, o padrão, limita a IA ao ponto mais adiante a que você chegou, inclusive o que ela já sabe do livro, então nada é estragado; **Livro todo** deixa ela ver tudo. O botão de ondas começa uma **conversa por voz**: pergunte em voz alta e a IA responde em voz alta, do mesmo jeito, com o que os dois dizem escrito na conversa enquanto falam.
- **Um modelo para cada uso.** Em **Configurações → Inteligência artificial**, capas, metadados, conversa nos livros e conversa por voz têm cada um o próprio modelo e esforço, o mais novo da sua chave se você não escolher. A conversa por voz também tem o próprio idioma, então a interface pode estar em inglês e a voz em português, e vozes que você ouve antes de escolher.
- **OpenAI, Gemini ou Claude.** Com mais de uma chave, o **Provedor** escolhe quem escreve a pesquisa, os temas, os planos, os prompts e as conferências das capas, quem preenche os dados e quem conversa com você no leitor, em voz alta também, cada um com o próprio modelo (o mais novo daquela chave se você não escolher). O **Provedor da imagem** escolhe quem desenha as capas: o modelo de imagem da OpenAI ou o do Gemini (Nano Banana), que desenha em 2:3, 3:4 e 1:1, mas não em 5:8. O Claude escreve, mas não desenha nem conversa no leitor, então só com a chave da Anthropic os dados e a conversa deles funcionam, e a tela Capas do Editar fica sem as capas com IA. Quando o modelo mais novo é do plano pago do Google e a sua chave está no plano gratuito, o Foliore usa o mais novo que a chave pode usar, a não ser que você tenha escolhido aquele modelo.
- **Pesquisa Google, com as sugestões dela.** O Gemini pesquisa com a Pesquisa Google e lê páginas, como as do Open Library, pelo endereço. Os termos do Google pedem que as sugestões de pesquisa dele apareçam junto da resposta que as usou, então essa resposta traz embaixo uma linha com as sugestões do Google, e cada uma abre aquela pesquisa no Google.
- Os dados do livro, o prompt dos metadados com as suas observações, os dados dos livros que você marca como estilo, as tags, observações e imagens de referência das capas, o que você escreve nas conversas, cada capa desenhada (para a conferência) e, no leitor, só as partes do livro que a IA olha vão com a sua chave para o provedor escolhido para aquele uso (OpenAI, Google ou Anthropic), e o uso é cobrado nessa conta. As conversas vão sempre do mesmo jeito, com as capas em miniatura, então a maior parte de cada pedido é lida do cache de prompt do provedor, por uma fração do preço. As chaves ficam seladas com a chave da biblioteca no servidor e nunca voltam para o navegador: o servidor começa a conversa por voz, e depois o som vai direto entre o navegador e a OpenAI ou o Google (no Gemini, com um token que o servidor faz só para aquela conversa).

#### Conectar um assistente (MCP)

O Claude, ou outro assistente que fale [MCP](https://modelcontextprotocol.io), pode trabalhar na sua biblioteca: achar livros, ler e mudar os dados e as capas deles e pedir à IA do Foliore para preencher os dados de um livro ou desenhar capas novas, como os botões do app fazem. Gere um token em **Configurações → Conector MCP** (cada conta tem o seu, mostrado uma vez só) e adicione o **endereço do conector** no Claude, em **Configurações → Conectores → Adicionar conector personalizado**; no Claude Code, copie o comando pronto. O conector aparece com o ícone do Foliore. As capas desenhadas assim ficam na conversa e no histórico de capas do livro, o uso da IA vai para a chave da conta como no app, e **Revogar** encerra o token na hora. As ferramentas e como um pedido longo continua estão em [docs/mcp.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/mcp.md).

#### Foliore para Kindle

O [Foliore para Kindle](https://github.com/JohanKRS/foliore-kindle) é um app para Kindles com jailbreak, feito sobre o KOReader, que guarda uma cópia da biblioteca inteira no Kindle e lê sem internet. Em **Configurações → Aparelhos**, **Conectar um aparelho** mostra o endereço do servidor e um código de seis dígitos, que vale uma vez por dez minutos, para digitar no Kindle. Ele também pode entrar uma vez com o usuário e a senha, e não guarda nenhum dos dois, só um token próprio.

Aí o Kindle baixa as capas, o EPUB preparado de cada livro (de novo só quando o texto ou a capa mudam) e os dicionários, e mantém o ponto de leitura, as notas, os livros lidos ou abandonados e o tempo de leitura em sintonia com a web. Com uma chave de IA na conta, ele conversa com a IA sobre a biblioteca e sobre o livro que está lendo, e não aplica nada do que a IA propõe. Ele não muda nenhum livro nem nenhuma configuração.

Cada aparelho aparece com o último uso. **Renomear** dá um nome próprio a ele, para diferenciar dois Kindles, e **Desconectar** encerra o acesso e faz ele apagar a cópia da biblioteca. Os detalhes estão em [docs/devices.md](docs/devices.md), e a instalação [no guia dele](https://github.com/JohanKRS/foliore-kindle/blob/main/docs/INSTALL.md).

#### Enviar para o Kindle

**Kindle**, na página do livro ou com livros selecionados na biblioteca, manda o EPUB preparado por e-mail para o seu Kindle. Configure uma vez em **Configurações → Kindle**:

- O seu endereço `@kindle.com` (na Amazon, em *Gerenciar seu conteúdo e dispositivos → Preferências → Configurações de documentos pessoais*).
- Um remetente SMTP: o e-mail, o servidor, a porta, o usuário e a senha. No Gmail, use `smtp.gmail.com`, porta 587 e uma [senha de app](https://myaccount.google.com/apppasswords). Adicione esse mesmo e-mail aos remetentes aprovados na Amazon.

A porta 465 usa TLS desde o início; qualquer outra porta precisa oferecer STARTTLS. O certificado do servidor é sempre conferido, e a senha nunca vai por uma conexão sem criptografia. A senha do SMTP fica selada com a chave da biblioteca, como os livros. Vários livros vão no menor número de e-mails que caibam em 24 MB, e o primeiro e-mail que falhar interrompe o resto. Um envio que caiu no meio fica marcado como sem confirmação e nunca é repetido sozinho: confira os enviados antes. Algumas hospedagens bloqueiam o envio de e-mail pelo PHP; nesse caso o erro diz que não foi possível conectar ao servidor SMTP.

#### Compartilhar um livro

**Compartilhar**, na página do livro ou com livros selecionados na biblioteca, manda os livros para outra pessoa:

- No celular ou tablet Android, abre o menu de compartilhar do sistema com um **link**, para mandar por WhatsApp, e-mail ou mensagem. Quem abrir vê a capa, o título e o autor do livro e baixa o EPUB, sem precisar de conta. O menu de compartilhar do Chrome não aceita arquivos EPUB, por isso o livro vai por link.
- No iPhone, no iPad ou no Mac, pelo Safari, vai o **próprio EPUB** para o menu de compartilhar (até 10 livros e 150 MB por vez); acima disso, vai um link.
- No computador, o link aparece para copiar.

Um link funciona por 7 dias e leva até 50 livros. **Configurações → Compartilhamento** lista os seus links e encerra qualquer um na hora, e excluir um livro de vez também encerra os links dele. Para cada link o servidor guarda uma cópia do livro como estava naquele momento, criptografada com uma chave que só o link carrega, então a pasta de dados sozinha não abre nada. Quem tiver o link consegue baixar o livro, então mande só para quem deve receber. O formato está em [docs/sharing.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/sharing.md). **Exportar**, na página do livro, continua baixando o EPUB para o seu próprio aparelho.

#### No tablet e no computador

No computador, ou no tablet deitado, com 840 pixels de largura ou mais, o cabeçalho reúne a navegação: o Foliore e o nome da página à esquerda; a **Biblioteca**, os botões da própria página e a sua conta à direita. O menu da conta abre **Todas as capas** e as **Configurações**, instala o app (quando o navegador oferece) e sai da conta. Uma faixa fina embaixo tem a versão e a **Lixeira** (com o número de livros nela) à esquerda e, no meio da página, a capa do livro que você está lendo com **Continuar lendo** e o quanto já leu; ela também avisa quando não há conexão.

No tablet em pé, a barra de baixo tem a **Biblioteca** numa ponta e a sua conta na outra, e a página do livro mostra a capa à esquerda e os detalhes à direita. No celular, a barra de baixo tem o mesmo. Entre as duas fica a capa do livro que você está lendo, com a barra subindo em volta dela: tocar nela retoma a leitura (**Continuar**), e a linha no pé da capa mostra o quanto você já leu. Na página de um livro, o meio tem as ações dele: **Kindle**, **Ler** (ou **Salvar**, enquanto houver mudanças) e **Compartilhar**; **Exportar** fica junto dos dados do arquivo. A sua conta, com a sua foto ou inicial e o seu nome, abre **Todas as capas**, as **Configurações**, a **Lixeira** (com o número de livros nela), instala o app (quando o navegador oferece) e sai da conta.

#### Atalhos de teclado

No computador, o teclado também anda pela biblioteca, e **?** mostra a lista dos atalhos em qualquer tela. Nenhum atalho age enquanto você digita numa caixa, e o Esc fecha uma janela antes de qualquer outra coisa.

- **Biblioteca:** as setas andam entre as capas como estão na tela (Home e End vão para a primeira e a última), Enter abre o livro, / busca, Ctrl+A (⌘A) seleciona todos os livros mostrados, e Esc sai da seleção e depois fecha a busca.
- **Página de um livro:** ← e → vão para o livro anterior ou o seguinte, na ordem da biblioteca (com a ordenação, os filtros e a busca dela); Esc volta para a biblioteca, com esse livro à vista; Enter abre o leitor; Ctrl+S (⌘S) salva as mudanças. Um livro com mudanças não salvas pergunta antes, como num clique.
- **Leitor:** ← e →, Page Up e Page Down, e Espaço (Shift+Espaço para voltar) passam a página; F esconde as barras ou mostra de novo; / busca no livro; Esc mostra as barras, depois solta o trecho selecionado, depois fecha a conversa e depois volta para a página do livro.
- **Lixeira e capas:** Esc volta, para o livro das capas ou para a biblioteca.

#### Selecionar vários livros

Na biblioteca, passe o mouse sobre uma capa e clique no círculo que aparece nela, ou use Ctrl+clique (⌘+clique) num livro, para começar a selecionar; no celular, mantenha o dedo sobre um livro. Depois, clique ou toque nos livros para marcar ou desmarcar, use Shift+clique para marcar todos entre dois livros, Ctrl+A (⌘A) para todos os mostrados e Esc para sair. Enquanto você seleciona, o cabeçalho conta os livros e tem o **Selecionar os mostrados**; o que fazer com eles fica na barra de baixo no celular e no tablet, e no cabeçalho no computador: editar juntos (autores, tags, série e mais), enviar ao Kindle, compartilhar ou mover para a Lixeira.

#### Lixeira

Excluir livros, na biblioteca ou na página de um livro, leva os livros para a **Lixeira**, com **Desfazer** logo em seguida. Eles ficam lá por 30 dias e depois são excluídos de vez. Na Lixeira, **Restaurar** traz um livro de volta, e **Excluir de vez** e **Esvaziar a Lixeira** apagam na hora. O formato está em [docs/trash.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/trash.md).

#### Histórico de capas

Toda capa que um livro recebe fica guardada: a que veio no EPUB, uma enviada do computador ou encontrada num catálogo ou na web, e toda capa que a IA desenha ou melhora, inclusive as que você não usa. **Todas as capas**, no menu da conta, mostra as capas por série e por livro, com a origem de cada uma, a data, o tamanho e a revisão da IA; **Histórico de capas**, na página do livro, mostra as daquele livro. Dá para buscar por livro, autor ou série, ou mostrar só um tipo. Escolha uma capa para ver maior, **Usar como capa** de novo, **Baixar** ou **Apagar**; a capa que o livro usa não pode ser apagada. Um livro cuja capa mudou antes de o histórico existir pode trazer de volta para ele a capa original do EPUB. A capa do livro e o histórico usam os mesmos arquivos, então nada é guardado duas vezes, e um livro excluído de vez leva as capas junto.

#### Instalar como app

O Foliore é um app web progressivo (PWA): no celular, no tablet ou no computador, o navegador o instala com o ícone dele, e ele abre na própria janela. No Chrome, no Edge e em outros navegadores que oferecem, use **Instalar o app** na biblioteca vazia, no menu da conta ou em **Configurações → App**, ou o botão de instalar do próprio navegador. No iPhone ou iPad, abra no Safari e escolha **Compartilhar → Adicionar à Tela de Início**. Instalar exige HTTPS.

- Sem conexão o Foliore continua abrindo: o navegador guarda a página e os scripts de cada versão, e a biblioteca mostra as últimas listas e capas que viu. Uma barra embaixo avisa que não há conexão.
- Os últimos 20 livros que você abriu ficam guardados naquele navegador e abrem sem conexão onde você parou. O ponto a que você chegar sem conexão espera ali e vai para o servidor quando a conexão voltar; se outro navegador tiver lido mais adiante nesse meio-tempo, vale o mais recente. Sem conexão, os livros não guardados aparecem apagados na biblioteca.
- O que o navegador guarda pertence à conta conectada: sair da conta, ou entrar com outra, apaga tudo. **Configurações → App** mostra quantos livros estão guardados, apaga esses livros e pode parar de guardar livros naquele navegador.
- No Android, a barra de status do app instalado fica preta onde é o próprio navegador que a pinta (Firefox e, por enquanto, Chrome). Onde o navegador desenha o app por baixo da barra de status, o vidro do cabeçalho vai até o topo da tela e os livros passam por trás do relógio; o Chrome só faz isso hoje com `chrome://flags/#web-app-short-edges-cutout-mode` na opção que inclui os apps instalados (standalone). O Firefox guarda a cor de quando o app foi adicionado à tela inicial: se a barra continuar clara depois de uma atualização, feche o app e abra de novo, ou remova da tela inicial e adicione outra vez.
- No servidor nada muda: os livros continuam criptografados lá. As cópias no navegador ficam protegidas como os demais dados dele, pelo aparelho.
- Uma versão nova do Foliore é aplicada na próxima vez que o app abrir com conexão.

### Seus livros ficam criptografados

EPUBs comprados muitas vezes não podem ser compartilhados, e um servidor web é mais fácil de alcançar que um celular. Por isso todo arquivo de livro que o Foliore guarda (o original, o EPUB preparado e as capas) fica criptografado, e só a sua senha ou a sua chave de recuperação conseguem abri-los:

- Cada arquivo é criptografado com uma chave própria (XChaCha20-Poly1305, 64 KB por vez, então arquivos danificados ou trocados são recusados). As chaves dos arquivos são seladas com a chave da biblioteca (X25519).
- A chave da biblioteca é trancada duas vezes: com a sua senha (Argon2id) e com a chave de recuperação. O servidor não guarda nenhuma das duas. Enquanto você está conectado, o cookie da sessão abre uma cópia guardada só para aquela sessão; sair, ou a sessão expirar, tranca de novo.
- Os envios são criptografados parte por parte, conforme chegam. Um livro só é descriptografado na memória ou num arquivo temporário de curta duração enquanto é importado, preparado, baixado ou enviado ao seu navegador para leitura.
- Uma cópia da pasta de dados, um backup ou um link direto para um arquivo mostram só bytes criptografados. Títulos, autores e os outros metadados continuam legíveis no banco, para a biblioteca poder listar e buscar.
- Cada conta tem a própria chave de biblioteca, trancada com a senha e a chave de recuperação dela, então os administradores não abrem os livros das outras contas.
- Um link de compartilhamento é o único jeito de um livro sair disso: é você quem cria, ele funciona por 7 dias, e a cópia dele é criptografada com uma chave que só o link carrega (veja [Compartilhar um livro](#compartilhar-um-livro)). A foto da conta não é um livro e não é criptografada.
- Não protege contra quem sabe a sua senha, nem contra quem controla o servidor enquanto você o usa.

### Ajuda e livros gratuitos

As Configurações terminam com o **Sobre**: a versão, as licenças de tudo o que vem junto, as fontes de metadados e as integrações, os **Termos de uso** e a **Privacidade**. Precisa de ajuda, achou um problema ou tem uma ideia? [Abra uma issue](https://github.com/JohanKRS/foliore-web/issues) neste repositório.

Procurando o que ler? A biblioteca vazia e o fim das Configurações têm links para EPUBs em domínio público: o Project Gutenberg no seu idioma e, em alguns idiomas, Wikisource, Elejandría, Ebooks libres et gratuits ou Liber Liber.

### Segurança

- A senha é guardada com Argon2id (ou bcrypt, se o PHP não tiver). Depois de 5 senhas erradas vindas do mesmo endereço, cada nova tentativa espera 30 segundos, dobrando até 15 minutos.
- As sessões ficam no banco (só um hash do cookie é guardado), duram 30 dias desde a última visita e usam cookies `HttpOnly`, `SameSite=Strict` e `Secure`. As Configurações mostram quantos navegadores estão conectados e desconectam os outros.
- Toda alteração exige um pedido JSON com um cabeçalho próprio e um token da sessão, então outros sites não agem em seu nome.
- As páginas usam uma Content Security Policy rígida: sem scripts embutidos e nada carregado de outros sites. Preact, htm e o conversor de MOBI vêm junto em `assets/vendor`; a política permite compilar WebAssembly (`'wasm-unsafe-eval'`), mas não `eval`.
- O leitor tira os scripts do próprio livro e mostra o livro num quadro isolado com uma política própria (na rolagem, os capítulos em volta do que você lê entram nesse mesmo quadro), então um livro não consegue rodar código nem carregar nada da internet. Links para outros sites só abrem depois que você confirma.
- Um aparelho de leitura tem um token próprio em vez de uma sessão: o servidor guarda só o SHA-256 dele, ele vale até o aparelho ser desconectado e pode ler a biblioteca e manter a leitura em sintonia, mas não muda nenhum livro nem nenhuma configuração.
- A senha do SMTP e as chaves de API da IA são seladas com a chave da biblioteca, como os livros, então só funcionam enquanto você está conectado.
- Só a página do leitor pode usar o microfone, para uma conversa por voz que você começa; todas as outras pedem ao navegador que o recuse.
- O service worker só guarda cópias dos arquivos e respostas do próprio Foliore; não envia nada para nenhum outro lugar.

### Licença

O Foliore é software livre, sob a [Licença Pública Geral GNU, versão 3](LICENSE). Inclui: [Preact](https://preactjs.com/) (MIT), [htm](https://github.com/developit/htm) (Apache 2.0), Cormorant Garamond (SIL Open Font License), Material Icons (Apache 2.0) e [libmobi](https://github.com/bfabiszewski/libmobi) (LGPL 3.0 ou posterior, com o miniz em domínio público; código em `third-party/libmobi`, também no ZIP Docker de cada release).

Não vêm junto, só são baixados quando um administrador os adiciona: os dicionários do leitor, com o conteúdo do [Wikcionário](https://www.wiktionary.org/), de seus colaboradores, sob [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/deed.pt_BR), montados pelo [xxyzz/wiktionary_stardict](https://github.com/xxyzz/wiktionary_stardict) (GPL-3.0 ou posterior) e reempacotados, sem mudanças, no [release dictionaries](https://github.com/JohanKRS/foliore-web/releases/tag/dictionaries) deste repositório.

#### Agradecimentos

O Foliore se apoia em projetos abertos e nas pessoas que os mantêm: as bibliotecas e fontes acima; a [Open Library](https://openlibrary.org), o [Internet Archive](https://archive.org) e a [BnF](https://catalogue.bnf.fr), cujos catálogos completam os dados dos livros; os colaboradores do Wikcionário e o xxyzz, pelos dicionários; e o [KOReader](https://github.com/koreader/koreader), sobre o qual o [Foliore para Kindle](https://github.com/JohanKRS/foliore-kindle) é feito. Obrigado.
