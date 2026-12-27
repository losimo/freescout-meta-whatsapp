# Nastavenie modulu MetaWhatsApp

[Späť na README](../../README.sk.md) · [Každodenné používanie](daily-use.md) · [Riešenie problémov](troubleshooting.md)

Všetky podrobnosti k [rýchlemu štartu](../../README.sk.md#rýchly-štart) v poradí, v akom ich budete potrebovať.

## Inštalácia

Postupujte podľa [oficiálneho návodu FreeScout na inštaláciu vlastných modulov](https://github.com/freescout-help-desk/freescout/wiki/FreeScout-Modules#3-installing-custom-modules):

1. Stiahnite si zip modulu zo [stránky Releases](https://github.com/losimo/freescout-meta-whatsapp/releases) (alebo skopírujte či symbolicky prepojte zdrojový kód modulu) do `Modules/MetaWhatsApp` vo vašej inštalácii FreeScout.

> **Poznámka k ručnej inštalácii**
>
> Ak namiesto zipu zo stránky Releases priamo kopírujete alebo symbolicky prepájate zdrojový kód modulu, pred aktiváciou modulu spustite v koreňovom adresári FreeScout príkaz `composer dump-autoload`. Je to nutné, keď vaša inštalácia používa optimalizovaný alebo uložený autoloading (napr. `composer install --optimize-autoloader`); inak FreeScout triedy modulu nenájde.

2. V aplikácii FreeScout prejdite do časti **Spravovať → Moduly** a aktivujte **MetaWhatsApp**. FreeScout automaticky spustí migrácie modulu a vymaže vyrovnávaciu pamäť.
3. Modul sa používateľom s rolou administrátora zobrazí v časti **Spravovať → WhatsApp**.
4. Overte, či je naozaj dostupný: otvorte v prehliadači `https://vas-freescout/meta-whatsapp/webhook`. Mali by ste vidieť riadok obyčajného textu, ktorý hovorí, že MetaWhatsApp je nainštalovaný a koncový bod je dostupný. Je to tá istá URL, ktorú neskôr vložíte do nastavení na strane Meta, a odpovedá bez prihlásenia, takže funguje, aj keď je niečo v neporiadku s reláciami alebo oprávneniami.

> Ak vám krok 4 namiesto toho zobrazí stránku, ktorá nebola nájdená, trasy modulu sa do aplikácie FreeScout nedostávajú. Skôr ako začnete čokoľvek nastavovať na strane Meta, pozrite [Riešenie problémov](troubleshooting.md).

Ak uprednostňujete príkazový riadok (napríklad na serveri bez prístupu k správcovi modulov cez používateľské rozhranie), rovnaké kroky vykonáte takto:

```bash
php artisan module:enable MetaWhatsApp
php artisan module:migrate MetaWhatsApp
php artisan freescout:clear-cache
```

Modul vytvorí tri vlastné tabuľky:

- `meta_whatsapp_accounts`
- `meta_whatsapp_messages`
- `meta_whatsapp_account_events`

Nikdy nespúšťa `ALTER` nad tabuľkami jadra FreeScout.

## Požiadavky na strane Meta

Pred nastavením kanála v aplikácii FreeScout si pripravte minimálne prostredie na [Meta for Developers](https://developers.facebook.com):

1. **Aplikáciu** (App) typu Business s pridaným produktom **WhatsApp**.
2. **Telefónne číslo** pridané, overené a [zaregistrované](#registracia-cisla) v produkte WhatsApp.
3. Tieto hodnoty:

| Hodnota | Kde ju nájdete |
|---|---|
| **ID telefónneho čísla** (Phone Number ID) | App Dashboard → WhatsApp → API Setup |
| **WABA ID** | App Dashboard → WhatsApp → API Setup |
| **Prístupový token** (Access Token) | Pozrite poznámku o trvalom tokene |
| **Tajný kľúč aplikácie** (App Secret) | App Dashboard → App Settings → Basic |
| **ID aplikácie** (App ID, voliteľné) | Na tej istej obrazovke, hneď vedľa tajného kľúča aplikácie. Vďaka nemu vám modul vie povedať, kedy uplynie platnosť prístupového tokenu |

> **Dôležitá poznámka k tokenu**
>
> Token zobrazený na obrazovke **API Setup** je dočasný a jeho platnosť zvyčajne uplynie za 24 hodín. Pre skutočné prostredie si v Meta Business Manager vygenerujte **trvalý token systémového používateľa** (System User), a udeľte mu tieto oprávnenia:
>
> - `whatsapp_business_messaging`
> - `whatsapp_business_management`
>
> Systémový používateľ potrebuje aplikáciu a **oba** účty: **účet WhatsApp** (WhatsApp account, vaše telefónne číslo) a **Messaging account** (fakturácia a šablóny). Systémový používateľ s rolou Admin ich má predvolene. Používateľ s rolou Employee nie: v Business Settings → System users → **Assign assets** mu priraďte aplikáciu a prístup ku každému z oboch účtov, jednému po druhom, pretože priradenie jedného nepriradí druhý. Bez oboch Meta odmieta volania s chybou oprávnení, napríklad `(#10)` alebo `(#200)`.

> **Používate už toto číslo v aplikácii WhatsApp alebo WhatsApp Business?**
>
> Ak ho chcete používať s týmto modulom, najprv musíte tento účet v aplikácii vymazať. **Prídete o históriu jeho konverzácií** a číslo nebude v aplikácii WhatsApp Business fungovať, kým bude v Cloud API. Konverzácie si predtým zálohujte alebo použite iné číslo. [Meta vysvetľuje jednotlivé kroky](https://developers.facebook.com/documentation/business-messaging/whatsapp/solution-providers/migrate-existing-whatsapp-number-to-a-business-account).

<a id="registracia-cisla"></a>

> **Zaregistrujte telefónne číslo**
>
> Pridať číslo a overiť ho vo WhatsApp Manageri nestačí: Meta vyžaduje aj jeho registráciu pre Cloud API a [uvádza](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-phone-numbers/registration), že sa to dá urobiť iba volaním API, nie na jej obrazovkách. Bez tohto kroku odosielanie zlyhá s chybou `133010`. Ak vaše číslo už cez Cloud API odosiela, tento krok preskočte. Inak spustite tento príkaz raz z terminálu so svojím Phone Number ID, prístupovým tokenom a 6-miestnym PIN kódom:
>
> ```bash
> curl 'https://graph.facebook.com/v27.0/PHONE_NUMBER_ID/register' \
>   -H 'Content-Type: application/json' \
>   -H 'Authorization: Bearer ACCESS_TOKEN' \
>   -d '{"messaging_product": "whatsapp", "pin": "123456"}'
> ```
>
> Meta tento PIN postupne ruší, číslo po čísle. Ak WhatsApp Manager pri vašom čísle už nezobrazuje kartu **Two-step verification** (dvojstupňové overenie), stačí ľubovoľných 6 číslic: Meta ich stále vyžaduje, ale [neberie ich do úvahy](https://developers.facebook.com/documentation/business-messaging/whatsapp/account-model-evolution/#2fa-pin). Ak tam karta je, použite súčasný PIN, alebo ak je dvojstupňové overenie vypnuté, zvoľte si vlastných 6 číslic a bezpečne si ich uložte, pretože sa stanú PIN kódom. Meta odpovie `{"success": true}` a povoľuje 10 pokusov na číslo za 72 hodín.

> **Majte všetky svoje čísla WhatsApp v jednom firemnom portfóliu**
>
> Modul podporuje čísla z jedného firemného portfólia Meta. ID používateľa v rámci firmy (BSUID) patrí do jedného portfólia: tá istá osoba dostane rovnaké ID zo všetkých čísel vo vašom portfóliu bez ohľadu na to, do ktorého účtu WABA číslo patrí, a v inom portfóliu iné ID. Ak sú čísla rozdelené medzi viac portfólií, modul nedokáže túto osobu rozpoznať ako jedného zákazníka a správy odoslané na BSUID z čísla v inom portfóliu zlyhajú. Nadradené ID používateľov v rámci firmy, ktoré Meta ponúka na zdieľanie jedného ID medzi portfóliami, nie sú podporované. Pozrite [poznámku spoločnosti Meta k ID používateľov v rámci firmy](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-scoped-user-ids/#business-scoped-user-id).

## Nastavenie kanála

### V aplikácii FreeScout

V časti **Spravovať → WhatsApp → Pridať účet**:

1. Zadajte **názov kanála**.
2. Zadajte **telefónne číslo** vo formáte E.164 (`+34...`).
3. Vyplňte **ID telefónneho čísla** (Phone Number ID), **Messaging account ID**, **prístupový token** (Access Token) a **tajný kľúč aplikácie** (App Secret).

> **K názvu.** Meta rozdeľuje účet WhatsApp Business na **účet WhatsApp** (WhatsApp account), ktorý obsahuje jedno telefónne číslo, a **Messaging account**, ktorý obsahuje šablóny, fakturáciu a odbery webhookov. Vaše doterajšie WABA ID ďalej slúži ako Messaging account ID: hodnota sa nemení a nemení sa ani nič z toho, čo s ňou tento modul robí. Obrazovky spoločnosti Meta stále uvádzajú WABA ID, preto tento názov používame nižšie tam, kde vysvetľujeme, kde hľadať.
4. Skopírujte automaticky vygenerovaný **overovací token**.
5. Skopírujte **URL webhooku**, ktorú zobrazí modul (vždy má tvar `https://vasa-domena/meta-whatsapp/webhook` a je spoločná pre všetky účty).
6. Vyberte, či chcete:
   - vytvoriť nový mailbox (odporúča sa), alebo
   - prepojiť existujúci kompatibilný mailbox (bez nastavených poštových serverov a neprepojený s iným účtom WhatsApp; rozbaľovací zoznam ponúka iba vhodné mailboxy).
7. Uložte účet.

### Odstránenie kanála

Keď v časti **Spravovať → WhatsApp** odstránite kanál, odstráni sa aj na strane Meta: modul požiada Meta, aby pre toto číslo zrušila odber webhooku, takže udalosti prestanú prichádzať. Ak to Meta odmietne, napríklad preto, že platnosť prístupového tokenu uplynula, kanál sa aj tak odstráni a modul vám oznámi, že odber treba zrušiť ručne v App Dashboard.

S kanálom zmiznú dve veci, obe zámerne:

- **Záznamy modulu o správach tohto kanála.** Obsahujú telefónne číslo kontaktu a ID správ od spoločnosti Meta, a keď kanál zmizne, nedá sa k nim dostať zo žiadnej obrazovky, preto sa vymažú, namiesto toho, aby zostali ležať. Samotné konverzácie zostanú v aplikácii FreeScout nedotknuté.
- **Všetko, čo tento modul do mailboxu pridáva.** Mailbox sa znova stane obyčajným mailboxom, takže sa vrátia polia Cc a Bcc, pod názvom mailboxu sa namiesto telefónneho čísla zobrazí technická adresa, vráti sa tlačidlo Nová konverzácia a zmizne odpočet okna aj tlačidlo šablón. Nič nie je pokazené; jednoducho to už nie je mailbox WhatsApp.

Ak namiesto toho odstránite **mailbox** vo vlastných nastaveniach mailboxu v aplikácii FreeScout, odstráni sa s ním aj kanál. Odpoveď, ktorá už v čase ktorejkoľvek z týchto udalostí čakala vo fronte, sa neodošle a agent o tom dostane poznámku v konverzácii.

### Na strane Meta

V časti **App Dashboard → WhatsApp → Configuration → Webhook**:

1. Do poľa **Callback URL** vložte URL webhooku modulu.
2. Do poľa **Verify Token** vložte overovací token vygenerovaný v aplikácii FreeScout.
3. Kliknite na **Verify and save**.
4. V časti **Webhook fields** zapnite aspoň pole **messages**. Pre záznam udalostí účtu zapnite aj `message_template_status_update`, `template_category_update`, `account_update`, `account_alerts`, `phone_number_quality_update` a `account_review_update`; čo každé z nich hlási, nájdete v [matici funkcií](../capability-matrix.md).

> **Dôležitá požiadavka**
>
> URL webhooku musí byť verejná, dostupná cez HTTPS a musí mať platný certifikát. Meta neakceptuje vlastnoručne podpísané certifikáty.

Keď je všetko správne nastavené, správa odoslaná na číslo WhatsApp vytvorí konverzáciu v prepojenom mailboxe.

**Zatiaľ sa nezaregistrujte do Marketing Messages API.** Modul cez ňu zatiaľ neodosiela:

- modul odosiela všetky šablóny cez `/messages`, takže registrácia vám zatiaľ nič neprinesie;
- po registrácii Meta predvolene zdieľa aktivitu správ (stav doručenia, prečítanie, kliknutie) ([Onboarding](https://developers.facebook.com/documentation/business-messaging/whatsapp/marketing-messages/onboarding)); dá sa to vypnúť v nastaveniach účtu WhatsApp Business;
- ak je váš účet už zaregistrovaný, nechajte `disable_marketing_messages_on_cloud_api` vypnuté: keď je zapnuté, `/messages` odmieta marketingové šablóny s chybou 131063, takže každá marketingová šablóna odoslaná z aplikácie FreeScout by zlyhala ([Send marketing messages](https://developers.facebook.com/documentation/business-messaging/whatsapp/marketing-messages/send-marketing-messages)).

Táto poznámka zmizne s verziou, ktorá bude odosielať cez Marketing Messages API.

## Kontrolný zoznam pred uvedením do prevádzky

Pred prechodom z testovania do produkcie:

1. ☐ Overte, že inštalácia je verejne dostupná cez HTTPS.
2. ☐ Použite platný certifikát.
3. ☐ Vygenerujte **trvalý token systémového používateľa** (System User) s priradenou aplikáciou, účtom WhatsApp a Messaging account.
4. ☐ Odstráňte testovacie účty a konverzácie, ktoré už nepotrebujete.
5. ☐ Vytvorte v module skutočný účet s finálnymi prihlasovacími údajmi.
6. ☐ Nastavte na strane Meta skutočný webhook so správnou URL a overovacím tokenom.
7. ☐ Overte, že odber poľa `messages` je aktívny.
8. ☐ Pošlite na číslo skutočnú správu a overte, že dorazí do aplikácie FreeScout.
9. ☐ Odpovedzte z aplikácie FreeScout v rámci 24-hodinového okna a overte, že odpoveď dorazí do telefónu.
10. ☐ Overte, že spracovanie fronty beží nepretržite.
11. ☐ Po prvých skutočných testoch skontrolujte logy.

## Kompatibilita s aplikáciou FreeScout

| Verzia modulu | Očakávaná verzia FreeScout |
|---|---|
| 1.10.0 a novšie | 1.8.234 alebo novšia |
| do 1.9.1 | ľubovoľná 1.8.x |

Otestované až po FreeScout 1.8.256.

Od verzie 1.10.0 modul používa API stavov konverzácie, ktoré FreeScout pridal vo verzii 1.8.234, aby stav pridaný iným modulom pochopil a nezaradil ho medzi neznáme. Na čomkoľvek staršom sa vráti k predchádzajúcemu správaniu, ktoré je tam presne správne, pretože jadro bez tohto API nedokáže niesť ani vlastné stavy. Nič sa nepokazí; obrazovka nastavení kanála vám povie, čo zistila.

Novšia verzia ako 1.8.234 sa oplatí aj sama osebe: verzie 1.8.235, 1.8.236 a 1.8.237 opravili bezpečnostné problémy v aplikácii FreeScout. Verzia 1.8.234 je zároveň tá, v ktorej vlastný HTML sanitizér aplikácie FreeScout začal povoľovať značku `<code>`. Na čomkoľvek staršom formátovanie neproporcionálnym písmom, ktoré tento modul vykresľuje v prichádzajúcom texte WhatsApp (pozrite [Rozsah funkcií](../../README.sk.md#funkcie)), potichu odstráni jadro, nie tento modul.

Verzia 1.8.252 sa oplatí z dôvodu, ktorý sa týka tohto modulu: je to vydanie, v ktorom vlastný bočný panel aplikácie FreeScout prestal ponúkať **Nová konverzácia** v mailboxe, ktorý nie je pripojený, a mailbox WhatsApp je presne taký. Dovtedy modul toto tlačidlo skrýval pravidlom v štýloch a pravidlo sa stále dodáva, pretože modul stále podporuje verzie od 1.8.234; od verzie 1.8.252 sa už na nič nevzťahuje. Verzia 1.8.255 vracia tlačidlo na nové miesto, takže pravidlo sa tam znova uplatní, rovnako ako vo verzii 1.8.256. Ručné založenie konverzácie server aj tak odmietal vo všetkých podporovaných verziách, takže sa tým mení to, čo vidíte, nie to, čo môžete robiť.

**Skôr ako aktualizujete FreeScout na verziu novšiu ako 1.8.253, aktualizujte tento modul.** FreeScout 1.8.254 odstraňuje stĺpec `customers.channel_id`, ktorý verzie modulu do 3.2.0 stále čítajú: na takom jadre im zlyháva obrazovka práva na vymazanie a každé zlúčenie zákazníkov zapíše do logu falošnú chybu. Táto verzia namiesto dôvery v číslo verzie meria databázu, pretože aktualizátor aplikácie FreeScout nahradí súbory skôr, ako spustí migrácie, a funguje na oboch stranách. To isté vydanie rozširuje ID WhatsApp na 191 znakov a modul túto šírku použije hneď, ako ju stĺpec má.
