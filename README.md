# Foliore Web

Foliore Web is the self-hosted web version of [Foliore](https://github.com/JohanKRS/foliore), the free and open source EPUB library manager. It runs on almost any PHP host: upload the folder, open the address, follow three steps. The library is kept in SQLite, protected by a password, and (in a coming version) synced with the Foliore Android app through Google Drive.

[Leia em português](#português)

> **Status: early.** This first version covers installation, the password, sign-in sessions, theme and language. Importing books, metadata, covers, the reader and Google Drive sync come in the next versions.

## Requirements

- PHP 8.1 or newer, with `pdo_sqlite`, `sodium`, `zip`, `dom`, `mbstring` and `json` (most hosts have them on).
- Recommended: `curl` and `openssl` (Google Drive), `gd` (cover thumbnails), `fileinfo`, `intl`.
- Apache, LiteSpeed, Nginx, Caddy or IIS. No database server, Composer, Node or command line needed.
- HTTPS on any address reachable from the internet.

## Install

1. Download `foliore-web-<version>.zip` from [Releases](https://github.com/JohanKRS/foliore-web/releases) and unzip it.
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

## Forgot the password

Delete `config.php` on the server and open the address again. Choose the same data folder: the library is kept and the new password replaces the old one. Every browser is signed out.

## Security

- The password is hashed with Argon2id (bcrypt where PHP lacks it). After 5 wrong passwords from one address, each new try waits 30 seconds, doubling up to 15 minutes.
- Sessions live in the database (only a hash of the cookie is stored), last 30 days from the last visit, and use `HttpOnly`, `SameSite=Strict` and `Secure` cookies. Settings shows how many browsers are signed in and can sign the others out.
- Every change needs a JSON request with a custom header and a per-session token, so other sites cannot act on your behalf.
- Pages send a strict Content Security Policy: no inline scripts, nothing loaded from other sites. Preact and htm are bundled in `assets/vendor`.
- Tokens and keys stored later (Google Drive, OpenAI) are encrypted with a key kept in `config.php`, outside the database.

## Development

```sh
php -S 127.0.0.1:8000 tools/dev-router.php   # then open http://127.0.0.1:8000
php tests/run.php                            # PHP tests, including a real HTTP server
node tools/check-assets.mjs                  # scripts parse, translations match en.json
tools/build-release.sh                       # dist/foliore-web-<version>.zip
```

There is no build step: the browser loads the ES modules in `assets/js` directly. Interface text lives in `assets/i18n/<language>.json`, one file per language the Android app supports.

A release is published by pushing a tag `v<version>` that matches `app/src/Version.php` and a section in `CHANGELOG.md`.

## License

[GNU General Public License version 3](LICENSE). Bundled: [Preact](https://preactjs.com/) (MIT), [htm](https://github.com/developit/htm) (Apache 2.0) and Cormorant Garamond (SIL Open Font License).

---

## Português

O Foliore Web é a versão web, para hospedar você mesmo, do [Foliore](https://github.com/JohanKRS/foliore), o gerenciador de bibliotecas EPUB gratuito e de código aberto. Funciona em quase qualquer hospedagem com PHP: envie a pasta, abra o endereço e siga três etapas. A biblioteca fica num banco SQLite, protegida por senha e (numa próxima versão) sincronizada com o app Foliore para Android pelo Google Drive.

> **Estado: inicial.** Esta primeira versão traz a instalação, a senha, as sessões, o tema e o idioma. Importar livros, metadados, capas, o leitor e o sync com o Google Drive chegam nas próximas versões.

### Requisitos

- PHP 8.1 ou mais novo, com `pdo_sqlite`, `sodium`, `zip`, `dom`, `mbstring` e `json` (a maioria das hospedagens já tem).
- Recomendado: `curl` e `openssl` (Google Drive), `gd` (miniaturas das capas), `fileinfo`, `intl`.
- Apache, LiteSpeed, Nginx, Caddy ou IIS. Sem servidor de banco de dados, Composer, Node ou linha de comando.
- HTTPS em qualquer endereço acessível pela internet.

### Instalação

1. Baixe o `foliore-web-<versão>.zip` em [Releases](https://github.com/JohanKRS/foliore-web/releases) e descompacte.
2. Envie a pasta `foliore-web` para a hospedagem (pode renomear), por exemplo para `public_html/livros`.
3. Abra o endereço, como `https://exemplo.com/livros/`. O instalador verifica o servidor, prepara a pasta de dados e pede uma senha.

O instalador não termina se o navegador conseguir abrir um arquivo de teste dentro da pasta de dados. No Apache, o `.htaccess` incluído já bloqueia. Em outros servidores, escolha uma pasta de dados fora da pasta pública (por exemplo `../foliore-data`) ou bloqueie a pasta como nos exemplos de Nginx e Caddy acima.

### Atualização

Envie os arquivos novos por cima dos antigos, mantendo o `config.php` e a pasta de dados. O banco é atualizado na visita seguinte, depois de uma cópia de segurança em `data/backups/`.

### Esqueci a senha

Apague o `config.php` no servidor e abra o endereço de novo. Escolha a mesma pasta de dados: a biblioteca é mantida e a senha nova substitui a antiga. Todos os navegadores saem da conta.

### Segurança

- A senha é guardada com Argon2id (ou bcrypt, se o PHP não tiver). Depois de 5 senhas erradas vindas do mesmo endereço, cada nova tentativa espera 30 segundos, dobrando até 15 minutos.
- As sessões ficam no banco (só um hash do cookie é guardado), duram 30 dias desde a última visita e usam cookies `HttpOnly`, `SameSite=Strict` e `Secure`. As Configurações mostram quantos navegadores estão conectados e desconectam os outros.
- Toda alteração exige um pedido JSON com um cabeçalho próprio e um token da sessão, então outros sites não agem em seu nome.
- As páginas usam uma Content Security Policy rígida: sem scripts embutidos e nada carregado de outros sites.
- Tokens e chaves guardados no futuro (Google Drive, OpenAI) são criptografados com uma chave que fica no `config.php`, fora do banco.

### Licença

[Licença Pública Geral GNU, versão 3](LICENSE).
