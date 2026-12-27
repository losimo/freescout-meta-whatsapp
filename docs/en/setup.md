# Setting up MetaWhatsApp

[Back to the README](../../README.md) · [Daily use](daily-use.md) · [Troubleshooting](troubleshooting.md)

The full detail behind the [quick start](../../README.md#quick-start), in the order you need it.

## Installation

Follow FreeScout's [official custom module installation guide](https://github.com/freescout-help-desk/freescout/wiki/FreeScout-Modules#3-installing-custom-modules):

1. Download the module zip from the [Releases page](https://github.com/losimo/freescout-meta-whatsapp/releases) (or copy/symlink the module source) into `Modules/MetaWhatsApp` of your FreeScout installation.

> **Note for manual installs**
>
> If you copy or symlink the module source directly instead of using the zip from the Releases page, run `composer dump-autoload` from the FreeScout root before activating the module. This is required when your installation uses optimized/cached autoloading (e.g. `composer install --optimize-autoloader`) — otherwise FreeScout won't find the module's classes.

2. Go to **Manage → Modules** in FreeScout and activate **MetaWhatsApp**. FreeScout runs the module's migrations and clears the cache automatically.
3. The module appears under **Manage → WhatsApp** for administrator users.
4. Check it is really reachable: open `https://your-freescout/meta-whatsapp/webhook` in a browser. You should see a plain-text line saying MetaWhatsApp is installed and the endpoint is reachable. That is the same URL you will paste into Meta later, and it answers without logging in, so it works even if something is wrong with sessions or permissions.

> If step 4 gives you a page-not-found instead, the module's routes are not reaching FreeScout. See [Troubleshooting](troubleshooting.md) before configuring anything in Meta.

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
2. A **phone number** added, verified and [registered](#register-the-number) in the WhatsApp product.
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

> **Is the number already in use in the WhatsApp or WhatsApp Business app?**
>
> To use it with this module, you first have to delete that account in the app. **Its chat history will be lost**, and the number won't work in the WhatsApp Business app while it is on the Cloud API. Back up your chats first, or use a different number. [Meta explains the steps](https://developers.facebook.com/documentation/business-messaging/whatsapp/solution-providers/migrate-existing-whatsapp-number-to-a-business-account).

<a id="register-the-number"></a>

> **Register the phone number**
>
> Adding the number and verifying it in WhatsApp Manager isn't enough: Meta also wants it registered for the Cloud API, and [says](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-phone-numbers/registration) this can only be done with an API call, not from its screens. Without it, sending fails with `133010`. If your number already sends through the Cloud API, skip this. Otherwise, run this once from a terminal, with your Phone Number ID, your access token and a 6-digit PIN:
>
> ```bash
> curl 'https://graph.facebook.com/v27.0/PHONE_NUMBER_ID/register' \
>   -H 'Content-Type: application/json' \
>   -H 'Authorization: Bearer ACCESS_TOKEN' \
>   -d '{"messaging_product": "whatsapp", "pin": "123456"}'
> ```
>
> Meta is retiring this PIN, number by number. If WhatsApp Manager no longer shows a **Two-step verification** tab for yours, any 6 digits will do: Meta still asks for them but [ignores them](https://developers.facebook.com/documentation/business-messaging/whatsapp/account-model-evolution/#2fa-pin). If the tab is there, use the current PIN, or, if two-step verification is off, choose 6 digits of your own and keep them safe, because they become the PIN. Meta answers `{"success": true}`, and allows 10 attempts per number in 72 hours.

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
4. Under **Webhook fields**, enable at least the **messages** field. For the account events record, enable `message_template_status_update`, `template_category_update`, `account_update`, `account_alerts`, `phone_number_quality_update` and `account_review_update` as well; what each one reports is in the [capability matrix](../capability-matrix.md).

> **Important requirement**
>
> The webhook URL must be public, reachable over HTTPS and carry a valid certificate. Meta does not accept self-signed certificates.

Once configured correctly, a message sent to the WhatsApp number creates a conversation in the linked mailbox.

**Do not onboard to the Marketing Messages API yet.** The module does not send through it yet:

- the module sends every template through `/messages`, so onboarding brings nothing for now;
- after onboarding, Meta shares message activity (delivery status, read, clicked) by default ([Onboarding](https://developers.facebook.com/documentation/business-messaging/whatsapp/marketing-messages/onboarding)); it can be turned off in the WhatsApp Business account settings;
- if your account is already onboarded, leave `disable_marketing_messages_on_cloud_api` off: when it is on, `/messages` refuses marketing templates with error 131063, so every marketing template sent from FreeScout would fail ([Send marketing messages](https://developers.facebook.com/documentation/business-messaging/whatsapp/marketing-messages/send-marketing-messages)).

This note goes away with the version that sends through the Marketing Messages API.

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

## FreeScout compatibility

| Module version | FreeScout it expects |
|---|---|
| 1.10.0 and later | 1.8.234 or newer |
| up to 1.9.1 | any 1.8.x |

Tested up to FreeScout 1.8.256.

From 1.10.0 the module uses the conversation status API that FreeScout added in 1.8.234, so that a status contributed by another module is understood rather than filed as unknown. On anything older it falls back to the previous behaviour, which is exactly right there, since a core without that API cannot carry custom statuses either. Nothing breaks; the channel settings screen tells you what it found.

Newer than 1.8.234 is worth having on its own: 1.8.235, 1.8.236 and 1.8.237 each closed security issues in FreeScout. 1.8.234 itself is also where FreeScout's own HTML sanitizer started allowing the `<code>` tag; on anything older, the monospace formatting this module renders for inbound WhatsApp text (see [Features](../../README.md#features)) gets silently stripped by the core, not by this module.

1.8.252 is worth having for a reason that belongs to this module: it is the release where FreeScout's own sidebar stopped offering **New Conversation** on a mailbox that is not connected, which is what a WhatsApp mailbox is. Until then the module hid that button with a stylesheet rule, and the rule still ships because the module still supports 1.8.234 and up; from 1.8.252 it matches nothing. 1.8.255 brings the button back in a new place, so the rule applies again there and in 1.8.256. Starting a conversation by hand was refused server-side on every supported version anyway, so this changes what you see rather than what you can do.

**Before you update FreeScout past 1.8.253, update this module.** FreeScout 1.8.254 removes the `customers.channel_id` column, which module versions up to 3.2.0 still read: on that core their right-of-erasure screen fails and every customer merge logs a false error. This version measures the database instead of trusting the version number, because FreeScout's updater replaces the files before it runs the migrations, and works on both sides. The same release widens WhatsApp IDs to 191 characters, and the module uses that width as soon as the column has it.
