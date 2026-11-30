# Settings channel (addition to sync format v4)

The settings people would otherwise type again on each installation travel
with the synced library: the Kindle address, the SMTP sender used to send to
Kindle, and the OpenAI API key. Each device keeps one small file with these
settings next to the library, like the [reading channel](reading-channel.md),
and reads the other devices' files when it syncs. Each device only ever writes
its own file, so there is no lock, journal or commit.

Passwords and keys are encrypted with a **settings passphrase** that the
person types once on each installation. Drive only ever holds them encrypted;
a device without the passphrase can carry them on but not read them. Both the
Foliore app and Foliore Web implement this file the same way.

What does **not** travel: the ChatGPT sign-in (renewing its token on one
device tends to sign out the other), the Google Drive sign-in, the theme, the
language and the library's sort and grid options, which stay per device.

## The file

- Name: `foliore-settings-<deviceId>.json`, in the root of the synced library
  (the Drive `appDataFolder` root, or the library folder for folder sync).
  `<deviceId>` is the device id the sync already uses (`android-<uuid>`,
  `web-<uuid>`), matching `[A-Za-z0-9_-]{1,128}`.
- The name does not start with `foliore-v4-`, so the index's own checks never
  look at it, and it never counts as a library file (the removal guard and
  "is there a library here" ignore it, like the reading files).
- Content: UTF-8 JSON, at most 256 KiB (readers ignore larger files):

```json
{
  "format": "foliore-settings",
  "version": 1,
  "libraryId": "<the index's libraryId>",
  "deviceId": "web-3f2a…",
  "updatedAt": 1764528000000,
  "groups": {
    "kindleEmail": {
      "updatedAt": 1764527000000, "deviceId": "android-0b0c…", "deleted": false,
      "value": { "email": "name@kindle.com" }
    },
    "smtp": {
      "updatedAt": 1764527990000, "deviceId": "web-3f2a…", "deleted": false,
      "value": {
        "sender": "me@gmail.com", "host": "smtp.gmail.com", "port": 587, "username": "me@gmail.com",
        "password": { "kdf": "pbkdf2-sha256", "iterations": 600000, "salt": "…", "cipher": "aes-256-gcm", "nonce": "…", "data": "…" }
      }
    },
    "openai": {
      "updatedAt": 1764520000000, "deviceId": "android-0b0c…", "deleted": true
    }
  }
}
```

- `updatedAt` (file and records) is milliseconds since the epoch.
- `groups` holds the device's whole merged state, not only what it changed:
  whatever a device learned travels on, even if the device that wrote it
  never comes back. A device that cannot read a secret still copies its
  record as it is.
- Readers ignore a file that does not parse, has another `format`, a higher
  `version`, or a `libraryId` different from the index's (when the reader
  knows it). Inside a file, a record that does not validate is dropped and the
  others are used.

## Groups

A group is the unit that is replaced as a whole, so a host from one device is
never paired with a password from another.

| Group | `value` | Secret fields |
|---|---|---|
| `kindleEmail` | `email`: the Kindle address | none |
| `smtp` | `sender`, `host`, `port` (1–65535), `username`, `password` | `password` |
| `openai` | `apiKey` | `apiKey` |

- A record is `{ "updatedAt": <ms>, "deviceId": <id>, "deleted": <bool>, "value": {…} }`.
  `value` is required when `deleted` is false and left out when it is true.
  Clearing a setting writes a record with `deleted: true`, so it is cleared on
  every device.
- Every device checks records with the same rules, so they all keep the same
  records (each may be stricter about what it saves for itself). A record
  whose values do not validate is dropped. Lengths count UTF-16 code units
  (Kotlin's `String.length`):
  - `email`, `sender`: trimmed, 3 to 254 long, exactly one `@` that is neither
    first nor last, no whitespace, no control characters (U+0000 to U+001F,
    U+007F to U+009F) and none of `<>,;:"\` (the app's
    `KindleMimeMessage.validAddress`).
  - `host`: trimmed, 1 to 253 long, no whitespace or control characters.
  - `port`: a JSON integer from 1 to 65535.
  - `username`: trimmed, 1 to 320 long, no control characters.
  - A secret: the object below, with valid fields.
- Values are kept as written (after trimming, which a conforming writer
  already did): no reader lowercases a host or rewrites a value. Fields a
  reader does not know inside a known group are dropped, so a newer version
  adds a field as a new group, not inside an existing one.
- The record text used to break ties is the record as compact JSON (no
  spaces, `/` and non-ASCII not escaped), with the keys in this order:
  `updatedAt`, `deviceId`, `deleted`, `value`; inside `value`, `email`;
  `sender`, `host`, `port`, `username`, `password`; `apiKey`; inside a secret,
  `kdf`, `iterations`, `salt`, `cipher`, `nonce`, `data`. A group nobody
  knows keeps its `value` as it was read.
- Groups a reader does not know are kept and written back unchanged, so a
  newer version can add groups without older ones dropping them.

### Merging

For each group, the record that wins is the one with the larger `updatedAt`,
then the larger `deviceId` (compared as strings), then the one with
`deleted: true`, then the larger record text (the record encoded as compact
JSON with its keys in the order above). This is the same order as
`ReadingState.merge`, so every device ends with the same record.

## Secrets

A secret field holds an object instead of a string:

```json
{ "kdf": "pbkdf2-sha256", "iterations": 600000, "salt": "<base64, 16 bytes>",
  "cipher": "aes-256-gcm", "nonce": "<base64, 12 bytes>", "data": "<base64: ciphertext then the 16-byte tag>" }
```

- Key: PBKDF2-HMAC-SHA256 of the passphrase's UTF-8 bytes (trimmed at both
  ends, otherwise as typed), with `salt` and `iterations`, 32 bytes long.
  Writers use 600000 iterations and a new random 16-byte salt per
  installation (one salt can serve all of a device's secrets, so the key is
  derived once). Readers accept 100000 to 10000000 iterations and cache keys
  by salt.
- Cipher: AES-256-GCM with a new random 12-byte nonce for every encryption,
  a 128-bit tag appended to the ciphertext (Java's `Cipher` output; PHP's
  `openssl_encrypt` tag goes after the ciphertext).
- Associated data: the UTF-8 bytes of `foliore-settings:1:<group>.<field>`,
  for example `foliore-settings:1:smtp.password`, so a secret cannot be moved
  to another field.
- Base64 is the standard alphabet with padding.

Test vector (checked with PHP and with Python's `cryptography`):

| | |
|---|---|
| passphrase | `correct horse battery staple` |
| salt | `AAECAwQFBgcICQoLDA0ODw==` (bytes 00 to 0f) |
| iterations | 600000 |
| key (hex) | `ef177144eec9420cbc1093d2a8b344a92bc506d0d4ec9c028dd19f8324d8c1e6` |
| nonce | `EBESExQVFhcYGRob` (bytes 10 to 1b) |
| associated data | `foliore-settings:1:smtp.password` |
| plaintext | `app password 123` |
| data | `bWIN5WCe2wS81eus7MJGyZbLIjBpRWMQ2mpS01Lfm0s=` |

## The passphrase

- Each installation keeps the passphrase itself (sealed: the app in
  `KeystoreSecretBox`, the web with the library key), so it can derive keys
  for salts other devices chose.
- Setting it: when any file already holds a secret, the passphrase must open
  the newest secret record (largest `updatedAt`); otherwise it is refused as
  "different from the other installations'". When no secret exists yet, any
  passphrase of at least 8 characters is accepted, and it becomes the
  passphrase the others must match.
- A new passphrase for every installation (to change it, or when it was
  forgotten) skips that check, after the person confirms it.
- After any passphrase is set, the device saves again (new `updatedAt`, its
  own `deviceId`) each secret group whose winning record it has applied and
  still holds, when that record does not open with the passphrase. So after a
  change on one device, the others fail to open the newer records, ask for
  the passphrase, and once it is typed they seal their own secrets again with
  it. A group the device has not applied (it is waiting for the passphrase) is
  never saved again from older values.
- Forgetting it removes it from this installation only.

## Writing (push)

When: after the person saves or clears one of these settings, and at the end
of every full sync if anything changed since the last push.

1. A device only pushes after it finished at least one full sync with this
   library (it knows the `libraryId`), and only when the root holds a library,
   by the same rule as the reading channel (a `foliore-v4-commit-*` newer than
   `library.deleted.json`, when the marker is there).
2. The device's own groups come from its settings. Saving or clearing a group
   gives it `updatedAt` = now and `deviceId` = this device. A group with a
   secret is only written once the device has the passphrase: until then it
   stays on the device (the settings page says so), and the file keeps the
   group's previous merged record. When it goes out, it keeps the
   `updatedAt` of the moment it was saved, so a newer record that another
   device wrote meanwhile still wins.
3. If `foliore-settings-<own id>.json` exists, replace its content in place
   (Drive: `PATCH /upload/drive/v3/files/<id>?uploadType=media`); otherwise
   create it. If a listing shows it twice, keep the most recently modified one
   and delete the others.

## Reading (pull)

When: at the start of every full sync's settings step (after the library
part finished), and when the settings page opens with Drive connected.

1. List the root, and download only the `foliore-settings-*.json` files of
   other devices whose `version`/`modifiedTime`/`size` changed since they were
   last read.
2. Merge every group of every file into the device's merged state.
3. Apply each group whose winning record is newer than what the device last
   applied: write its values into the device's own settings, or clear them
   when `deleted` is true. A group with a secret that the device cannot open
   (no passphrase, or a different one) is not applied at all, so the old
   values stay whole; the settings page asks for the passphrase, and the group
   is applied as soon as it is typed.
4. Push if the merged state differs from the device's file.

Settings saved before a device knew this channel have no `updatedAt`: when the
files already hold a record for that group, the record wins and replaces them;
when they hold none, the device writes its own values with `updatedAt` = now.
So the first installation to sync a setting defines it.

## In the app

- `kindleEmail` and `smtp` map to `KindleEmailPreferenceRepository`
  (`kindle_email`; `sender_email`, `smtp_host`, `smtp_port`, `smtp_username`
  and the password); `openai` maps to `AiPreferenceRepository`'s API key. The
  Gmail sending account and the provider choice stay on the device.
- The passphrase and each group's last applied `updatedAt`/`deviceId` go in
  the app's own preferences (the passphrase through `KeystoreSecretBox`).
- Pull and push run as part of the Drive sync worker, and a push is scheduled
  after the Kindle or AI settings are saved.

## In Foliore Web

- `kindleEmail` and `smtp` map to the Kindle settings (`kindle.*`, the SMTP
  password sealed with the library key), and `openai` to the OpenAI API key
  in Settings, Artificial intelligence (`ai.openai.apiKey`, sealed with the
  library key).
- The passphrase, the derived keys, the merged state and each group's last
  applied record go in the `settings` table (the passphrase and the keys
  sealed with the library key).
- The channel runs at the end of every full sync, when the settings page
  opens, and after the Kindle settings or the OpenAI key are saved or
  cleared. The passphrase is
  set in Settings, in the Google Drive section.
