# Troubleshooting MetaWhatsApp

[Back to the README](../../README.md) · [Setup](setup.md) · [Daily use](daily-use.md)

## Troubleshooting

| Symptom | Likely cause |
|---|---|
| Meta cannot verify the webhook | URL not publicly reachable, invalid certificate or wrong verify token |
| Meta gets 403 on webhook POSTs | Unknown `phone_number_id` or WABA, inactive account or invalid HMAC signature |
| Messages come in but replies do not go out | Error `131047` (24-hour window) or error `190` (expired token) |
| Account shows `⚠ Mailbox unlinked` | The mailbox row is missing. Deleting a mailbox no longer leaves this behind, since the channel goes with it, so expect this only after a restore or a change made straight in the database |
| Nothing gets processed | Queue worker stopped (`php artisan queue:work`) |
| **Manage → WhatsApp** gives "page could not be found" | The module's routes are not reaching FreeScout. Open `/meta-whatsapp/webhook`: if that answers, the routes are alive and the problem is elsewhere; if it also 404s, they are not. Note that `/meta-whatsapp` is a route, not a folder, so there is nothing to look for on disk, and a 404 is never written to any log, so an empty log tells you nothing |
| A fix from a module update does not seem to apply | Queue worker keeps running with old code in memory. Restarting cron does not reload it; run `php artisan queue:restart` |
| Pages 500, or the window clock never updates after a module update | A broken module asset symlink. Open **Manage → Modules** once; FreeScout repairs it automatically |

All module logs carry the `[MetaWhatsApp]` prefix.

```bash
grep MetaWhatsApp storage/logs/laravel-$(date +%Y-%m-%d).log
```

A line about a message names it by `message_fingerprint` and not by Meta's message ID, because that ID carries the customer's phone number and FreeScout's log is a place the erasure screen cannot reach. The fingerprint is `erased-` followed by the SHA-256 of the ID, the same value an erased row keeps, so it still leads to the conversation for anyone with database access (add your table prefix if you use one):

```sql
-- MySQL / MariaDB
SELECT conversation_id, thread_id, direction, created_at
FROM meta_whatsapp_messages
WHERE CONCAT('erased-', SHA2(wamid, 256)) = '<message_fingerprint>'
   OR wamid = '<message_fingerprint>';

-- PostgreSQL 11 and newer
SELECT conversation_id, thread_id, direction, created_at
FROM meta_whatsapp_messages
WHERE 'erased-' || encode(sha256(convert_to(wamid, 'UTF8')), 'hex') = '<message_fingerprint>'
   OR wamid = '<message_fingerprint>';
```

A message the module kept no row for (a group message, one with no readable sender, a failed status for a message sent from elsewhere) can only be traced through detailed logging, which records the payload as Meta sent it.

**To be e-mailed about Meta errors**, go to **Settings » Alerts**, tick `metawhatsapp_errors` under logs monitoring and choose how often. That log holds every error an administrator has to fix: a refused or failed send whose code points at the account, the number, a template or a limit, an error Meta reports for the number with no message attached (the rate limit is one), a failure for a message the module has no record of, and an account event rated as an error. Each record carries Meta's code and title, the channel and the conversation number, and never a phone number, a WhatsApp ID or a message's text. It also says when a webhook from Meta could not be processed after every attempt, with at least how many failed messages were left without a note. That record has only the channel, the count and Meta's codes; the application log says why. An error about one customer only, such as a closed 24-hour window, stays in that conversation's note. The switch for this log is on the module's settings page and is on unless you turn it off; with it off, an error Meta reports for the number with no message still shows on the channel's health panel until a send goes through or a message arrives.

## When it is not the module

Some of what stops this module working is not in the module at all: a cron that never runs, a queue driver that quietly changes what "sent" means, a directory the web server cannot write to. The settings screen now checks for these and names the ones it can find, in red when the installation cannot work and in yellow when it works with a caveat.

We would rather hand you the diagnosis than leave you guessing, which is what these checks are for. What the module cannot do is change your server: several of these are settings only you or your hosting provider can touch. If yours cannot change them, that is still worth knowing, because it moves the question from what you might be doing wrong to what the host allows.

| What you see | What to check |
|---|---|
| Nothing goes out, nothing comes in, and there is no error anywhere | The queue worker. A reply is queued, so it looks sent in the conversation and never leaves. Check that cron runs FreeScout's scheduler every minute, and how many rows the `jobs` table holds |
| It all worked, then nothing did, usually after moving server | FreeScout's `APP_KEY`. Credentials are encrypted with it, so a new key makes them unreadable. Re-enter the token and the app secret on the channel page |
| Meta will not verify the webhook | The URL has to be exactly the one the channel page prints, on https with a valid public certificate, and its domain has to match `APP_URL` |
| The channel went quiet right after detailed logging was turned on | `storage/logs` is not writable, usually after running artisan commands as root. Restore its owner. The module now refuses to switch logging on in that state instead of stopping the channel |
| Test connection reports error 60, or times out | The CA bundle or an outbound firewall on your host, not your credentials |
| Test connection or sending fails with a permission error such as `(#10) Viewer cannot access the provided Paid Message Account` or `(#200)` | The system user behind the token, not your credentials or the module. It needs the App and access to both the WhatsApp account and the Messaging account, assigned one by one in Business Settings (see the [token note](setup.md#meta-prerequisites)) |
| Sending fails with `133010`, although Test connection works | The phone number isn't registered for the Cloud API yet. Verifying it in WhatsApp Manager isn't enough: see [Register the phone number](setup.md#register-the-number) |
| Large attachments never arrive while small ones do | PHP's `memory_limit`. Incoming media is held in memory and WhatsApp accepts documents of up to 100 MB. The module now refuses an oversized file and keeps the message, rather than losing both |

If you would like us to look, the two useful things are the text of any notice on the settings screen and the module's own log lines:

```bash
grep MetaWhatsApp storage/logs/laravel-$(date +%Y-%m-%d).log
```

Please take out customer phone numbers and message text before posting them.
