# Changelog

Every release, oldest at the bottom, a few lines each. This file is the complete list
and is never pruned; the notes on the releases page tell each one properly, for
someone deciding whether to update. Kept current at every release.

## 3.11.0 (2026-12-29)

The second digit: the 24-hour window now follows the customer, across all their conversations with the same number of yours. Nothing to configure, no migration, and the FreeScout floor stays at 1.8.234. Tested on FreeScout 1.8.255 and 1.8.256, on MySQL 8.

### The 24-hour window (#117)

- **Behaviour change**: the countdown, the expired-window banner, the template send and the file job now count from the customer's last message to the sending number, whatever conversation it was filed in. They used to look only at the messages of the conversation on screen, so a conversation moved to another mailbox could show the window closed although the customer had just written to that number in another one. The customer is the person who wrote last in the conversation, the one the reply goes to, matched by phone number, or by WhatsApp ID when either message came without a number.
- As in any conversation with the window open, a template is refused there and an ordinary reply can be sent.
- In a conversation with messages from two people, the window is now that of the one who wrote last. It used to open with a message from either of them.

### Conversations deleted for good (#104)

- **Fix**: when conversations are deleted for good, the module's rows for their messages are emptied: no conversation, message or file, no phone number, no WhatsApp ID, and Meta's message ID kept only as a fingerprint. The rows stay, because the monthly figure counts them and the fingerprint stops a repeated webhook from bringing the customer back. They used to keep everything. On a database that hands out the IDs of deleted rows again after a restart (MySQL 5.7 and earlier, MariaDB before 10.2.4), a new reply could be taken for one already sent, and never leave.
- A message that a merge moved to another conversation keeps its row when the merged conversation is deleted. If the clean-up fails, FreeScout still deletes the conversation and the error goes to the log.
- Known limits: rows left by conversations deleted before this version are not cleaned yet, so on those old databases one of them can still stop a reply. The right-of-erasure screen finds them by the customer's number or ID. A conversation deleted while one of its messages is being sent can still leave a row with the number. After a deletion, another conversation of the same customer can show the window closed until they write again, because the emptied rows no longer say whose they were.

### Failed deliveries (#116)

- **Fix**: when Meta reports the same failure twice at the same moment, or the process stops half way, the agent gets one note instead of two. The mark and the note are now saved together or not at all, only one process can take the mark, and if the note fails the error record is undone with it.
- **New**: when a webhook from Meta still fails after every attempt, the administrator gets one record in `metawhatsapp_errors`, with the channel, how many failed messages were left without a note, and Meta's codes for them. The count can be short, because it misses sends whose Meta ID was not known yet. It has no phone number, message ID or conversation number. Before, only the application log said so. It follows the switch of that log, which is on unless you turn it off.
- Known limit: on a MySQL server whose messages are not in English (`lc_messages`), a deadlock at that exact moment can still leave two notes, and the queue worker should then be restarted. English is MySQL's default.

[@MarkoD](https://github.com/MarkoD) worked out most of the design of #104, merged conversations included.

## 3.10.1 (2026-12-22)

The third digit: several photos sent together no longer start with an "Unsupported message (album)" entry. Nothing to configure, no migration, and the FreeScout floor stays at 1.8.234. Tested on FreeScout 1.8.255 and 1.8.256, on MySQL 8.

- **Fix**: before the photos of an album, Meta sends an `unsupported` message whose `unsupported.type` is `album`, with error `131051` and nothing in it. It was written into the conversation as a message that could not be shown, with a warning in the log. With that code, it is now treated like the announcements of an edit or a pin: no entry, no conversation opened or reopened by it, and one `info` line in the log, which now also names the kind. The photos arrive as messages of their own, as before. With any other code, such as `131060`, where WhatsApp says it could not hand the message over, or with none, the agent is still told (#119). Reported by @MarkoD, with the payloads. Meta's documentation, as saved on 2026-11-22, does not mention albums, so this rests on those payloads.

## 3.10.0 (2026-12-21)

The second digit: the module now says when the access token cannot open the channel's Messaging account, on save and in the note of a permission error. Nothing to configure, no migration, and the FreeScout floor stays at 1.8.234. Tested on FreeScout 1.8.255 and 1.8.256, on MySQL 8.

### The Meta setup (#118)

- **New**: saving a channel, created or edited, asks Meta for the numbers of its Messaging account (`GET /{waba_id}/phone_numbers`) with the channel's access token. If Meta answers with a permission code, or with `100`, which it returns for an ID that does not exist or cannot be loaded for lack of permissions, a warning names the account, says to check the Messaging account ID and to assign that account and the WhatsApp account to the system user in Business Settings → System users → Assign assets, and then to open the channel and press Subscribe webhook. It does not need the App ID. If Meta cannot be reached or answers with another code, there is no warning. When the App ID is filled in, an invalid token, a missing permission or a token check that failed is shown instead of it, since only one warning shows per save. The warning says sending may fail rather than will, and lists the `whatsapp_business_management` permission among the things to check, because a token without it cannot list the numbers but may still send.
- **New**: Meta's permission codes, `3`, `10` and `200` to `299`, have their own sentence in the agent's note: an administrator should check that the system user behind the access token has the app and access to both the WhatsApp account and the Messaging account. Who is told does not change: the agent is still told not to send it again until an administrator has fixed the cause.
- The README says that the system user needs both accounts, in the note about the token, in a new row of "When it is not the module" for `(#10) Viewer cannot access the provided Paid Message Account`, and in the go-live checklist. Reported by @CoolR-Vasu.

## 3.9.0 (2026-12-20)

The second digit: a customer who writes with only their WhatsApp ID (BSUID) can now be answered, by reply, file and template, and every send leaves from the WhatsApp channel of the mailbox the conversation is in, with the 24-hour window counted on that channel. A send queued from another channel is refused with a note, and error 131062 has its own advice. Nothing to configure, no migration, and the FreeScout floor stays at 1.8.234. Tested on FreeScout 1.8.255 and 1.8.256, on MySQL 8.

### Replies and templates to a WhatsApp ID (#75)

- **New**: when the customer's last incoming message came with a business-scoped user ID (BSUID) and no phone number, the reply, each of its files and every template, from the expired-window banner or from the template list, now go to that ID. They used to be refused. The ID is taken from that message, never from the customer's record, and goes out as stored, never trimmed or cut. A phone number still comes first: a last message with a number goes to the number, whatever ID it also carries. As with numbers, the last incoming message of the conversation decides, whichever channel received it.
- So that a reply cannot reach the wrong person, a message from an ID no longer joins a conversation that belongs to another ID on the same customer record: it opens its own, as a message from another phone number already did. A message that carries a number or an ID the conversation already holds still joins it, and so does a message to a conversation whose messages carry no ID at all, such as history from before IDs.
- A send to an ID uses Meta's `recipient` field instead of `to`, never both, for text, files and templates. The outbound row stores the ID in `contact_user_id` and leaves `contact_phone` empty, so the right-of-erasure screen finds it. Queued jobs keep the same properties: the ID travels in the existing recipient property with an internal marker, which never reaches Meta, a column of the module's, a note or a log line.
- The check that the contact was not erased while the send waited in the queue now covers IDs too: an ID erased in the meantime is not sent, and the agent gets the usual note for an erased contact.
- **Fix**: when a contact is erased between that check and the moment a failed send is recorded, the failed row is now written without the phone number or the ID. A failure recorded with no earlier row for the send used to write the phone number back on a row the erasure screen had just cleared. This applies to phone numbers and IDs alike.
- A last incoming message with neither a number nor an ID, as after a right-of-erasure request, or with an ID made only of spaces, is still refused, with the note for no recipient.
- A failed delivery to an ID, which Meta reports without `recipient_id` or `contacts`, is matched by its message ID and gets the usual note. That needed no code change; a test now covers it.
- **New**: error `131062`, which Meta returns when a message can't be sent to a BSUID, has its own advice for the agent: "WhatsApp doesn't allow this message to be sent to a customer known only by their WhatsApp ID. Send a template of another type, or tell your administrator." The administrator still gets the error record. Meta documents the code on its business-scoped user ID page, not in its error code reference.
- The texts for no recipient now name the WhatsApp ID as well as the phone number, in English, Catalan, Spanish and Slovak: "Nothing was sent to WhatsApp: there is no phone number or WhatsApp ID to send the reply to." for a reply, "No phone number or WhatsApp ID could be resolved for this conversation." for a template, and "No WhatsApp phone number or WhatsApp ID could be found for this conversation, so a template can't be sent from here." on the banner.
- The texts for a customer known only by their ID (`not_sent_id_only`, `template_id_only`, `template_id_only_notice`) are no longer used. They stay in the language files until 4.0.0.
- If you go back to 3.8.0 with a send to an ID still in the queue, it is not sent, and the agent gets a note: 3.8.0 does not find the ID among the numbers it holds and treats it as an erased contact.

### The sending channel and the window (#103)

- **Behaviour change**: templates, the expired-window banner, the window countdown and the banner's live refresh now use the WhatsApp channel of the mailbox the conversation is in now, the one replies already used. They used to take the channel of any message row in the conversation, so after a conversation moved between two channels' mailboxes the banner could offer, and send, the old channel's templates. A conversation with module messages in a mailbox with no channel, or in an e-mail mailbox, shows no banner or countdown and offers no template, and a reply there gets the existing note that the mailbox has no WhatsApp channel, as before.
- **Behaviour change**: both window clocks, and the window checks of the template send and of the file job, now count the customer's last message to the sending channel, since Meta counts the window per business number. They used to count the last message to any channel. A conversation moved to a channel the customer never wrote to shows the window closed. Who the reply goes to does not change: the last incoming message, whichever channel received it.
- **New**: a reply, file or template still in the queue when its conversation moves to another channel's mailbox, or to a mailbox with no channel, is not sent. The conversation gets a note: "Nothing was sent to WhatsApp: the WhatsApp channel of this mailbox is not the one this message was prepared with. It is here in FreeScout, but the customer has not received it. Send it again." A template refused this way leaves a failed row, so it does not block the next template as pending. The same happens to a send queued by 3.8.0 from a channel that is not the mailbox's, which 3.8.0 could do for a template because it took the channel from any message row. A send whose own channel was deleted or switched off keeps its existing note.
- **New**: the expired-window banner now carries the channel it offered templates from, and a send from it is refused, with nothing sent, when the conversation has since moved to another channel's mailbox or to one with no channel: "The template was not sent: this conversation moved to another mailbox after the page was loaded, so the WhatsApp channel it would leave from has changed. Reload the conversation and send again if you still need to." A banner loaded before the update carries no channel and is not checked; it sends from the mailbox's channel. The template list was already bound to its channel, so after a move to another channel's mailbox it asks to be opened again.

Planned with [@MarkoD](https://github.com/MarkoD) on #75 and #103, following his proposals. He also settled that a conversation moved to another channel's mailbox is answered from the new channel instead of being refused.

## 3.8.0 (2026-12-20)

The second digit: notes, and the texts the module stores in a conversation, are written in the installation's language whoever set them off; the channel's health panel says when the access token can't be checked instead of showing a date; and the template list shows no send button on a channel whose credentials can't be decrypted. Log lines move to the level that says whether someone needs to act, an account event Meta sends again with a new time is processed once, a template that can't be queued leaves nothing behind, and a database error in the module no longer carries the customer's number, Meta's message ID or the message text to `laravel.log`. The module is now also in Slovak. A message whose database write fails on a duplicate is skipped only when it is really already stored, a template refused because the customer wrote with their WhatsApp ID only now says so, and on FreeScout 1.8.255 and 1.8.256 the dashboard no longer offers "New Conversation" for a WhatsApp mailbox. Nothing to configure, no migration, and the FreeScout floor stays at 1.8.234. Tested on FreeScout 1.8.255 and 1.8.256, on MySQL 8.

### Language of notes and stored texts

- **Behaviour change**: the module's notes, and the texts the webhook stores in a conversation, are now written in the installation's language, the one chosen in FreeScout's general settings (#90). They used to follow whatever language the worker or the agent's request was in. FreeScout's job that notifies users switches the worker to each recipient's language and does not switch it back, so the next job on that worker wrote in the last recipient's language, and one installation could get notes in several languages. The core still does this on 1.8.254 and on `master`. The module now builds each text in the installation's language and puts the previous language back afterwards, also when building the text fails.
- This covers the notes about a reply or file that was not sent, Meta's refusals with their advice, a failed delivery with its advice, a changed contact number, a contact matching several customers, and the note written when an agent changes the customer, which used to be in that agent's language. It also covers the subject of a new conversation, "Chat opened, no message yet", the placeholders for media, for a message that can't be shown and for shared contacts, the reactions, and the name the right-of-erasure screen gives an erased contact.
- What is on screen (the expired-window banner, the template list, the health panel, the messages after saving) still follows the language of whoever is looking at it. Texts already stored keep the language they were written in.

### Health panel and template list

- **Fix**: when the access token or the app secret can't be decrypted, the health panel's access token row now says "Can't be checked: the credentials can't be decrypted. See above." (#95). It used to show the expiry date or state stored from the last check, for credentials the module can no longer use, and could show it as about to expire. Nothing is written to the database: put the old `APP_KEY` back and the real state shows again at once. A new token saved next to a secret that still can't be decrypted gets the same line.
- **Fix**: the template list checks that both the token and the secret can be decrypted before it lists anything (#87). With a readable token and an unreadable secret it used to list the templates with send buttons that every send then refused. It now shows the credentials message, the administrator's or the agent's, with no template and no send button, as it already did when the token itself could not be read.
- **Fix**: when a channel is deleted and Meta refuses to stop sending its events, the reason added to the message on screen is now escaped and cut to 300 characters (#87), the same as the token check. FreeScout shows that message as HTML. Meta's error message and the number's verified name in the messages after testing the connection, subscribing to webhooks or creating a channel are now escaped and cut the same way.

### Log levels

- Lines in FreeScout's log now sit at the level that matches what they ask of an administrator (#102). At `APP_LOG_LEVEL=error` you now also see, as errors: an incoming webhook whose channel was deleted or switched off after it arrived and before it was processed (one refused on arrival is still a warning), a message event dropped because it had no `phone_number_id` or because the channel has no mailbox, an error record the module could not write, and a WhatsApp number or ID that could not be added to a customer because another customer holds it. These were warnings.
- The line written for every incoming webhook and two of the three lines for a number or ID change with nothing to move (neither identifier on the message; old and new the same) are now debug, no longer info. The third, when Meta did not have the previous identifier, stays info. An account update from Meta with no event name is now a warning, no longer info. A second, different error code from Meta for the same message no longer gets a line of its own: the failed delivery's error line now carries the earlier code as `previous_code`.
- **Fix**: when the module could not store Meta's error code on the message, the agent's note about the failed delivery was never written, even after every retry (#102). The failure line and the error record are now written first. If storing the code fails, one error line says so, without Meta's message ID, and the note is still written once.
- `docs/personal-data.md` now says that the normal log carries no phone number, no Meta message ID and no WhatsApp ID at any level, `debug` included, and that the full payloads go only to `metawhatsapp-debug-*.log`. It also says where that stops: an error the database raises in FreeScout's own code, outside the module's jobs, pages and hooks, is still reported by FreeScout with the values of its statement.

### Templates and sends

- **Fix**: a template refused because the customer's last message came with their WhatsApp ID only now says so (#113). The expired-window banner said the contact had no phone number on file, and a send from the banner or the template list was refused as having no number that could be resolved, which misled agents who could see a number on the customer's card. The banner now reads "The customer's last message came with their WhatsApp ID only, not a phone number, and this module needs the sender's phone number to send a template. You can send one once a message from the customer arrives with their phone number." The notice for a conversation where no number could be found is shorter and, in English, Catalan, Spanish and Slovak, no longer claims the contact has none: "No WhatsApp phone number could be found for this conversation, so a template can't be sent from here." Which sends are refused does not change.
- **Fix**: when a template could not be put on the queue after its audit thread was written, the agent got an error page and the thread stayed with no job behind it. Templates in that conversation were then blocked as pending for up to ten minutes and the thread was called unconfirmed afterwards. The job is now queued before other agents' pages are told about the template. If queueing fails, the audit thread is deleted and the conversation's thread count, last reply, preview and the other columns the thread changed are put back as they were (when another thread arrived in between, only the count and a preview still showing the template are corrected). An error line with the conversation and thread ids and no number is logged, and the agent is told the template was not sent because it could not be queued, and asked to try again; nothing blocks sending it again. If even the deletion fails, a second error line says so and templates stay blocked until the thread ages out. One rare case stays open: a queue that stored the job but reported a failure. A worker that takes that job in the moment before the thread is deleted sends the template, and the agent's retry can send it a second time.
- **Fix**: when a send failed and the module could not update the row it had written for it, the database's error carried the customer's phone number to `laravel.log`. It is now thrown on as another error that keeps only the database error's class and code.
- **Fix**: when a job could not be put on the queue (an incoming webhook, a reply, or the text or a file of a reply), the database's error carried the job, with the customer's number in it, or for a webhook Meta's whole payload, to `laravel.log`. It is now thrown on as another error that says what could not be queued and keeps only the class and code. Nothing else changes: Meta still gets an error and sends the webhook again, and the reply's job still fails.
- **Fix**: any failed query of the module could carry the customer's number, Meta's message ID or the message text to `laravel.log`, because the database's error spells out the statement with its values and FreeScout's handler writes it whole. A review listed ten such queries (a status looked up by message ID, the number checked before every send, a number change, customer matching, the right-of-erasure search), and any query keyed by one of those values could do it. So the change sits at the module's doors: the four jobs, including the step that runs when their retries are over, the module's pages and webhook, the module's check on FreeScout's new-conversation pages, and every hook the module adds to FreeScout. A database error leaving one of them becomes another error that keeps the class, the SQLSTATE, the driver's error number and the module file and line where the query was made, without the values and without the original error. A lost database connection is still named as one, so the queue worker still stops on it instead of running on a dead connection. While one of those doors is open, any other error raised in the module, on PHP 7.4 and later, is logged without the arguments of the calls that led to it, which could hold a number; PHP 7.1 to 7.3 have no switch for that. The checks inside that read the database's error (a duplicate delivery, a busy template lock) see it as before, and a job is retried as before. When a deleted channel's events cannot be stopped because of a database error, the reason logged and shown on screen is described the same way. An internal guard fails if a new job, route group or hook skips the door. What FreeScout's own code writes outside the module is not covered.

### Webhook

- **Security fix**: an incoming message whose database write fails because of a duplicate is now skipped only when the message is really already stored. Both places that handled a duplicate treated any MySQL duplicate error as Meta sending the message again and ended quietly, but the write also covers the customer, its channel, the conversation and the thread, so a duplicate on one of those lost the message with nobody told and no retry. PostgreSQL's duplicate error was not recognised at all, so a real repeat there failed the job. Now a duplicate ends quietly only when it is recognised as one, on MySQL or PostgreSQL, and the message is found recorded afterwards. Anything else is tried again, and the log gets no message text, number or message ID. Reported by [@MarkoD](https://github.com/MarkoD).
- **Fix**: an account level event that Meta sends again with a different time is now processed once (#58). The module already answered a second copy within ten minutes without processing it, but it told copies apart by their time too, so a copy with a new time counted as new. The time is no longer part of what makes two copies the same.

### Languages

- **New**: Slovak. The module's screens, notes and messages, the README, the contribution guide, the security policy and the code of conduct are now also in Slovak, reviewed by [@MarkoD](https://github.com/MarkoD). The screenshots stay in English for now.

### FreeScout 1.8.255 and 1.8.256

- **Fix**: on FreeScout 1.8.255 and 1.8.256 the dashboard no longer offers "New Conversation" for a WhatsApp mailbox. Those versions show it on any mailbox with an outgoing mail method, and the module refuses a conversation started from there.
- **Fix**: on 1.8.256, with the large "New Conversation" button hidden for a WhatsApp mailbox, the mailbox settings button in the sidebar keeps its normal shape, the one the core gives it when there is no such button beside it.

### Documentation

- The README no longer says that a reply written while the channel is inactive goes out later (#111). Since 3.5.0 it stays unsent, and the note asks the agent to send it again once the connection is back. The README now says so.
- A rare case in the reply hook is now documented in the code, and not changed (#114). The text of a reply could reach the customer twice if the hook runs twice in the moment between putting the text on the queue and its job starting. Measured, that is very unlikely. A text that failed is not sent again later as the caption of a file.

Reported by [@MarkoD](https://github.com/MarkoD) in #90, #95, #102, #87, #58, #111, #113 and #114, who also proposed the shape of the #90 and #95 fixes.

## 3.7.2 (2026-12-20)

The third digit: a reply or template is refused when the customer's last message came with a WhatsApp ID only, instead of going to the number on their record, and the blue ticks work again after a conversation moves mailbox. A reply, file or template goes out once when two runs of the same send overlap, a send Meta accepted but the module could not record now tells the agent, and the customer's phone number stays out of `laravel.log` in those cases. Nothing to configure, one migration that only adds a column and its unique index, and the FreeScout floor stays at 1.8.234. Tested on FreeScout 1.8.253, 1.8.254 and `master`, all on MySQL 8.

### Replies and templates

- **Behaviour change**: when the customer's last incoming message came with their WhatsApp ID (BSUID) only and no phone number, the reply and every template are now refused, whether or not the customer was changed (#76). Until now the customer's record decided, so a record with one number got the reply even though nothing tied that number to the person who wrote. The reply gets its own note: "Nothing was sent to WhatsApp: the customer's last message came with their WhatsApp ID only, not a phone number, and this module only sends to phone numbers so far. Your reply is here in FreeScout, but the customer has not received it. Send it again once a message from the customer arrives with their phone number." It also gets its own line in FreeScout's log, at error level. A template, from the expired-window banner or from the template list, is refused as having no phone number, and the banner shows its existing notice for a contact known only by their WhatsApp ID, with no send button. Agents will see more refusals than before, also in conversations where nobody changed the customer.
- When the customer was changed during the undo delay and the last incoming message carries only a WhatsApp ID, the note is the WhatsApp ID one above, no longer the one saying the customer was changed.
- A last incoming message emptied by the right-of-erasure screen, with neither a number nor an ID, is refused with the usual note for a contact with no phone number, whatever the customer's record holds.
- The texts for a customer with several numbers no longer ask the agent to leave only the right number on the record, which nothing in FreeScout lets an agent do (#76). The reply's note says to send it again once the customer writes again from the number to use. The template refusal and the expired-window banner say that, once the customer writes again from that number, they can be answered there: with a normal reply while their 24-hour window is open, or with a template after it closes. The several-numbers case is now reached only by a conversation with no incoming message, so its note and log line, which say the conversation has no incoming message, are now always right.

### Template picker

- The message at the top of the page names a refused field as the picker labels it (#92): "Header", "Variable 1", or the variable's name, such as "first_name", instead of `{{1}}` or `{{first_name}}`. A link button's field is still "the link". The picker and the message now take the label from the same place.
- A value made only of spaces now marks its field when the form comes back (#92). The message is still "Fill in every field before sending.", and nothing is written under the field.

### Read receipts

- **Fix**: after a conversation was moved to another WhatsApp mailbox, the customer's last message was no longer marked as read, so the blue ticks stopped (#103). Broken since 3.5.0, when replies started leaving through the mailbox the conversation is in when they go out. The reply leaves through the account of the mailbox the conversation is in, and the read receipt went through that account too, which Meta refuses for a message another account received; the error is ignored on purpose, so nothing showed. The read receipt now goes through the account that received the message. When that account has been deleted, is switched off or has unreadable credentials, nothing is marked and the reply still counts as sent, and nothing thrown while marking can make the job fail or send the reply again.

### Sending once

- **Fix**: a reply, a file or a template could go out twice when two runs of the same send overlapped (#98). A send held its place with a temporary message ID, and that ID was replaced by Meta's once Meta accepted the send, which freed the place for a second run that started meanwhile. The row now keeps the reservation in a new column, `send_key`, with a unique index, for as long as the row exists. A run that finds the place taken ends without sending. It took two queue workers, or a worker that stalled and had its job picked up again, to get there; FreeScout's own scheduler runs one.
- **Fix**: the customer's phone number could reach `laravel.log` when two runs of the same reply raced (#98). The run that lost threw the database's duplicate-key error, and its text carried the number. It now ends quietly, with a debug line holding the account, thread and attachment ids and no number. Any other database error on that insert is rethrown with the number left out.
- **Fix**: two more places could put the customer's number in `laravel.log` (#98, #77). When two runs of one reply both failed before their row was written, the second insert hit the unique key and its error spelled out the number; that run now ends quietly with a debug line, since the other one recorded the failure and writes the note, and any other error on that insert is rethrown with the number left out. And when putting a job back on the queue failed after Meta had accepted its send, the queue's insert error, which carries the serialized job, was logged; it is now rethrown as another error without the previous one, so only its class and code reach the log.
- **Fix**: the reply hook no longer puts the text in the first file's caption when the text already has its row from an earlier run that saw no file (#98).
- **Fix**: when Meta accepted a send and the module then failed to record it, the job threw an error whose text carried Meta's message ID, which carries the number, and the agent was told nothing (#77). The job now logs one error line (account, thread, attachment and row ids, and the error's class and code when it is a database error; no number and no Meta ID), is released for 65 seconds, and does not send again. The retry finds the row still unconfirmed and writes the existing note: "The module could not confirm whether this reply reached the customer..." If it was the last attempt, the worker marks the job failed on its next pickup and the note is written there instead, once.
- **Fix**: two template sends for the same conversation at the same instant, from two agents or two forms, could both go out (#91). The template send now checks for a pending template and writes its audit thread inside one transaction that first locks the conversation's row. The second send waits for the first, finds it pending and is refused as before. The push to other agents' screens and the queued job now happen after the commit.
- A new text, when a template send finds the conversation busy (#91), for example while a customer change holds its row, and the wait runs out: "The template was not sent: someone else was changing this conversation at the same moment. Please try again." The log gets a warning with the conversation id. Nothing was written or queued, so sending it again is safe.

### Database

- One migration adds `send_key` (nullable, 100 characters) to `meta_whatsapp_messages`, with a unique index, and only adds: rows that exist keep it empty, since filling it could stop the migration on two rows the bug had left for one reply. FreeScout applies it on update. It is reversible, and it also adds the index when the column was already there from a migration that stopped halfway.

PostgreSQL is covered by code for the duplicate key and the lock, but our tests ran on MySQL 8 only.

Reported by [@MarkoD](https://github.com/MarkoD) in #76, #92, #103, #98, #91 and #77.

## 3.7.0 (2026-12-05)

The second digit: an agent notices the template picker naming the field it
refused and the part it cannot send, and a reply's number is now chosen from
the conversation as it is when the reply goes out. Nothing to configure, no
migration, and the FreeScout floor stays at 1.8.234. Tested on FreeScout
1.8.253, 1.8.254 and `master`.

### Replies

- **Fix**: a reply in a conversation with no incoming message went to the number on the customer's record, not the number the conversation is held with (#76). Deleting a channel removes the module's record of its messages, so its older conversations have none. If an agent had then changed the customer, the reply was refused because the new customer had several numbers, or went to the new customer's only number. A conversation with no incoming message now answers the number it is held with (the core's `conversations.channel_id`, which exists from FreeScout 1.8.253 and which this module writes from 3.2.0). A conversation with incoming messages answers the number of the last one, as before. When the last one carries only a WhatsApp ID (BSUID), the held number is not used, because the inbound path does not compare it with a sender that has no number, and the customer's record decides as before.
- **Fix**: a customer changed during the undo delay could send the reply to the previous customer's number (#76). The reply hook read the customer from the copy of the conversation queued when the agent pressed send. It now reads the conversation as it is when the reply goes out. When neither the last incoming message nor the held number gives a number and the customer is no longer the one in the queued copy, the reply is not sent, and the agent's note says: "The customer was changed while this reply was being sent, so it was not sent. Send it again if it should still go out." A customer attached during the delay to a conversation that had none counts as a change. **Behaviour change**: when the last incoming message of a conversation carries only a WhatsApp ID and the customer was changed during the undo delay, the reply is now refused with that note instead of going to the previous customer's number.
- The reply hook asks `Support/ReplyRecipient.php` for the number, and a test fails if the hook decides it on its own again. On FreeScout 1.8.234 to 1.8.252, which have no `conversations.channel_id`, there is no held number, and the rest of the rule applies.
- **Behaviour change**: a template now goes to the number a reply would go to (#76), from the expired-window banner and from the template list alike. It used to go to the newest number recorded in any message of the conversation, incoming or outgoing, so when the last incoming message carried only a WhatsApp ID and the customer had been changed, it could go to an earlier number the reply no longer used. The number is now chosen by `ReplyRecipient`, with the conversation as it is when the template is sent: the number of the last incoming message, the held number when nothing ever came in, and otherwise the customer's record. A record with several numbers refuses the send with "No template was sent: this customer has more than one WhatsApp number on their record and the conversation does not say which one to write to. Leave only the right number on their record.", and in that case the expired-window banner, when it offers templates at all, shows no send button and says: "This customer has more than one WhatsApp number on their record and this conversation does not say which one to write to, so a template can't be sent from here. Leave only the right number on their record." A record with no number refuses it. That is new in one case: a conversation whose only number was on outgoing messages, with nothing held and no number on the record, used to send to that number. A test fails if the controller or the banner reads the number on its own again.
- **Behaviour change**: "Change Customer" now picks the conversation's identifiers in the same order as the reply (#76). Both read the number through one method, `ConversationIdentity::answeringNumber()`, and a test fails if either reads the held number on its own again. When the last incoming message carries only a WhatsApp ID, the change moves that ID alone, no longer also the number of an earlier message, and on FreeScout 1.8.253 and later it empties `conversations.channel_id` instead of leaving that earlier number there. Changing the customer back moves the ID back and leaves the column empty. A last incoming message with neither a number nor an ID, as after a right-of-erasure request, moves nothing, whatever the column holds.

### Template picker

- A refused value now says which field and why (#92). "A field is too long or has characters that can't be sent" is replaced by the field and the reason: too long, with the maximum, or characters that can't be sent, such as tabs, line breaks or more than four spaces in a row. In the message at the top of the page, a header or body field is named by its variable, such as `{{1}}`, and a link button's field is "the link", with a reminder that spaces and accented letters count as more than one. When the form comes back, that field is highlighted, and the same reason is written under it with the label the picker shows, such as "Button: Track order" or "Variable 2", so two link buttons can be told apart. Both happen in the refused template's form only. An empty field still gets "Fill in every field before sending."
- A template the picker cannot send names the part in words an agent understands (#92), for example 'This template has a "Copy code" button, which can't be sent from here yet.', instead of Meta's internal name in parentheses. Named parts: "Copy code" and one-time password buttons, WhatsApp Flows, product catalogue buttons, carousels, limited-time offers and product headers. Any other part gets "This template has a part that can't be sent from here yet." Administrators see Meta's name for the part when they point at the line; agents do not.
- **Fix**: a variable made only of digits with a leading zero, such as `{{01}}` or `{{007}}`, got a field, and `{{1}} and {{01}}` got one field for two variables (#101). Such a template is now listed with the reason and no send button, whether the variable is in the header, the body or a link button. Whether Meta accepts one is not known. A variable with any other character, such as `{{1a}}`, is still a named one.
- **Fix**: a header whose fixed text already filled Meta's 60 characters, or a link button whose fixed part already filled its 2,000, got a field limited to one character, and any value would have gone past the limit (#101). Such a template is now listed with the reason.
- When Meta refuses a template send with one of five template errors (132000, 132001, 132012, 132015 or 132016), the agent's note now says the template may have changed in WhatsApp Manager since it was offered, to send it from the template list as it is now, and that another template is needed if it is no longer there (#83). The sentence reads the same whether the error comes from the template list or from the expired-window banner. These codes used to say not to send it again until an administrator had fixed the cause. The administrator still gets the error record, which now marks the codes as known.
- **Behaviour change**: after the first template send, the browser holds back every template form then on the page, not only the one that was clicked (#91). The server's check is per conversation, so a quick click on a second template of the same page now stops in the browser too. A form drawn later, such as a redrawn expired-window banner, is not held back by the browser; the server refuses it while the first template is pending. Two sends reaching the server at the same instant are still open in #91.

### FreeScout 1.8.254

- Comments and `docs/personal-data.md` now say what 1.8.254 changed: a customer merge moves the absorbed customer's channel rows itself, so the module's merge listener finds none left there, and the module card runs a root-relative image path through `asset()`. The module keeps its icon as a data URI because it still supports 1.8.234.
- `docs/personal-data.md` no longer says that FreeScout's log carries phone numbers or Meta's message ID, or that it receives the detailed log's payloads at debug level: both stopped in 3.3.0 (#71), and the document had not caught up. Pointed out by [@MarkoD](https://github.com/MarkoD) on #102.

### Documentation

- The README now asks administrators not to onboard to the Marketing Messages API until the module sends through it (#100), with Meta's pages for each reason: onboarding brings nothing yet, Meta shares message activity by default after it, and on an onboarded account `disable_marketing_messages_on_cloud_api` turned on makes every marketing template sent from FreeScout fail with 131063.

Reported by [@MarkoD](https://github.com/MarkoD) on #76, #83, #91, #92, #100 and #101.

## 3.6.0 (2026-12-04)

The second digit: the template picker now sends the templates WhatsApp
Manager builds with named variables, and a send it refuses keeps what was
typed. Nothing to configure, no migration, and the FreeScout floor stays at
1.8.234. Tested on FreeScout 1.8.252, 1.8.253 and `master`.

- A template with named variables built in WhatsApp Manager could not be sent from the picker (#83, #85). Manager names the header and body variables but writes a link button's variable as `{{1}}`, so the template mixed names and positions and was listed with the reason; a named header was refused on its own too. A link button's `{{1}}` no longer counts in that check, a header takes a named variable, and a value carries `parameter_name` exactly when its key is a name: the header and body values with it, the button's `{{1}}` without, as in the send Meta accepted. A header value sent without its name is what Meta refused, with `(#100) Invalid parameter`. Every other template 3.5.0 could send builds the same payload as before, and a picker page opened before the update still sends it.
- A header holds exactly one variable: `{{1}} - {{1}}` is now listed with the reason. A template with two link buttons, one `{{1}}` and one named, stays blocked as before: Manager cannot build one, and nobody has seen Meta's answer to it.
- A send the server refuses from the picker keeps the values typed (#92). They come back only in the form of the template that was refused, and only when the signed description sent with the form belongs to the same account and conversation, names the same template and language, and matches the template's current fields exactly. Only text values are put back, escaped. The expired-window banner does not keep values.

Reported by [@MarkoD](https://github.com/MarkoD) on #83, #85 and #92, who also tested the Manager case on a real account.

## 3.5.0 (2026-12-03)

The second digit: a channel switched back on no longer sends the replies
refused while it was off, and the channel's health panel shows two new
states for the access token. Two additive migrations, both reversible, and
3.4.0 keeps working on the new schema. The FreeScout floor stays at
1.8.234. Tested on FreeScout 1.8.252, 1.8.253 and `master`.

### Replies

- **Fix**: an earlier agent reply with no send record went out again the next time an agent wrote in the conversation (#89). The core hands the reply hook every message thread of the conversation, and the hook sent each published reply without a row. So deleting a channel and creating it again resent the agent's whole history in older conversations, and a reply refused because the channel was off, the customer had no number or had several numbers went out late with the next one. The hook now sends only the reply the event is for, the first thread the core passes. Texts, files and captions are sent as before.
- A reply refused because the channel is off no longer goes out by itself when the channel is back. The agent's note now says so and asks for the reply to be sent again once the connection is back; the send jobs use the same note. No failed row is written, since nothing would send the reply again.
- A chat conversation of another module moved into a WhatsApp mailbox is no longer answered over WhatsApp. A conversation with no channel, which every conversation made before 19 August 2026 is, is still ours, so its replies still go out.
- **Fix**: the hook took the channel from the mailbox the conversation was in when the agent pressed send, not when the worker ran (found by our review). A conversation moved to another WhatsApp mailbox during the undo delay went out on the old number, and a reply in a mailbox whose channel had been deleted was dropped with no note and looked delivered. The channel is now read from the conversation as it is when the worker runs, and a WhatsApp conversation in a mailbox with no channel gets a note asking for the reply to be sent again once a channel is set up. Conversations made since 19 August 2026 carry the channel that says they are WhatsApp. An older one gets the note when its customer has a WhatsApp number, which deleting a channel keeps; one with neither may be another module's chat and is left alone. A WhatsApp conversation moved into a mailbox with no WhatsApp channel gets the same note, whose wording speaks of a deleted channel.

### The access token

- **Fix**: a token check Meta refused said nothing, and the health panel then said "Does not expire" (#88). The check now shows Meta's message on the page, cut and escaped, and logs a warning with the channel, Meta's code and Meta's message, and nothing else. A new column, `token_checked_at`, records the last check Meta answered: "Does not expire" is shown only next to it, and without it the panel says the token is not confirmed with Meta yet. Rows that already had an expiry date are marked as checked when they were last saved; a channel with an App ID and a permanent token shows "not confirmed" until it is saved once.
- **Fix**: a token Meta answered as not valid was stored like a good check, so after one warning the panel said "Does not expire" for good (#94, found by our review). A new column, `token_invalid_at`, is set when Meta says so and cleared by the first check that finds the token valid, or by a refused check. The panel then says the token is not valid and asks for a new one, before any date.

### Smaller fixes

- An agent who meets a channel whose credentials cannot be read is asked to call an administrator, not sent to the channel's settings, which only an administrator can open (#87). The expired-window banner of such a channel says what to do, in the agent's or the administrator's version, instead of showing template buttons that could only be refused.
- A template marker with spaces inside the braces, such as `{{ name }}`, is kept as plain text by Meta, but the picker offered a field for it and the send was refused (#83). Such a template is now listed with the reason and no send button, and so is one that repeats a positional variable (`{{1}} ... {{1}}`), which WhatsApp Manager refuses like a repeated name. An internal guard keeps the marker pattern in one place.
- A reinstatement whose ban state came with spaces around it was filed as an error (#66). The ban state is now trimmed like every other value the account events map to a severity.

Most of the points above were reported or reviewed by [@MarkoD](https://github.com/MarkoD) on #66, #83, #87, #88 and #89.

## 3.4.0 (2026-12-02)

The second digit: the template picker changes what an agent sees and fills in,
and template sends now wait for each other across agents. Nothing to
configure, no migration, and the FreeScout floor stays at 1.8.234. Tested on
FreeScout 1.8.252, 1.8.253 and `master`.

### The template picker

- **Fix**: templates with named parameters (`{{first_name}}`) showed no field in the picker and were sent without their values (#83). The picker now reads `parameter_format` and the markers themselves, labels each field with Meta's name for it, and sends `parameter_name` with each value. A positional template whose variables are all in the body sends exactly the payload it sent before.
- **Fix**: the picker read only the first 100 entries of `message_templates`, one per template and language, and filtered the approved ones afterwards (#84). It now asks Meta for approved templates only and follows the `after` cursor, up to 10 pages (1,000 entries) or 15 seconds, whichever comes first; each page gets only the time left, so the picker answers before the web server gives up. The next page is always built from our own URL: the `paging.next` URL in Meta's answer is never requested, so the access token cannot be sent anywhere else. When the list stops at either limit, or Meta stops answering or returns a cursor it cannot follow, the picker says the list may be incomplete and how many pages it read. A complete list is kept for 120 seconds per channel; **Refresh list** reads it again, and a refresh that fails keeps the list already read. A first page that takes more than 15 seconds now gives an error instead of a long wait.
- **Fix**: a text variable in the header and the variable of a URL button were sent empty (#85). Each now has its own field. A URL button's value is percent-encoded and measured against Meta's 2,000-character URL once encoded. In a named template the URL variable is named too, and is sent with `parameter_name`, as Meta's own example does. Meta's example for each field is shown only as a placeholder and is never filled in, signed or sent.
- Templates the picker cannot fill are listed with the reason and no send button (#85): a media or location header, a named variable in the header (not confirmed against Meta yet), a button type other than URL, quick reply, phone number or voice call, a component the picker does not know, and variables it cannot read reliably (a repeated name, a gap in the numbering, named and positional mixed, or a marker it does not recognise).
- The picker's form carries a signed description of the template, bound to the channel and the conversation and valid for 12 hours. The server sends only that template, accepts exactly its fields, and checks every value for length and for control characters before anything is queued. A picker page opened before this update cannot send and asks to be opened again.

### Sending a template

- **Fix**: a second template could reach the same customer (#86). The server refused one for 60 seconds after the previous, but a queue that ran late let a second agent send while the first job still waited, and both went out. A template now stays pending until Meta has accepted it and 60 seconds have passed since it was sent, or for at most ten minutes while Meta has not answered; a template Meta refused is not pending, so the agent can send again at once. After ten minutes an unanswered template no longer blocks, and the banner and the picker say it is unconfirmed, even if a newer template failed since; a template job that has not started within nine minutes is not sent, so a send in progress is over before another is allowed, and leaves a note asking the agent to check and send it again. One rule decides it for the server, the banner and the picker, and an internal guard fails if a second copy appears.
- Other agents see a template without reloading: the audit note is pushed to their open pages through FreeScout's realtime updates, and their send buttons wait, saying who sent it and when. While Meta has not answered, an open page asks every ten seconds, so the buttons come back without a reload.
- **Fix**: the send buttons of the picker and of the expired-window banner never disabled on click, because FreeScout's Content-Security-Policy blocks inline event handlers (#86). The handler is now a script of the module, and an internal guard fails if a view carries an inline handler again. A page restored by the browser's back button gets its buttons back.
- **Fix**: a template the banner could not send said nothing: the conversation page reloaded and the agent did not know why. Every refusal now shows on the page.
- A template job carries its components inside an existing property, so a worker still running 3.3.1 after a downgrade refuses it with a note and sends nothing, on any PHP version. A new property would have made PHP 8.2 fail to unserialize every template job, with no note to the agent. No job gains a property in this release.
- The values in the audit note of a template send, and the static template's label, are escaped. FreeScout's purifier already stopped scripts, but a remote image survived.

### Credentials and the token check

- **Fix**: a channel whose stored credentials cannot be decrypted with the current `APP_KEY` gave a 500 on the picker, **Test connection**, **Subscribe webhook** and saving the channel, and both template actions said "Template sent" before the job failed (#87). Each now shows that the token and secret have to be entered again; saving still saves, which is how the administrator fixes it. A text, media or template job that meets such credentials fails at once with a note saying so, instead of three retries and a generic note, and an inbound file from such a channel arrives with the missing-file notice instead of stopping the message.
- **Fix**: the token check sent the app token, which contains the App Secret, in the URL of `debug_token` (#88). It now goes in the `Authorization: Bearer` header, as Meta's own example does, and only the token being checked stays in the query. Reported by [@MarkoD](https://github.com/MarkoD) on #81.

Most of the points above were reviewed or proposed by [@MarkoD](https://github.com/MarkoD) on #83 to #87.

## 3.3.1 (2026-12-01)

The third digit: fixes to what 3.3.0 already did, and nothing to configure.
The FreeScout floor stays at 1.8.234. Tested on FreeScout 1.8.252, 1.8.253
and `master`, which already carries the core's own fix for merges (#5863),
expected in 1.8.254.

- **Fix**: a closed conversation that a failed reply brings back to Active now counts in the sidebar (#80, found by [@MarkoD](https://github.com/MarkoD)). The core's `setStatus()` moves a conversation to its folder but recounts nothing, and the folder counts the sidebar shows only change when the mailbox recounts. The module now fires the core's `ConversationStatusChanged`, as FreeScout does after an agent changes a status, so the core's own listener recounts. The event carries no user, so no agent is named as the one who reopened it. A recount that throws is logged and costs neither the note nor the agent's notification (found by our review before release).
- The health panel's last delivery status is in the viewer's language for every status (sent, delivered, read, failed), not only for *not confirmed yet* (#77, [@MarkoD](https://github.com/MarkoD)).
- Three texts said more than the code does (#60, [@MarkoD](https://github.com/MarkoD)). The help for *Keep customer identifiers in audit records* now says that switching it off keeps the identifiers already written until the log is cleared. The erasure receipt says an administrator clears that whole log, because FreeScout cannot delete one row there. `docs/personal-data.md` says that any user who can see a customer can edit its phone list, not only an administrator.
- `docs/capability-matrix.md` said that subscribing to Meta's webhook enables every field. It enables none: each field is enabled for the app in Meta's App Dashboard (#81, [@MarkoD](https://github.com/MarkoD)). Three code comments said the same and are corrected.
- The Spanish strings now address the reader as *vosotros* throughout, like the Spanish README. Ten had used *usted* and two *tú*. An internal guard fails if one of those forms comes back.
- Two merge tests asserted the old core's behaviour and failed on `master`. They now ask the core what its merge does instead of reading its version number, which `master` still reports as 1.8.253. The module's behaviour is unchanged; removing its merge workaround is tracked on #79.

## 3.3.0 (2026-11-30)

The second digit moves for what an administrator sees: a new log,
`metawhatsapp_errors`, with its own switch on the module's settings page, a new
row on the channel's health panel, and **Change customer** now moving the
WhatsApp number with the conversation. The FreeScout floor stays at 1.8.234,
nothing already configured changes meaning, and no stored data changes meaning
either.

Two things to know before updating. If you run 3.2.0, update this module before
you update FreeScout past 1.8.253: the next core removes a column 3.2.0 still
reads. And a reply whose answer from Meta never came is no longer retried on its
own: the agent is asked to check with the customer instead, so a brief overload
at Meta that used to recover silently now shows up as a note.

### FreeScout after 1.8.253

- **Fix**: the release of FreeScout after 1.8.253 removes the `customers.channel_id` column, and this module still read and wrote it (#78). On that core the right-of-erasure screen failed at the search and rolled back every erasure, so a request could not be answered, and every customer merge involving WhatsApp logged that the identifiers could not be moved, which was false: they had moved, and only the flag that lists a customer's channels was left unset. A fresh install of the module on that core also stopped at a migration from August 2026 that named the same column. The module now asks the database whether the column is there, rather than trusting the version number, because FreeScout's updater replaces the files before it runs the migrations. On the newer core the merge sets the flag as the core now defines it, `customers.channel` alone, and the erasure has nothing to clear on the customer record, since that flag no longer holds a number. If setting the flag ever fails, the log now says that step, and not that the identifiers stayed behind. Tested on FreeScout's `master`, 1.8.253 and 1.8.252. **If you run 3.2.0, update this module before you update FreeScout past 1.8.253.** Found by [@MarkoD](https://github.com/MarkoD), the day the change reached the core's `master`.

- **Fix**: the module assumed FreeScout keeps a WhatsApp ID in 64 characters, which is true up to 1.8.253 and not after it, where the core widened the column to 191 at our request (#75, freescout-help-desk/freescout#5860). On a widened core it would have gone on refusing every business-scoped ID longer than 64, though Meta documents them up to the country code, a period and 128 characters. It now measures the column. On a core that cannot hold the ID, a customer known only by it still cannot be reached, and that is now said where it can be acted on: an error in the log, and a record in the new `metawhatsapp_errors` log that says the message is lost and that updating FreeScout fixes only the ones after it. The record does not say who wrote, so that no WhatsApp ID ends up where the erasure screen cannot reach, and the settings page says what that costs. Agreed with [@MarkoD](https://github.com/MarkoD) on #75.

### Requests to Meta

- **Fix**: the module ignored FreeScout's proxy and timeout settings (#72). On an installation whose outbound traffic must go through `APP_PROXY`, every request to Meta went direct and failed: nothing could be sent, no media downloaded, the template list and the connection test failed, and the administrator saw a connection error with nothing pointing at the proxy. Every request now starts from the core's own defaults, `APP_PROXY`, `APP_CURL_TIMEOUT` and `APP_CURL_CONNECTION_TIMEOUT`, the way the rest of FreeScout's traffic does. The send and the read receipt, the two calls a queue worker makes on every reply, keep their own 15-second bound; file transfers, which had 30 seconds for up to 100 MB, now take the administrator's value. Certificate checks stay on even where `APP_CURL_SSL_VERIFYPEER` turns them off for the rest of FreeScout, because every request carries the channel's access token. Two consequences to know: behind a proxy that inspects TLS with a certificate of its own, add that certificate to the server's trust store, since switching `APP_CURL_SSL_VERIFYPEER` off does not reach this module; and a slow line moving large files may need `APP_CURL_TIMEOUT` raised above its default of 40 seconds. Found by [@MarkoD](https://github.com/MarkoD) reading FreeScout's module development guide.
- The module's alias is defined once, as the same guide asks, and its scripts take their public path from the core instead of a path written out.
- **Fix**: a reply Meta had already accepted could reach the customer two or three times (#74, #77). The record of a send was written after Meta's answer, and the check that stops a second send reads only that record, so anything that failed in between left nothing to find and the worker sent the message again: an exception after the call (#69 was one), a worker stopped half-way, a connection that timed out after the request had left, and a 5xx from Meta. The record is now written before the call, as *sending*, and settled once Meta answers. When the request left and no clear answer came back, the reply is not sent again on its own: the agent gets a note saying the module could not confirm it and to check with the customer first, and the channel's health panel says *not confirmed yet*. The same happens when a retry finds a send that an earlier run started and never saw finish, such as a worker stopped half-way, once it is old enough that no run can still be waiting on it. If Meta did deliver it, its status webhook names the record through the identifier the send carried (`biz_opaque_callback_data`), and the module records the delivery; the conversation itself does not say so. A request that never left still retries automatically. **One change you may notice**: a brief overload at Meta that used to recover on its own by retrying now asks an agent to check, which is the price of never sending the same message twice. A doubtful send is not counted in the usage figure until Meta confirms it. Designed by [@MarkoD](https://github.com/MarkoD) on #74.

### Change customer

- **Fix**: after an agent used **Change customer** on a WhatsApp conversation, the module's replies went to the number that wrote while 3.2.0 cleared the core's record of that number, so other modules were pointed at the new customer's latest number instead (#76). Settled with [@MarkoD](https://github.com/MarkoD): the number that wrote is the fact, and the customer card is what the agent corrected. So the conversation's WhatsApp number, and the WhatsApp IDs seen with it, now move to the customer the agent chose, the core's column keeps the number the replies go to, the new customer's phone list gets it if it was missing, and a note and an identity audit record say what happened, without the number. The next message from that number arrives on the chosen customer. Changing back moves it back. The previous customer keeps their phone list and their other conversations: taking those too would move one person's chats onto another's card where two people sharing a phone are filed separately, so that part stays open on #76 for whoever files them that way.

### Meta errors

- **New**: which Meta errors an agent sees and which an administrator sees (#67, with the rule from [@MarkoD](https://github.com/MarkoD)'s proposal on #62). Where an error arrives decides whether it belongs to a conversation, and its code only decides who else is told. Every code is treated as the whole account's unless it is on a short list of codes about one recipient, so a code Meta adds tomorrow reaches the administrator rather than nobody. The agent's note now carries Meta's code, its title and its own explanation, and says what to do: send a template, send it again later, check the file, do not bother, or wait for an administrator. Before, it said to read the server log, which an agent usually cannot. The administrator's side is a new activity log, `metawhatsapp_errors`, which can be ticked under **Settings » Alerts** to be e-mailed. It takes refusals and failures that point at the account, the number, a template or a limit, failures for messages the module has no record of (#65), and account events rated as errors, such as a restriction or a ban, whether or not the account events table is on. Each record holds Meta's code and title, the source, the channel and the conversation number, and nothing that identifies a customer. It has its own switch on the settings page, on by default, so the account events switch keeps the meaning it shipped with. `131066`, which Meta starts returning in March 2027, needs nothing of its own: only an administrator can act on it, which is what the default says (#73, found by [@MarkoD](https://github.com/MarkoD)).
- **Fix**: an error Meta reports for the number with no message attached, such as its own example, `130429`, the rate limit, was answered and dropped without one line in the log (#62). It is now logged with Meta's explanation, shown on the channel's health panel until a send goes through or a message arrives, written to the account events table when that is on and to the error record when that is on. Checked against the number the delivery names before anything else, so an error about another number is never filed on this channel. Found by reading the typed webhook model of [OpenBSP](https://github.com/matiasbattocchia/open-bsp-api), by [@matiasbattocchia](https://github.com/matiasbattocchia); the history and the panel row are [@MarkoD](https://github.com/MarkoD)'s design.

### Logs

- **Fix**: eight log lines wrote Meta's message ID in the clear, six of them at error level, which FreeScout writes on every installation and keeps for days where the erasure screen cannot reach (#71). That ID carries the customer's phone number. They now write the fingerprint #65 introduced (`message_fingerprint`), which still tells two failures of one message from failures of two and matches the row once erased; the README shows how to get from it to the conversation. A test fails if any log line passes a message ID, a phone number or a WhatsApp ID (BSUID) again. Files written by earlier versions keep what they hold until FreeScout rotates them out. The line for a second, different error code on one message also names its conversation now.
- **Fix**: the detailed log's payloads were also written to FreeScout's own log, whenever its level was lowered to debug for any reason, outside the window and the retention and warned about nowhere (#71). A leftover from before the module had its own file. They are now written only to the file you switch on, as Meta sent them, and a test holds that.
- **Fix**: the detailed log missed what Meta sends a channel that is switched off, which is when an administrator goes looking, for example after error 190 has switched it off (#71). A delivery for such a channel is still refused, but written to the detailed log first when its signature is that channel's own; an unsigned one is not. A send that fails before any answer now writes that to the detailed log too, so a request no longer appears with nothing after it.
- Identity changes the module had to refuse are logged at error level, since somebody has to repair the contact by hand, and a change missing its new identifier at warning, since that points at a payload whose shape changed. A missing previous identifier stays at info, because Meta documents leaving it out when it does not have it. Routine changes stay at info (#71).
- The detailed logging help text says it also holds Meta's message IDs, WhatsApp IDs and usernames, and that the right-of-erasure screen does not reach it.

All four found by [@MarkoD](https://github.com/MarkoD), the BSUID half included.

### Elsewhere

- **Fix**: a module that adjusts conversations through FreeScout's `conversation.created_by_customer` or `conversation.customer_replied` filters had no effect on WhatsApp conversations, because this module fired the events of those names without applying the filters (#56). It now applies them before saving and before the events, in the order FreeScout uses for an e-mail. Found by [@MarkoD](https://github.com/MarkoD).
- **Fix**: an account-level event, such as a template approval or an account restriction, was checked against the app secret of the first channel on its WhatsApp account, so a WhatsApp account shared with a second app, which has its own secret, had its events refused with a 403 and one warning line (#58). Every active channel on that account is now asked, and the event is filed on the one whose secret matches. A delivery signed with a secret no channel holds, which is how a changed app secret shows up too, goes to the `metawhatsapp_errors` log at most once an hour per channel, so an administrator hears of it before Meta disables the webhook.
- **New**: the module's card under Manage » Modules links to this repository with *View details*, and the author's name to their GitHub profile (#70). Suggested by [@MarkoD](https://github.com/MarkoD).
- **Fix**: every mailbox and conversation page asked the database which WhatsApp account it belonged to three times, and a conversation asked for its window clock's account twice, including on mailboxes with no WhatsApp channel (#54). Each answer is now kept for the request that asked, and only for it: the module's service provider lives as long as the PHP process, so an answer kept without its request would reach the next page. Found by [@MarkoD](https://github.com/MarkoD).
- **Fix**: the image preview the module adds under WhatsApp media appeared under every image attachment in every mailbox, e-mail included, although the README says e-mail is not affected (#50). It now appears only in the module's own conversations, including those created before v3.0.0 and those whose channel was deleted later, and not in an e-mail conversation of a mailbox linked to a channel. Found by [@MarkoD](https://github.com/MarkoD).
- **Fix**: in the account events log, a throughput or messaging-limit event Meta's dated page does not document was always filed as information (#66). Good news stays information: `ONBOARDING` and `THROUGHPUT_UPGRADE`, and the older `UPGRADE` and `UNFLAGGED` integrators still document. `FLAGGED`, which Meta's own solution-provider page still shows, a lowered limit (`DOWNGRADE`) and any event nobody documented are warnings, as unknown events already were in the other three families. Account alerts also read their severity without stray spaces now, as the others did. Found by [@MarkoD](https://github.com/MarkoD) after 3.1.0.
- **Fix**: on the module's settings page, a save sent back for another field, such as a note author that no longer exists, showed the detailed log's window back on *Leave as it is* and the retention back on the stored number. Fixing the field and saving again then dropped both without a word. The form now shows what was chosen, the note author and the two switches on the same page included. What is stored still follows the page's rule: a failed save can only have switched something off.

## 3.2.0 (2026-11-30)

The second digit moves for two things an administrator sees: a new switch on
the module's settings page, and a new line on the right-of-erasure screen. The FreeScout
floor stays at 1.8.234, nothing already configured changes meaning, and no
stored data changes meaning either: the new switch defaults to the behaviour
of every previous release.

Almost all of this release is one subject seen from both ends: a person who
has more than one WhatsApp identity, and a person who changes the one they
have. It comes from issues #60 and #61, both opened by
[@MarkoD](https://github.com/MarkoD) reading the 3.1.x code, and from the
answer the FreeScout team gave to the question #61 sent upstream.

One thing to know before updating: on FreeScout 1.8.253 or newer this release
starts filling the core's new `conversations.channel_id` column for
conversations held with a phone number, which is how the core decides where a
reply goes. Below that release the column does not exist and nothing is
written.

### One person with two WhatsApp numbers

- **Fix**: a second WhatsApp ID of the same person replaced the first (#61). A person with two WhatsApp numbers has two business-scoped IDs, so this is the normal case and not an edge: each message from one of them overwrote the other's ID, and once that person hid their number behind a username their history split into a second customer, which is the duplicate issue #59 exists to prevent arriving through the other door. An identity change missed as well, because the row it looks for had just been overwritten. The phone side of the module had been protected since 3.1.0 and the WhatsApp ID side had not.
- Both channels now go through one place, and nothing in the module calls the core's `addChannel()` directly any more. Where the behaviour differs between FreeScout versions the difference is measured rather than trusted: the gate reads a version number, because the method exists on both sides of the change and only its behaviour moved, so a test adds two identifiers through the core's own call, counts the rows it left and fails if the gate's answer disagrees with what this core really did.
- **New**: from FreeScout 1.8.253 the module records on each conversation which number it is being held with (a conversation from before the update gets it with its next inbound message carrying a phone number), in the core's own `conversations.channel_id`. That column is the core's answer to the question #61 asked upstream: with two numbers on one customer, which of them does a reply go to. A conversation held with a business-scoped ID alone is deliberately left empty, because the core hands whatever is in that column to anybody asking about any channel, so an ID stored there would be given out as a phone number. The number arrives later if it was not known at the start, a number change moves it, and a conversation whose customer is corrected forgets it, because FreeScout's own "change customer" writes the new customer and nothing else and the column would go on naming the previous customer's number as the one a reply goes to.

### When two customers are merged

- **Fix**: merging two customers lost the absorbed one's WhatsApp identifiers. FreeScout's merge moves conversations, e-mails and the phone list, but not the channel rows, and then deletes the absorbed record together with them. A phone number came back on the next message through the phone list. A business-scoped ID has no such route, so the next message carrying only that ID created a new placeholder: the very duplicate the agent had just merged away. The module now moves its own rows, on channels 103 and 104, onto the surviving customer on the core's `customer.merged` hook, before the delete, on every FreeScout version this module supports. Another chat module's rows are left to the core. A survivor without a channel of its own, an e-mail-only record for example, also gets a WhatsApp flag, which the core's merge skips: the absorbed record's when it is a WhatsApp one, and otherwise its own oldest WhatsApp row. If moving the rows fails, the error is logged and the core finishes the merge as before. Found by [@MarkoD](https://github.com/MarkoD) on #61.
- One effect you may notice after a merge: the surviving customer now holds both numbers straight away, so in a conversation with no inbound message, one started from a template for example, a reply is refused with the note that the customer has several WhatsApp numbers, where before the merge it went to the survivor's only number. That is the rule every customer with two numbers already follows, and before this release it arrived anyway with the absorbed number's next message.
- **Fix**: a number change announced for a number that no customer row held any more was dropped as being about somebody unknown, while the module's own message rows still carried it, so the next reply went to a number its owner had given up and that Meta may have handed to somebody else. A merge was one way to get there. The module's own records now move, with the note to the agent, and the same refusal as before applies when the new number already belongs to another customer. The customer's phone list is not edited and no channel row is written for the new number on this path, because without a channel row nothing names whose record it is, and for the same reason no audit record is written; so when the person next writes from the new number a new customer is created, as it already was before. Conversations an agent created, which hold the number only in the core's column, get the note too. Found by reviewing this release before publishing it.
- After an agent changes a conversation's customer, the module's own replies still go to the number that wrote, while the core's column is cleared and other modules are pointed at the new customer's number. The two disagree on purpose until [#76](https://github.com/losimo/freescout-meta-whatsapp/issues/76) settles what changing the customer means; the explanation in the code now says so instead of calling the fallback right by construction.

### A number or a WhatsApp ID that changes

- **Fix**: a number change did not reach a customer record that was not carrying the old number (#60). This one is a change in behaviour and not only a fix: the new number is now added to such a record, as a mobile, after checking that it is not on the list already. It is reachable through an administrator who edited the list after the module filed the record and through a core merge that combined two records, and the alternative was a profile that cannot reach the person this module is already writing to.
- **Fix**: a record already holding the new number in another spelling ended up showing one number twice, where the spelling is one a person types: `+34 655 444 555` against `+34655444555`. FreeScout's own filter removes some repeats and not others, measured rather than assumed, and it keeps exactly the pair a human types. The same check now covers both the branch that rewrites a number and the branch that adds one, and neither of them touches a number this module was not told about.
- **New**: *Keep customer identifiers in audit records* on the module's settings page, off by default and for the whole installation. With it on, the activity-log record of a number or WhatsApp ID change also keeps the identifier WhatsApp replaced. It is there for an installation that verifies each change by hand, which needs the value it is verifying against. Only a change that was actually applied keeps one; a refused change keeps nothing, because there the contact still uses that identifier.
- The switch was built per channel first, which is what the issue asked for, and [@MarkoD](https://github.com/MarkoD) argued it back to one installation-wide decision on the same issue. A per-channel switch cannot be described truthfully: a second announcement of a change that has already been applied finds nothing left to move and writes no record, so which of your numbers Meta announces on would decide whether the identifier is kept, and Meta documents nothing about that. The records also live in one installation-wide log that one alert address receives. The name is general, with its boundary written down: audit records of a customer's identity and nothing else, never FreeScout's log files, never the module's detailed log, never the error and event records.
- What the switch costs is in its own help text and in `docs/personal-data.md`, three facts rather than one: the right-of-erasure screen does not reach FreeScout's activity log, so an identifier kept there survives an erasure request made later; FreeScout never deletes those rows by itself, so they go only when an administrator clears the whole log; and with this log ticked under Settings » Alerts, FreeScout's log monitor puts each record's contents verbatim into the alert mail, where no erasure can recall it. The last two were found by [@MarkoD](https://github.com/MarkoD) and verified against the core before they were written down.

### Elsewhere

- **Fix**: on the channel form, a checkbox the administrator had just unticked came back ticked whenever something else on the form failed validation. They would correct the field that was really wrong, save, and the switch would still be on. It has affected the e-mail copy and usage counter switches in every version that has had them, and it was found on the identity switch above, where what comes back on by accident is a customer's identifier written where the erasure screen cannot reach it. The module's settings page had the same defect for the two switches it holds, the identity switch and the account events log, once the identity switch moved there: switching either of them off now lands on every save, and so does turning the detailed log off, while switching anything on lands only when the save succeeds, so a page that reports a failure has changed nothing else. A refusal because the log folder is not writable also leaves the retention and the note author as they were, where before it saved both first.

### The right of erasure

- **New**: the receipt names FreeScout's activity log among the places this screen cannot reach, which it has to from this release because the switch above can put a number there.
- **New**: the screen and the receipt count the conversations whose routing number is removed. Without it the screen would have reported an identity gone while the core went on handing that number out as the one a reply goes to, and the search would have missed a number held nowhere else.

### For contributors

- The guard that keeps every write to `customer_channel` in one place now also catches a direct `CustomerChannel::create()`, the same insert the core's `addChannel()` ends in, and every other way Eloquent inserts a row there, `new CustomerChannel` included. Suggested by [@MarkoD](https://github.com/MarkoD) on #61.
- The README's note on business portfolios now says portfolio where it said WABA, names the failures a split causes, and says parent business-scoped IDs are not supported. Corrections by [@MarkoD](https://github.com/MarkoD) on #61, checked against Meta's page.
- **New**: 25 of the 27 internal guards are published, in `Tests/`, so a pull request runs the rules it can break: the ban on `curl_close()`, the log level for a refusal, one place writing the notes, and from this release one place touching each of the two columns above. The two that stayed behind are house style, and `CONTRIBUTING.md` says which part lives where. Found by [@MarkoD](https://github.com/MarkoD) checking a release commit against its own changelog (#74): the 3.1.1 notes credited a guard nobody outside could see or run.

## 3.1.1 (2026-11-28)

One fix, for installations running PHP 8.5. Nothing else changes, and the
FreeScout floor stays at 1.8.234.

- **Fix**: on PHP 8.5 every outbound message threw after it had already been sent (#69, reported by [@szucher](https://github.com/szucher)). `curl_close()` is deprecated in that version because a cURL handle frees itself, and FreeScout raises a deprecation as an exception, so the call failed. Where it sat is what made it expensive rather than cosmetic: after the request, so Meta had accepted the message before anything went wrong. The row that records a send is written once the API client returns, so it never was, and the job's own check against sending twice reads exactly that row. Each of the three attempts sent the message again, so a recipient could receive it three times while the agent read that the reply had failed. The five calls are gone and nothing replaces them. The call was never required on any supported version: before PHP 8.0 a cURL handle is a reference-counted resource freed when the last reference goes out of scope, which here is the return of the method that opened it. Measured on PHP 7.1, 7.3 and 7.4: 500 calls through the same shape leave zero live handles.
- The module was checked against the entire deprecation list in php-src's PHP 8.5 `UPGRADING` file rather than only the line in the report, and `curl_close()` is the only entry from it that appears anywhere in the module. Our own test environment runs PHP 8.2, so that is a statement about the list and not about a run on 8.5.
- Two internal guards were widened by what this issue showed. One forbids the call across the whole module, because the reason a sixth cURL call site would close a handle is the reason there were five. The other checks Catalan text that reaches a log line: it only looked at literals written at the logging call itself, so the message this release translates had sat in English-only log output since the outbound path was written in July 2026, which is every release the module has had.

## 3.1.0 (2026-11-27)

The second digit moves because of what an agent notices: the module's
automatic notes now reach the people who asked to be told about notes, which
they never did in any version. Nothing an administrator configured changes,
no stored data changes meaning, and the FreeScout floor stays at 1.8.234.

One thing to look at before updating if you use Workflows: the module now
fires the core's `conversation.note_added` action, so a rule that reacts to a
note being added will start matching the module's notes.

Most of this release comes from the five issues [@MarkoD](https://github.com/MarkoD)
opened after reading the 3.0.0 code, plus the items the 3.0.0 branch review
deferred and what three review passes over this work turned up.

### Notifications

- **Fix**: every note this module writes notified nobody (#64). A refused reply, a message Meta reported as undelivered, a send that failed: the note appeared in the conversation and no bell, e-mail or browser push said so, not even for an agent subscribed to "Notify me when another FreeScout user replies or adds a note…". The core fires its note event from `Thread::create()`, and this module builds the note row by hand, so neither that event nor `conversation.note_added` ever ran.
- The event is registered by the module rather than by firing `UserAddedNote`, and attributed to the configured note author instead of to whoever signs the note. That is MarkoD's direction and it decides one case the obvious implementation gets wrong: the core leaves whoever an event is attributed to out of its own notification, so firing the event as it stood would have told everybody except the one agent whose reply had just failed.
- The flush has no equivalent in the core for a queue worker. Registering an event only appends to a static buffer, and the core empties it in two places that never run in a worker, which was #46. Every entry point of the module that can write a note now runs inside one place that flushes it: the three send jobs including the path that runs when their retries are over, the inbound job, and the reply hook.
- **Fix**: the reply hook was missed by the first version of that fix, and it is the commonest refusal of all. The core fires `chat_conversation.send_reply` through a queued job, not in the request that wrote the reply, so a reply refused with the channel switched off wrote its note and told nobody. The guard that should have caught it was asking which folder a file lives in; it asks about reach now.
- A note is told about once its row is certain. Two of the module's four notes are written inside a transaction for reasons of their own, so the core is told after the work is over and only if the row survived, and a listener that throws can no longer take the remaining notifications with it.
- **Fix**: with no note author chosen, an automatic note was signed by the agent it is about (#68), which FreeScout renders to that agent as if they had written it, and that reading is what the setting exists to remove. The first administrator signs it now. MarkoD found this and it is also why the chosen user, which is the one user left out of these notifications, should be a placeholder rather than somebody who works conversations.

### What Meta reports about the account

- **Fix**: the account events switch promised a record of quality ratings and restrictions, and the router handled two fields, both about templates (#66). Everything else was dropped, so an administrator who turned the switch on for that sentence got an empty screen. Four families are handled now: account restrictions, violations, bans and reinstatements and offboarding; alerts about messaging limits, Official Business Account status and a deleted profile photo; throughput changes per number; and the policy review decision. Each with its own severity rule, since the same field carries the ban and the reinstatement.
- The promise of quality ratings is gone from the help text rather than fulfilled, because it cannot be: Meta sends no webhook carrying the messaging quality rating at all. `phone_number_quality_update`, whatever its name suggests, reports a phone number's throughput level. The text now says where the rating can be read instead. Checked against a dated snapshot of Meta's own reference pages.
- A fact about one number is filed on the channel that owns that number, resolved from the payload and matched against every channel of the account including switched-off ones. The free text Meta sends with an alert is deliberately not stored; the alert type says what happened without it.
- **Fix**: a failure Meta reported for a message this module cannot match ended in a debug line, and FreeScout's default log level is error, so it was written nowhere (#65). It is an error now, and the message identifier goes in as a one-way fingerprint, since Meta's identifiers carry the phone number inside them.

### Replies

- **Fix**: a reply refused while the channel was switched off was kept on one path and lost on the other. Refused before dispatching it waited and went out when the channel came back; refused seconds later inside the job it was never sent again, because the failed row it wrote is also what tells the dispatcher the reply has been dealt with. One decision answers that for all three jobs now.
- **Fix**: three places each decided which inbound message was the last one, by Meta's time, by row date and by row id. Meta retries a delivery it cannot make for up to seven days, so the row written last is not the message sent last: a read receipt ticked a message the customer had already seen answered, and on a conversation holding two of a customer's numbers the reply went to whichever row the worker wrote last.
- **New**: the E-mail copy switch says when the installation has that feature switched off for everybody, or when the mailbox has no active outgoing method (#57), instead of looking like a setting that does something.
- **Fix**: a message whose timestamp was older than seven days had that timestamp thrown away, and the window clock then read it as having just arrived. Meta never delivers one that old, but our own queue can: a job waiting in `failed_jobs` until somebody retries it, or a worker stopped over a long break, arrived with a real time that was discarded, so the window read as open on a conversation Meta had long closed and the agent's free-form reply came back as a 131047. The floor now rejects only a time no WhatsApp message can carry, which is what the original defect was, a value read with a bare cast coming out as 1970. Believing an old time can only close the window, which is the truth when it is real and the conservative answer when it is not. Found by the last review before publishing; it shipped in 3.0.0.

### The right of erasure

- **New**: the erasure takes the identity off the customer record's name as well, which is the most visible copy of all: it shows in the customer list, in search results and against every conversation in the list. Only a name that is the identifier itself, which is the one this module writes when it creates a customer; any other name is somebody's work and stays as it is.
- **New**: the screen says how many of the records it is about to change hold other data as well, such as an imported contact that happens to carry the number. The erasure reaches every record holding the number, because that is the column FreeScout resolves a number by, and only the erased identity comes off those records.
- **Fix**: a record whose name carried the number with stray whitespace was found by neither the screen nor the erasure, so the number stayed visible as the label under a receipt saying the identity was gone.

### Appearance and the trademark

- **New**: the module card has an icon (#63), a white handset on FreeScout blue. Blue rather than WhatsApp green, and a handset on its own rather than one inside a speech bubble: that shape is Meta's trademark, and the blue says this is a FreeScout module and not a WhatsApp product. The glyph is Font Awesome Free, recoloured, with the attribution the licence asks for in the file and in the READMEs.
- **New**: the READMEs and the settings screen name the trademark owner and say that this project is not affiliated with them, which was written nowhere before.

### Internal

- **Fix**: deleting a channel with no Messaging account id on it sent an unsubscribe with an empty id in the path, and the screen then asked the administrator to remove by hand, in Meta's dashboard, a subscription that had never existed. Reachable on a legacy or hand-edited row.
- The four note writers became one, with the three fields that encode #43, #55 and the assignee mirror written down beside it, and a guard that fails if a second writer appears.
- New guards: every entry point that can write a note sits inside a flush, nothing outside one place touches the notification buffer, the router's handled webhook families and the event log's field whitelists are the same set, and no docblock is left documenting nothing.

## 3.0.0 (2026-11-25)

The first digit moves for one reason and it is not the size of the list below: **the meaning of stored data changed.** Answering a right-of-erasure request now rewrites Meta's message identifiers in this module's own table, and a migration does the same to rows erased by earlier versions. Nothing an administrator configured changes, and the FreeScout floor stays at 1.8.234.

Most of this release comes from 41 tickets opened by [@MarkoD](https://github.com/MarkoD) after reading the code, plus what verifying them turned up. Thirty-nine were confirmed.

### Privacy and the right of erasure

- **Fix**: Meta's message identifiers carry the phone number inside them, base64 encoded. An erasure now replaces each one with a one-way fingerprint of itself, which keeps redeliveries recognisable without keeping the number readable. A migration does the same to rows that earlier versions erased. (The erasure screen itself arrived in 2.2.0; a draft of these notes announced it again here, which it should not have.)
- **Fix**: the search answered "this module holds nothing under that identifier" once the channel or its mailbox had been deleted, because those take the module's message rows with them and leave the contact links in `customer_channel`, which no FreeScout screen reaches either. It reads both now, so the one thing that can remove those rows can still find them.
- **Fix**: an erasure also takes the number off the customer record itself, in the two places this module is the reason it is there: the entry on the customer's phone list, which is the column FreeScout searches a number by, and the core's denormalised channel copy. Only the number asked about, never another number on the same record, and never the record itself. The receipt counts them.
- **Fix**: deleting a channel, or the mailbox that holds it, now tells Meta and cleans up after itself, and a mailbox with a WhatsApp channel can be deleted at all.
- **Fix**: deleting one channel no longer stops the other numbers on the same Meta Messaging account from receiving. The call that removes the webhook subscription is account-wide, not per number, so with two numbers under one WABA, which is what the README recommends, it silently took the sibling down with it. It is sent for the last channel on an account and not before.

### The 24-hour window

- **Fix**: the free reply window is counted from the time **Meta** records for a message rather than from the moment this module's queue worker wrote the row. Every delay between the two used to make the module believe the window was more open than it was.

### Replies that went nowhere

- **Fix**: eight paths that refused to send a reply left nothing in the conversation. Every one of them now leaves a note the agent can see, including a reply that dies because the channel was switched off, which previously left no trace anywhere at all.
- **Fix**: an agent's text is no longer lost with the attachment that was carrying it. When the file cannot be sent, the words go out on their own.
- **Fix**: a file in a subtype WhatsApp does not accept is sent as a document rather than as the image or audio it was going to be refused as, so it arrives; and if Meta refuses it anyway, the note the agent reads carries Meta's own reason instead of nothing at all. An earlier draft of this line said the file was no longer sent, which was never what the code did.
- **Fix**: the refusal note was suppressed for five minutes per conversation, so the second of two failed replies said nothing. One note per reply now, and per reason.

### Inbound messages

- **Fix**: a message whose sender the module could not read took every other message in the same delivery with it. People who write with a WhatsApp username and no phone number available are now filed correctly, which never worked before.
- **New**: a message of a type this module cannot draw (`order`, an `interactive` list reply, anything Meta delivers as `unsupported`) arrives in the conversation as an **Unsupported message** entry instead of being dropped into the log, and counts for the 24-hour window like any other. Announcements *about* a message, such as a deletion or an edit, are deliberately not shown.
- **Fix**: the caption survives when the attachment cannot be downloaded. The file is the module's problem; the sentence next to it is the customer's message.
- **Fix**: a delivery status arriving out of order no longer walks a message backwards, and a failure is final. A late `delivered` on a failed message used to take the breakage off the health panel and count the message as billable.
- **Fix**: a message Meta could not hand over (error `131060`) is no longer discarded. It is somebody writing in for the first time to a number also in use in the WhatsApp Business app, or from an unsupported companion device, and the module was dropping exactly the first message it had set out to stop losing. It now arrives in the conversation with Meta's own advice on where to read it.
- **Fix**: the time the 24-hour window counts from is read as a number and bounded at both ends. A payload value that was not one came out as 1970, so the window read as closed on a message that had just arrived and the module offered a paid template in place of the free reply the agent should have written.
- **New**: somebody opening a chat without writing, which Meta sends as `request_welcome` and typically comes from an ad that clicks to WhatsApp, arrives as a **Chat opened** entry rather than being dropped into the log. It is deliberately not described as a message nobody could show, because nobody sent one, and it counts for the 24-hour window: the event is what lets an agent greet them with a free-form reply.
- **Fix**: the attachment is no longer downloaded from Meta before checking whether the message had already been processed, which it was on every redelivery.
- **Fix**: inbound formatting no longer rewrites URLs and e-mail addresses, and invented file names no longer carry media type parameters.

### Who a message belongs to

- **New**: a WhatsApp message from a number that already belongs to a customer in FreeScout is filed under that customer instead of creating a second one. Matching is on the exact digits, through the core's own lookup, with the ITU `00` prefix as the one extra candidate.
- **New**: when Meta announces that a contact changed their phone number or business-scoped ID, the module follows it: the channel link, this module's own rows and the entry on the customer's phone list move to the new identifier, so an agent's reply does not go to a number its owner has given up, and a number the operator later reassigns does not land in its previous owner's record. Every announcement that concerns a contact also leaves a row in FreeScout's own activity log, under `metawhatsapp_identity`, readable at **Manage » Logs** and without any number in it.
- **Change**: a customer the module creates is named after their phone number, or after their business-scoped ID when Meta sends no number, and Meta's profile name is not used at all. A profile name is often initials or a nickname, so it looks like a real name without being one, while a customer still called `+34...` reads at a glance as one nobody has matched to a record yet. Asked for and argued by [@MarkoD](https://github.com/MarkoD).
- **Fix**: one person can hold two WhatsApp numbers without the first one being overwritten, and a conversation belongs to a number, so a reply cannot be delivered to whichever of their numbers wrote last. What the core supports here is an open question, asked in #61.

### Replies and the core's own e-mail copy

- **New**: an **E-mail copy** switch per channel, off by default. FreeScout 1.8.251 added a checkbox that also sends a chat reply by e-mail, already ticked, so an agent who did not notice it sent the same answer twice. With the switch off the module stops the copy and hides the checkbox; with it on the module steps aside entirely. It has an effect on 1.8.251 and later, and whether the copy arrives is the installation's outbound setup.

### Smaller things

- **Fix**: the note on a reply refused because the channel was switched off no longer asks the agent to send it again. That reply is not discarded, so following the note delivered the same answer to the customer twice.
- **Fix**: the Cc and Bcc fields are hidden, not only the toggle that reveals them.
- **Fix**: three-letter template language codes such as `fil` are accepted, and the template picker's **Back** link points at the conversation instead of at itself.
- **Fix**: automatic notes always carry an author the core's print view can read. Printing a conversation that held one used to fail.
- **Fix**: the module stops firing `conversation.status_changed` when a customer's message reopens a conversation. The core does not fire it for anything a customer does, and firing it meant inventing an agent to attribute it to.
- **Performance**: an index on `meta_whatsapp_messages.thread_id`.

## 2.4.0 (2026-11-16)

- **New**: the mailbox name in the left sidebar now carries the channel's phone number underneath, where a WhatsApp mailbox used to show nothing (#45). The module had been hiding the technical address with CSS, which collapsed that header by 27px and left the official Mailbox Icons module's hover icon partly covered. Reported with before and after screenshots by [@MarkoD](https://github.com/MarkoD).
- **Fix**: automatic notes carried the wrong name on the right. `threads.user_id` is the conversation's assignee mirrored onto the thread, which is what the core writes there, and this module was putting an agent in one case and whichever user had access to the mailbox in the other, so the same name appeared on every note (#43).
- **Fix**: the install section said the module creates two tables and listed two; it creates three (#47).
- The quick start and the settings page now say which webhook fields Meta needs before the account events panel can fill. Without `message_template_status_update` and `template_category_update` enabled at Meta, that switch does nothing and says nothing (#47).
- The October pricing change is written as history rather than as a warning, in its own section beside the 24-hour window. The payment-method note stays at the top, shorter, because an account without one stops having messages delivered and that failure is a quiet one.
- CONTRIBUTING now says what the version numbers mean. The rule existed and lived only in the maintainers' heads.

## 2.3.0 (2026-11-15)

- **Fix**: agents never received a notification for an inbound WhatsApp message, in any version of this module (#46). No email, no bell, no push. FreeScout's listener only buffers the event and the core flushes that buffer in two places, neither of which runs inside a queue worker, which is where this module processes webhooks. Reported with the full diagnosis by [@MarkoD](https://github.com/MarkoD).
- **New**: an administrator can choose which user the module's automatic notes are attributed to, from the settings page (#43). Leave it unset and nothing changes: the note carries the agent it concerns, as in 2.2.0. Pick a user, for example one named System or WhatsApp, and the notes carry that one instead, which avoids FreeScout showing the note to an agent as though they had written it. If that user is later deleted, the notes go back to the agent.
- The expired-window banner no longer says that sending a template to a contact known only by their WhatsApp ID is unsupported by Meta. Meta accepts a WhatsApp ID as a message recipient; this module has not built it yet, and now says so.

## 2.2.0 (2026-11-14)

- **New**: an administrator screen for answering a right-of-erasure request. Search what the module holds about one person by phone number or WhatsApp ID, erase it, and take away a one-time receipt that also states, honestly, what remains outside the module's reach and where each of those things is removed. A queued message waiting to be sent to an erased contact is refused instead of delivered, and says so in the conversation. This closes a gap the module had documented about itself: `meta_whatsapp_messages` was never cleaned when a customer or a conversation was deleted in FreeScout, so an administrator could believe they had answered an erasure request while the phone number and the WhatsApp ID stayed behind.
- **New**: starting a conversation is refused in a WhatsApp mailbox, by the sidebar button, by the new-conversation route and by Clone (#44). The form behind it could never work, since the Cloud API only allows replying inside the window the customer opened or sending an approved template, and an agent who used it got a conversation that looked saved while nothing was delivered and nothing was logged. The refusal explains itself rather than bouncing silently.
- **Fix**: an inbound message is no longer filed into a conversation an agent created by hand (#44). The conversation it reuses is now required to be a chat conversation, so the email-type one left behind by that button cannot swallow the customer's next message. This is also what protects installs that already carry such conversations.
- **New**: the module's automatic notes (a refused reply, a failed delivery) now carry the face and name of the agent they concern, like any other note, instead of appearing without an avatar (#43). Where no author can be resolved, the note still appears, exactly as before.
- The README now says why the module will not link a number through WhatsApp Web's unofficial companion-device protocol, which needs no Cloud API approval and can get the number suspended. CONTRIBUTING now names who maintains each language, Dutch included.

## 2.1.0 (2026-11-06)

- **New**: the window countdown and the recovery banner now update live while a conversation stays open, through FreeScout's own real-time channel — a customer reply or the window closing is reflected automatically, no page reload needed (#41, #42).
- **New**: recognizes Meta's `played` webhook status for voice notes, giving a played voice note the same "opened" treatment a read text message already had.
- **New**: debug log retention accepts `0` for "keep every file forever", and the ceiling is raised from 90 to 365 days (#10).

## 2.0.1 (2026-09-25)

- **Fix**: the window countdown was unreachable to screen readers — an `aria-label` on the same element as the visible text overrode it, so only the tooltip was announced, never the countdown itself.
- **Fix**: the countdown was hidden behind "Show Details" for any conversation with Chat Mode on, which every conversation this module creates has available. It now renders from a different hook that Chat Mode's collapse never wraps; the existing recovery banner is unaffected.

## 2.0.0 (2026-09-25)

Committed publicly on 2026-08-25 (issue #2): every open conversation now shows a real, live countdown to Meta's 24-hour window, not just a banner after it has already closed.

- **New**: a small always-visible indicator counts down the time left in the customer service window, from the customer's last message. It switches to a warning style in the last hour. Purely informational — it always reflects Meta's real rule and is completely independent from the existing recovery threshold, which keeps working exactly as before.
- The indicator carries a small clock icon, inlined from the [Lucide](https://lucide.dev) set, no external request. The first icon this module ships beyond FreeScout's own Glyphicons — a round-number release earns a bit more care in how something looks, not only what it does.
- First major version bump since 1.0.0, tied to this being a notable, publicly-promised feature rather than to anything breaking — the versioning convention reserves round numbers for this.

## 1.15.0 (2026-09-21)

- **Broken credentials now show on the accounts list and the edit screen**, not just in the log. `credentialsAreReadable()` existed since v1.14.0 but nothing called it outside the tests. Found by [@jeroenedig](https://github.com/jeroenedig) (#38).

## 1.14.1 (2026-09-21)

- **Fix**: the message telling an admin to re-enter a channel's token and secret after an `APP_KEY` change was in Catalan, glued onto an otherwise English log line and exception message. Found by [@jeroenedig](https://github.com/jeroenedig) reading the code for the Dutch translation (#38).

## 1.14.0 (2026-09-20)

Out of an audit asking what this module takes for granted about the machine it runs on. The subdirectory bug in 1.13.0 was one of those, found by a user; these are the rest, found before anyone had to report them.

- **The pricing notice now links Meta's own page**, which documents the 1 October change at last: "Effective October 1, 2026, Meta will charge for service messages". The caveat stays where it belongs, on the allowance: the figure of 1,000 is still on no Meta page. Two of Meta's own pages disagree as of today, and the notice says which to read for what.
- **Fix**: one line needed PHP 7.4 while the README promised 7.1, the floor FreeScout itself declares. On 7.1, 7.2 or 7.3 the file that processes webhooks did not parse, so the settings screen worked, the channel saved, Meta's handshake passed, and every inbound message died with a 500 invisible from inside FreeScout.
- **Fix**: the `wamid` column held 100 characters and Meta documents no maximum. FreeScout turns MySQL's strict mode off, so a longer id was cut and stored rather than refused, receipts stopped matching, and two ids sharing a prefix collided on the unique index, where the error reads as "already processed".
- **The settings screen now names what is wrong with the environment**, which the module cannot fix but can see: a queue worker that is not running (the worst of them, because a reply looks sent and simply never leaves), the `sync` driver, missing curl, an `APP_URL` that is not https, a log directory that cannot be written, and a memory limit too small for the attachments WhatsApp accepts. Red means the install cannot work; yellow means it works with a caveat.
- **When FreeScout's `APP_KEY` changes**, on a server move or a `key:generate` taken from a forum, the module says so instead of failing everywhere at once. Credentials are encrypted with that key, and until now the channel list rendered perfectly while every delivery answered 500, which Meta retries for up to seven days, so the backlog grew with nothing saying why. (This line said Meta eventually disabled the webhook; Meta's own documentation says it retries, and says nothing about disabling.)
- **Turning on detailed logging no longer stops the channel** when `storage/logs` is not writable. The log is written before a message is processed, so the diagnostic tool was killing the thing it was meant to diagnose. Turning it off always works.
- **Oversized incoming media is refused with its numbers** instead of taking the whole message with it. The file was held in memory while downloading, and a document larger than the memory limit killed the worker and lost the message, not just the attachment.
- **A new README section for what is not the module**, with what to check and what to send us. Some of it can only be fixed by the server's owner, and that is said plainly.

## 1.13.0 (2026-09-18)

- **Fix**: on a FreeScout installed below the domain root, at `/tickets` for example, nothing in this module could be reached. FreeScout registers its own routes inside the subdirectory prefix and a module's routes are loaded outside it, so every route here answered 404: the settings screen, and the webhook too, which means Meta's deliveries never arrived either. Found by [@SenseiFreak](https://github.com/SenseiFreak) (#33).
- **Meta rejecting, pausing or disabling an approved template now shows on the account health panel**, naming the template, the language and what happened to it, instead of first appearing as a send that failed. The row goes away when Meta approves the same template again.
- **An optional record of what Meta reports about the account**, off by default and switched on once for the whole instance, with a screen to read it. Kept 90 days. It holds account-level facts only and never anything that identifies a customer.
- **Template category changes are now recorded**, both the warning sent 24 hours ahead and the change itself: the category is what sets a template's price. Nothing breaks, so this goes to the account event log and not the panel, which is where faults go.
- Every webhook field other than messages now goes through one router rather than being logged and dropped, which is what the remaining families will hang off.

- **A customer who writes without a phone number is named after their WhatsApp username** instead of their raw business-scoped ID, which told the agent nothing about who was on the other side. Meta sends the username in the same payload and it was not being read.
- The counter's note no longer lists where else a number might be sending from. Naming the WhatsApp Business app and "another tool" was both too narrow and too wide: without Meta's Coexistence, which needs a provider, a number on the Cloud API cannot be used from the app at all. It now says anywhere else.
- **Fix**: a business-scoped ID longer than 100 characters was thrown away, and when that message carried no phone number the message went with it: the customer wrote and nothing appeared anywhere. Meta's ceiling is 131 and the column now holds 191.

## 1.12.1 (2026-09-13)

- **Critical fix**: saving a WhatsApp channel from its form returned a 500 and lost the edit. 1.12.0 called `Request::boolean()`, which does not exist on the Laravel this runs on. If you installed 1.12.0, update. No test covered that route, which is how it went out; two now go through the form.

## 1.12.0 (2026-09-12)

- Outbound messages now record Meta's billing **category** (`service` or `template`). Nothing is backfilled: rows written before this stay unknown and are never counted.
- **Monthly service message counter**, per account and off by default, in the account health panel. It counts what left through FreeScout, which is all we can honestly see; if the same number is also used from the WhatsApp Business app the real total at Meta is higher, and the panel says so. Failed sends are not counted, since Meta bills per delivered message.
- **Messages sent in a group are refused and logged** instead of being filed as a private conversation with whoever wrote them, which is what happened until now and would have sent an agent's reply to that person alone. The log carries the group id and never the participant's phone number.
- The account health panel reports **how many groups the number belongs to**, checked during a connection test rather than on every page load. The module never creates groups, so anything above zero was done through the API from elsewhere.
- **Fix**: every webhook event that is not a message was reported in the log as a `phone_number_id` mismatch, which names a serious cross-channel problem, for what is simply an event kind we do not handle. Subscribing a WABA subscribes it to every field Meta offers, so template status and category changes, quality ratings and account alerts all arrive here. They now say what they are, by field name.
- **Dutch brought up to date**, contributed by [@jeroenedig](https://github.com/jeroenedig): the pricing notice on the Dutch README, the 28 strings that had fallen behind since 1.10.0, and the README sections that changed since that page went in (#34, #35).
- The outdated-core notice no longer names which FreeScout versions closed security issues. A list of version numbers inside a translated string goes stale every time FreeScout ships a fix, and it had: it stopped at 1.8.237 while six advisories have been published since 29 August.
- The README carries a notice about Meta's **1 October 2026 pricing change**: service messages and utility templates sent inside the 24-hour window become chargeable, with a monthly allowance of 1,000 service messages per business phone number.

## 1.11.0 (2026-09-10)

- Opening the webhook URL in a browser now answers that the module is installed and the entry point responds, instead of a bare `403` that said nothing either way. The courtesy applies only to a request with no parameters, which is never Meta; it answers `200` on purpose, because shared hosts replace error pages with their own (#33).
- The detailed log is now switched on from the panel, with a window and a retention in days, instead of editing `METAWHATSAPP_DEBUG` in FreeScout's `.env`, which is out of reach on shared hosting.
- New `docs/personal-data.md`: every field the module stores, verified against the code and the database, gaps included.
- The translation invitation now explains that FreeScout's own translation screen reads community modules, so no PHP is needed to contribute a language.

## 1.10.0 (2026-09-03)

- Warns before the access token expires, rather than at the first failed message. Needs the new optional **App ID** field; accounts without it say "not checked" and nothing changes for them.
- Reports an invalid token or missing permissions when the channel is saved, not at the first send.
- Warns when FreeScout is older than the module expects. Nothing is blocked; the module falls back where newer core APIs are missing.
- A reply that cannot be sent now leaves a note on the conversation. Two paths used to end in silence: a contact with no phone number, and an attachment that no longer resolves.
- Fix: five log lines about undelivered or discarded messages were written at `warning` level and vanished on installations that filter warnings.
- **Requires FreeScout 1.8.234 or newer.**

## 1.9.1 (2026-08-31)

- Fix: every mailbox the module created carried two copies of each shared folder, because the account form created folders that core's `MailboxObserver` had already made. Present since the first release (#30).
- Repair migration: duplicates are removed and any conversation in the copy that goes away is moved into the one that stays. Mailboxes the module never created are untouched.
- Dutch translation, contributed by [@jeroenedig](https://github.com/jeroenedig) (#31).

## 1.9.0 (2026-08-25)

- One source of truth for templates: the legacy `template_name`/`template_lang` pair is folded into the first free slot and both columns are dropped.
- The static template buttons and the live picker no longer appear together for agents.
- The template section of the form now explains which configuration wins.
- Fix: nothing was sent while a channel was inactive and only templates said so. All outbound paths now share one check, record the failure and leave a note.
- Fix: the conversation banner offered agents admin-only links, which produced a 403.

## 1.8.1 (2026-08-25)

- Fix: the last log messages still written in Catalan are now in English. The earlier fix translated the `Log::` calls and left the exception messages, which only fire on transient errors and went unnoticed for two months.
- Fix: sending a template on an inactive account left no trace while the conversation still looked delivered.

## 1.8.0 (2026-08-24)

- Delivery failures are logged whichever way Meta reports them. `131047` is documented as synchronous and arrives over the webhook, so the branch that carried the error semantics never ran for text messages. All outbound jobs and the webhook now share one failure handler (#25).
- A second, different error code for the same message is reported instead of quietly replacing the first.
- `error_data.details` is used for the failure text, which is where the actionable wording lives.
- Fix: a token rejection arriving over the webhook no longer deactivates the account. Only a rejection returned to our own call does (#25).
- Fix: dashboard cards for WhatsApp mailboxes no longer keep the grey "inactive" background.
- Docs: multiple numbers must belong to the same business portfolio, or the same person gets a different business-scoped ID per number (#27).

## 1.7.0 (2026-08-23)

- Inbound WhatsApp formatting: `*bold*`, `_italic_`, `~strikethrough~` and ` ```monospace``` ` render as formatted text, following WhatsApp's rules rather than CommonMark (#21).
- Native channel badge and Chat Mode button, in the conversation view and the list. Not retroactive for older conversations (#5).
- Customer messages are marked as read after an agent's reply goes out (#23).
- A delivery failure sets the conversation back to `Active`. Spam and deleted conversations are left alone and the assigned agent never changes (#19).
- Failure notes quote a 60-character excerpt of the undelivered message instead of the raw `wamid` (#19).
- Fix: dashboard mailbox counters were hidden for WhatsApp mailboxes.
- Fix: the Cc/Bcc fields could flash into view before being hidden (#17).

## 1.6.2 (2026-08-19)

- Fix: the "message not delivered" note for error `131047` was logged at `warning` level and could be dropped on installations with a higher `log_level` (#18).
- Removed stray em dashes from user-facing strings (#20).

## 1.6.1 (2026-08-16)

- Guided account reactivation: a successful "Test connection" reactivates an auto-deactivated account, with an audit trail of who and when (#9).

## 1.6.0 (2026-08-16)

- Up to 5 configured templates per account for the expired-window banner, instead of one (#2).
- Dynamic template picker: fetches the account's APPROVED templates live from Meta and fills in `{{n}}` variables (#2).
- Sticker messages supported (#11, #14).
- Contact cards show the shared contact's name and phone numbers (#14).
- Reactions quote a short excerpt of the message they reacted to.
- A message Meta accepts and later reports as failed now leaves a visible note.
- Adding an account subscribes it to Meta's webhooks automatically, with a manual retry button.
- Debug payloads are no longer truncated to "Over 9 levels deep"; module-only debug logging via `METAWHATSAPP_DEBUG` writes to its own daily-rotated file (#10, #11).
- Fix: the "Add new WhatsApp account" page could 500 on PHP 8.1+ (#13).

## 1.5.1 (2026-08-02)

- Official channel IDs `103`/`104` assigned by the FreeScout team, replacing the provisional `100`/`101`. Existing installations migrate automatically (#4).
- **Critical fix**: 1.5.0 shipped a `require_once` placed before the file's `namespace`, which is invalid PHP and stopped the module loading at all. If you installed 1.5.0, update immediately.

## 1.5.0 (2026-07-31)

- Inbound location messages become a Google Maps link; reactions, including removing one, are shown as text (#14).
- Per-account connection test and health snapshot panel.
- A media message with no caption is no longer discarded when the placeholder text is empty.
- New `docs/capability-matrix.md` and `docs/incidents.md`.
- Fix: the module declares its own `vendor/autoload.php` and requires it from the service provider, as FreeScout's module guide expects (#13).

## 1.4.1 (2026-07-28)

- Inbound WhatsApp `button` messages are processed as regular text (#2, #14).
- Debug-level payload logging for inbound webhook processing and outbound API calls (#10, #11).
- `delivered_at` and `read_at` on `meta_whatsapp_messages`, including the fallback when `read` arrives before `delivered` (#16).
- Per-account `conversation_subject_template` with `%YEAR%` and `:phone` placeholders (#15).
- Database migrations for both of the above.

## 1.4.0 (2026-07-21)

- Media support: inbound images, video, audio and documents are downloaded and stored as FreeScout attachments, with an inline thumbnail for images; outbound attachments are uploaded to Meta and sent one WhatsApp message per attachment, with per-type size caps (#1).

## 1.3.0 (2026-07-19)

- Expired window recovery: when Meta's 24-hour window looks expired, agents get a banner offering a single pre-approved template, configured per account. Guarded by a server-side re-check and a 60-second idempotency window, since each template send is billed (#2).
- Fix: `firePostEvents()` fired `conversation.status_changed` with a null user, which crashed with the Workflows module active and lost the inbound message (#7).
- Fix: an unsupported message type was logged at `info` with no sender, so it was invisible with the default log level (#8).
- Fix: the remaining Catalan log messages are in English (#6).

## 1.2.0 (2026-07-15)

- **Default behaviour change**: a conversation closed by an agent is now reopened when the customer writes again, which is FreeScout's standard chat behaviour. The mailbox option "Start a new conversation when chat is closed" restores the old behaviour (#1).
- Native read indicator: Meta's `read` status sets the thread's `opened_at`, so FreeScout shows its own read marker (#3).

## 1.1.0 (2026-07-15)

- BSUID phase 2: customer and conversation resolve by business-scoped user ID, so someone hiding their phone number gets a working conversation instead of a dead end (#1).
- A BSUID arriving alongside a phone number is learned onto the phone customer, in a dedicated "WhatsApp ID" channel.
- A placeholder customer who later reveals a phone belonging to an existing customer is merged into it, annotated and left inert, never deleted.
- BSUIDs longer than the core channel column are stored on the message but never learned as a channel.

## 1.0.1 (2026-07-13)

- BSUID phase 1: `contacts[].user_id` is accepted and stored alongside phone-based identity, in a new indexed `contact_user_id` column (#1).
- A message identified only by a BSUID is persisted and logged instead of rejected.
- A numeric `from` matching `contacts[].user_id` is treated as a BSUID, never as a phone number.

## 1.0.0 (2026-07-04)

- First public release. Plain-text WhatsApp Business channel for FreeScout 1.8.x via the Meta Cloud API, with no third-party gateways. Channel-first setup, no core modifications, fail-closed webhook with mandatory HMAC verification.
