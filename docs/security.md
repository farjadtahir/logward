# Encryption and tamper evidence

* [Turning them on](#turning-them-on)
* [Reading encrypted logs](#reading-encrypted-logs)
* [Checking for tampering](#checking-for-tampering)
* [Rotating keys](#rotating-keys)
* [What a line looks like](#what-a-line-looks-like)
* [Encrypted spool and fallback files](#encrypted-spool-and-fallback-files)

## Turning them on

Both are switched on per destination, so you can encrypt the local file while still sending readable logs elsewhere.

1. Create the keys:

   ```bash
   php artisan logward:key --type=encryption
   php artisan logward:key --type=integrity
   ```

2. Put them in `.env` (or your secret store):

   ```dotenv
   LOGWARD_ENCRYPTION_KEY=base64:...
   LOGWARD_INTEGRITY_KEY=base64:...
   LOGWARD_FILE_ENCRYPT=true
   LOGWARD_FILE_HASH_CHAIN=true
   ```

Encryption and integrity use separate keys, and neither falls back to `APP_KEY`, so rotating `APP_KEY` never makes old logs unreadable. If a destination asks for encryption and no key is set, the channel refuses to start rather than writing plain text.

## Reading encrypted logs

```bash
php artisan logward:decrypt storage/logs/logward-2026-12-04.log
php artisan logward:decrypt storage/logs/logward-2026-12-04.log --output=/tmp/plain.log
```

The file is streamed, so size does not matter. `--output` never overwrites an existing file and creates the new one readable by its owner only.

## Checking for tampering

```bash
php artisan logward:verify storage/logs/logward-2026-12-0*.log storage/logs/logward-fallback.log
```

The command exits with a non zero status if anything is wrong, so it can run on a schedule. It reports edited lines, lines missing from the middle of the log, lines out of order, lines signed with an unknown key, and lines with no chain fields (use `--allow-unchained` if older, unchained lines are expected).

Each PHP worker keeps its own chain (identified by a random stream id), because many workers append to one file at the same time. Verification does not need the encryption key.

## Rotating keys

Give the new key a new id and keep the old key as a previous key:

```dotenv
LOGWARD_ENCRYPTION_KEY_ID=k2
LOGWARD_ENCRYPTION_KEY=base64:NEW...
LOGWARD_ENCRYPTION_PREVIOUS_KEYS=k1:base64:OLD...
```

New lines use `k2`. Lines written with `k1` stay readable for as long as `k1` is listed. The integrity key rotates the same way with the `LOGWARD_INTEGRITY_*` variables.

## What a line looks like

```json
{"_enc":{"v":1,"kid":"k1","iv":"...","ct":"...","tag":"..."},"_chain":{"kid":"i1","sid":"9f2c41d07a3be815","seq":41,"prev":"...","mac":"..."}}
```

Encryption and the chain add roughly 300 bytes per line, so a typical 200 byte record becomes about 500 bytes on disk. In a local benchmark the two together cost about 5 microseconds per record.

## Encrypted spool and fallback files

Destination encryption covers what a destination stores. Two more switches cover the files Logward itself keeps on disk, using the same `LOGWARD_ENCRYPTION_KEY`:

* `LOGWARD_SPOOL_ENCRYPT=true` encrypts spool files. See [Encrypting the spool](delivery.md#encrypting-the-spool).
* `LOGWARD_FALLBACK_ENCRYPT=true` encrypts fallback files. See [Fallback files and replay](delivery.md#fallback-files-and-replay).
