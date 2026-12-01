# Foliore Web

Foliore Web is the self-hosted web version of [Foliore](https://github.com/JohanKRS/foliore), the free and open source EPUB library manager. It runs on almost any PHP host: upload the folder, open the address, follow three steps. The library is kept in SQLite, the books are stored encrypted with your password, and the library syncs with the Foliore Android app through Google Drive.

[Leia em português](#português)

> **Status: early.** This version covers installation, accounts for several people, importing EPUB, MOBI and AZW3 files from the browser, the library with search, filters and sorting, editing metadata and covers, looking up metadata in open catalogs, downloading the prepared EPUB, sending books to a Kindle by e-mail, reading in the browser, syncing books, reading positions and settings with the Foliore app through Google Drive, and the optional AI features with your own OpenAI API key. Signing in with ChatGPT comes in a next version.

## Requirements

- PHP 8.1 or newer, with `pdo_sqlite`, `sodium`, `zip`, `dom`, `mbstring` and `json` (most hosts have them on).
- Recommended: `curl` and `openssl` (Google Drive, online metadata, Send to Kindle and AI), `gd` (cover thumbnails), `fileinfo`, `intl`.
- Apache, LiteSpeed, Nginx, Caddy or IIS. No database server, Composer, Node or command line needed.
- Any upload size limit works: books go up in parts of up to 8 MB (half of `post_max_size` when that is smaller), up to 256 MB per book.
- HTTPS on any address reachable from the internet.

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

## Update

Upload the new files over the old ones, keeping `config.php` and the data folder. The database is updated on the next visit, after a backup copy in `data/backups/`.

## Docker (optional)

Each release also has `foliore-web-docker-<version>.zip`: the same files plus the Docker setup, this README, the changelog and libmobi's sources. It builds an image on the official `php:8.3-apache` image with every extension Foliore Web uses. From its unzipped folder:

```sh
cd foliore-web
docker compose up -d        # then open http://localhost:8080
```

- The code stays read-only in the image. `config.php` and the library live in the `foliore-web` volume, mounted at `/var/lib/foliore`; the installer offers `/var/lib/foliore/data` as the data folder.
- To update, put the new release's files in the folder and run `docker compose up -d --build`. The volume is kept.
- Forgot the password: `docker compose exec foliore-web rm /var/lib/foliore/config.php`, then follow [Forgot the password](#forgot-the-password).
- Put it behind a reverse proxy that serves HTTPS before reaching it from the internet. Set `FOLIORE_TRUSTED_PROXIES` to the proxy's addresses (for example `172.16.0.0/12` on a Docker network) so wrong passwords are slowed down per visitor; it is commented out in `compose.yaml`.
- An image built from a clone of the repository has no Google sign-in; see [Sync with the Foliore app](#sync-with-the-foliore-app).
- Outside Docker, the `FOLIORE_CONFIG_DIR` environment variable does the same: it moves `config.php`, and the default data folder, out of the code's folder.

## Accounts

The installer makes the first account, an administrator. In **Settings → Accounts**, an administrator can add accounts for other people, each with its own library, Google Drive, Kindle and AI settings. A new account starts with a temporary password; at the first sign-in the person chooses their own, which locks their books and gives them their own recovery key, so not even administrators can open someone else's books. Administrators can also rename accounts, make them administrators or users, reset a forgotten password and delete an account with its library. Signing in takes the user name and the password; after updating from 0.1.0, the user name is **admin**. The details are in [docs/accounts.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/accounts.md).

Updating from 0.1.0 turns its password into the administrator **admin**, with the same password, library and signed-in browsers.

## Forgot the password

If there are other accounts, ask an administrator to reset it in **Settings → Accounts**. At the next sign-in you choose a new password and type your **recovery key** to keep your books, or start over with an empty library on this server (the books in Google Drive come back when you sync).

For the first account, when no other administrator can help: delete `config.php` on the server and open the address again. Choose the same data folder and type the **recovery key** shown when you installed: the library is kept, its books open with the new password, and every browser is signed out. Without the recovery key the books cannot be opened again, so keep it somewhere safe. Settings can make a new one (the old one then stops working).

## MOBI and AZW3

Kindle books in MOBI or AZW3 are imported too, as in the app. They are converted to EPUB in your browser, before anything is sent, by [libmobi](https://github.com/bfabiszewski/libmobi): the same library and the same steps as the app, compiled to WebAssembly. The server checks the EPUB again and keeps the Kindle file, encrypted, in the book's **Original files**. Books with DRM cannot be converted, and neither can print replica (AZW4) books.

## Read in the browser

**Read** on a book's page opens the reader, the same one as the app: pages or scrolling (the whole book as one scroll, with the chapters joined as you reach them), paper, light and dark themes (the dark one a little darker if you choose **Darker** under **Settings → Appearance**), the book's own formatting or yours (font, size, spacing, margins), the table of contents, search, bookmarks, notes in a box, and fixed-layout books scaled to the window. The keyboard, the mouse wheel and taps on the page edges turn pages. Positions and bookmarks are kept in the app's format, so they move between the browser and the phone. The library shows how far you read each book under its cover and can sort by **Recently read**.

## Online metadata

**Search metadata** in the book editor looks the book up in three open catalogs: Open Library, Internet Archive and the Bibliothèque nationale de France (BnF). It uses the title, authors, ISBN and language in the editor, with the same search and ranking as the app.

- Choose a result, tick the fields you want and **Apply selected fields**: they go into the form, and nothing is kept until you save. The cover is only taken when ticked, and then replaces the book's cover right away, as in the app.
- The server does the searching, so the browser only talks to Foliore Web. The catalogs see the server's address and the title, authors and ISBN being looked up. No account or key is needed.
- Answers are kept for 15 minutes, and Open Library requests are spaced at least a second apart, to stay within its limits.

## AI (optional)

Foliore Web works fully without AI. With your own OpenAI API key, added in **Settings → Artificial intelligence**, it does what the app does with one:

- **Search metadata** opens on an **AI** tab: a preview of the book's details, filled in and checked on the web from what is in the editor (this can take up to a minute). **Apply preview** puts them into the form, and nothing is kept until you save. The open catalogs stay on their own tab.
- **Generate covers** on the book page draws two new covers in different styles, or finds covers already published for the book. Found covers are downloaded and checked by the server (only from public `https` addresses), and belong to their rights holders: use them only in your personal library. **Use cover** replaces the book's cover right away. A drawn cover you use becomes the visual reference for the next books of the same series, also in the app.
- The book's details and the prompt (which you can edit) go to OpenAI with your key, and the usage is billed to your OpenAI account. The key is sealed with the library key on the server, never comes back to the browser, and travels to your other installations only encrypted with the settings passphrase.

## Send to Kindle

**Kindle** on a book's page, or on books selected in the library, e-mails the prepared EPUB to your Kindle, as the app does. Set it up in **Settings → Kindle**:

- Your `@kindle.com` address (on Amazon, under *Manage your content and devices → Preferences → Personal Document Settings*).
- An SMTP sender: its e-mail address, the server, the port, the user name and the password. With Gmail that is `smtp.gmail.com`, port 587 and an [app password](https://myaccount.google.com/apppasswords). Add the same e-mail address to Amazon's approved senders.

Port 465 uses TLS from the start; any other port must offer STARTTLS. The server's certificate is always checked, and the password is never sent over an unencrypted connection. The SMTP password is sealed with the library key, like the Google sign-in. Several books go in as few e-mails as fit under 24 MB, and the first e-mail that fails stops the rest. A send that broke midway is marked as not confirmed and is never repeated on its own: check your sent mail first. Some hosts block outgoing e-mail from PHP; the error then says the SMTP server could not be reached.

## On a computer

On a screen 840 pixels wide or more, the header holds the navigation: **Library** and **Trash** on the left, with the number of books in the Trash, the page's own buttons, and your account on the right. The account's menu opens **Settings**, syncs now (or sets up the sync) and signs out. A thin strip at the bottom shows when the library last synced, with **Sync now**, the version and a link to the source code. On a phone, the bar at the bottom stays, as in the app.

## Select several books

In the library, point at a cover and click the round marker that appears on it, or Ctrl-click (⌘-click) a book, to start selecting; on a phone, hold a finger on a book. Then click or tap books to add or remove them, Shift-click to select every book between two, press Ctrl+A (⌘A) for all the books shown, and Esc to stop. **Select books** in the library's options does the same. The selected books can be edited together (authors, tags, series and more), sent to the Kindle or moved to the Trash.

## Trash

Deleting books, from the library or from a book's page, moves them to the **Trash**, with **Undo** right after. They stay there for 30 days and are then deleted for good. In the Trash, **Restore** brings a book back, and **Delete permanently** and **Empty Trash** delete at once. With sync, the Trash is shared with the app and your other installations: a book moved to the Trash, restored or deleted for good on one of them is on the others after their next sync. The format is in [docs/trash.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/trash.md).

## Sync with the Foliore app

In **Settings → Google Drive**, choose **Connect Google Drive** and sign in to the same Google account as the Foliore app. After you allow access, Google sends you to an address starting with `http://127.0.0.1:8765` that does not load: copy the whole address from the address bar and paste it back into Foliore Web. This roundabout step is the only way Google lets a self-hosted server reach the app's hidden Drive folder.

- The web and the app share one library in the hidden Foliore area of Drive, in the app's format: books, edits, covers, the Trash and deletions go both ways, and the app's reading positions are kept. A book deleted here is deleted on the phone, and the other way round. Edits made on both sides at once are merged when they touch different fields; otherwise both versions are kept, as in the app.
- The sync runs while the library is open in a browser: when you open it, shortly after each change, when you come back to the tab, and with **Sync now**. The server cannot sync on its own, because the books are encrypted with your password.
- Reading positions also take a faster path: leaving a book, or closing or hiding the tab, sends a small file with this library's positions and bookmarks, and opening a book reads the other devices' files. If the phone is further along, the reader asks whether to continue from there. The format is in [docs/reading-channel.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/reading-channel.md).
- The Kindle address and the SMTP sender travel with the library too, so they are typed once. The SMTP password and the OpenAI API key only travel encrypted with a passphrase you type once on each installation, in **Settings → Google Drive**; Drive never sees them in the clear. The theme, the language and the Google sign-in stay on each installation. The format is in [docs/settings-sync.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/settings-sync.md), shared with the app.
- If the Drive library was deleted or emptied elsewhere, the sync pauses instead of uploading everything again, until you choose **Recreate in Drive from this library**.
- This version writes the library format v5, which added the Trash. Its first sync upgrades the Drive library, and versions of the app from before the Trash then stop syncing with it until they are updated.
- **Disconnect without deleting** forgets the Google sign-in on this server only. It never revokes Foliore's access, which would sign out the app too.
- The release ZIPs include Foliore's Google sign-in. A copy built from the source code needs its own OAuth client of the *Desktop app* type in Google Cloud (Drive API on, scope `drive.appdata`), set in `config.php` as `'google_client_id'` and `'google_client_secret'`. It then sees its own Drive folder, not the app's.

## Your books are encrypted

Purchased EPUBs often may not be shared, and a web server is easier to reach than a phone. So every book file Foliore Web keeps (the original, the prepared EPUB and the covers) is stored encrypted, and only your password or your recovery key can open them:

- Each file is encrypted with its own key (XChaCha20-Poly1305, 64 KB at a time, so damaged or swapped files are refused). File keys are sealed to the library's key (X25519).
- The library key is locked twice: with your password (Argon2id) and with the recovery key. The server stores neither. While you are signed in, your session cookie opens a copy kept for that session only; signing out, or the session expiring, locks it again.
- Uploads are encrypted part by part as they arrive. A book is only decrypted in memory or in a short-lived temporary file while it is imported, prepared, downloaded or sent to your browser to read.
- A copied data folder, a backup or a direct link to a file shows only encrypted bytes. Titles, authors and the other metadata stay readable in the database, so the library can list and search them.
- Each account has its own library key, locked with its own password and recovery key, so administrators cannot open other accounts' books.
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
- The Google Drive sign-in, the SMTP password and the OpenAI API key are sealed with the library's key, like the books, so they work only while you are signed in.

## Development

```sh
php -S 127.0.0.1:8000 tools/dev-router.php   # then open http://127.0.0.1:8000
php tests/run.php                            # PHP tests, including a real HTTP server
node tools/check-assets.mjs                  # scripts parse, translations match en.json
tools/build-release.sh                       # dist/foliore-web-<version>.zip and foliore-web-docker-<version>.zip
tools/docker-smoke.sh                        # builds the Docker image and tries it
```

There is no build step: the browser loads the ES modules in `assets/js` directly. Interface text lives in `assets/i18n/<language>.json`, one file per language the Android app supports.

The one compiled file is `assets/vendor/libmobi/mobi.wasm`, the MOBI and AZW3 converter. It is built from the unchanged libmobi sources in `third-party/libmobi` by `third-party/libmobi/foliore/build.sh` (clang and wasi-libc on Ubuntu 24.04), and CI checks that the committed file matches them.

A release is published by merging into `main` a new version in `app/src/Version.php` (without a suffix such as `-dev`) with its section in `CHANGELOG.md`. The release workflow then runs the tests, tags that commit `v<version>`, publishes both ZIPs and writes Foliore's Google sign-in into them (`app/google-client.php`) from the `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` Actions secrets; it is never committed.

## License

[GNU General Public License version 3](LICENSE). Bundled: [Preact](https://preactjs.com/) (MIT), [htm](https://github.com/developit/htm) (Apache 2.0), Cormorant Garamond (SIL Open Font License), Material Icons (Apache 2.0) and [libmobi](https://github.com/bfabiszewski/libmobi) (LGPL 3.0 or later, with miniz in the public domain; sources in `third-party/libmobi`, also in the Docker ZIP of each release).

---

## Português

O Foliore Web é a versão web, para hospedar você mesmo, do [Foliore](https://github.com/JohanKRS/foliore), o gerenciador de bibliotecas EPUB gratuito e de código aberto. Funciona em quase qualquer hospedagem com PHP: envie a pasta, abra o endereço e siga três etapas. A biblioteca fica num banco SQLite, os livros ficam criptografados com a sua senha e a biblioteca sincroniza com o app Foliore para Android pelo Google Drive.

> **Estado: inicial.** Esta versão traz a instalação, contas para várias pessoas, a importação de EPUB, MOBI e AZW3 pelo navegador, a biblioteca com busca, filtros e ordenação, a edição de metadados e capas, a busca de metadados em catálogos abertos, o download do EPUB preparado, o envio de livros para o Kindle por e-mail, a leitura no navegador, a sincronização de livros, posições de leitura e ajustes com o app Foliore pelo Google Drive, e as funções opcionais de IA com a sua própria chave de API da OpenAI. O login com o ChatGPT chega numa próxima versão.

### Requisitos

- PHP 8.1 ou mais novo, com `pdo_sqlite`, `sodium`, `zip`, `dom`, `mbstring` e `json` (a maioria das hospedagens já tem).
- Recomendado: `curl` e `openssl` (Google Drive, metadados online, envio para o Kindle e IA), `gd` (miniaturas das capas), `fileinfo`, `intl`.
- Apache, LiteSpeed, Nginx, Caddy ou IIS. Sem servidor de banco de dados, Composer, Node ou linha de comando.
- Qualquer limite de envio funciona: os livros sobem em partes de até 8 MB (metade do `post_max_size`, se for menor), até 256 MB por livro.
- HTTPS em qualquer endereço acessível pela internet.

### Instalação

1. Baixe o `foliore-web-<versão>.zip` em [Releases](https://github.com/JohanKRS/foliore-web/releases) e descompacte. Ele tem só o que roda no servidor: sem Composer, etapa de build ou arquivos para apagar.
2. Envie a pasta `foliore-web` para a hospedagem (pode renomear), por exemplo para `public_html/livros`.
3. Abra o endereço, como `https://exemplo.com/livros/`. O instalador verifica o servidor, prepara a pasta de dados e pede uma senha.

O instalador não termina se o navegador conseguir abrir um arquivo de teste dentro da pasta de dados. No Apache, o `.htaccess` incluído já bloqueia. Em outros servidores, escolha uma pasta de dados fora da pasta pública (por exemplo `../foliore-data`) ou bloqueie a pasta como nos exemplos de Nginx e Caddy acima.

### Atualização

Envie os arquivos novos por cima dos antigos, mantendo o `config.php` e a pasta de dados. O banco é atualizado na visita seguinte, depois de uma cópia de segurança em `data/backups/`.

### Docker (opcional)

Cada release também traz o `foliore-web-docker-<versão>.zip`: os mesmos arquivos mais a configuração do Docker, este README, o changelog e o código do libmobi. Ele monta uma imagem sobre a imagem oficial `php:8.3-apache`, com todas as extensões que o Foliore Web usa. Na pasta descompactada:

```sh
cd foliore-web
docker compose up -d        # depois abra http://localhost:8080
```

- O código fica somente leitura na imagem. O `config.php` e a biblioteca ficam no volume `foliore-web`, montado em `/var/lib/foliore`; o instalador sugere `/var/lib/foliore/data` como pasta de dados.
- Para atualizar, coloque os arquivos do release novo na pasta e rode `docker compose up -d --build`. O volume é mantido.
- Esqueceu a senha: `docker compose exec foliore-web rm /var/lib/foliore/config.php` e siga [Esqueci a senha](#esqueci-a-senha).
- Antes de abrir para a internet, coloque um proxy reverso com HTTPS na frente. Defina `FOLIORE_TRUSTED_PROXIES` com os endereços do proxy (por exemplo `172.16.0.0/12` numa rede Docker) para que senhas erradas sejam freadas por visitante; a linha está comentada no `compose.yaml`.
- Uma imagem montada a partir de um clone do repositório não tem o login do Google; veja [Sincronizar com o app Foliore](#sincronizar-com-o-app-foliore).
- Fora do Docker, a variável de ambiente `FOLIORE_CONFIG_DIR` faz o mesmo: tira o `config.php`, e a pasta de dados padrão, da pasta do código.

### Contas

O instalador cria a primeira conta, de administrador. Em **Configurações → Contas**, um administrador pode criar contas para outras pessoas, cada uma com a própria biblioteca, Google Drive, Kindle e IA. Uma conta nova começa com uma senha provisória; no primeiro acesso a pessoa escolhe a própria senha, que tranca os livros dela e gera a chave de recuperação dela, então nem os administradores conseguem abrir os livros dos outros. Os administradores também podem renomear contas, tornar administrador ou usuário, redefinir uma senha esquecida e excluir uma conta com a biblioteca dela. Para entrar, digite o usuário e a senha; depois de atualizar da 0.1.0, o usuário é **admin**. Os detalhes estão em [docs/accounts.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/accounts.md).

Ao atualizar da 0.1.0, a senha dela vira o administrador **admin**, com a mesma senha, a mesma biblioteca e os mesmos navegadores conectados.

### Esqueci a senha

Se houver outras contas, peça a um administrador para redefinir em **Configurações → Contas**. No próximo acesso você escolhe uma senha nova e digita a sua **chave de recuperação** para manter os livros, ou recomeça com a biblioteca vazia neste servidor (os livros do Google Drive voltam ao sincronizar).

Para a primeira conta, quando nenhum outro administrador puder ajudar: apague o `config.php` no servidor e abra o endereço de novo. Escolha a mesma pasta de dados e digite a **chave de recuperação** mostrada na instalação: a biblioteca é mantida, os livros abrem com a senha nova e todos os navegadores saem da conta. Sem a chave de recuperação, os livros não podem mais ser abertos, então guarde-a em um lugar seguro. Nas Configurações dá para criar uma nova (a anterior deixa de funcionar).

### MOBI e AZW3

Livros do Kindle em MOBI ou AZW3 também são importados, como no app. Eles são convertidos para EPUB no seu navegador, antes de qualquer envio, pela [libmobi](https://github.com/bfabiszewski/libmobi): a mesma biblioteca e os mesmos passos do app, compilados para WebAssembly. O servidor confere o EPUB de novo e guarda o arquivo do Kindle, criptografado, em **Arquivos originais** do livro. Livros com DRM não podem ser convertidos, nem livros de réplica impressa (AZW4).

### Ler no navegador

**Ler** na página do livro abre o leitor, o mesmo do app: páginas ou rolagem, temas papel, claro e escuro, a formatação do livro ou a sua (fonte, tamanho, espaçamento, margens), sumário, busca, marcadores, notas numa caixa e livros de layout fixo ajustados à janela. O teclado, a roda do mouse e toques nas bordas da página viram as páginas. Posições e marcadores ficam no formato do app, então passam do navegador para o celular e vice-versa. A biblioteca mostra sob cada capa quanto você já leu e pode ordenar por **Lidos recentemente**.

### Metadados online

**Buscar metadados**, no editor do livro, procura o livro em três catálogos abertos: Open Library, Internet Archive e Biblioteca Nacional da França (BnF). Usa o título, os autores, o ISBN e o idioma que estão no editor, com a mesma busca e ordenação do app.

- Escolha um resultado, marque os campos que quiser e use **Aplicar selecionados**: eles vão para o formulário, e nada fica gravado até você salvar. A capa só é usada se for marcada, e aí substitui a capa do livro na hora, como no app.
- Quem faz a busca é o servidor, então o navegador só fala com o Foliore Web. Os catálogos veem o endereço do servidor e o título, os autores e o ISBN buscados. Não precisa de conta nem de chave.
- As respostas ficam guardadas por 15 minutos, e os pedidos ao Open Library ficam a pelo menos um segundo de distância, para respeitar os limites dele.

### IA (opcional)

O Foliore Web funciona por completo sem IA. Com a sua própria chave de API da OpenAI, adicionada em **Configurações → Inteligência artificial**, ele faz o que o app faz com uma:

- **Buscar metadados** abre na aba **IA**: uma prévia dos dados do livro, preenchidos e conferidos na web a partir do que está no editor (pode levar até um minuto). **Aplicar prévia** coloca os dados no formulário, e nada fica gravado até você salvar. Os catálogos abertos continuam na aba deles.
- **Gerar capas**, na página do livro, desenha duas capas novas em estilos diferentes, ou encontra capas já publicadas do livro. As capas encontradas são baixadas e conferidas pelo servidor (só de endereços `https` públicos) e pertencem aos seus titulares: use-as só na sua biblioteca pessoal. **Usar capa** troca a capa do livro na hora. Uma capa desenhada que você usa vira a referência visual dos próximos livros da mesma série, também no app.
- Os dados do livro e o prompt (que você pode editar) vão para a OpenAI com a sua chave, e o uso é cobrado na sua conta da OpenAI. A chave fica selada com a chave da biblioteca no servidor, nunca volta para o navegador e só vai para as suas outras instalações criptografada com a frase-senha dos ajustes.

### Enviar para o Kindle

**Kindle**, na página do livro ou com livros selecionados na biblioteca, manda o EPUB preparado por e-mail para o seu Kindle, como o app. Configure em **Configurações → Kindle**:

- O seu endereço `@kindle.com` (na Amazon, em *Gerenciar seu conteúdo e dispositivos → Preferências → Configurações de documentos pessoais*).
- Um remetente SMTP: o e-mail, o servidor, a porta, o usuário e a senha. No Gmail, use `smtp.gmail.com`, porta 587 e uma [senha de app](https://myaccount.google.com/apppasswords). Adicione esse mesmo e-mail aos remetentes aprovados na Amazon.

A porta 465 usa TLS desde o início; qualquer outra porta precisa oferecer STARTTLS. O certificado do servidor é sempre conferido, e a senha nunca vai por uma conexão sem criptografia. A senha do SMTP fica selada com a chave da biblioteca, como o login do Google. Vários livros vão no menor número de e-mails que caibam em 24 MB, e o primeiro e-mail que falhar interrompe o resto. Um envio que caiu no meio fica marcado como sem confirmação e nunca é repetido sozinho: confira os enviados antes. Algumas hospedagens bloqueiam o envio de e-mail pelo PHP; nesse caso o erro diz que não foi possível conectar ao servidor SMTP.

### No computador

Numa tela com 840 pixels de largura ou mais, o cabeçalho reúne a navegação: **Biblioteca** e **Lixeira** à esquerda, com o número de livros na Lixeira, os botões da própria página e a sua conta à direita. O menu da conta abre as **Configurações**, sincroniza na hora (ou configura a sincronização) e sai da conta. Uma faixa fina embaixo mostra quando a biblioteca sincronizou pela última vez, com **Sincronizar agora**, a versão e um link para o código-fonte. No celular, a barra de baixo continua, como no app.

### Selecionar vários livros

Na biblioteca, passe o mouse sobre uma capa e clique no círculo que aparece nela, ou use Ctrl+clique (⌘+clique) num livro, para começar a selecionar; no celular, mantenha o dedo sobre um livro. Depois, clique ou toque nos livros para marcar ou desmarcar, use Shift+clique para marcar todos entre dois livros, Ctrl+A (⌘A) para todos os mostrados e Esc para sair. **Selecionar livros**, nas opções da biblioteca, faz o mesmo. Os livros selecionados podem ser editados juntos (autores, tags, série e mais), enviados ao Kindle ou movidos para a Lixeira.

### Lixeira

Excluir livros, na biblioteca ou na página de um livro, leva os livros para a **Lixeira**, com **Desfazer** logo em seguida. Eles ficam lá por 30 dias e depois são excluídos de vez. Na Lixeira, **Restaurar** traz um livro de volta, e **Excluir de vez** e **Esvaziar a Lixeira** apagam na hora. Com a sincronização, a Lixeira é a mesma no app e nas suas outras instalações: um livro movido para a Lixeira, restaurado ou excluído de vez em uma delas aparece assim nas outras depois da próxima sincronização. O formato está em [docs/trash.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/trash.md).

### Sincronizar com o app Foliore

Em **Configurações → Google Drive**, escolha **Conectar Google Drive** e entre na mesma conta Google do app Foliore. Depois de permitir o acesso, o Google leva você a um endereço começando com `http://127.0.0.1:8765` que não carrega: copie o endereço inteiro da barra de endereços e cole de volta no Foliore Web. Esse passo a mais é o único jeito de o Google deixar um servidor próprio chegar à pasta oculta do app no Drive.

- A web e o app compartilham uma biblioteca na área oculta do Foliore no Drive, no formato do app: livros, edições, capas, a Lixeira e exclusões vão e voltam, e as posições de leitura do app são mantidas. Um livro apagado aqui é apagado no celular, e vice-versa. Edições feitas nos dois lados ao mesmo tempo são mescladas quando mexem em campos diferentes; senão, as duas versões ficam, como no app.
- A sincronização roda enquanto a biblioteca está aberta num navegador: ao abrir, pouco depois de cada mudança, ao voltar para a aba e em **Sincronizar agora**. O servidor não sincroniza sozinho, porque os livros estão criptografados com a sua senha.
- As posições de leitura também têm um caminho mais rápido: sair de um livro, ou fechar ou esconder a aba, envia um arquivo pequeno com as posições e marcadores desta biblioteca, e abrir um livro lê os arquivos dos outros aparelhos. Se o celular estiver mais adiante, o leitor pergunta se você quer continuar de lá. O formato está em [docs/reading-channel.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/reading-channel.md).
- O e-mail do Kindle e o remetente SMTP também vão junto com a biblioteca, então você só digita uma vez. A senha do SMTP e a chave de API da OpenAI só vão criptografadas com uma frase-senha que você digita uma vez em cada instalação, em **Configurações → Google Drive**; o Drive nunca as vê abertas. O tema, o idioma e o login do Google ficam em cada instalação. O formato está em [docs/settings-sync.md](https://github.com/JohanKRS/foliore-web/blob/main/docs/settings-sync.md), o mesmo do app.
- Se a biblioteca do Drive foi apagada ou esvaziada em outro lugar, a sincronização pausa em vez de enviar tudo de novo, até você escolher **Recriar no Drive com esta biblioteca**.
- Esta versão grava o formato v5 da biblioteca, que trouxe a Lixeira. A primeira sincronização atualiza a biblioteca do Drive, e versões do app de antes da Lixeira deixam de sincronizar com ela até serem atualizadas.
- **Desconectar sem apagar** esquece o login do Google só neste servidor. Nunca revoga o acesso do Foliore, o que desconectaria o app também.
- Os ZIPs do release já incluem o login do Google do Foliore. Uma cópia feita a partir do código-fonte precisa de um cliente OAuth próprio do tipo *App para computador* no Google Cloud (API do Drive ativada, escopo `drive.appdata`), configurado no `config.php` como `'google_client_id'` e `'google_client_secret'`. Essa cópia vê a própria pasta no Drive, não a do app.

### Seus livros ficam criptografados

EPUBs comprados muitas vezes não podem ser compartilhados, e um servidor web é mais fácil de alcançar que um celular. Por isso todo arquivo de livro que o Foliore Web guarda (o original, o EPUB preparado e as capas) fica criptografado, e só a sua senha ou a sua chave de recuperação conseguem abri-los:

- Cada arquivo é criptografado com uma chave própria (XChaCha20-Poly1305, 64 KB por vez, então arquivos danificados ou trocados são recusados). As chaves dos arquivos são seladas com a chave da biblioteca (X25519).
- A chave da biblioteca é trancada duas vezes: com a sua senha (Argon2id) e com a chave de recuperação. O servidor não guarda nenhuma das duas. Enquanto você está conectado, o cookie da sessão abre uma cópia guardada só para aquela sessão; sair, ou a sessão expirar, tranca de novo.
- Os envios são criptografados parte por parte, conforme chegam. Um livro só é descriptografado na memória ou num arquivo temporário de curta duração enquanto é importado, preparado, baixado ou enviado ao seu navegador para leitura.
- Uma cópia da pasta de dados, um backup ou um link direto para um arquivo mostram só bytes criptografados. Títulos, autores e os outros metadados continuam legíveis no banco, para a biblioteca poder listar e buscar.
- Cada conta tem a própria chave de biblioteca, trancada com a senha e a chave de recuperação dela, então os administradores não abrem os livros das outras contas.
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
- O login do Google Drive, a senha do SMTP e a chave de API da OpenAI são selados com a chave da biblioteca, como os livros, então só funcionam enquanto você está conectado.

### Licença

[Licença Pública Geral GNU, versão 3](LICENSE). Inclui: [Preact](https://preactjs.com/) (MIT), [htm](https://github.com/developit/htm) (Apache 2.0), Cormorant Garamond (SIL Open Font License), Material Icons (Apache 2.0) e [libmobi](https://github.com/bfabiszewski/libmobi) (LGPL 3.0 ou posterior, com o miniz em domínio público; código em `third-party/libmobi`, também no ZIP Docker de cada release).
