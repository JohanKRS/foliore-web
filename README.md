# Foliore Web

Foliore Web is the self-hosted web version of [Foliore](https://github.com/JohanKRS/foliore), the free and open source EPUB library manager. It runs on almost any PHP host: upload the folder, open the address, follow three steps. The library is kept in SQLite, the books are stored encrypted with your password, and (in a coming version) the library syncs with the Foliore Android app through Google Drive.

[Leia em português](#português)

> **Status: early.** This version covers installation, the password, importing EPUB files from the browser, the library with search, filters and sorting, editing metadata and covers, and downloading the prepared EPUB. Google Drive sync, the reader and online metadata come in the next versions.

## Requirements

- PHP 8.1 or newer, with `pdo_sqlite`, `sodium`, `zip`, `dom`, `mbstring` and `json` (most hosts have them on).
- Recommended: `curl` and `openssl` (Google Drive), `gd` (cover thumbnails), `fileinfo`, `intl`.
- Apache, LiteSpeed, Nginx, Caddy or IIS. No database server, Composer, Node or command line needed.
- Any upload size limit works: books go up in parts of up to 8 MB (half of `post_max_size` when that is smaller), up to 256 MB per book.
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

Delete `config.php` on the server and open the address again. Choose the same data folder and type the **recovery key** shown when you installed: the library is kept, its books open with the new password, and every browser is signed out. Without the recovery key the books cannot be opened again, so keep it somewhere safe. Settings can make a new one (the old one then stops working).

## Your books are encrypted

Purchased EPUBs often may not be shared, and a web server is easier to reach than a phone. So every book file Foliore Web keeps (the original, the prepared EPUB and the covers) is stored encrypted, and only your password or your recovery key can open them:

- Each file is encrypted with its own key (XChaCha20-Poly1305, 64 KB at a time, so damaged or swapped files are refused). File keys are sealed to the library's key (X25519).
- The library key is locked twice: with your password (Argon2id) and with the recovery key. The server stores neither. While you are signed in, your session cookie opens a copy kept for that session only; signing out, or the session expiring, locks it again.
- Uploads are encrypted part by part as they arrive. A book is only decrypted in memory or in a short-lived temporary file while it is imported, prepared or downloaded.
- A copied data folder, a backup or a direct link to a file shows only encrypted bytes. Titles, authors and the other metadata stay readable in the database, so the library can list and search them.
- It does not protect against someone who knows your password, or who controls the server while you use it.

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

O Foliore Web é a versão web, para hospedar você mesmo, do [Foliore](https://github.com/JohanKRS/foliore), o gerenciador de bibliotecas EPUB gratuito e de código aberto. Funciona em quase qualquer hospedagem com PHP: envie a pasta, abra o endereço e siga três etapas. A biblioteca fica num banco SQLite, os livros ficam criptografados com a sua senha e (numa próxima versão) a biblioteca sincroniza com o app Foliore para Android pelo Google Drive.

> **Estado: inicial.** Esta versão traz a instalação, a senha, a importação de EPUBs pelo navegador, a biblioteca com busca, filtros e ordenação, a edição de metadados e capas e o download do EPUB preparado. O sync com o Google Drive, o leitor e os metadados online chegam nas próximas versões.

### Requisitos

- PHP 8.1 ou mais novo, com `pdo_sqlite`, `sodium`, `zip`, `dom`, `mbstring` e `json` (a maioria das hospedagens já tem).
- Recomendado: `curl` e `openssl` (Google Drive), `gd` (miniaturas das capas), `fileinfo`, `intl`.
- Apache, LiteSpeed, Nginx, Caddy ou IIS. Sem servidor de banco de dados, Composer, Node ou linha de comando.
- Qualquer limite de envio funciona: os livros sobem em partes de até 8 MB (metade do `post_max_size`, se for menor), até 256 MB por livro.
- HTTPS em qualquer endereço acessível pela internet.

### Instalação

1. Baixe o `foliore-web-<versão>.zip` em [Releases](https://github.com/JohanKRS/foliore-web/releases) e descompacte.
2. Envie a pasta `foliore-web` para a hospedagem (pode renomear), por exemplo para `public_html/livros`.
3. Abra o endereço, como `https://exemplo.com/livros/`. O instalador verifica o servidor, prepara a pasta de dados e pede uma senha.

O instalador não termina se o navegador conseguir abrir um arquivo de teste dentro da pasta de dados. No Apache, o `.htaccess` incluído já bloqueia. Em outros servidores, escolha uma pasta de dados fora da pasta pública (por exemplo `../foliore-data`) ou bloqueie a pasta como nos exemplos de Nginx e Caddy acima.

### Atualização

Envie os arquivos novos por cima dos antigos, mantendo o `config.php` e a pasta de dados. O banco é atualizado na visita seguinte, depois de uma cópia de segurança em `data/backups/`.

### Esqueci a senha

Apague o `config.php` no servidor e abra o endereço de novo. Escolha a mesma pasta de dados e digite a **chave de recuperação** mostrada na instalação: a biblioteca é mantida, os livros abrem com a senha nova e todos os navegadores saem da conta. Sem a chave de recuperação, os livros não podem mais ser abertos, então guarde-a em um lugar seguro. Nas Configurações dá para criar uma nova (a anterior deixa de funcionar).

### Seus livros ficam criptografados

EPUBs comprados muitas vezes não podem ser compartilhados, e um servidor web é mais fácil de alcançar que um celular. Por isso todo arquivo de livro que o Foliore Web guarda (o original, o EPUB preparado e as capas) fica criptografado, e só a sua senha ou a sua chave de recuperação conseguem abri-los:

- Cada arquivo é criptografado com uma chave própria (XChaCha20-Poly1305, 64 KB por vez, então arquivos danificados ou trocados são recusados). As chaves dos arquivos são seladas com a chave da biblioteca (X25519).
- A chave da biblioteca é trancada duas vezes: com a sua senha (Argon2id) e com a chave de recuperação. O servidor não guarda nenhuma das duas. Enquanto você está conectado, o cookie da sessão abre uma cópia guardada só para aquela sessão; sair, ou a sessão expirar, tranca de novo.
- Os envios são criptografados parte por parte, conforme chegam. Um livro só é descriptografado na memória ou num arquivo temporário de curta duração enquanto é importado, preparado ou baixado.
- Uma cópia da pasta de dados, um backup ou um link direto para um arquivo mostram só bytes criptografados. Títulos, autores e os outros metadados continuam legíveis no banco, para a biblioteca poder listar e buscar.
- Não protege contra quem sabe a sua senha, nem contra quem controla o servidor enquanto você o usa.

### Segurança

- A senha é guardada com Argon2id (ou bcrypt, se o PHP não tiver). Depois de 5 senhas erradas vindas do mesmo endereço, cada nova tentativa espera 30 segundos, dobrando até 15 minutos.
- As sessões ficam no banco (só um hash do cookie é guardado), duram 30 dias desde a última visita e usam cookies `HttpOnly`, `SameSite=Strict` e `Secure`. As Configurações mostram quantos navegadores estão conectados e desconectam os outros.
- Toda alteração exige um pedido JSON com um cabeçalho próprio e um token da sessão, então outros sites não agem em seu nome.
- As páginas usam uma Content Security Policy rígida: sem scripts embutidos e nada carregado de outros sites.
- Tokens e chaves guardados no futuro (Google Drive, OpenAI) são criptografados com uma chave que fica no `config.php`, fora do banco.

### Licença

[Licença Pública Geral GNU, versão 3](LICENSE).
