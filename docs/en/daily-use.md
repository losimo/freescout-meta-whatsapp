# Using MetaWhatsApp day to day

[Back to the README](../../README.md) · [Setup](setup.md) · [Troubleshooting](troubleshooting.md)

## Daily operation

- Incoming messages create a new conversation or are appended to the customer's open conversation.
- Customer identity is resolved by phone number, as described below.
- Replying from FreeScout sends the reply to WhatsApp **after the 15 seconds** of the core undo window.
- If the agent undoes the reply within that margin, nothing is sent.
- **Internal notes are never sent** to the customer.
- WhatsApp text formatting (bold, italics, monospace) is shown as formatting, not as symbols, and a reaction quotes the message it refers to when the module can find it.
- When the customer reads a reply, or listens to a voice note, it is marked as opened with FreeScout's own indicator.
- When an agent replies, the customer's last message is marked as read on WhatsApp.
- Conversations carry FreeScout's own WhatsApp tag and its Chat Mode button.
- The Cc and Bcc fields and the mailbox's technical address are hidden in WhatsApp mailboxes. E-mail mailboxes don't change.

### Who the message is filed under

An incoming message looks for the person behind the number in this order:

1. A customer who already has that number as their WhatsApp channel.
2. A customer who already holds that number on their record, imported or typed in by an agent. The module adds the WhatsApp channel to that customer and leaves the rest of the record alone.
3. Otherwise a new customer, named after the phone number, or after the business-scoped ID when Meta sends no number.

Step 2 compares the digits exactly, so `+34650387943`, `+34 650 38 79 43` and `0034650387943` all match the same sender. A number stored **without its country code does not match, on purpose**: `650387943` could be that Spanish mobile or the tail of a number somewhere else, and attaching a conversation to the wrong person is a failure nobody sees. Store numbers in E.164 (`+34650387943`) if you want them matched.

FreeScout does not require phone numbers to be unique. When several customers hold the same number, the conversation goes to the oldest record and an internal note names the others, so an agent can merge them.

Meta's profile name is deliberately not used. It is often initials or a nickname, so it looks like a real name without being one, while a customer still called `+34...` reads at a glance as one nobody has matched to a record yet. A name a person typed is never touched either: this module writes a name only on a customer it creates itself.

**If the contact changes their phone number**, WhatsApp says so and the module follows: the link and that person's messages move to the new number, so their history stays in one place and replies keep reaching them. An internal note tells the agent it happened, without printing either number. Where the new number already belongs to a different customer nothing is moved, because merging two people is not a decision a module takes by itself.

**One person with two WhatsApp numbers** is supported: both numbers point at the same customer, and each one gets its own conversation. That is what keeps a reply from reaching the wrong number, since the recipient is the conversation's own last incoming message. If an agent replies in a conversation that has no incoming message at all while the customer holds several numbers, the module refuses to guess and says so in the conversation.

### The 24-hour window

The Meta Cloud API only allows free-form messages within 24 hours of the customer's last message.

Every send, whether a reply, a file or a template, leaves from the WhatsApp channel of the mailbox the conversation is in now, and since v3.9.0 the window counts from the customer's last message to that channel, as Meta counts it.

The window belongs to the customer and your number, not to one conversation. If the customer has written to the same number in another conversation in the last 24 hours, this one shows the window open too. You can then reply with an ordinary message, and a template is refused. When a conversation holds messages from two people, the window is that of whoever wrote last, because your reply goes to them.

If a reply is attempted outside the window:

- Meta returns error `131047`.
- The message is recorded as failed.
- The customer receives nothing.

Since v1.3.0, an expired window can be manually recovered with a pre-approved HSM template — see below.

The countdown runs on the time **Meta** records for the customer's message, not on the time it reached FreeScout. The two differ whenever something is delayed: a stopped queue, a job retrying, or Meta redelivering after your endpoint was unreachable. Counting from arrival showed a window more open than the real one, which is the dangerous direction, because the countdown looked healthy and the reply came back as `131047` with the customer receiving nothing.

### What Meta charges

Since 1 October 2026 Meta bills service messages, which means every free-form reply sent inside that 24-hour window. Utility templates sent inside the window are billed again too, after fifteen months of being free. Meta's own wording, on [its pricing page for non-template messages](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing/non-template-messages): "Effective October 1, 2026, Meta will charge for service messages, which have not been charged since November 2024."

What Meta still does not publish anywhere is the allowance. The figure of **1,000 service messages per business phone number per month**, resetting monthly and not rolling over, comes from industry sources that agree on it, and we pass it on as exactly that and nothing more.

Two of Meta's own pages still disagree. The one linked above carries the date; the [rates page](https://whatsappbusiness.com/products/platform-pricing/#rates) continues to say service conversations are free, and so are utility templates inside the window. Use the first for what changed and the second for the rates in your market and currency, where each category is priced differently.

None of this is a module change. The module charges nothing and takes no commission, and its idempotency guards stop a queue retry from re-sending a message that already went out.

### Window countdown (v2.0.0)

Every open conversation for this channel shows how much of the 24-hour window is left, counting from the customer's last message — your replies never reset it. It switches to a warning style in the last hour. This is purely informational: it always reflects Meta's real rule, never the internal threshold below.

Since v2.1.0, the clock and the recovery banner also update live while the conversation stays open: a customer reply or the window closing is reflected automatically, with no page reload needed.

### Expired window recovery (v1.3.0)

When the customer window looks expired, a banner appears in the conversation offering to send a **pre-approved WhatsApp template**. Sending is always **manual**: an agent clicks the button in the banner, there is no automatic template retry.

- Each account can have up to **5** fixed templates, or the agent can pick any template Meta has approved for it and fill in its variables. A template the picker cannot send is listed with the reason.
- Whether the banner appears is governed by a configurable **internal operational threshold** (`template_threshold_minutes`, default **1435 minutes**). This threshold only controls when the module starts treating the window as expired for its own UI — it does **not** change Meta's real 24-hour rule. See the [Meta documentation](https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages).
- Before actually sending, the server re-checks the window and rejects the request if the customer has written again in the meantime (window re-opened) or if a template was already sent for the same conversation in the last 60 seconds (double-click / double-submit protection).
- Template messages are **billed by Meta** like any other HSM template, independently of this module.

### Invalid or expired token

If Meta returns error `190`:

- the account switches to **Inactive**,
- the channel stops sending and receiving properly,
- and the access token must be updated from the account edit screen.
- A reply an agent writes while the channel is inactive stays in FreeScout but isn't sent to WhatsApp. The conversation gets a note asking for it to be sent again once the connection is restored. A refused reply is never sent later by itself.

### Media support (v1.4.0)

Inbound image, video, audio and document messages are downloaded from the Meta Cloud API and stored as regular FreeScout attachments on the conversation thread. Images additionally get an inline thumbnail preview; other types show as a standard downloadable attachment (FreeScout's default file row).

Outbound media follows the same rule as text: it is **only sent within the open 24h customer window** (see above) — there is no template-based fallback for media. When an agent replies with attachments:

- One WhatsApp message is sent **per attachment** (Meta does not support more than one media object per message).
- The reply's text travels as the **caption** of the first attachment, except when that attachment is **audio** (Meta does not support captions on audio) — in that case the text is sent as a separate plain-text message.
- Each attachment is size-checked against Meta's own limits before upload: **5 MB** for images, **16 MB** for video/audio, **100 MB** for documents. Oversized attachments are not sent and are recorded as failed.

Media is stored using FreeScout's existing local attachment storage — no separate storage adapter is introduced.

### Also sending the reply by e-mail

FreeScout shows a checkbox, **Also send reply to customer by email**, on replies written in a chat conversation outside Chat Mode, and it arrives already ticked. On a WhatsApp mailbox that means the same answer can go out twice, once over WhatsApp and once by e-mail, without the agent choosing it.

The module stops that by default and hides the checkbox. If you want that choice on a channel, turn on **E-mail copy** in its settings: the module then steps aside and the checkbox works as FreeScout intends. It is still ticked by default when it appears, so tell your agents before you turn it on.

Two conditions on it. The switch only has an effect on FreeScout 1.8.251 and later, and whether the copy actually arrives is your installation's outbound mail setup rather than anything this module does. And one trap worth knowing before you start, pointed out by [@MarkoD](https://github.com/MarkoD): the channel form only offers mailboxes with no mail connection configured, so if you are attaching WhatsApp to a mailbox you also want to send mail from, **associate it first and configure the connection afterwards**, or you will not find it in the list.

The core is adding its own controls for the same checkbox. `APP_CHAT_CONVERSATION_REPLY_BY_EMAIL=false` in `.env` removes it everywhere, and the rest of the condition is that the conversation is not in Chat Mode, the customer has an e-mail address, and the mailbox is out-active. An earlier version of this line said out-active meant a mail connection configured; it does not, and the difference matters here: FreeScout's default outgoing method is PHP mail, which counts as active with nothing configured, so on a WhatsApp mailbox the checkbox does appear. This module's switch is what takes it away. The change is on FreeScout's master branch as of 25 November 2026, after 1.8.252, so it reaches the release after that one. If you have switched that parameter off, the channel's settings now say so next to **E-mail copy**, because with the core's gate shut turning the switch on would achieve nothing. The same is said when the mailbox itself has no active outgoing method, which that gate refuses too.

## Known limitations

These limitations are known and accepted within the current feature scope:

- Message types other than text, media (incl. stickers), button, location, reaction and contacts (e.g. `order`, `interactive` list replies, or anything Meta delivers as `unsupported`) cannot be rendered. Since v3.0.0 they are no longer dropped: the message arrives in the conversation as an **Unsupported message** entry, naming the kind when Meta names it, and counts for the 24-hour window like any other. It appears where the customer's own message would, because that is what it is, so it also reopens a closed conversation and notifies the assigned agent. What they actually sent is only visible in WhatsApp. Announcements *about* a message (a deletion, an edit, a pin) are not shown and do not reopen anything. Neither is the empty `album` message Meta sends before several photos sent together: the photos arrive on their own.
- A customer who writes with a WhatsApp **username** and no phone number available is filed correctly, and since v3.9.0 replies, files and templates go to their business-scoped ID. Meta does not accept that ID for every kind of message: when it refuses one with error `131062`, the agent's note suggests sending a template of another type or telling an administrator.
- Inbound media has no size validation on this module's side beyond what Meta itself enforces before delivering the webhook.
- No image/video gallery or carousel view — each attachment appears as its own row/thumbnail, same as any other FreeScout attachment.
- Up to 5 statically-configured templates per account, or any APPROVED template fetched live via the dynamic picker (named and positional body variables, a text header variable and URL button variables; a template the picker cannot fill is listed with the reason and cannot be sent from it); no automatic sync/caching of the static list from Meta's catalog.
- Sending the recovery template is always **manual**, triggered by an agent from the conversation banner; there is no automatic retry outside the window.
- `delivered` and `read` states are stored in the module database; only `read` is shown visually (via the thread's native "opened" indicator) — `delivered` is not shown in the conversation.
- If Meta batches several events in a single delivery, each is routed by what it actually is: a message is attributed by its own phone number and discarded if it names a different one, while an account level fact reaches every active channel on the WABA it belongs to, and is discarded if it names another WABA. A fact about one business phone number, such as a throughput change or an alert naming that number, goes to the channel that owns it instead, including a channel you have switched off, since which channel a number belongs to is a question about identity. In practice Meta usually delivers separate webhooks per number, but keep this in mind with several numbers under the same App.
- In chat mode, the FreeScout core may leave **empty drafts** in the conversation due to editor autosave; they are harmless and can be discarded manually.
- The channel's **technical mailbox** remains visible under **Manage → Mailboxes**.
- The webhook implements no rate limiting of its own; the HMAC signature is the main barrier.
- The `verify_token` lookup during the handshake is not constant-time.
