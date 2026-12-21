# MetaWhatsApp — WhatsApp Business for FreeScout via Meta Cloud API

[![Latest release](https://img.shields.io/github/v/release/losimo/freescout-meta-whatsapp)](https://github.com/losimo/freescout-meta-whatsapp/releases/latest) [![License](https://img.shields.io/github/license/losimo/freescout-meta-whatsapp)](LICENSE) [![FreeScout version](https://img.shields.io/badge/FreeScout-1.8.234%2B-0078D7)](#freescout-compatibility) [![PHP version](https://img.shields.io/badge/PHP-7.1%2B-777BB4)](#freescout-compatibility)

[Català](README.ca.md) · [English](README.md) · [Castellano](README.es.md) · [Nederlands](README.nl.md) · [Slovenčina](README.sk.md)

> [!NOTE]
> **Check that your WhatsApp Business Account has a payment method on file.** Industry sources report that accounts without one stop having their service messages delivered, rather than being billed afterwards. It is on no Meta page, this module cannot check it for you, and the failure is a quiet one: customers keep writing and replies stop arriving. See [What Meta charges](#what-meta-charges).

<!-- Revisit when Meta publishes the allowance itself, or stops contradicting
     itself between the pricing page and the changelog. As of November 2026 the
     changelog still says service conversations have been free since November
     2024. -->

FreeScout module that integrates **WhatsApp Business directly with the Meta Cloud API**, without paid intermediaries such as 1msg.io or Twilio. Messages travel from Meta to your FreeScout installation and nowhere else, with full control over credentials, data and the operational flow.

The project is public and has been running in real production use since v1.0, iterating through user-reported issues rather than a fixed roadmap: templates, media, stickers, contacts, location and reaction messages, connection health monitoring and guided account reactivation were all added in response to actual day-to-day use, not planned upfront. It's stable, but still actively evolving — see [Known limitations](#known-limitations) below for gaps found this way that aren't fixed yet.

## Key features

- **Channel-first**: you configure a WhatsApp channel, not an email mailbox.
- **Zero-core**: no FreeScout core file is modified.
- **Fail-closed**: the webhook rejects any request without a valid HMAC signature.
- **Direct Meta integration**: no third-party gateways.
- **Email-free interface**: on channel pages the module hides the core's email artifacts (Cc/Bcc toggle, internal technical address) without affecting regular email mailboxes.
- **Compatible with FreeScout 1.8.x**, which runs on Laravel 5.5 and PHP 7.1 or newer.

## Quick start

Five steps from a fresh FreeScout install to a working WhatsApp channel. Each links to the full detail further down — this is the shortest path through it, not a replacement for it.

1. **Install the module.** Activate **MetaWhatsApp** from Manage → Modules (or the three `artisan` commands if you're working from the command line). See [Installation](#installation).
2. **Prepare Meta.** You need a Business-type App with the WhatsApp product added, a phone number registered in it, and four values from the App Dashboard: **Phone Number ID**, **Messaging account ID** (the field Meta still labels **WABA ID**), **Access Token**, **App Secret**. See [Meta prerequisites](#meta-prerequisites) — in particular, generate a permanent token rather than the 24-hour one Meta shows you by default.
3. **Add the channel in FreeScout.** Manage → WhatsApp → Add account, paste the four values in, save. See [Channel configuration → In FreeScout](#in-freescout).
4. **Point Meta at the webhook.** Paste the webhook URL and verify token the account page just gave you into Meta's own Webhook configuration screen, and enable the `messages` field. If you also want the account events panel to fill, enable `message_template_status_update`, `template_category_update`, `account_update`, `account_alerts`, `phone_number_quality_update` and `account_review_update` there too: without them Meta sends nothing and that panel stays empty no matter what you switch on in FreeScout. See [Channel configuration → In Meta](#in-meta).
5. **Send a real message** to the number from a phone and confirm it creates a conversation in FreeScout, then reply from FreeScout and confirm it arrives back on the phone.

If step 5 doesn't work, start with [Troubleshooting](#troubleshooting) and [When it is not the module](#when-it-is-not-the-module) before assuming something is broken in the module itself — a stopped queue worker, a webhook URL that doesn't quite match, or a certificate problem account for most first-run issues.

## Screenshots

<table>
<tr>
<td width="50%" valign="top"><a href="docs/en/accounts-list.png"><img src="docs/en/accounts-list.png" alt="WhatsApp accounts list"></a><br><sub>List of configured WhatsApp channels</sub></td>
<td width="50%" valign="top"><a href="docs/en/add-channel.png"><img src="docs/en/add-channel.png" alt="Add channel form"></a><br><sub>Adding a new channel (channel-first form)</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/en/conversation-view.png"><img src="docs/en/conversation-view.png" alt="WhatsApp conversation view"></a><br><sub>A WhatsApp conversation as an agent sees it, with the channel badge FreeScout renders natively</sub></td>
<td width="50%" valign="top"><a href="docs/en/account-health.png"><img src="docs/en/account-health.png" alt="Account health panel"></a><br><sub>Per-account health snapshot, with the live connection test and webhook subscription buttons, and the last error Meta reported for the number itself</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/en/detailed-log.png"><img src="docs/en/detailed-log.png" alt="Detailed logging panel"></a><br><sub>Module settings: detailed logging switched on for a window and kept for a number of days, whether the errors an administrator has to fix are recorded, whether audit records keep a customer's identifiers, and who the module's automatic notes come from</sub></td>
<td width="50%" valign="top"><a href="docs/en/expired-window-banner.png"><img src="docs/en/expired-window-banner.png" alt="Expired window banner"></a><br><sub>Expired-window banner shown in a conversation when the 24h customer window looks closed</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/en/erasure-screen.png"><img src="docs/en/erasure-screen.png" alt="Right of erasure screen"></a><br><sub>Answering a right-of-erasure request: what the module holds about one person, before deciding to erase it</sub></td>
<td width="50%" valign="top"><a href="docs/en/template-picker.png"><img src="docs/en/template-picker.png" alt="Template picker"></a><br><sub>The template picker: each field with Meta's name for it and Meta's example as a hint, and a template it cannot send yet, with the reason</sub></td>
</tr>
</table>

## Feature scope

Currently covers:

- **Plain text** messages, inbound and outbound.
- One or more WhatsApp numbers, each as an independent module account.
- Automatic conversation creation in FreeScout from incoming messages.
- Replies from FreeScout to WhatsApp honoring the core undo window.
- Best-effort tracking of `delivered` and `read` states in the module database; since v1.2.0, a `read` receipt from Meta also marks the outbound thread as opened, using FreeScout's native "opened" indicator. Since v2.1.0, a `played` status (a voice note the customer has listened to) gets the same treatment.
- Since v1.3.0, manual recovery of an expired window with a pre-approved HSM template — see [Expired window recovery](#expired-window-recovery-v130) below.
- Since v1.4.0, media messages (image, video, audio, document): inbound download & attachment, image thumbnail preview, outbound send gated to the open 24h window — see [Media support](#media-support-v140) below.
- Since v1.5.0, inbound location and reaction messages (including quoted-message context), and a connection health panel per account (last inbound/outbound, last error, "Test connection" button).
- Since v1.5.1, official Meta channel IDs (`103`/`104`).
- Since v1.6.0: up to 5 statically-configured recovery templates per account (in addition to the single-template flow from v1.3.0) or any Meta-approved template fetched live via a dynamic picker; inbound stickers and shared contact cards; asynchronous delivery-failure visibility (a note is added if Meta reports a message as failed after initial acceptance); automatic webhook subscription from the account form (no manual Meta Business Manager step).
- Since v1.6.1, guided reactivation of an inactive account straight from "Test connection", with an audit trail (who/when) on the health panel.
- Since v1.7.0: inbound WhatsApp text formatting is rendered rather than shown literally; conversations carry the channel, so FreeScout's own WhatsApp tag and Chat Mode button appear; the customer's last message is marked as read after an agent replies; and a failed delivery reopens the conversation with a quoted excerpt of the message that didn't arrive.
- An administrator screen for answering a right-of-erasure request: search what the module holds about one person by phone number or WhatsApp ID, erase it, and take away a one-time receipt that also states what remains outside the module's reach.

Out of scope:

- Image/video transformation or resizing, image gallery/carousel views.
- A cloud storage adapter (S3, etc.) for media — attachments use FreeScout's existing local storage only.
- Visual `delivered/read` indicators in the conversation (the `read` receipt only opens the thread — see above).
- Chatbots, advanced automations or shared multichannel integrations.
- Linking a number through WhatsApp Web's unofficial companion-device protocol, the way some desktop clients do. It needs no Cloud API approval, which is precisely what makes it tempting, and it is out of scope here on purpose: the protocol is reverse-engineered, Meta can break it whenever it likes, and using it can get the number suspended. On a personal account that is the owner's own bet. On a company's support line a suspension stops every conversation at once, so the module will not take that risk on your behalf.

## What's new in v3.9.0

- **Customers who write with only their WhatsApp ID can now be answered** (#75). A customer who turns on a WhatsApp username can stop sending their phone number, and then the module gets only their business-scoped ID. Until now the module filed those conversations but refused the reply and every template. The reply, its files and templates now go to that ID, and the agent does nothing different. A phone number still comes first: the ID is used when the customer's last message came without a number, and it is taken from that message, never from the customer's record.
- **A message from another WhatsApp ID opens its own conversation** (#75). If two people on the same customer record write with different IDs, a message from one no longer joins the other's conversation, so a reply can't reach the wrong person. It works as a message from another phone number already did, and the same person, or history from before IDs, still joins as before.
- **When Meta won't take a WhatsApp ID for a message** (error `131062`), the agent's note says so and suggests sending a template of another type or telling the administrator, who also gets the error record.
- **Templates, the expired-window banner and the countdown use the mailbox's channel** (#103). Replies already left from the WhatsApp channel of the mailbox the conversation is in, but templates, the banner and the clock took the channel of any message in the conversation, so after a move between two channels' mailboxes they could disagree with the reply. Every send now leaves from the mailbox's channel, and the 24-hour window counts the customer's last message to that channel, as Meta does.
- **A send still in the queue when its conversation moves does not go out from the old channel** (#103). If a reply, file or template is still queued when the conversation moves to another channel's mailbox, or to a mailbox with no channel, nothing is sent and the note asks the agent to send it again. The same goes for a send queued by 3.8.0 from a channel that is not the mailbox's. A template sent from a banner opened before the move, and after the update, is refused, with a message asking to reload the conversation.
- **The texts for a conversation with nobody to send to now name the WhatsApp ID as well as the phone number**, since an ID now counts as someone to send to.
- **A send to a WhatsApp ID is stored like a send to a number**: the ID goes where the right-of-erasure screen looks for it, and a contact erased while the send waits in the queue gets nothing, as with phone numbers.

One thing you may notice: after a conversation moves between two channels' mailboxes, the countdown can show less time, or a closed window, because it now counts only the customer's messages to the new channel. If the customer has never written to that channel, the window there is closed: send a template.

Both changes follow proposals by [@MarkoD](https://github.com/MarkoD) on #75 and #103.

Nothing to configure, no database change, and the FreeScout floor stays at 1.8.234. Tested on FreeScout 1.8.255 and 1.8.256, on MySQL 8.

## What's new in v3.8.0

- **Notes and stored texts are written in the installation's language** (#90), the one chosen in FreeScout's general settings. They used to follow the language of the worker or of the agent's request, and FreeScout's notification job leaves the worker in the last recipient's language, so one installation could get notes in several languages. This covers the module's notes, the one written when an agent changes the customer included, the texts the webhook stores (a new conversation's subject, the placeholders for media and shared contacts, reactions and the like), and an erased contact's name. What is on screen still follows each person's language, and texts already stored keep theirs.
- **The health panel says when the access token can't be checked** (#95): "Can't be checked: the credentials can't be decrypted. See above." It used to show the date stored from the last check, for credentials the module can no longer read. Putting the old `APP_KEY` back shows the real state again.
- **The template picker shows no send button when the channel's secret can't be decrypted** (#87). With a readable token it used to list the templates, and every send was then refused; it now shows the credentials message. And when a deleted channel's events can't be stopped, Meta's reason on screen is now escaped and cut to 300 characters, as are Meta's error and the number's verified name after testing the connection or subscribing to webhooks.
- **Log levels say whether someone needs to act** (#102). A webhook whose channel was deleted or switched off after it arrived and before it was processed (one refused on arrival is still a warning), a message event with no `phone_number_id` or for a channel with no mailbox, an error record the module could not write, and a number or ID it could not add to a customer are now errors, so they show at `APP_LOG_LEVEL=error`. The line for every incoming webhook is now debug, and a second error code from Meta for the same message goes into the failure line instead of a line of its own. If the module can't store Meta's error code, the agent still gets the note about the failed delivery.
- **A template that can't be put on the queue leaves nothing behind.** The agent used to get an error page, and templates in that conversation stayed blocked for up to ten minutes. Now the audit thread is removed, the conversation's count and preview are put back, and the agent is told the template could not be queued and asked to try again; nothing blocks sending it again.
- **A database error in the module no longer writes the customer's number to `laravel.log`**, nor Meta's message ID or the message text. In a job, on the module's pages, in the webhook or in a hook the module adds to FreeScout, the log gets the error's codes and where it happened, without the values. On PHP 7.4 and later, any other error raised while the module runs is logged without the arguments of the calls that led to it. Errors in FreeScout's own code, outside the module, are not covered.
- **An account event Meta sends again with a new time is processed once** (#58).
- **An incoming message is skipped as a repeat only when it is really already stored.** When saving a message failed because of a duplicate, the module took it for Meta sending the message again, even when the duplicate was in the customer or the conversation, so the message could be lost with nobody told. PostgreSQL's duplicate error was not recognised, so a real repeat there failed the job. Now it is skipped only when the message is found recorded, on MySQL and on PostgreSQL. Anything else is tried again, and nothing from the message goes to the log. Reported by [@MarkoD](https://github.com/MarkoD).
- **A template refused because the customer wrote with their WhatsApp ID only now says so** (#113). The banner said no phone number was on file, and a send from the banner or the template list was refused as having no number that could be resolved, which misled agents who saw a number on the customer's card. Which sends are refused does not change.
- **On FreeScout 1.8.255 and 1.8.256 the dashboard no longer offers "New Conversation" for a WhatsApp mailbox**, which led to a refusal. On 1.8.256 the mailbox settings button keeps its normal shape in the sidebar.
- **The module now also speaks Slovak**: its screens, notes and messages, this README, the contribution guide, the security policy and the code of conduct, reviewed by [@MarkoD](https://github.com/MarkoD). The screenshots stay in English for now.

One thing you may notice: an agent whose FreeScout is in another language than the installation's now reads the module's notes in the installation's language.

Reported by [@MarkoD](https://github.com/MarkoD) in #90, #95, #102, #87, #58, #111, #113 and #114, who also proposed the shape of the #90 and #95 fixes.

Nothing to configure, no database change, and the FreeScout floor stays at 1.8.234. Tested on FreeScout 1.8.255 and 1.8.256, on MySQL 8.

## What's new in v3.7.2

- **A reply or template is refused when the customer's last message came with their WhatsApp ID only** (#76), whether or not the customer was changed. It used to go to the number on the customer's record, although nothing tied that number to the person who wrote. The reply's note says the last message had no phone number and asks for the reply to be sent again once a message from the customer arrives with one; the expired-window banner says the contact has only their WhatsApp ID and shows no send button. A last message emptied after a right-of-erasure request gets the usual note for a contact with no phone number.
- **The notes for a customer with several numbers no longer ask you to remove one** (#76), which nothing in FreeScout lets an agent do. They say to send the reply again once the customer writes again from the number to use or, for a template, that you can answer them there.
- **The template picker names a refused field by the label it shows** (#92), such as "Header" or "Variable 1" instead of `{{1}}`, and a value made only of spaces now marks its field.
- **The blue ticks work again after a conversation is moved to another mailbox** (#103). The read receipt went through the new mailbox's account, which Meta refuses for a message another account received, so they had stopped since 3.5.0; it now goes through the account that received the message.
- **A reply, file or template no longer goes out twice when two runs of the same send overlap** (#98). The place a send holds now lasts as long as its row, and a run that finds it taken ends without sending. It took two queue workers, or a worker that stalled and had its job picked up again; FreeScout's own scheduler runs one.
- **The customer's phone number no longer reaches `laravel.log` in two cases** (#98, #77): when two runs of the same reply race, because the database's duplicate-key error carried it, and when recording Meta's acceptance fails, because Meta's message ID carries it.
- **Two more places no longer write the customer's number to `laravel.log`** (#98, #77): a failed send recorded by two runs at once, where the database's duplicate-key error carried it (the second run now ends quietly, since the other one writes the note), and a job that could not be put back on the queue, whose error carried the serialized job (it is now rethrown without it).
- **When Meta accepted a send and the module could not record it, the agent now gets the "not confirmed" note** (#77) instead of silence. Nothing is sent again, and the note arrives with the retry, a minute or so later.
- **Two template sends for the same conversation at the same instant can no longer both go out** (#91), whether from two agents or two forms. The second is refused as pending. In the rare case the conversation stays busy too long (a deadlock, or a wait that runs out), the agent reads "The template was not sent: someone else was changing this conversation at the same moment. Please try again."
- The reply hook no longer puts the text in the first file's caption when the text already has its row from an earlier run that saw no file (#98).

One thing you may notice: agents will see more refusals than before, also in conversations where nobody changed the customer. Each one says why.

Reported by [@MarkoD](https://github.com/MarkoD) in #76, #92, #103, #98, #91 and #77.

Nothing to configure, one database change that only adds a column and its unique index (FreeScout applies it on update), and the FreeScout floor stays at 1.8.234. Tested up to FreeScout 1.8.254, and on `master`, on MySQL 8.

Older releases are listed on the [releases page](https://github.com/losimo/freescout-meta-whatsapp/releases).

## FreeScout compatibility

| Module version | FreeScout it expects |
|---|---|
| 1.10.0 and later | 1.8.234 or newer |
| up to 1.9.1 | any 1.8.x |

Tested up to FreeScout 1.8.256.

From 1.10.0 the module uses the conversation status API that FreeScout added in 1.8.234, so that a status contributed by another module is understood rather than filed as unknown. On anything older it falls back to the previous behaviour, which is exactly right there, since a core without that API cannot carry custom statuses either. Nothing breaks; the channel settings screen tells you what it found.

Newer than 1.8.234 is worth having on its own: 1.8.235, 1.8.236 and 1.8.237 each closed security issues in FreeScout. 1.8.234 itself is also where FreeScout's own HTML sanitizer started allowing the `<code>` tag; on anything older, the monospace formatting this module renders for inbound WhatsApp text (see [Feature scope](#feature-scope)) gets silently stripped by the core, not by this module.

1.8.252 is worth having for a reason that belongs to this module: it is the release where FreeScout's own sidebar stopped offering **New Conversation** on a mailbox that is not connected, which is what a WhatsApp mailbox is. Until then the module hid that button with a stylesheet rule, and the rule still ships because the module still supports 1.8.234 and up; from 1.8.252 it matches nothing. 1.8.255 brings the button back in a new place, so the rule applies again there and in 1.8.256. Starting a conversation by hand was refused server-side on every supported version anyway, so this changes what you see rather than what you can do.

**Before you update FreeScout past 1.8.253, update this module.** FreeScout 1.8.254 removes the `customers.channel_id` column, which module versions up to 3.2.0 still read: on that core their right-of-erasure screen fails and every customer merge logs a false error. This version measures the database instead of trusting the version number, because FreeScout's updater replaces the files before it runs the migrations, and works on both sides. The same release widens WhatsApp IDs to 191 characters, and the module uses that width as soon as the column has it.

## Installation

Follow FreeScout's [official custom module installation guide](https://github.com/freescout-help-desk/freescout/wiki/FreeScout-Modules#3-installing-custom-modules):

1. Download the module zip from the [Releases page](https://github.com/losimo/freescout-meta-whatsapp/releases) (or copy/symlink the module source) into `Modules/MetaWhatsApp` of your FreeScout installation.

> **Note for manual installs**
>
> If you copy or symlink the module source directly instead of using the zip from the Releases page, run `composer dump-autoload` from the FreeScout root before activating the module. This is required when your installation uses optimized/cached autoloading (e.g. `composer install --optimize-autoloader`) — otherwise FreeScout won't find the module's classes.

2. Go to **Manage → Modules** in FreeScout and activate **MetaWhatsApp**. FreeScout runs the module's migrations and clears the cache automatically.
3. The module appears under **Manage → WhatsApp** for administrator users.
4. Check it is really reachable: open `https://your-freescout/meta-whatsapp/webhook` in a browser. You should see a plain-text line saying MetaWhatsApp is installed and the endpoint is reachable. That is the same URL you will paste into Meta later, and it answers without logging in, so it works even if something is wrong with sessions or permissions.

> If step 4 gives you a page-not-found instead, the module's routes are not reaching FreeScout. See [Troubleshooting](#troubleshooting) before configuring anything in Meta.

If you prefer the command line (e.g. on a server without UI access to the module manager), the equivalent steps are:

```bash
php artisan module:enable MetaWhatsApp
php artisan module:migrate MetaWhatsApp
php artisan freescout:clear-cache
```

The module creates three tables of its own:

- `meta_whatsapp_accounts`
- `meta_whatsapp_messages`
- `meta_whatsapp_account_events`

It never runs `ALTER` on FreeScout core tables.

## Meta prerequisites

Before configuring the channel in FreeScout, prepare a minimal setup at [Meta for Developers](https://developers.facebook.com):

1. A Business-type **App** with the **WhatsApp** product added.
2. A **phone number** registered in the WhatsApp product.
3. The following values:

| Value | Where to find it |
|---|---|
| **Phone Number ID** | App Dashboard → WhatsApp → API Setup |
| **WABA ID** | App Dashboard → WhatsApp → API Setup |
| **Access Token** | See the permanent token note |
| **App Secret** | App Dashboard → App Settings → Basic |
| **App ID** (optional) | The same screen, right next to the App Secret. With it the module can tell you when the access token expires |

> **Important note about the token**
>
> The token shown on the **API Setup** screen is temporary and usually expires in 24 hours. For a real environment, generate a **permanent System User token** from Meta Business Manager, with the permissions:
>
> - `whatsapp_business_messaging`
> - `whatsapp_business_management`
>
> The system user needs the App and **both** accounts: the **WhatsApp account** (your phone number) and the **Messaging account** (billing and templates). An Admin system user has them by default. An Employee one does not: in Business Settings → System users → **Assign assets**, give it the App and access to each of the two accounts, one by one, because assigning one does not assign the other. Without both, Meta refuses the calls with a permission error such as `(#10)` or `(#200)`.

> **Keep all your WhatsApp numbers in one business portfolio**
>
> The module supports numbers from a single Meta business portfolio. A business-scoped user ID belongs to one portfolio: the same person gets the same ID from every number in your portfolio, whichever WABA a number belongs to, and a different ID in another portfolio. With numbers split across portfolios the module cannot recognise that person as one customer, and messages sent to a business-scoped ID from a number in another portfolio fail. Parent business-scoped user IDs, which Meta offers for sharing an ID across portfolios, are not supported. See [Meta's note on business-scoped user IDs](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-scoped-user-ids/#business-scoped-user-id).

## Channel configuration

### In FreeScout

From **Manage → WhatsApp → Add account**:

1. Enter the **channel name**.
2. Enter the **phone number** in E.164 format (`+34...`).
3. Fill in **Phone Number ID**, **Messaging account ID**, **Access Token** and **App Secret**.

> **On the name.** Meta is splitting the WhatsApp Business Account into a **WhatsApp account**, which holds one phone number, and a **Messaging account**, which holds templates, billing and webhook subscriptions. Your existing WABA ID carries on as the Messaging account ID: the value is unchanged, and so is everything this module does with it. Meta's own screens still say WABA ID, so that is the name used below where it tells you where to look.
4. Copy the auto-generated **verify token**.
5. Copy the **webhook URL** shown by the module (it always has the form `https://your-domain/meta-whatsapp/webhook`, shared by all accounts).
6. Choose whether to:
   - create a new mailbox (recommended), or
   - link a compatible existing one (no mail servers configured and not linked to another WhatsApp account; the dropdown only lists valid ones).
7. Save the account.

### Removing a channel

From **Manage → WhatsApp**, deleting a channel removes it from Meta's side as well: the module asks Meta to drop the webhook subscription for that number, so events stop arriving. If Meta refuses, for example because the access token has expired, the channel is still deleted and the module tells you to remove the subscription by hand in the App Dashboard.

Two things go with the channel, and both are deliberate:

- **The module's message records for that channel.** They hold the contact's phone number and Meta's message ids, and once the channel is gone nothing can reach them from any screen, so they are deleted rather than left behind. The conversations themselves stay in FreeScout, untouched.
- **Everything this module adds to the mailbox.** The mailbox becomes an ordinary one again, so the Cc and Bcc fields come back, the technical address appears under the mailbox name instead of the phone number, the New Conversation button returns, and the window countdown and template button are gone. Nothing is broken; it is simply no longer a WhatsApp mailbox.

Deleting the **mailbox** instead, from FreeScout's own mailbox settings, deletes the channel with it. A reply that was already queued when either happened is not sent, and the agent gets a note in the conversation saying so.

### In Meta

From **App Dashboard → WhatsApp → Configuration → Webhook**:

1. In **Callback URL**, paste the module's webhook URL.
2. In **Verify Token**, paste the verify token generated in FreeScout.
3. Press **Verify and save**.
4. Under **Webhook fields**, enable at least the **messages** field. For the account events record, enable `message_template_status_update`, `template_category_update`, `account_update`, `account_alerts`, `phone_number_quality_update` and `account_review_update` as well; what each one reports is in the [capability matrix](docs/capability-matrix.md).

> **Important requirement**
>
> The webhook URL must be public, reachable over HTTPS and carry a valid certificate. Meta does not accept self-signed certificates.

Once configured correctly, a message sent to the WhatsApp number creates a conversation in the linked mailbox.

**Do not onboard to the Marketing Messages API yet.** The module does not send through it yet:

- the module sends every template through `/messages`, so onboarding brings nothing for now;
- after onboarding, Meta shares message activity (delivery status, read, clicked) by default ([Onboarding](https://developers.facebook.com/documentation/business-messaging/whatsapp/marketing-messages/onboarding)); it can be turned off in the WhatsApp Business account settings;
- if your account is already onboarded, leave `disable_marketing_messages_on_cloud_api` off: when it is on, `/messages` refuses marketing templates with error 131063, so every marketing template sent from FreeScout would fail ([Send marketing messages](https://developers.facebook.com/documentation/business-messaging/whatsapp/marketing-messages/send-marketing-messages)).

This note goes away with the version that sends through the Marketing Messages API.

## Daily operation

- Incoming messages create a new conversation or are appended to the customer's open conversation.
- Customer identity is resolved by phone number, as described below.
- Replying from FreeScout sends the reply to WhatsApp **after the 15 seconds** of the core undo window.
- If the agent undoes the reply within that margin, nothing is sent.
- **Internal notes are never sent** to the customer.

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

When the customer window looks expired, a banner appears in the conversation offering to send a **single pre-approved WhatsApp template**, configured per account (name + language). Sending is always **manual**: an agent clicks the button in the banner, there is no automatic template retry.

- Only **one** template per account is supported; there is no template picker and no variables/parameters.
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

## Personal data

[What this module stores about your customers, where, and what is removed when you delete a customer or a conversation](docs/personal-data.md). It also states the gaps plainly, including the three places erasure cannot reach: the detailed log file, the core's job queue, and the two channel columns FreeScout writes on a customer and never clears.

## Known limitations

These limitations are known and accepted within the current feature scope:

- Message types other than text, media (incl. stickers), button, location, reaction and contacts (e.g. `order`, `interactive` list replies, or anything Meta delivers as `unsupported`) cannot be rendered. Since v3.0.0 they are no longer dropped: the message arrives in the conversation as an **Unsupported message** entry, naming the kind when Meta names it, and counts for the 24-hour window like any other. It appears where the customer's own message would, because that is what it is, so it also reopens a closed conversation and notifies the assigned agent. What they actually sent is only visible in WhatsApp. Announcements *about* a message (a deletion, an edit, a pin) are not shown and do not reopen anything.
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

## Go-live checklist

Before moving from testing to production:

1. ☐ Confirm the installation is publicly reachable over HTTPS.
2. ☐ Use a valid certificate.
3. ☐ Generate a **permanent System User token**, with the App, the WhatsApp account and the Messaging account assigned to that system user.
4. ☐ Remove test accounts and conversations you no longer need.
5. ☐ Create the real account in the module with the final credentials.
6. ☐ Configure the real webhook in Meta with the correct URL and verify token.
7. ☐ Confirm the `messages` field subscription is active.
8. ☐ Send a real message to the number and confirm it reaches FreeScout.
9. ☐ Reply from FreeScout within the 24-hour window and confirm it reaches the phone.
10. ☐ Confirm the queue worker runs continuously.
11. ☐ Review the logs after the first real tests.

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

**To be e-mailed about Meta errors**, go to **Settings » Alerts**, tick `metawhatsapp_errors` under logs monitoring and choose how often. That log holds every error an administrator has to fix: a refused or failed send whose code points at the account, the number, a template or a limit, an error Meta reports for the number with no message attached (the rate limit is one), a failure for a message the module has no record of, and an account event rated as an error. Each record carries Meta's code and title, the channel and the conversation number, and never a phone number, a WhatsApp ID or a message's text. An error about one customer only, such as a closed 24-hour window, stays in that conversation's note. The switch for this log is on the module's settings page and is on unless you turn it off; with it off, an error Meta reports for the number with no message still shows on the channel's health panel until a send goes through or a message arrives.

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
| Test connection or sending fails with a permission error such as `(#10) Viewer cannot access the provided Paid Message Account` or `(#200)` | The system user behind the token, not your credentials or the module. It needs the App and access to both the WhatsApp account and the Messaging account, assigned one by one in Business Settings (see the token note above) |
| Large attachments never arrive while small ones do | PHP's `memory_limit`. Incoming media is held in memory and WhatsApp accepts documents of up to 100 MB. The module now refuses an oversized file and keeps the message, rather than losing both |

If you would like us to look, the two useful things are the text of any notice on the settings screen and the module's own log lines:

```bash
grep MetaWhatsApp storage/logs/laravel-$(date +%Y-%m-%d).log
```

Please take out customer phone numbers and message text before posting them.

## Tests

Run the module test suite with:

```bash
vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php Modules/MetaWhatsApp/Tests
```

Tests run against the installation database with per-test rollback and leave no persistent data.

## License

AGPL-3.0, same as FreeScout.

## Trademarks

WhatsApp and Meta are trademarks of Meta Platforms, Inc. This module is an
independent project, not affiliated with or endorsed by Meta Platforms, Inc.,
and it uses those names only to say which service it connects to.

## Credits

The phone glyph in the module icon is from Font Awesome Free 6.7.2 by
Fonticons, Inc., licensed under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).
It has been recoloured white and placed on a solid FreeScout-blue field.
