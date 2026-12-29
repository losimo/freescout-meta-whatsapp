<div align="center">

<img src="Public/img/icon.svg" alt="" width="96">

# MetaWhatsApp

Odpovedajte zákazníkom z WhatsApp Business priamo z aplikácie FreeScout

[![Najnovšie vydanie](https://img.shields.io/github/v/release/losimo/freescout-meta-whatsapp)](https://github.com/losimo/freescout-meta-whatsapp/releases/latest) [![Licencia](https://img.shields.io/github/license/losimo/freescout-meta-whatsapp)](LICENSE) [![Verzia FreeScout](https://img.shields.io/badge/FreeScout-1.8.234%2B-0078D7)](docs/sk/setup.md#kompatibilita-s-aplikáciou-freescout) [![Verzia PHP](https://img.shields.io/badge/PHP-7.1%2B-777BB4)](docs/sk/setup.md#kompatibilita-s-aplikáciou-freescout)

[Català](README.ca.md) · [English](README.md) · [Castellano](README.es.md) · [Nederlands](README.nl.md) · [Slovenčina](README.sk.md)

**[Rýchly štart](#rýchly-štart) · [Funkcie](#funkcie) · [Obmedzenia](#obmedzenia) · [Riešenie problémov](docs/sk/troubleshooting.md) · [Bezpečnosť](SECURITY.sk.md) · [Vydania](https://github.com/losimo/freescout-meta-whatsapp/releases)**

</div>

Modul pripája FreeScout **priamo ku Cloud API spoločnosti Meta**, s vaším vlastným účtom Meta a bez plateného sprostredkovateľa. Keď sa správa nedá doručiť, agentovi oznámi dôvod.

<a href="docs/en/conversation-view.png"><img src="docs/en/conversation-view.png" alt="Konverzácia WhatsApp v aplikácii FreeScout tak, ako ju vidí agent"></a>

> [!NOTE]
> **Skontrolujte, či má váš účet WhatsApp Business zadaný spôsob platby.** Podľa zdrojov z odvetvia sa účtom bez neho prestanú doručovať servisné správy, namiesto toho, aby im prišla faktúra dodatočne. Neuvádza to žiadna stránka spoločnosti Meta, tento modul to za vás nedokáže overiť a zlyhanie je tiché: zákazníci ďalej píšu a odpovede k nim prestanú prichádzať. Pozrite [Čo účtuje spoločnosť Meta](docs/sk/daily-use.md#čo-účtuje-spoločnosť-meta).

<!-- Revisit when Meta publishes the allowance itself, or stops contradicting
     itself between the pricing page and the changelog. As of November 2026 the
     changelog still says service conversations have been free since November
     2024. -->

> **Najnovšie vydanie: 3.11.0.** 24-hodinové okno teraz zohľadňuje správy zákazníka vo všetkých konverzáciách s tým istým číslom. Pozrite [vydania](https://github.com/losimo/freescout-meta-whatsapp/releases) a úplný [zoznam zmien](CHANGELOG.md) v angličtine.

## Rýchly štart

**Čo potrebujete:** FreeScout 1.8.234 alebo novší (testované do verzie 1.8.256), PHP 7.1 alebo novšie, verejnú adresu HTTPS, spustený cron aplikácie FreeScout a telefónne číslo pre WhatsApp. Viac o [verziách](docs/sk/setup.md#kompatibilita-s-aplikáciou-freescout).

> **Používate už toto číslo v aplikácii WhatsApp alebo WhatsApp Business?** Najprv musíte tento účet v aplikácii vymazať a **prídete o históriu jeho konverzácií**. Konverzácie si zálohujte alebo použite iné číslo. [Čo treba vedieť vopred](docs/sk/setup.md#požiadavky-na-strane-meta).

1. **Nainštalujte modul.** Stiahnite si zip zo [stránky s vydaniami](https://github.com/losimo/freescout-meta-whatsapp/releases), rozbaľte ho do `Modules/MetaWhatsApp` a aktivujte ho v časti **Spravovať → Moduly**. [Inštalácia](docs/sk/setup.md#inštalácia)
2. **Pripravte si Meta.** Vytvorte aplikáciu (App) typu Business s produktom WhatsApp, [zaregistrujte telefónne číslo](docs/sk/setup.md#registracia-cisla) a získajte ID telefónneho čísla (Phone Number ID), Messaging account ID (Meta ho stále označuje ako **WABA ID**), trvalý prístupový token a tajný kľúč aplikácie (App Secret). [Požiadavky na strane Meta](docs/sk/setup.md#požiadavky-na-strane-meta)
3. **Pridajte kanál.** V časti **Spravovať → WhatsApp → Pridať účet** vložte tieto štyri hodnoty a uložte. [V aplikácii FreeScout](docs/sk/setup.md#v-aplikácii-freescout)
4. **Pripojte webhook.** Zo stránky účtu skopírujte do nastavení Meta URL webhooku a overovací token a zapnite pole `messages`. [Na strane Meta](docs/sk/setup.md#na-strane-meta)
5. **Vyskúšajte to.** Napíšte na číslo z telefónu, odpovedzte z aplikácie FreeScout a overte, že odpoveď dorazila.

Ak krok 5 nefunguje, pozrite [Riešenie problémov](docs/sk/troubleshooting.md). Skôr než modul začnete používať so zákazníkmi, prejdite si [kontrolný zoznam pred uvedením do prevádzky](docs/sk/setup.md#kontrolný-zoznam-pred-uvedením-do-prevádzky).

## Funkcie

| Oblasť | Čo robí |
|---|---|
| **Správy** | Prijíma text, obrázky, video, zvuk, dokumenty, nálepky, polohu, kontakty a reakcie. Odosiela text a súbory. Čo nedokáže zobraziť, príde ako „Nepodporovaná správa“, takže nikto neprehliadne, že zákazník napísal. |
| **24-hodinové okno** | Živý odpočet v konverzácii. Po uplynutí okna ponúkne pruh schválenú šablónu. [Viac](docs/sk/daily-use.md#24-hodinové-okno) |
| **Šablóny** | Až 5 pevných na účet alebo výber zo šablón, ktoré schválila Meta, aj s ich premennými. Vždy ich odosiela agent. |
| **Neúspešné správy** | Agent dostane poznámku s dôvodom a konverzácia sa znova otvorí. Chyby, ktoré musí opraviť administrátor, môžu prísť aj e-mailom. |
| **Viac čísel** | Každé číslo je samostatný kanál a odpovede odchádzajú z kanála mailboxu, v ktorom je konverzácia. |
| **Zákazníci** | Rozpoznávajú sa podľa telefónneho čísla alebo ID WhatsApp, nikdy nie podľa mena v profile. Zmenu čísla modul zachytí. [Viac](docs/sk/daily-use.md#ku-komu-sa-správa-priradí) |
| **Stavový panel** | Test pripojenia, posledná aktivita, posledná chyba a voliteľný záznam toho, čo Meta o účte hlási. |
| **Osobné údaje** | Obrazovka na vyhľadanie a vymazanie toho, čo modul o jednej osobe uchováva, s potvrdením. [Čo sa ukladá a kde](docs/personal-data.md) (v angličtine) |
| **Bezpečnosť** | Volania webhooku bez platného podpisu od spoločnosti Meta sa odmietajú. Prístupové údaje sa ukladajú šifrované. |
| **FreeScout** | Žiadny súbor jadra sa nemení a e-mailové mailboxy fungujú ako doteraz. V slovenčine, angličtine, katalánčine, španielčine a holandčine. |

Podrobnosti ku každému typu nájdete v [matici funkcií](docs/capability-matrix.md) v angličtine.

## Snímky obrazovky

<table>
<tr>
<td width="50%" valign="top"><a href="docs/en/accounts-list.png"><img src="docs/en/accounts-list.png" alt="Zoznam účtov WhatsApp"></a><br><sub>Zoznam nastavených kanálov WhatsApp</sub></td>
<td width="50%" valign="top"><a href="docs/en/add-channel.png"><img src="docs/en/add-channel.png" alt="Formulár na pridanie kanála"></a><br><sub>Pridanie nového kanála (formulár channel-first)</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/en/account-health.png"><img src="docs/en/account-health.png" alt="Panel stavu účtu"></a><br><sub>Prehľad stavu každého účtu s tlačidlami na živý test pripojenia a na prihlásenie na odber webhooku a s poslednou chybou, ktorú Meta nahlásila pre samotné číslo</sub></td>
<td width="50%" valign="top"><a href="docs/en/detailed-log.png"><img src="docs/en/detailed-log.png" alt="Panel podrobného logu"></a><br><sub>Nastavenia modulu: podrobný log zapnutý na určitý čas a uchovávaný určitý počet dní, či sa zaznamenávajú chyby, ktoré musí opraviť administrátor, či auditné záznamy uchovávajú identifikátory zákazníka a od koho pochádzajú automatické poznámky modulu</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/en/expired-window-banner.png"><img src="docs/en/expired-window-banner.png" alt="Pruh o zatvorenom okne"></a><br><sub>Pruh o zatvorenom okne, ktorý sa zobrazí v konverzácii, keď sa 24-hodinové okno zákazníka javí ako zatvorené</sub></td>
<td width="50%" valign="top"><a href="docs/en/erasure-screen.png"><img src="docs/en/erasure-screen.png" alt="Obrazovka práva na vymazanie"></a><br><sub>Vybavenie žiadosti o vymazanie osobných údajov: čo modul o jednej osobe uchováva, ešte pred rozhodnutím o vymazaní</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/en/template-picker.png"><img src="docs/en/template-picker.png" alt="Výber šablóny"></a><br><sub>Výber šablóny: každé pole s názvom, ktorý mu dáva Meta, a s príkladom od spoločnosti Meta ako nápovedou, a šablóna, ktorú zatiaľ nemožno odoslať, aj s dôvodom</sub></td>
<td width="50%"></td>
</tr>
</table>

## Obmedzenia

- **Prvý píše zákazník.** Agent zatiaľ nemôže začať konverzáciu WhatsApp z aplikácie FreeScout.
- **Mimo 24-hodinového okna iba šablóny.** Je to pravidlo spoločnosti Meta a platí aj pre súbory.
- **Šablóny s obrázkom, videom, dokumentom alebo polohou v hlavičke** sa zatiaľ nedajú odoslať.
- **Marketing Messages API:** zatiaľ sa do neho neregistrujte, pretože modul cez neho neodosiela. [Prečo](docs/sk/setup.md#na-strane-meta)
- **Čísla v jednom firemnom portfóliu.** Čísla z viacerých portfólií Meta nie sú podporované. [Prečo](docs/sk/setup.md#požiadavky-na-strane-meta)

[Všetky známe obmedzenia](docs/sk/daily-use.md#známe-obmedzenia)

Čo zámerne nerobíme: chatboty, hromadné kampane a automatizácie ani pripojenie cez neoficiálny protokol WhatsApp Web. Tento protokol je získaný reverzným inžinierstvom a jeho používanie môže viesť k pozastaveniu čísla, čo na linke podpory zastaví všetky konverzácie naraz.

## Priamo so spoločnosťou Meta alebo cez sprostredkovateľa

Zákaznícku podporu možno s WhatsApp prepojiť dvoma spôsobmi. Tento modul používa prvý. Druhý vám môže vyhovovať viac, ak chcete, aby vám s časťou na strane Meta niekto pomohol.

| | Priamo so spoločnosťou Meta (tento modul) | Cez sprostredkovateľa |
|---|---|---|
| **Čo platíte** | Sadzby spoločnosti Meta. Modul je zadarmo a neúčtuje si žiadnu províziu | Sadzby spoločnosti Meta a poplatok sprostredkovateľa, za mesiac alebo za správu¹ |
| **Kadiaľ idú správy** | Medzi spoločnosťou Meta a vašou aplikáciou FreeScout | Prechádzajú aj cez sprostredkovateľa |
| **Účet a prístup** | Váš vlastný účet Meta a prístupový token | Sprostredkovateľovi dáte prístup k svojmu účtu alebo použijete účet, ktorý vám poskytne² |
| **Nastavenie** | Aplikáciu Meta, token a webhook vytvoríte sami podľa nášho [návodu](docs/sk/setup.md) | Zvyčajne jednoduchšie, s podporou sprostredkovateľa² |
| **Ponechanie čísla v aplikácii WhatsApp Business** | Nie je možné | Možné s niektorými partnermi spoločnosti Meta³ |

<sub>Overené 27. decembra 2026. ¹ Napríklad [Twilio](https://www.twilio.com/en-us/whatsapp/pricing) účtuje 0,005 $ za správu, prijatú aj odoslanú, a [1msg.io](https://1msg.io/) 39 $ za kanál mesačne. ² Podľa tej istej stránky 1msg.io a [návodu na registráciu od Twilio](https://www.twilio.com/docs/whatsapp/self-sign-up). ³ [Stránka spoločnosti Meta o presune čísla](https://developers.facebook.com/documentation/business-messaging/whatsapp/solution-providers/migrate-existing-whatsapp-number-to-a-business-account).</sub>

**Ak potrebujete niečo iné**, tieto projekty s otvoreným zdrojovým kódom tiež používajú oficiálne API spoločnosti Meta:

- [wacrm](https://github.com/ArnasDon/wacrm): CRM pre WhatsApp na predajné procesy, kampane a automatizácie.
- [libredesk](https://github.com/abhinavxd/libredesk): zákaznícka podpora s WhatsApp pre tímy, ktoré nepoužívajú FreeScout.

## Dokumentácia

- [Nastavenie](docs/sk/setup.md): inštalácia, Meta, kanál, kontrolný zoznam pred uvedením do prevádzky a kompatibilita
- [Každodenné používanie](docs/sk/daily-use.md): ako sa rozpoznávajú zákazníci, 24-hodinové okno, čo účtuje Meta, súbory a šablóny
- [Riešenie problémov](docs/sk/troubleshooting.md): príznaky, logy a [keď chyba nie je v module](docs/sk/troubleshooting.md#keď-chyba-nie-je-v-module)
- V angličtine: [osobné údaje](docs/personal-data.md) · [matica funkcií](docs/capability-matrix.md) · [zoznam zmien](CHANGELOG.md)

## Komunita

Otázky, chyby a nápady sú vítané v [issues](https://github.com/losimo/freescout-meta-whatsapp/issues). Ak sa chcete zapojiť, pozrite [príručku pre prispievateľov](CONTRIBUTING.sk.md) a [kódex správania](docs/conduct.sk.md). Ak chcete súkromne nahlásiť zraniteľnosť, pozrite [bezpečnostnú politiku](SECURITY.sk.md).

## Testy

Testovaciu sadu modulu spustíte takto:

```bash
vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php Modules/MetaWhatsApp/Tests
```

Testy bežia nad databázou inštalácie, zmeny každého testu sa vrátia späť (rollback) a nezanechajú žiadne trvalé dáta.

## Licencia

AGPL-3.0, rovnako ako FreeScout.

## Ochranné známky

WhatsApp a Meta sú ochranné známky spoločnosti Meta Platforms, Inc. Tento modul je
nezávislý projekt, nie je prepojený so spoločnosťou Meta Platforms, Inc., ani ňou
podporovaný a tieto názvy používa iba na označenie služby, ku ktorej sa pripája.

## Poďakovanie

Ikona telefónu v ikone modulu pochádza z Font Awesome Free 6.7.2 od spoločnosti
Fonticons, Inc. a je licencovaná podľa [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).
Bola prefarbená na bielo a umiestnená na jednofarebné pozadie v modrej farbe FreeScout.
