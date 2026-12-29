<div align="center">

<img src="Public/img/icon.svg" alt="" width="96">

# MetaWhatsApp

Answer your WhatsApp Business customers from FreeScout

[![Latest release](https://img.shields.io/github/v/release/losimo/freescout-meta-whatsapp)](https://github.com/losimo/freescout-meta-whatsapp/releases/latest) [![License](https://img.shields.io/github/license/losimo/freescout-meta-whatsapp)](LICENSE) [![FreeScout version](https://img.shields.io/badge/FreeScout-1.8.234%2B-0078D7)](#freescout-compatibility) [![PHP version](https://img.shields.io/badge/PHP-7.1%2B-777BB4)](#freescout-compatibility)

[Català](README.ca.md) · [English](README.md) · [Castellano](README.es.md) · [Nederlands](README.nl.md) · [Slovenčina](README.sk.md)

**[Quick start](#quick-start) · [Features](#features) · [Limits](#known-limitations) · [Troubleshooting](docs/en/troubleshooting.md) · [Security](SECURITY.md) · [Releases](https://github.com/losimo/freescout-meta-whatsapp/releases)**

</div>

The module connects FreeScout **directly to Meta's Cloud API**, with your own Meta account and no paid intermediary. When a message can't be delivered, it tells the agent why.

<a href="docs/en/conversation-view.png"><img src="docs/en/conversation-view.png" alt="A WhatsApp conversation in FreeScout, as an agent sees it"></a>

> [!NOTE]
> **Check that your WhatsApp Business Account has a payment method on file.** Industry sources report that accounts without one stop having their service messages delivered, rather than being billed afterwards. It is on no Meta page, this module cannot check it for you, and the failure is a quiet one: customers keep writing and replies stop arriving. See [What Meta charges](docs/en/daily-use.md#what-meta-charges).

<!-- Revisit when Meta publishes the allowance itself, or stops contradicting
     itself between the pricing page and the changelog. As of November 2026 the
     changelog still says service conversations have been free since November
     2024. -->

> **Latest release: 3.11.0.** The 24-hour window now counts the customer's messages in all their conversations with the same number. See the [releases](https://github.com/losimo/freescout-meta-whatsapp/releases) and the full [changelog](CHANGELOG.md).

## <a id="installation"></a>Quick start

<a id="freescout-compatibility"></a>**You need** FreeScout 1.8.234 or newer (tested up to 1.8.256), PHP 7.1 or newer, a public HTTPS address, FreeScout's cron running, and a phone number for WhatsApp. More on [versions](docs/en/setup.md#freescout-compatibility).

> **Is the number already in use in the WhatsApp or WhatsApp Business app?** You first have to delete that account in the app, and **its chat history will be lost**. Back up your chats, or use a different number. [What to know first](docs/en/setup.md#meta-prerequisites).

1. <a id="meta-prerequisites"></a><a id="in-meta"></a>**Install the module.** Download the zip from the [releases page](https://github.com/losimo/freescout-meta-whatsapp/releases), unpack it into `Modules/MetaWhatsApp` and activate it in **Manage → Modules**. [Installation](docs/en/setup.md#installation)
2. **Prepare Meta.** Create a Business-type App with the WhatsApp product, [register the phone number](docs/en/setup.md#register-the-number) and get the Phone Number ID, the Messaging account ID (Meta's screens still call it **WABA ID**), a permanent access token and the App Secret. [Meta prerequisites](docs/en/setup.md#meta-prerequisites)
3. **Add the channel.** In **Manage → WhatsApp → Add account**, paste those four values and save. [In FreeScout](docs/en/setup.md#in-freescout)
4. **Connect the webhook.** Copy the webhook URL and the verify token from the account page into Meta, and enable the `messages` field. [In Meta](docs/en/setup.md#in-meta)
5. **Try it.** Write to the number from a phone, answer from FreeScout and check that the reply arrives.

If step 5 doesn't work, go to [Troubleshooting](docs/en/troubleshooting.md). Before using it with customers, go through the [go-live checklist](docs/en/setup.md#go-live-checklist).

## <a id="media-support-v140"></a>Features

| Area | What it does |
|---|---|
| **Messages** | Receives text, images, video, audio, documents, stickers, locations, contacts and reactions. Sends text and files. Anything it can't show arrives as an "Unsupported message" entry, so nobody misses that the customer wrote. |
| **24-hour window** | A live countdown in the conversation. When the window closes, a banner offers an approved template. [More](docs/en/daily-use.md#the-24-hour-window) |
| **Templates** | Up to 5 fixed ones per account, or a picker with the templates Meta has approved, with their variables. An agent always sends them. |
| **Failed messages** | The agent gets a note with the reason and the conversation reopens. Errors an administrator has to fix can also arrive by e-mail. |
| **Several numbers** | Each number is its own channel, and replies leave from the channel of the conversation's mailbox. |
| **Customers** | Matched by phone number or WhatsApp ID, never by the profile name. A change of number is followed. [More](docs/en/daily-use.md#who-the-message-is-filed-under) |
| **Account health** | Connection test, latest activity, last error, and an optional log of what Meta reports about the account. |
| **Personal data** | A screen to find and erase what the module holds about one person, with a receipt. [What is stored, and where](docs/personal-data.md) |
| **Security** | Webhook calls without a valid signature from Meta are rejected. Credentials are stored encrypted. |
| **FreeScout** | No core file is changed, and e-mail mailboxes work as before. In English, Catalan, Spanish, Dutch and Slovak. |

The [capability matrix](docs/capability-matrix.md) has the detail, type by type.

## Screenshots

<table>
<tr>
<td width="50%" valign="top"><a href="docs/en/accounts-list.png"><img src="docs/en/accounts-list.png" alt="WhatsApp accounts list"></a><br><sub>List of configured WhatsApp channels</sub></td>
<td width="50%" valign="top"><a href="docs/en/add-channel.png"><img src="docs/en/add-channel.png" alt="Add channel form"></a><br><sub>Adding a new channel (channel-first form)</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/en/account-health.png"><img src="docs/en/account-health.png" alt="Account health panel"></a><br><sub>Per-account health snapshot, with the live connection test and webhook subscription buttons, and the last error Meta reported for the number itself</sub></td>
<td width="50%" valign="top"><a href="docs/en/detailed-log.png"><img src="docs/en/detailed-log.png" alt="Detailed logging panel"></a><br><sub>Module settings: detailed logging switched on for a window and kept for a number of days, whether the errors an administrator has to fix are recorded, whether audit records keep a customer's identifiers, and who the module's automatic notes come from</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/en/expired-window-banner.png"><img src="docs/en/expired-window-banner.png" alt="Expired window banner"></a><br><sub>Expired-window banner shown in a conversation when the 24h customer window looks closed</sub></td>
<td width="50%" valign="top"><a href="docs/en/erasure-screen.png"><img src="docs/en/erasure-screen.png" alt="Right of erasure screen"></a><br><sub>Answering a right-of-erasure request: what the module holds about one person, before deciding to erase it</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/en/template-picker.png"><img src="docs/en/template-picker.png" alt="Template picker"></a><br><sub>The template picker: each field with Meta's name for it and Meta's example as a hint, and a template it cannot send yet, with the reason</sub></td>
<td width="50%"></td>
</tr>
</table>

## <a id="known-limitations"></a>Limits

- **The customer writes first.** An agent can't start a WhatsApp conversation from FreeScout yet.
- **Outside the 24-hour window, only templates.** This is Meta's rule, and it includes files.
- **Templates with an image, video, document or location in the header** can't be sent yet.
- **Marketing Messages API:** don't onboard to it yet, because the module doesn't send through it. [Why](docs/en/setup.md#in-meta)
- **Numbers in one business portfolio.** Numbers from several Meta portfolios are not supported. [Why](docs/en/setup.md#meta-prerequisites)

[All known limitations](docs/en/daily-use.md#known-limitations)

What we leave out on purpose: chatbots, bulk campaigns and automations, and connecting through WhatsApp Web's unofficial protocol. That protocol is reverse-engineered, and using it can get your number suspended, which on a support line stops every conversation at once.

## Direct to Meta, or through an intermediary

There are two ways to connect a helpdesk to WhatsApp. This module uses the first one. The other can suit you better if you'd rather have someone else help you with the Meta side.

| | Direct to Meta (this module) | Through an intermediary |
|---|---|---|
| **What you pay** | Meta's rates. The module is free and takes no commission | Meta's rates plus the intermediary's fee, by month or by message¹ |
| **Where messages go** | Between Meta and your FreeScout | They also pass through the intermediary |
| **Account and access** | Your own Meta account and access token | You give the intermediary access to your account, or use one it provides² |
| **Setting it up** | You create the Meta App, the token and the webhook, with our [setup guide](docs/en/setup.md) | Usually simpler, with the intermediary's support² |
| **Keeping the number in the WhatsApp Business app** | Not possible | Possible with some Meta partners³ |

<sub>Checked on 27 December 2026. ¹ For example, [Twilio](https://www.twilio.com/en-us/whatsapp/pricing) charges $0.005 per message, in or out, and [1msg.io](https://1msg.io/) $39 per channel per month. ² From the same 1msg.io page and [Twilio's sign-up guide](https://www.twilio.com/docs/whatsapp/self-sign-up). ³ [Meta's page on moving a number](https://developers.facebook.com/documentation/business-messaging/whatsapp/solution-providers/migrate-existing-whatsapp-number-to-a-business-account).</sub>

**If you need something else**, these open source projects also use Meta's official API:

- [wacrm](https://github.com/ArnasDon/wacrm): a WhatsApp CRM, for sales pipelines, campaigns and automations.
- [libredesk](https://github.com/abhinavxd/libredesk): a helpdesk with WhatsApp, for teams that don't use FreeScout.

## Documentation

- <a id="when-it-is-not-the-module"></a><a id="troubleshooting"></a><a id="register-the-number"></a>[Setup](docs/en/setup.md): installation, Meta, the channel, the go-live checklist and compatibility
- [Daily use](docs/en/daily-use.md): how customers are matched, the 24-hour window, what Meta charges, files and templates
- [Troubleshooting](docs/en/troubleshooting.md): symptoms, logs, and [when it is not the module](docs/en/troubleshooting.md#when-it-is-not-the-module)
- [Personal data](docs/personal-data.md) · [Capability matrix](docs/capability-matrix.md) · [Changelog](CHANGELOG.md)

## Community

Questions, bugs and ideas are welcome in the [issues](https://github.com/losimo/freescout-meta-whatsapp/issues). To take part, see the [contributing guide](CONTRIBUTING.md) and the [code of conduct](CODE_OF_CONDUCT.md). To report a vulnerability in private, see the [security policy](SECURITY.md).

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
