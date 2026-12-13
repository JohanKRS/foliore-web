# MCP connector

Foliore is also an [MCP](https://modelcontextprotocol.io) server, so an
assistant such as Claude can work on a library. It finds and reads the books,
changes their details and covers, and asks Foliore's own AI to fill in a
book's details or draw new covers, as the app's buttons do.

## Connect an assistant

Each account has its own token, made in **Settings → MCP connector** with
**Make a token**. It is shown once, in two forms:

- **Connector address**: `https://<your server>/<folder>/index.php?mcp=<token>`.
  In Claude (claude.ai, the desktop and mobile apps), add it under
  **Settings → Connectors → Add custom connector**, leaving the OAuth fields
  empty. Any client that takes only an address works the same way.
- **Claude Code**: a ready command, which sends the token in the
  `Authorization` header instead of the address:

  ```
  claude mcp add --transport http foliore https://<your server>/<folder>/index.php?mcp --header "Authorization: Bearer <token>"
  ```

The connector shows Foliore's icon: the server gives it to the client in
`serverInfo.icons`, first written into the answer itself (a 128 px PNG, the
only kind Claude shows: it never fetches an icon from an address), then at its
address on the site for other clients, and the site has a `favicon.ico` for
clients that look for one. Without the inline one, Claude shows the icon of the
address's domain, which for a Foliore on a subdomain is the main site's. Claude
keeps the icon it got when the connector was added: if it still shows another
one after an update, remove the connector and add it again.

**Make a new token** replaces the token (the one before stops working at
once), and **Revoke** ends it. The settings show when it was made and when it
was last used.

## What it can do

| Tool | What it does |
| --- | --- |
| `list_books` | Finds books by title, author or series, or the ones missing a field (an About, a cover, tags…), sorted and in pages. |
| `get_book` | A book's details, with its cover and, if asked, a passage from the middle of the book. |
| `update_book` | Changes the fields given (title, authors, series, language, tags, About…); `null` clears one. |
| `update_books` | Gives several books the same author, publisher, tags or language, or numbers them in a series. |
| `metadata_standard` | Foliore's rules for details (Thema tags, BCP 47 languages, the editorial guidance and HTML for About) and the tags the library already uses. |
| `fill_details` | Foliore's AI researches a book and fills in every field to that standard; it shows a preview, or saves it with `apply`. |
| `generate_covers` | Foliore's cover designer draws one to four covers, with the style tags and notes given, or in the look of other books of the series. |
| `find_covers` | Looks for the published covers of a book on the web. |
| `check_request` | Brings a request that went on after its call ended. |
| `list_covers` | The book's cover history, with previews. |
| `use_cover` | Uses a cover drawn, found or from the history. |
| `set_cover` | Sets a cover from a public `https` address, from the image itself or from an image attached to the chat. |
| `add_covers` | Adds images to a book's covers (its cover history, as Sent) without changing its cover, from addresses, the images themselves, images attached to the chat or ZIPs of them, up to 12 at a time. With nothing to add, it gives a link for you instead (see below). |
| `replace_file` | Replaces a book's EPUB with another edition, from a public `https` address, the file itself or a file attached to the chat, keeping its details, cover and reading. |

### Styles and writing guidance

`generate_covers` uses the app's art direction even when you omit `style_tags`.
The server lists all available style keys in the tool's schema and accepts up
to six together. If the assistant still lists older choices after a Foliore
update, refresh the client's tool list. You can also describe a look in `notes`.

`fill_details` uses the app's About guidance. Pass up to six `style_book_ids`
to follow specific library examples. An assistant writing the description
itself can read the same guidance with `metadata_standard`.

### Images from another assistant

An assistant hands an image to `set_cover` or `add_covers` in one of three
ways: a public `https` address (another connector's download link, such as
Atelier's), the image itself as base64, or a file attached to the chat. ChatGPT
passes a file you attach (or paste) in the chat as a temporary download link,
because these tools name their file fields in `_meta["openai/fileParams"]`.

An image the assistant drew in the chat itself usually can't be passed: ChatGPT
keeps it as a path in its own sandbox, which no server can reach, and Gemini
has no way to pass one either. Copy the image and paste it in the chat as an
attachment, or ask for `add_covers` with nothing: it answers with a link,
`https://<your server>/<folder>/#/book/<id>/cover`, that opens the book's Edit
on Covers with the panel to paste, drop or choose an image.

The AI tools use the account's AI key from **Settings → Artificial
intelligence**, and the usage is billed to that account, as in the app. Covers
drawn this way are in the book's covers conversation (on the Conversations
page) and in its cover history, where they can be worked on in the app.

A call that waits for the AI is answered as a stream that says something every
few seconds, so proxies keep it open. It answers before the web server's own
time limit (on Hostinger, 120 seconds); when the work is not done by then, it
goes on on the server and the answer gives a `request_id` for `check_request`.

## Security

- The token is 256 random bits. The server keeps only its SHA-256, and the
  account's library key sealed with the token, as it does for a signed-in
  browser. Making a new token, revoking it, an administrator resetting the
  account's password or deleting the account ends it. Changing your own
  password or signing out other devices keeps it.
- The token works only at `index.php?mcp`, never as a browser's session, and
  that address never reads cookies: another site can neither call it with
  your session nor read its answers.
- Anyone with the token can read and change the account's books and spend its
  AI credits, as you can. Keep it like a password, and revoke it if it leaks.

## Hosting notes

- On Apache with PHP as CGI or FastCGI, Apache drops the `Authorization`
  header unless told otherwise; Foliore's `.htaccess` passes it on. Clients
  that use the address with the token don't need it.
- On LiteSpeed (Hostinger and others), the `.htaccess` keeps an MCP call
  running when its client leaves, as it does for the app's AI requests.
- Behind Nginx with PHP-FPM, the header reaches PHP as `HTTP_AUTHORIZATION`
  with the usual `fastcgi_params`.
