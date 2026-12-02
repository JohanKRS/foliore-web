# Foliore Web

Foliore Web is the self-hosted web version of [Foliore](https://github.com/JohanKRS/foliore), the free and open source EPUB library manager. It runs on almost any PHP host: upload the folder, open the address, follow three steps. The library is kept in SQLite, the books are stored encrypted with your password, and it installs as an app on phones, tablets and computers, where the books you opened can be read without a connection.

Foliore Web is now the main Foliore: the Android app is discontinued, and its code stays open source. See [The Foliore app](#the-foliore-app).

[Leia em português](#português)

> **Status: early.** This version covers installation, accounts for several people, importing EPUB, MOBI and AZW3 files from the browser, the library with search, filters and sorting, editing metadata and covers, looking up metadata in open catalogs, downloading the prepared EPUB, sharing books by the phone's share menu or a link, sending books to a Kindle by e-mail, reading in the browser, installing as an app with offline reading, and the optional AI features with your own OpenAI API key. Signing in with ChatGPT comes in a next version.

## Requirements

- PHP 8.1 or newer, with `pdo_sqlite`, `sodium`, `zip`, `dom`, `mbstring` and `json` (most hosts have them on).
- Recommended: `curl` and `openssl` (online metadata, Send to Kindle and AI), `gd` (cover thumbnails), `fileinfo`, `intl`.
- Apache, LiteSpeed, Nginx, Caddy or IIS. No database server, Composer, Node or command line needed.
- Any upload size limit works: books go up in parts of up to 8 MB (half of `post_max_size` when that is smaller), up to 256 MB per book.
- HTTPS on any address reachable from the internet. Installing the app and reading offline need it too (or `localhost`).

## Install

1. Download `foliore-web-<version>.zip` from [Releases](https://github.com/JohanKRS/foliore-web/releases) and unzip it. It holds only what runs on the server: no Composer, build step or other files to remove.
2. Upload the `foliore-web` folder to your host (rename it if you like), for example to `public_html/books`.
3. Open its address, such as `https://example.com/books/`. The installer checks the server, prepares the data folder and asks for a password.

The installer refuses to finish if the browser can open a test file inside the data folder. On Apache the included `.htaccess` blocks it. On other servers, either choose a data folder outside the public folder (for example `../foliore-data`) or block it:

```nginx
# Nginx: inside the server block that serves Foliore Web
location ^~ /books/data/   { deny all; }
location ^~ /books/app/    { deny all; }
location = /books/config.php { deny all; }
```

```caddyfile
# Caddy
@foliorePrivate path /books/data/* /books/app/* /books/config.php
respond @foliorePrivate 403
```

## Hosting notes

- **AI requests run in the background.** An AI request can take a few minutes: the model checks the book on the web, and a cover takes long to draw. Many hosts stop every PHP process of the web server after a fixed time, whatever `max_execution_time` says. LiteSpeed's `LSAPI_MAX_PROCESS_TIME`, 120 seconds on Hostinger, is the usual one, and it can't be changed in the control panel. So Foliore answers the page at once and runs the request in a command line PHP process of its own, which the web server doesn't stop, and the page follows it until it ends. This needs `proc_open` and the command line PHP, ideally the same version as the site (Hostinger has both). Without them, the request goes on after the answer in the web server's own process (PHP-FPM and LiteSpeed), where such a limit can still cut a long one short; the page then says the server stopped it. If the separate process fails, the reason is in the PHP error log, and Foliore tries it again an hour later. `'separate_process' => false` in `config.php` turns it off.
- **PHP limits**: the included `.user.ini` (and `.htaccess`, for PHP inside Apache) asks for `max_execution_time = 300` and `memory_limit = 256M`. Nothing else needs to change: books go up in parts, and updates go in short steps.
- **CDN or proxy** in front of the site (Cloudflare, the host's own CDN): many cut a request that stays without an answer for 100 to 120 seconds (on Cloudflare, error 524). AI requests don't stay open, so this doesn't affect them. If requests still fail after about the same time, turn the CDN off for the site's address.
- **LiteSpeed**: the included `.htaccess` turns on `noabort` for the AI requests only, so one that runs in the web server isn't stopped as soon as the page has its answer.

## Update

**From Settings › Updates.** An administrator sees the versions on GitHub with what changes in each, and updates in place with one button. Foliore Web downloads the release ZIP, checks it against the SHA-256 GitHub publishes, keeps a copy of its code, `config.php` and every account's database, replaces its files, brings every database up to date and checks that each one opens. Anyone else using Foliore meanwhile sees "Updating" for a few seconds. If something fails once the files have changed, the update undoes itself.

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

Each release also has `foliore-web-docker-<version>.zip`: the same files plus the Docker setup, this README, the changelog and libmobi's sources. It builds an image on the official `php:8.3-apache` image with every extension Foliore Web uses. From its unzipped folder:

```sh
cd foliore-web
docker compose up -d        # then open http://localhost:8080
```

- The code stays read-only in the image. `config.php` and the library live in the `foliore-web` volume, mounted at `/var/lib/foliore`; the installer offers `/var/lib/foliore/data` as the data folder.
- To update, put the new release's files in the folder and run `docker compose up -d --build`. The volume is kept. Settings › Updates shows the new versions and these steps.
- Forgot the password: `docker compose exec foliore-web rm /var/lib/foliore/config.php`, then follow [Forgot the password](#forgot-the-password).
- Put it behind a reverse proxy that serves HTTPS before reaching it from the internet. Set `FOLIORE_TRUSTED_PROXIES` to the proxy's addresses (for example `172.16.0.0/12` on a Docker network) so wrong passwords are slowed down per visitor; it is commented out in `compose.yaml`.
- Outside Docker, the `FOLIORE_CONFIG_DIR` environment variable does the same: it moves `config.php`, and the default data folder, out of the code's folder.

## Accounts

The installer makes the first account, an administrator. In **Settings → Accounts**, an administrator can add accounts for other people, each with its own library, Kindle and AI settings. A new account starts with a temporary password; at the first sign-in the person chooses their own, which locks their books and gives them their own recovery key, so not even administrators can open someone else's books. Administrators can also rename accounts, make them administrators or users, reset a forgotten password and delete an account with its library. In **Settings → Profile**, each person can choose a photo for their account, shown in the menu and in the bar at the bottom in place of their initial. Signing in takes the user name and the password; after updating from 0.1.0, the user name is **admin**. The details are in [docs/accounts.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/accounts.md).

Updating from 0.1.0 turns its password into the administrator **admin**, with the same password, library and signed-in browsers.

## Forgot the password

If there are other accounts, ask an administrator to reset it in **Settings → Accounts**. At the next sign-in you choose a new password and type your **recovery key** to keep your books, or start over with an empty library on this server.

For the first account, when no other administrator can help: delete `config.php` on the server and open the address again. Choose the same data folder and type the **recovery key** shown when you installed: the library is kept, its books open with the new password, and every browser is signed out. Without the recovery key the books cannot be opened again, so keep it somewhere safe. Settings can make a new one (the old one then stops working).

## MOBI and AZW3

Kindle books in MOBI or AZW3 are imported too, as in the app. They are converted to EPUB in your browser, before anything is sent, by [libmobi](https://github.com/bfabiszewski/libmobi): the same library and the same steps as the app, compiled to WebAssembly. The server checks the EPUB again and keeps the Kindle file, encrypted, in the book's **Original files**. Books with DRM cannot be converted, and neither can print replica (AZW4) books.

## Read in the browser

**Read** on a book's page opens the reader, the same one as the app: pages or scrolling (the whole book as one scroll, with the chapters joined as you reach them), paper, light and dark themes (the dark one a little darker if you choose **Darker** under **Settings → Appearance**), the book's own formatting or yours (font, size, spacing, margins), the table of contents, search, bookmarks, notes in a box, and fixed-layout books scaled to the window. The keyboard, the mouse wheel and taps on the page edges turn pages. Positions and bookmarks are kept in the library, so any browser opens the book where you left it. The library shows how far you read each book under its cover and can sort by **Recently read**.

## Online metadata

**Search metadata** in the book editor looks the book up in three open catalogs: Open Library, Internet Archive and the Bibliothèque nationale de France (BnF). It uses the title, authors, ISBN and language in the editor, with the same search and ranking as the app.

- Choose a result, tick the fields you want and **Apply selected fields**: they go into the form, and nothing is kept until you save. The cover is only taken when ticked, and then replaces the book's cover right away, as in the app.
- The server does the searching, so the browser only talks to Foliore Web. The catalogs see the server's address and the title, authors and ISBN being looked up. No account or key is needed.
- Answers are kept for 15 minutes, and Open Library requests are spaced at least a second apart, to stay within its limits.

## AI (optional)

Foliore Web works fully without AI. With your own OpenAI API key, added in **Settings → Artificial intelligence**, it does what the app does with one:

- **Search metadata** opens on an **AI** tab: a preview of the book's details, filled in and checked on the web from what is in the editor, and from your notes (this can take a minute or two). The About comes in simple HTML (paragraphs, italics, rarely bold), which reading apps show too. **Apply preview** puts them into the form, and nothing is kept until you save. The open catalogs stay on their own tab.
- **Generate covers** on the book page draws one to four new covers, finds covers already published for the book, or **improves** the cover it has. New covers start from what the AI researches about the book on the web, and from the style tags you mix (classic, retro, typographic and more) and your notes; each version starts from its own kind of idea, so they differ, and the book's current cover is never used. For a book of a series, you can tick up to four covers the library has for its other books: the new covers keep their typography, layout, palette and numbering, as one more volume. **Improve** redraws the current cover at a high quality without changing it, or with only the changes you write (a publisher's logo or a price sticker to remove, for example), at the cover's own resolution or 1.5 or 2 times larger (GPT Image 2 and later, up to 3840 pixels on the longer side; a small cover comes out at least at the standard 1024 × 1536). Found covers are downloaded and checked by the server (only from public `https` addresses), and belong to their rights holders: use them only in your personal library. **Use cover** replaces the book's cover right away.
- **AI covers** in "Edit in batch" draws a series in one to four sets, each with its own theme. The text model plans each set before drawing (the exact lettering, grid, palette, technique, and each cover's words and motif), and every cover of a set is drawn from its first one. Keep the set you like best.
- The book's details, the metadata prompt with your notes, and your cover tags and notes go to OpenAI with your key, and the usage is billed to your OpenAI account. The key is sealed with the library key on the server, never comes back to the browser, and travels to your other installations only encrypted with the settings passphrase.

## Send to Kindle

**Kindle** on a book's page, or on books selected in the library, e-mails the prepared EPUB to your Kindle, as the app does. Set it up in **Settings → Kindle**:

- Your `@kindle.com` address (on Amazon, under *Manage your content and devices → Preferences → Personal Document Settings*).
- An SMTP sender: its e-mail address, the server, the port, the user name and the password. With Gmail that is `smtp.gmail.com`, port 587 and an [app password](https://myaccount.google.com/apppasswords). Add the same e-mail address to Amazon's approved senders.

Port 465 uses TLS from the start; any other port must offer STARTTLS. The server's certificate is always checked, and the password is never sent over an unencrypted connection. The SMTP password is sealed with the library key, like the books. Several books go in as few e-mails as fit under 24 MB, and the first e-mail that fails stops the rest. A send that broke midway is marked as not confirmed and is never repeated on its own: check your sent mail first. Some hosts block outgoing e-mail from PHP; the error then says the SMTP server could not be reached.

## Share a book

**Share** on a book's page, or on books selected in the library, sends them to someone else:

- On an Android phone or tablet, the system's share menu opens with a **link**, to send by WhatsApp, e-mail or a message. Whoever opens it sees the book's cover, title and author and downloads the EPUB, without an account. Chrome's share menu does not take EPUB files, so the link is how a book gets there.
- On an iPhone, iPad or Mac, in Safari, the **EPUB itself** goes to the share menu (up to 10 books and 150 MB at a time); more than that goes as a link.
- On a computer, the link is shown to copy.

A link works for 7 days and holds up to 50 books. **Settings → Sharing** lists your links and ends any of them at once, and deleting a book for good ends its links too. For a link the server keeps a copy of the book as it was then, encrypted with a key that only the link carries, so the data folder alone opens nothing; anyone who has the link can download the book, so send it only to people it is meant for. The format is in [docs/sharing.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/sharing.md). **Export**, on the book's page, still downloads the EPUB to your own device.

## On a tablet or a computer

On a computer, or a tablet turned sideways, 840 pixels wide or more, the header holds the navigation: Foliore and the page's name on the left; **Library**, the page's own buttons and your account on the right. The account's menu opens **Settings**, installs the app (when the browser offers it) and signs out. A thin strip at the bottom shows the version and the **Trash**, with the number of books in it, and says when there is no connection.

A tablet held upright keeps the app's tablet layout: the bar at the bottom holds **Library** at one end and your account at the other, and the book's page shows the cover on the left and its details on the right. On a phone, the bar at the bottom holds the same. Between the two stands the cover of the book you are reading, with the bar rising around it: tapping it goes on with the book (**Continue**), and the line along its foot shows how far you are. On a book's page the middle holds the book's actions: **Kindle**, **Read** (or **Save**, while there are changes) and **Share**; **Export** is with the file's details. Your account, with your photo or initial and your name, opens **Settings**, the **Trash** (with the number of books in it), installs the app (when the browser offers it) and signs out.

## Select several books

In the library, point at a cover and click the round marker that appears on it, or Ctrl-click (⌘-click) a book, to start selecting; on a phone, hold a finger on a book. Then click or tap books to add or remove them, Shift-click to select every book between two, press Ctrl+A (⌘A) for all the books shown, and Esc to stop. **Select books** in the library's options does the same. While you select, the header counts the books and has **Select all shown**; what to do with them is in the bar at the bottom on a phone or tablet, and in the header on a computer: edit them together (authors, tags, series and more), send them to the Kindle, share them or move them to the Trash.

## Trash

Deleting books, from the library or from a book's page, moves them to the **Trash**, with **Undo** right after. They stay there for 30 days and are then deleted for good. In the Trash, **Restore** brings a book back, and **Delete permanently** and **Empty Trash** delete at once. The format is in [docs/trash.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/trash.md).

## Install as an app

Foliore Web is a progressive web app: on a phone, a tablet or a computer the browser installs it with its icon, and it opens in its own window. In Chrome, Edge and other browsers that offer it, use **Install the app** in the empty library, in the account's menu or in **Settings → App**, or the browser's own install button. On an iPhone or iPad, open it in Safari and choose **Share → Add to Home Screen**. Installing needs HTTPS.

- Without a connection Foliore still opens: the browser keeps the page and its scripts for each version, and the library shows the last lists and covers it saw. A bar at the bottom says there is no connection.
- The last 20 books you opened are kept in that browser and open offline where you left them. The place you reach offline waits there and goes to the server when the connection is back; a newer place read in another browser meanwhile is kept. While offline, the books not kept are faded in the library.
- What the browser keeps belongs to the account signed in: signing out, or another account signing in, deletes it. **Settings → App** shows how many books are kept, deletes them, and can stop keeping books in that browser.
- On Android the installed app's status bar is black where the browser paints it itself (Firefox, and Chrome for now). Where the browser draws the app under the status bar, the header's glass reaches the top of the screen and the books pass behind the clock; Chrome does this today only with `chrome://flags/#web-app-short-edges-cutout-mode` set to the option that includes standalone apps. Firefox keeps the colour from when the app was added to the home screen: if the bar stays light after an update, close the app and open it again, or remove it from the home screen and add it once more.
- On the server nothing changes: the books stay encrypted there. The copies in the browser are protected like the rest of its data, by the device.
- An update of Foliore Web is picked up the next time the app opens with a connection.

## The Foliore app

The Foliore Android app is discontinued: Foliore Web, installed as an app, takes its place. Its code stays open source at [JohanKRS/foliore](https://github.com/JohanKRS/foliore).

Since 0.8.0 Foliore Web no longer syncs with the app or with other installations through Google Drive, and settings no longer travel between them: everything lives on your server. Books synced before stay in the library. The Drive folder is left as it was; Foliore Web no longer reads or writes it.

## Your books are encrypted

Purchased EPUBs often may not be shared, and a web server is easier to reach than a phone. So every book file Foliore Web keeps (the original, the prepared EPUB and the covers) is stored encrypted, and only your password or your recovery key can open them:

- Each file is encrypted with its own key (XChaCha20-Poly1305, 64 KB at a time, so damaged or swapped files are refused). File keys are sealed to the library's key (X25519).
- The library key is locked twice: with your password (Argon2id) and with the recovery key. The server stores neither. While you are signed in, your session cookie opens a copy kept for that session only; signing out, or the session expiring, locks it again.
- Uploads are encrypted part by part as they arrive. A book is only decrypted in memory or in a short-lived temporary file while it is imported, prepared, downloaded or sent to your browser to read.
- A copied data folder, a backup or a direct link to a file shows only encrypted bytes. Titles, authors and the other metadata stay readable in the database, so the library can list and search them.
- Each account has its own library key, locked with its own password and recovery key, so administrators cannot open other accounts' books.
- A share link is the one way a book leaves this: you make it, it works for 7 days, and its copy is encrypted with a key only the link carries (see *Share a book*). An account's photo is not a book and is not encrypted.
- It does not protect against someone who knows your password, or who controls the server while you use it.

## Help and free books

Settings ends with **About**: the version, the licenses of everything bundled, the metadata sources and integrations, the **Terms of use** and the **Privacy** notice. For help, or to report a problem, [open an issue](https://github.com/JohanKRS/foliore-web/issues) in this repository.

As in the app, an empty library and the end of Settings link to public domain EPUBs: Project Gutenberg in your language, plus Wikisource, Elejandría, Ebooks libres et gratuits or Liber Liber for some languages.

## Security

- The password is hashed with Argon2id (bcrypt where PHP lacks it). After 5 wrong passwords from one address, each new try waits 30 seconds, doubling up to 15 minutes.
- Sessions live in the database (only a hash of the cookie is stored), last 30 days from the last visit, and use `HttpOnly`, `SameSite=Strict` and `Secure` cookies. Settings shows how many browsers are signed in and can sign the others out.
- Every change needs a JSON request with a custom header and a per-session token, so other sites cannot act on your behalf.
- Pages send a strict Content Security Policy: no inline scripts, nothing loaded from other sites. Preact, htm and the MOBI converter are bundled in `assets/vendor`; the policy allows compiling WebAssembly (`'wasm-unsafe-eval'`), not `eval`.
- The reader takes the book's own scripts out and shows the book in a sandboxed frame with its own policy (when scrolling, the chapters around the one you read join that same frame), so a book cannot run code or load anything from the internet. Its links to other sites open only after you confirm.
- The SMTP password and the OpenAI API key are sealed with the library's key, like the books, so they work only while you are signed in.
- The service worker only keeps copies of Foliore's own files and answers; it sends nothing anywhere else.

## Development

```sh
php -S 127.0.0.1:8000 tools/dev-router.php   # then open http://127.0.0.1:8000
php tests/run.php                            # PHP tests, including a real HTTP server
node tools/check-assets.mjs                  # scripts parse, translations match en.json
tools/build-release.sh                       # dist/foliore-web-<version>.zip and foliore-web-docker-<version>.zip
tools/docker-smoke.sh                        # builds the Docker image and tries it
```

There is no build step: the browser loads the ES modules in `assets/js` directly. Interface text lives in `assets/i18n/<language>.json`, one file per language.

The one compiled file is `assets/vendor/libmobi/mobi.wasm`, the MOBI and AZW3 converter. It is built from the unchanged libmobi sources in `third-party/libmobi` by `third-party/libmobi/foliore/build.sh` (clang and wasi-libc on Ubuntu 24.04), and CI checks that the committed file matches them.

A release is published by merging into `main` a new version in `app/src/Version.php` (without a suffix such as `-dev`) with its section in `CHANGELOG.md`. The release workflow then runs the tests, tags that commit `v<version>` and publishes both ZIPs.

## License

[GNU General Public License version 3](LICENSE). Bundled: [Preact](https://preactjs.com/) (MIT), [htm](https://github.com/developit/htm) (Apache 2.0), Cormorant Garamond (SIL Open Font License), Material Icons (Apache 2.0) and [libmobi](https://github.com/bfabiszewski/libmobi) (LGPL 3.0 or later, with miniz in the public domain; sources in `third-party/libmobi`, also in the Docker ZIP of each release).

---

## Português

O Foliore Web é a versão web, para hospedar você mesmo, do [Foliore](https://github.com/JohanKRS/foliore), o gerenciador de bibliotecas EPUB gratuito e de código aberto. Funciona em quase qualquer hospedagem com PHP: envie a pasta, abra o endereço e siga três etapas. A biblioteca fica num banco SQLite, os livros ficam criptografados com a sua senha e ele se instala como app no celular, no tablet e no computador, onde os livros que você abriu podem ser lidos sem conexão.

O Foliore Web agora é o Foliore principal: o app para Android foi descontinuado, e o código dele continua aberto. Veja [O app Foliore](#o-app-foliore).

> **Estado: inicial.** Esta versão traz a instalação, contas para várias pessoas, a importação de EPUB, MOBI e AZW3 pelo navegador, a biblioteca com busca, filtros e ordenação, a edição de metadados e capas, a busca de metadados em catálogos abertos, o download do EPUB preparado, o compartilhamento de livros pelo menu do celular ou por link, o envio de livros para o Kindle por e-mail, a leitura no navegador, a instalação como app com leitura sem conexão, e as funções opcionais de IA com a sua própria chave de API da OpenAI. O login com o ChatGPT chega numa próxima versão.

### Requisitos

- PHP 8.1 ou mais novo, com `pdo_sqlite`, `sodium`, `zip`, `dom`, `mbstring` e `json` (a maioria das hospedagens já tem).
- Recomendado: `curl` e `openssl` (metadados online, envio para o Kindle e IA), `gd` (miniaturas das capas), `fileinfo`, `intl`.
- Apache, LiteSpeed, Nginx, Caddy ou IIS. Sem servidor de banco de dados, Composer, Node ou linha de comando.
- Qualquer limite de envio funciona: os livros sobem em partes de até 8 MB (metade do `post_max_size`, se for menor), até 256 MB por livro.
- HTTPS em qualquer endereço acessível pela internet. Instalar o app e ler sem conexão também exigem HTTPS (ou `localhost`).

### Instalação

1. Baixe o `foliore-web-<versão>.zip` em [Releases](https://github.com/JohanKRS/foliore-web/releases) e descompacte. Ele tem só o que roda no servidor: sem Composer, etapa de build ou arquivos para apagar.
2. Envie a pasta `foliore-web` para a hospedagem (pode renomear), por exemplo para `public_html/livros`.
3. Abra o endereço, como `https://exemplo.com/livros/`. O instalador verifica o servidor, prepara a pasta de dados e pede uma senha.

O instalador não termina se o navegador conseguir abrir um arquivo de teste dentro da pasta de dados. No Apache, o `.htaccess` incluído já bloqueia. Em outros servidores, escolha uma pasta de dados fora da pasta pública (por exemplo `../foliore-data`) ou bloqueie a pasta como nos exemplos de Nginx e Caddy acima.

### Observações de hospedagem

- **Os pedidos de IA rodam em segundo plano.** Um pedido de IA pode levar alguns minutos: o modelo confere o livro na web, e uma capa demora a ser desenhada. Muitas hospedagens encerram todo processo PHP do servidor web depois de um tempo fixo, seja qual for o `max_execution_time`. O mais comum é o `LSAPI_MAX_PROCESS_TIME` do LiteSpeed, de 120 segundos na Hostinger, que não muda pelo painel. Por isso o Foliore responde à página na hora e roda o pedido num processo PHP de linha de comando separado, que o servidor web não encerra, e a página acompanha até ele terminar. Isso precisa do `proc_open` e do PHP de linha de comando, de preferência na mesma versão do site (a Hostinger tem os dois). Sem eles, o pedido continua depois da resposta no próprio processo do servidor web (PHP-FPM e LiteSpeed), onde esse limite ainda pode cortar um pedido longo; a página então avisa que o servidor o interrompeu. Se o processo separado falhar, o motivo fica no log de erros do PHP, e o Foliore tenta de novo uma hora depois. `'separate_process' => false` no `config.php` desliga o processo separado.
- **Limites do PHP**: o `.user.ini` incluído (e o `.htaccess`, para o PHP dentro do Apache) pede `max_execution_time = 300` e `memory_limit = 256M`. Não precisa mudar mais nada: os livros sobem em partes, e as atualizações vão em passos curtos.
- **CDN ou proxy** na frente do site (Cloudflare, o CDN da própria hospedagem): muitos cortam um pedido que fica sem resposta por 100 a 120 segundos (na Cloudflare, erro 524). Os pedidos de IA não ficam abertos, então isso não os afeta. Se os pedidos ainda falharem sempre depois de mais ou menos o mesmo tempo, desligue o CDN para o endereço do site.
- **LiteSpeed**: o `.htaccess` incluído liga o `noabort` só para os pedidos de IA, para que um que rode no servidor web não seja encerrado assim que a página recebe a resposta.

### Atualização

**Em Configurações › Atualizações.** Um administrador vê as versões do GitHub com o que muda em cada uma e atualiza no lugar com um botão. O Foliore Web baixa o ZIP do release, confere com o SHA-256 que o GitHub publica, guarda uma cópia do código, do `config.php` e do banco de cada conta, troca os arquivos, atualiza todos os bancos e confere que cada um abre. Quem estiver usando o Foliore nessa hora vê "Atualizando" por alguns segundos. Se algo falhar depois que os arquivos mudaram, a atualização se desfaz sozinha.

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

Cada release também traz o `foliore-web-docker-<versão>.zip`: os mesmos arquivos mais a configuração do Docker, este README, o changelog e o código do libmobi. Ele monta uma imagem sobre a imagem oficial `php:8.3-apache`, com todas as extensões que o Foliore Web usa. Na pasta descompactada:

```sh
cd foliore-web
docker compose up -d        # depois abra http://localhost:8080
```

- O código fica somente leitura na imagem. O `config.php` e a biblioteca ficam no volume `foliore-web`, montado em `/var/lib/foliore`; o instalador sugere `/var/lib/foliore/data` como pasta de dados.
- Para atualizar, coloque os arquivos do release novo na pasta e rode `docker compose up -d --build`. O volume é mantido. Configurações › Atualizações mostra as versões novas e estes passos.
- Esqueceu a senha: `docker compose exec foliore-web rm /var/lib/foliore/config.php` e siga [Esqueci a senha](#esqueci-a-senha).
- Antes de abrir para a internet, coloque um proxy reverso com HTTPS na frente. Defina `FOLIORE_TRUSTED_PROXIES` com os endereços do proxy (por exemplo `172.16.0.0/12` numa rede Docker) para que senhas erradas sejam freadas por visitante; a linha está comentada no `compose.yaml`.
- Fora do Docker, a variável de ambiente `FOLIORE_CONFIG_DIR` faz o mesmo: tira o `config.php`, e a pasta de dados padrão, da pasta do código.

### Contas

O instalador cria a primeira conta, de administrador. Em **Configurações → Contas**, um administrador pode criar contas para outras pessoas, cada uma com a própria biblioteca, Kindle e IA. Uma conta nova começa com uma senha provisória; no primeiro acesso a pessoa escolhe a própria senha, que tranca os livros dela e gera a chave de recuperação dela, então nem os administradores conseguem abrir os livros dos outros. Os administradores também podem renomear contas, tornar administrador ou usuário, redefinir uma senha esquecida e excluir uma conta com a biblioteca dela. Em **Configurações → Perfil**, cada pessoa pode escolher uma foto para a conta, que aparece no menu e na barra de baixo no lugar da inicial. Para entrar, digite o usuário e a senha; depois de atualizar da 0.1.0, o usuário é **admin**. Os detalhes estão em [docs/accounts.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/accounts.md).

Ao atualizar da 0.1.0, a senha dela vira o administrador **admin**, com a mesma senha, a mesma biblioteca e os mesmos navegadores conectados.

### Esqueci a senha

Se houver outras contas, peça a um administrador para redefinir em **Configurações → Contas**. No próximo acesso você escolhe uma senha nova e digita a sua **chave de recuperação** para manter os livros, ou recomeça com a biblioteca vazia neste servidor.

Para a primeira conta, quando nenhum outro administrador puder ajudar: apague o `config.php` no servidor e abra o endereço de novo. Escolha a mesma pasta de dados e digite a **chave de recuperação** mostrada na instalação: a biblioteca é mantida, os livros abrem com a senha nova e todos os navegadores saem da conta. Sem a chave de recuperação, os livros não podem mais ser abertos, então guarde-a em um lugar seguro. Nas Configurações dá para criar uma nova (a anterior deixa de funcionar).

### MOBI e AZW3

Livros do Kindle em MOBI ou AZW3 também são importados, como no app. Eles são convertidos para EPUB no seu navegador, antes de qualquer envio, pela [libmobi](https://github.com/bfabiszewski/libmobi): a mesma biblioteca e os mesmos passos do app, compilados para WebAssembly. O servidor confere o EPUB de novo e guarda o arquivo do Kindle, criptografado, em **Arquivos originais** do livro. Livros com DRM não podem ser convertidos, nem livros de réplica impressa (AZW4).

### Ler no navegador

**Ler** na página do livro abre o leitor, o mesmo do app: páginas ou rolagem, temas papel, claro e escuro, a formatação do livro ou a sua (fonte, tamanho, espaçamento, margens), sumário, busca, marcadores, notas numa caixa e livros de layout fixo ajustados à janela. O teclado, a roda do mouse e toques nas bordas da página viram as páginas. Posições e marcadores ficam na biblioteca, então qualquer navegador abre o livro onde você parou. A biblioteca mostra sob cada capa quanto você já leu e pode ordenar por **Lidos recentemente**.

### Metadados online

**Buscar metadados**, no editor do livro, procura o livro em três catálogos abertos: Open Library, Internet Archive e Biblioteca Nacional da França (BnF). Usa o título, os autores, o ISBN e o idioma que estão no editor, com a mesma busca e ordenação do app.

- Escolha um resultado, marque os campos que quiser e use **Aplicar selecionados**: eles vão para o formulário, e nada fica gravado até você salvar. A capa só é usada se for marcada, e aí substitui a capa do livro na hora, como no app.
- Quem faz a busca é o servidor, então o navegador só fala com o Foliore Web. Os catálogos veem o endereço do servidor e o título, os autores e o ISBN buscados. Não precisa de conta nem de chave.
- As respostas ficam guardadas por 15 minutos, e os pedidos ao Open Library ficam a pelo menos um segundo de distância, para respeitar os limites dele.

### IA (opcional)

O Foliore Web funciona por completo sem IA. Com a sua própria chave de API da OpenAI, adicionada em **Configurações → Inteligência artificial**, ele faz o que o app faz com uma:

- **Buscar metadados** abre na aba **IA**: uma prévia dos dados do livro, preenchidos e conferidos na web a partir do que está no editor e das suas observações (pode levar um ou dois minutos). O Sobre vem em HTML simples (parágrafos, itálico e, raramente, negrito), que os apps de leitura também mostram. **Aplicar prévia** coloca os dados no formulário, e nada fica gravado até você salvar. Os catálogos abertos continuam na aba deles.
- **Gerar capas**, na página do livro, desenha de uma a quatro capas novas, encontra capas já publicadas do livro ou **melhora** a capa que ele tem. As capas novas partem do que a IA pesquisa sobre o livro na web, das tags de estilo que você mistura (clássico, retrô, tipográfico e outras) e das suas observações; cada versão parte de um tipo de ideia, para que fiquem diferentes, e a capa atual do livro nunca é usada. Num livro de série, você pode marcar até quatro capas que a biblioteca tem dos outros livros dela: as novas seguem as letras, a composição, as cores e a numeração delas, como mais um volume. **Melhorar** refaz a capa atual em alta qualidade sem mudá-la, ou só com as mudanças que você escrever (tirar o logo da editora ou uma etiqueta de preço, por exemplo), na resolução da própria capa ou 1,5 ou 2 vezes maior (GPT Image 2 em diante, até 3840 pixels no lado maior; uma capa pequena sai no mínimo no padrão de 1024 × 1536). As capas encontradas são baixadas e conferidas pelo servidor (só de endereços `https` públicos) e pertencem aos seus titulares: use-as só na sua biblioteca pessoal. **Usar capa** troca a capa do livro na hora.
- **Capas com IA**, em "Editar em lote", desenha uma série em um a quatro conjuntos, cada um com um tema. O modelo de texto planeja cada conjunto antes de desenhar (as letras exatas, a grade, as cores, a técnica e as palavras e o motivo de cada capa), e todas as capas de um conjunto partem da primeira. Fique com o conjunto de que mais gostar.
- Os dados do livro, o prompt dos metadados com as suas observações e as tags e observações das capas vão para a OpenAI com a sua chave, e o uso é cobrado na sua conta da OpenAI. A chave fica selada com a chave da biblioteca no servidor, nunca volta para o navegador e só vai para as suas outras instalações criptografada com a frase-senha dos ajustes.

### Enviar para o Kindle

**Kindle**, na página do livro ou com livros selecionados na biblioteca, manda o EPUB preparado por e-mail para o seu Kindle, como o app. Configure em **Configurações → Kindle**:

- O seu endereço `@kindle.com` (na Amazon, em *Gerenciar seu conteúdo e dispositivos → Preferências → Configurações de documentos pessoais*).
- Um remetente SMTP: o e-mail, o servidor, a porta, o usuário e a senha. No Gmail, use `smtp.gmail.com`, porta 587 e uma [senha de app](https://myaccount.google.com/apppasswords). Adicione esse mesmo e-mail aos remetentes aprovados na Amazon.

A porta 465 usa TLS desde o início; qualquer outra porta precisa oferecer STARTTLS. O certificado do servidor é sempre conferido, e a senha nunca vai por uma conexão sem criptografia. A senha do SMTP fica selada com a chave da biblioteca, como os livros. Vários livros vão no menor número de e-mails que caibam em 24 MB, e o primeiro e-mail que falhar interrompe o resto. Um envio que caiu no meio fica marcado como sem confirmação e nunca é repetido sozinho: confira os enviados antes. Algumas hospedagens bloqueiam o envio de e-mail pelo PHP; nesse caso o erro diz que não foi possível conectar ao servidor SMTP.

### Compartilhar um livro

**Compartilhar**, na página do livro ou com livros selecionados na biblioteca, manda os livros para outra pessoa:

- No celular ou tablet Android, abre o menu de compartilhar do sistema com um **link**, para mandar por WhatsApp, e-mail ou mensagem. Quem abrir vê a capa, o título e o autor do livro e baixa o EPUB, sem precisar de conta. O menu de compartilhar do Chrome não aceita arquivos EPUB, por isso o livro vai por link.
- No iPhone, no iPad ou no Mac, pelo Safari, vai o **próprio EPUB** para o menu de compartilhar (até 10 livros e 150 MB por vez); acima disso, vai um link.
- No computador, o link aparece para copiar.

Um link funciona por 7 dias e leva até 50 livros. **Configurações → Compartilhamento** lista os seus links e encerra qualquer um na hora, e excluir um livro de vez também encerra os links dele. Para cada link o servidor guarda uma cópia do livro como estava naquele momento, criptografada com uma chave que só o link carrega, então a pasta de dados sozinha não abre nada; quem tiver o link consegue baixar o livro, então mande só para quem deve receber. O formato está em [docs/sharing.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/sharing.md). **Exportar**, na página do livro, continua baixando o EPUB para o seu próprio aparelho.

### No tablet e no computador

No computador, ou no tablet deitado, com 840 pixels de largura ou mais, o cabeçalho reúne a navegação: o Foliore e o nome da página à esquerda; a **Biblioteca**, os botões da própria página e a sua conta à direita. O menu da conta abre as **Configurações**, instala o app (quando o navegador oferece) e sai da conta. Uma faixa fina embaixo mostra a versão e a **Lixeira**, com o número de livros nela, e avisa quando não há conexão.

O tablet em pé mantém o layout de tablet do app: a barra de baixo tem a **Biblioteca** numa ponta e a sua conta na outra, e a página do livro mostra a capa à esquerda e os detalhes à direita. No celular, a barra de baixo tem o mesmo. Entre as duas fica a capa do livro que você está lendo, com a barra subindo em volta dela: tocar nela retoma a leitura (**Continuar**), e a linha no pé da capa mostra o quanto você já leu. Na página de um livro, o meio tem as ações dele: **Kindle**, **Ler** (ou **Salvar**, enquanto houver mudanças) e **Compartilhar**; **Exportar** fica junto dos dados do arquivo. A sua conta, com a sua foto ou inicial e o seu nome, abre as **Configurações**, a **Lixeira** (com o número de livros nela), instala o app (quando o navegador oferece) e sai da conta.

### Selecionar vários livros

Na biblioteca, passe o mouse sobre uma capa e clique no círculo que aparece nela, ou use Ctrl+clique (⌘+clique) num livro, para começar a selecionar; no celular, mantenha o dedo sobre um livro. Depois, clique ou toque nos livros para marcar ou desmarcar, use Shift+clique para marcar todos entre dois livros, Ctrl+A (⌘A) para todos os mostrados e Esc para sair. **Selecionar livros**, nas opções da biblioteca, faz o mesmo. Enquanto você seleciona, o cabeçalho conta os livros e tem o **Selecionar os mostrados**; o que fazer com eles fica na barra de baixo no celular e no tablet, e no cabeçalho no computador: editar juntos (autores, tags, série e mais), enviar ao Kindle, compartilhar ou mover para a Lixeira.

### Lixeira

Excluir livros, na biblioteca ou na página de um livro, leva os livros para a **Lixeira**, com **Desfazer** logo em seguida. Eles ficam lá por 30 dias e depois são excluídos de vez. Na Lixeira, **Restaurar** traz um livro de volta, e **Excluir de vez** e **Esvaziar a Lixeira** apagam na hora. O formato está em [docs/trash.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/trash.md).

### Instalar como app

O Foliore Web é um app web progressivo (PWA): no celular, no tablet ou no computador, o navegador o instala com o ícone dele, e ele abre na própria janela. No Chrome, no Edge e em outros navegadores que oferecem, use **Instalar o app** na biblioteca vazia, no menu da conta ou em **Configurações → App**, ou o botão de instalar do próprio navegador. No iPhone ou iPad, abra no Safari e escolha **Compartilhar → Adicionar à Tela de Início**. Instalar exige HTTPS.

- Sem conexão o Foliore continua abrindo: o navegador guarda a página e os scripts de cada versão, e a biblioteca mostra as últimas listas e capas que viu. Uma barra embaixo avisa que não há conexão.
- Os últimos 20 livros que você abriu ficam guardados naquele navegador e abrem sem conexão onde você parou. O ponto a que você chegar sem conexão espera ali e vai para o servidor quando a conexão voltar; se outro navegador tiver lido mais adiante nesse meio-tempo, vale o mais recente. Sem conexão, os livros não guardados aparecem apagados na biblioteca.
- O que o navegador guarda pertence à conta conectada: sair da conta, ou entrar com outra, apaga tudo. **Configurações → App** mostra quantos livros estão guardados, apaga esses livros e pode parar de guardar livros naquele navegador.
- No Android, a barra de status do app instalado fica preta onde é o próprio navegador que a pinta (Firefox e, por enquanto, Chrome). Onde o navegador desenha o app por baixo da barra de status, o vidro do cabeçalho vai até o topo da tela e os livros passam por trás do relógio; o Chrome só faz isso hoje com `chrome://flags/#web-app-short-edges-cutout-mode` na opção que inclui os apps instalados (standalone). O Firefox guarda a cor de quando o app foi adicionado à tela inicial: se a barra continuar clara depois de uma atualização, feche o app e abra de novo, ou remova da tela inicial e adicione outra vez.
- No servidor nada muda: os livros continuam criptografados lá. As cópias no navegador ficam protegidas como os demais dados dele, pelo aparelho.
- Uma atualização do Foliore Web é aplicada na próxima vez que o app abrir com conexão.

### O app Foliore

O app Foliore para Android foi descontinuado: o Foliore Web, instalado como app, ocupa o lugar dele. O código do app continua aberto em [JohanKRS/foliore](https://github.com/JohanKRS/foliore).

Desde a 0.8.0 o Foliore Web não sincroniza mais com o app nem com outras instalações pelo Google Drive, e as configurações não viajam mais entre elas: tudo fica no seu servidor. Os livros sincronizados antes continuam na biblioteca. A pasta do Drive fica como estava; o Foliore Web não lê nem grava mais nela.

### Seus livros ficam criptografados

EPUBs comprados muitas vezes não podem ser compartilhados, e um servidor web é mais fácil de alcançar que um celular. Por isso todo arquivo de livro que o Foliore Web guarda (o original, o EPUB preparado e as capas) fica criptografado, e só a sua senha ou a sua chave de recuperação conseguem abri-los:

- Cada arquivo é criptografado com uma chave própria (XChaCha20-Poly1305, 64 KB por vez, então arquivos danificados ou trocados são recusados). As chaves dos arquivos são seladas com a chave da biblioteca (X25519).
- A chave da biblioteca é trancada duas vezes: com a sua senha (Argon2id) e com a chave de recuperação. O servidor não guarda nenhuma das duas. Enquanto você está conectado, o cookie da sessão abre uma cópia guardada só para aquela sessão; sair, ou a sessão expirar, tranca de novo.
- Os envios são criptografados parte por parte, conforme chegam. Um livro só é descriptografado na memória ou num arquivo temporário de curta duração enquanto é importado, preparado, baixado ou enviado ao seu navegador para leitura.
- Uma cópia da pasta de dados, um backup ou um link direto para um arquivo mostram só bytes criptografados. Títulos, autores e os outros metadados continuam legíveis no banco, para a biblioteca poder listar e buscar.
- Cada conta tem a própria chave de biblioteca, trancada com a senha e a chave de recuperação dela, então os administradores não abrem os livros das outras contas.
- Um link de compartilhamento é o único jeito de um livro sair disso: é você quem cria, ele funciona por 7 dias, e a cópia dele é criptografada com uma chave que só o link carrega (veja *Compartilhar um livro*). A foto da conta não é um livro e não é criptografada.
- Não protege contra quem sabe a sua senha, nem contra quem controla o servidor enquanto você o usa.

### Suporte e livros gratuitos

As Configurações terminam com o **Sobre**: a versão, as licenças de tudo o que vem junto, as fontes de metadados e as integrações, os **Termos de uso**, a **Privacidade** e o **Suporte**. O Suporte envia só a mensagem que você escrever, a partir do seu servidor, ao mesmo serviço do Foliore que o app usa (`foliore.johankrs.com`); se ela não chegar, o texto continua lá e pode ir por e-mail. **Gerar capas** tem o mesmo link de Suporte, como no app.

Como no app, a biblioteca vazia e o fim das Configurações têm links para EPUBs em domínio público: o Project Gutenberg no seu idioma e, em alguns idiomas, Wikisource, Elejandría, Ebooks libres et gratuits ou Liber Liber.

### Segurança

- A senha é guardada com Argon2id (ou bcrypt, se o PHP não tiver). Depois de 5 senhas erradas vindas do mesmo endereço, cada nova tentativa espera 30 segundos, dobrando até 15 minutos.
- As sessões ficam no banco (só um hash do cookie é guardado), duram 30 dias desde a última visita e usam cookies `HttpOnly`, `SameSite=Strict` e `Secure`. As Configurações mostram quantos navegadores estão conectados e desconectam os outros.
- Toda alteração exige um pedido JSON com um cabeçalho próprio e um token da sessão, então outros sites não agem em seu nome.
- As páginas usam uma Content Security Policy rígida: sem scripts embutidos e nada carregado de outros sites. A política permite compilar WebAssembly (`'wasm-unsafe-eval'`), para o conversor de MOBI, mas não `eval`.
- O leitor tira os scripts do próprio livro e mostra cada capítulo num quadro isolado com uma política própria, então um livro não consegue rodar código nem carregar nada da internet. Links para outros sites só abrem depois que você confirma.
- A senha do SMTP e a chave de API da OpenAI são seladas com a chave da biblioteca, como os livros, então só funcionam enquanto você está conectado.
- O service worker só guarda cópias dos arquivos e respostas do próprio Foliore; não envia nada para nenhum outro lugar.

### Licença

[Licença Pública Geral GNU, versão 3](LICENSE). Inclui: [Preact](https://preactjs.com/) (MIT), [htm](https://github.com/developit/htm) (Apache 2.0), Cormorant Garamond (SIL Open Font License), Material Icons (Apache 2.0) e [libmobi](https://github.com/bfabiszewski/libmobi) (LGPL 3.0 ou posterior, com o miniz em domínio público; código em `third-party/libmobi`, também no ZIP Docker de cada release).
