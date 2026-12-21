# MetaWhatsApp: WhatsApp Business pre FreeScout cez Meta Cloud API

[![Najnovšie vydanie](https://img.shields.io/github/v/release/losimo/freescout-meta-whatsapp)](https://github.com/losimo/freescout-meta-whatsapp/releases/latest) [![Licencia](https://img.shields.io/github/license/losimo/freescout-meta-whatsapp)](LICENSE) [![Verzia FreeScout](https://img.shields.io/badge/FreeScout-1.8.234%2B-0078D7)](#kompatibilita-s-aplikáciou-freescout) [![Verzia PHP](https://img.shields.io/badge/PHP-7.1%2B-777BB4)](#kompatibilita-s-aplikáciou-freescout)

[Català](README.ca.md) · [English](README.md) · [Castellano](README.es.md) · [Nederlands](README.nl.md) · [Slovenčina](README.sk.md)

> [!NOTE]
> **Skontrolujte, či má váš účet WhatsApp Business zadaný spôsob platby.** Podľa zdrojov z odvetvia sa účtom bez neho prestanú doručovať servisné správy, namiesto toho, aby im prišla faktúra dodatočne. Neuvádza to žiadna stránka spoločnosti Meta, tento modul to za vás nedokáže overiť a zlyhanie je tiché: zákazníci ďalej píšu a odpovede k nim prestanú prichádzať. Pozrite [Čo účtuje spoločnosť Meta](#čo-účtuje-spoločnosť-meta).

<!-- Revisit when Meta publishes the allowance itself, or stops contradicting
     itself between the pricing page and the changelog. As of November 2026 the
     changelog still says service conversations have been free since November
     2024. -->

Modul pre FreeScout, ktorý prepája **WhatsApp Business priamo s Meta Cloud API**, bez platených sprostredkovateľov, ako sú 1msg.io alebo Twilio. Správy putujú od spoločnosti Meta do vašej inštalácie FreeScout a nikam inam, a vy máte plnú kontrolu nad prihlasovacími údajmi, dátami aj priebehom prevádzky.

Projekt je verejný a od verzie 1.0 beží v reálnej produkčnej prevádzke. Vyvíja sa podľa problémov, ktoré nahlásili používatelia, a nie podľa pevného plánu: šablóny, médiá, nálepky, kontakty, správy s polohou a reakciami, sledovanie stavu pripojenia aj riadená reaktivácia účtu pribudli ako odpoveď na skutočné každodenné používanie, nie podľa vopred pripraveného plánu. Modul je stabilný, ale stále sa aktívne vyvíja. Medzery, ktoré sa takto našli a ešte nie sú opravené, nájdete nižšie v časti [Známe obmedzenia](#známe-obmedzenia).

## Hlavné funkcie

- **Channel-first**: nastavujete kanál WhatsApp, nie e-mailový mailbox.
- **Zero-core**: neupravuje sa žiadny súbor jadra FreeScout.
- **Fail-closed**: webhook odmietne každú požiadavku bez platného podpisu HMAC.
- **Priama integrácia so spoločnosťou Meta**: žiadne brány tretích strán.
- **Rozhranie bez e-mailu**: na stránkach kanála modul skryje e-mailové prvky jadra (prepínač Cc/Bcc, internú technickú adresu) a bežné e-mailové mailboxy pritom nijako neovplyvní.
- **Kompatibilný s FreeScout 1.8.x**, ktorý beží na Laravel 5.5 a PHP 7.1 alebo novšom.

## Rýchly štart

Päť krokov od čerstvej inštalácie FreeScout po funkčný kanál WhatsApp. Každý krok odkazuje na podrobný popis nižšie. Toto je najkratšia cesta, nie náhrada podrobného popisu.

1. **Nainštalujte modul.** Aktivujte **MetaWhatsApp** v časti Spravovať → Moduly (alebo tromi príkazmi `artisan`, ak pracujete z príkazového riadka). Pozrite [Inštalácia](#inštalácia).
2. **Pripravte si Meta.** Potrebujete aplikáciu (App) typu Business s pridaným produktom WhatsApp, v nej zaregistrované telefónne číslo a štyri hodnoty z App Dashboard: **ID telefónneho čísla** (Phone Number ID), **Messaging account ID** (pole, ktoré Meta stále označuje ako **WABA ID**), **prístupový token** (Access Token) a **tajný kľúč aplikácie** (App Secret). Pozrite [Požiadavky na strane Meta](#požiadavky-na-strane-meta). Najmä si vygenerujte trvalý token namiesto 24-hodinového, ktorý vám Meta predvolene ukáže.
3. **Pridajte kanál v aplikácii FreeScout.** Spravovať → WhatsApp → Pridať účet, vložte štyri hodnoty a uložte. Pozrite [Nastavenie kanála → V aplikácii FreeScout](#v-aplikácii-freescout).
4. **Nasmerujte Meta na webhook.** URL webhooku a overovací token, ktoré vám práve zobrazila stránka účtu, vložte do obrazovky nastavenia webhooku na strane Meta a zapnite pole `messages`. Ak chcete, aby sa plnil aj panel udalostí účtu, zapnite tam aj `message_template_status_update`, `template_category_update`, `account_update`, `account_alerts`, `phone_number_quality_update` a `account_review_update`: bez nich Meta nič neposiela a tento panel zostane prázdny bez ohľadu na to, čo zapnete v aplikácii FreeScout. Pozrite [Nastavenie kanála → Na strane Meta](#na-strane-meta).
5. **Pošlite z telefónu skutočnú správu** na dané číslo a overte, že v aplikácii FreeScout vytvorí konverzáciu. Potom z nej odpovedzte a overte, že odpoveď dorazí späť do telefónu.

Ak krok 5 nefunguje, skôr než budete predpokladať, že chyba je v samotnom module, začnite časťami [Riešenie problémov](#riešenie-problémov) a [Keď chyba nie je v module](#keď-chyba-nie-je-v-module). Väčšinu problémov pri prvom spustení spôsobí zastavené spracovanie fronty, URL webhooku, ktorá celkom nesedí, alebo problém s certifikátom.

## Snímky obrazovky

<table>
<tr>
<td width="50%" valign="top"><a href="docs/en/accounts-list.png"><img src="docs/en/accounts-list.png" alt="Zoznam účtov WhatsApp"></a><br><sub>Zoznam nastavených kanálov WhatsApp</sub></td>
<td width="50%" valign="top"><a href="docs/en/add-channel.png"><img src="docs/en/add-channel.png" alt="Formulár na pridanie kanála"></a><br><sub>Pridanie nového kanála (formulár channel-first)</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/en/conversation-view.png"><img src="docs/en/conversation-view.png" alt="Zobrazenie konverzácie WhatsApp"></a><br><sub>Konverzácia WhatsApp tak, ako ju vidí agent, s odznakom kanála, ktorý FreeScout vykresľuje natívne</sub></td>
<td width="50%" valign="top"><a href="docs/en/account-health.png"><img src="docs/en/account-health.png" alt="Panel stavu účtu"></a><br><sub>Prehľad stavu každého účtu s tlačidlami na živý test pripojenia a na prihlásenie na odber webhooku a s poslednou chybou, ktorú Meta nahlásila pre samotné číslo</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/en/detailed-log.png"><img src="docs/en/detailed-log.png" alt="Panel podrobného logu"></a><br><sub>Nastavenia modulu: podrobný log zapnutý na určitý čas a uchovávaný určitý počet dní, či sa zaznamenávajú chyby, ktoré musí opraviť administrátor, či auditné záznamy uchovávajú identifikátory zákazníka a od koho pochádzajú automatické poznámky modulu</sub></td>
<td width="50%" valign="top"><a href="docs/en/expired-window-banner.png"><img src="docs/en/expired-window-banner.png" alt="Pruh o zatvorenom okne"></a><br><sub>Pruh o zatvorenom okne, ktorý sa zobrazí v konverzácii, keď sa 24-hodinové okno zákazníka javí ako zatvorené</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/en/erasure-screen.png"><img src="docs/en/erasure-screen.png" alt="Obrazovka práva na vymazanie"></a><br><sub>Vybavenie žiadosti o vymazanie osobných údajov: čo modul o jednej osobe uchováva, ešte pred rozhodnutím o vymazaní</sub></td>
<td width="50%" valign="top"><a href="docs/en/template-picker.png"><img src="docs/en/template-picker.png" alt="Výber šablóny"></a><br><sub>Výber šablóny: každé pole s názvom, ktorý mu dáva Meta, a s príkladom od spoločnosti Meta ako nápovedou, a šablóna, ktorú zatiaľ nemožno odoslať, aj s dôvodom</sub></td>
</tr>
</table>

## Rozsah funkcií

Aktuálne pokrýva:

- Správy s **obyčajným textom**, prichádzajúce aj odchádzajúce.
- Jedno alebo viac čísel WhatsApp, každé ako samostatný účet modulu.
- Automatické vytváranie konverzácií v aplikácii FreeScout z prichádzajúcich správ.
- Odosielanie odpovedí z aplikácie FreeScout cez WhatsApp s rešpektovaním lehoty jadra na vrátenie späť.
- Sledovanie stavov `delivered` a `read` v databáze modulu bez záruky úplnosti (best-effort); od verzie 1.2.0 potvrdenie `read` od spoločnosti Meta označí aj odchádzajúce vlákno ako otvorené pomocou natívneho indikátora „otvorené“ v aplikácii FreeScout. Od verzie 2.1.0 sa rovnako spracuje aj stav `played` (hlasová správa, ktorú si zákazník vypočul).
- Od verzie 1.3.0 ručné obnovenie po uplynutí okna vopred schválenou šablónou HSM. Pozrite nižšie [Obnovenie po uplynutí okna](#obnovenie-po-uplynutí-okna-v130).
- Od verzie 1.4.0 mediálne správy (obrázok, video, zvuk, dokument): stiahnutie prichádzajúcich médií a ich pripojenie ako príloh, náhľad obrázka v miniatúre, odosielanie iba v otvorenom 24-hodinovom okne. Pozrite nižšie [Podpora médií](#podpora-médií-v140).
- Od verzie 1.5.0 prichádzajúce správy s polohou a reakciami (vrátane kontextu citovanej správy) a stavový panel pripojenia pre každý účet (posledná prichádzajúca a odchádzajúca správa, posledná chyba, tlačidlo „Otestovať pripojenie“).
- Od verzie 1.5.1 oficiálne ID kanálov Meta (`103`/`104`).
- Od verzie 1.6.0: až 5 staticky nastavených šablón na obnovenie pre každý účet (popri toku s jedinou šablónou z verzie 1.3.0) alebo ľubovoľná šablóna schválená spoločnosťou Meta, načítaná naživo cez dynamický výber šablóny; prichádzajúce nálepky a zdieľané kontakty; viditeľnosť asynchrónnych zlyhaní doručenia (ak Meta po prvotnom prijatí nahlási správu ako neodoslanú, pridá sa poznámka); automatické prihlásenie webhooku na odber priamo z formulára účtu (bez ručného kroku v Meta Business Manager).
- Od verzie 1.6.1 riadená reaktivácia neaktívneho účtu priamo z tlačidla „Otestovať pripojenie“, so záznamom auditu (kto a kedy) na paneli stavu.
- Od verzie 1.7.0: formátovanie prichádzajúceho textu WhatsApp sa vykreslí, namiesto toho, aby sa zobrazilo doslovne; konverzácie nesú kanál, takže sa zobrazí vlastný štítok WhatsApp a tlačidlo režimu chatu z aplikácie FreeScout; posledná správa zákazníka sa po odpovedi agenta označí ako prečítaná; a neúspešné doručenie znova otvorí konverzáciu s citovaným úryvkom správy, ktorá nedorazila.
- Obrazovka pre administrátora na vybavenie žiadosti o vymazanie osobných údajov: vyhľadá, čo modul o jednej osobe uchováva, podľa telefónneho čísla alebo ID WhatsApp, vymaže to a vydá jednorazové potvrdenie, ktoré uvádza aj to, čo zostáva mimo dosahu modulu.

Mimo rozsahu:

- Úprava alebo zmena veľkosti obrázkov a videí, zobrazenie v galérii alebo karuseli.
- Adaptér cloudového úložiska (S3 a podobne) pre médiá. Prílohy používajú iba existujúce lokálne úložisko FreeScout.
- Vizuálne indikátory `delivered/read` v konverzácii (potvrdenie `read` iba otvorí vlákno, pozrite vyššie).
- Chatboty, pokročilé automatizácie alebo zdieľané viackanálové integrácie.
- Prepojenie čísla cez neoficiálny protokol sprievodného zariadenia WhatsApp Web, ako to robia niektorí desktopoví klienti. Nevyžaduje žiadne schválenie Cloud API, a práve to ho robí lákavým, no tu je zámerne mimo rozsahu: protokol je získaný reverzným inžinierstvom, Meta ho môže kedykoľvek pokaziť a jeho používanie môže viesť k pozastaveniu čísla. Pri osobnom účte je to riziko samotného majiteľa. Na linke podpory firmy pozastavenie zastaví všetky konverzácie naraz, preto modul toto riziko za vás nepodstúpi.

## Novinky vo verzii 3.9.0

- **Zákazníkom, ktorí píšu iba so svojím ID WhatsApp, sa teraz dá odpovedať** (#75). Zákazník, ktorý si zapne používateľské meno WhatsApp, môže prestať posielať svoje telefónne číslo a modul potom dostane iba jeho ID používateľa v rámci firmy. Doteraz modul takéto konverzácie zaradil, ale odpoveď aj všetky šablóny odmietol. Teraz idú odpoveď, jej súbory aj šablóny na toto ID a agent nemusí robiť nič inak. Telefónne číslo má stále prednosť: ID sa použije, keď posledná správa zákazníka prišla bez čísla, a berie sa z tejto správy, nikdy nie z profilu zákazníka.
- **Správa z iného identifikátora WhatsApp otvorí vlastnú konverzáciu** (#75). Ak dvaja ľudia na tej istej karte zákazníka píšu s rôznymi identifikátormi, správa jedného sa už nepridá do konverzácie druhého, aby odpoveď nedostal niekto iný. Funguje to tak, ako už fungovala správa z iného telefónneho čísla, a tá istá osoba alebo história spred identifikátorov sa pridáva ako doteraz.
- **Keď Meta pre správu neprijme ID WhatsApp** (chyba `131062`), poznámka to agentovi povie a navrhne mu odoslať šablónu iného typu alebo to oznámiť administrátorovi, ktorý dostane aj záznam o chybe.
- **Šablóny, pruh o zatvorenom okne a hodiny okna používajú kanál mailboxu** (#103). Odpovede už odchádzali z kanála WhatsApp mailboxu, v ktorom je konverzácia, ale šablóny, pruh a hodiny brali kanál ktorejkoľvek správy v konverzácii, takže po presune medzi mailboxmi dvoch kanálov sa s odpoveďou nemuseli zhodovať. Teraz všetko odchádza z kanála mailboxu a 24-hodinové okno sa počíta od poslednej správy zákazníka do tohto kanála, tak ako to robí Meta.
- **Odoslanie, ktoré je ešte vo fronte, keď sa konverzácia presunie, neodíde zo starého kanála** (#103). Ak je odpoveď, súbor alebo šablóna ešte vo fronte, keď sa konverzácia presunie do mailboxu iného kanála alebo do mailboxu bez kanála, nič sa neodošle a poznámka agenta požiada, aby to odoslal znova. To isté platí pre odoslanie, ktoré do fronty zaradila verzia 3.8.0 z kanála, ktorý nie je kanálom mailboxu. Šablóna odoslaná z pruhu otvoreného pred presunom, ale po aktualizácii, sa odmietne so správou, ktorá žiada znova načítať konverzáciu.
- **Texty pre konverzáciu, v ktorej niet komu odoslať, teraz okrem telefónneho čísla uvádzajú aj ID WhatsApp**, keďže aj ID sa teraz počíta ako príjemca.
- **Odoslanie na ID WhatsApp sa uloží ako odoslanie na číslo**: ID ide tam, kde ho hľadá obrazovka práva na vymazanie, a kontakt vymazaný, kým odoslanie čaká vo fronte, nedostane nič, rovnako ako pri telefónnych číslach.

Jedna vec, ktorú si možno všimnete: po presune konverzácie medzi mailboxmi dvoch kanálov môžu hodiny okna ukazovať menej času alebo zatvorené okno, pretože teraz počítajú iba správy zákazníka do nového kanála. Ak zákazník do tohto kanála nikdy nepísal, okno je tam zatvorené: pošlite mu šablónu.

Obe zmeny vychádzajú z návrhov od [@MarkoD](https://github.com/MarkoD) v #75 a #103.

Nič netreba nastavovať, databáza sa nemení a minimálna verzia FreeScout zostáva 1.8.234. Otestované s FreeScout 1.8.255 a 1.8.256, na MySQL 8.

## Novinky vo verzii 3.8.0

- **Poznámky a uložené texty sa píšu v jazyku inštalácie** (#90), teda v tom, ktorý je zvolený vo všeobecných nastaveniach aplikácie FreeScout. Predtým sa riadili jazykom procesu fronty alebo požiadavky agenta, a úloha aplikácie FreeScout na odosielanie notifikácií nechá proces fronty v jazyku posledného príjemcu, takže jedna inštalácia mohla mať poznámky vo viacerých jazykoch. Týka sa to poznámok modulu vrátane tej, ktorá sa zapíše, keď agent zmení zákazníka, textov, ktoré ukladá webhook (predmet novej konverzácie, zástupné texty pre médiá a zdieľané kontakty, reakcie a podobne), a mena vymazaného kontaktu. Čo je na obrazovke, sa naďalej riadi jazykom každého používateľa a už uložené texty si ponechajú svoj jazyk.
- **Panel stavu povie, keď sa prístupový token nedá skontrolovať** (#95): „Nedá sa overiť: prístupové údaje sa nedajú dešifrovať. Pozrite vyššie.“ Predtým zobrazoval dátum uložený pri poslednej kontrole, a to pre prihlasovacie údaje, ktoré modul už nedokáže prečítať. Keď vrátite pôvodný `APP_KEY`, znova sa zobrazí skutočný stav.
- **Výber šablóny nezobrazí tlačidlo na odoslanie, keď sa tajný kľúč kanála nedá dešifrovať** (#87). Pri čitateľnom tokene predtým vypísal šablóny a každé odoslanie potom bolo odmietnuté; teraz zobrazí správu o prihlasovacích údajoch. A keď sa udalosti odstráneného kanála nedajú zastaviť, dôvod od spoločnosti Meta na obrazovke sa teraz ošetrí (escapuje) a skráti na 300 znakov, rovnako ako chyba od spoločnosti Meta a overený názov čísla po teste pripojenia alebo po prihlásení na odber webhookov.
- **Úrovne logu hovoria, či musí niekto konať** (#102). Webhook, ktorého kanál bol odstránený alebo vypnutý po jeho prijatí a pred spracovaním (webhook odmietnutý už pri prijatí je naďalej varovanie), udalosť správy bez `phone_number_id` alebo pre kanál bez mailboxu, záznam o chybe, ktorý modul nedokázal zapísať, a číslo alebo ID, ktoré nedokázal pridať zákazníkovi, sú teraz chyby, takže sa zobrazia pri `APP_LOG_LEVEL=error`. Riadok pre každý prichádzajúci webhook má teraz úroveň ladenia (`debug`) a druhý kód chyby od spoločnosti Meta pre tú istú správu už nemá vlastný riadok: je súčasťou riadku s chybou. Ak modul nedokáže uložiť kód chyby od spoločnosti Meta, agent aj tak dostane poznámku o neúspešnom doručení.
- **Šablóna, ktorú sa nepodarí zaradiť do fronty, po sebe nič nenechá.** Agent predtým dostal chybovú stránku a šablóny v tejto konverzácii zostali zablokované až na desať minút. Teraz sa auditné vlákno odstráni, počet a náhľad konverzácie sa vrátia do pôvodného stavu a agent sa dozvie, že šablónu sa nepodarilo zaradiť do fronty, s výzvou, aby to skúsil znova; nič nebráni jej opätovnému odoslaniu.
- **Chyba databázy v module už nezapisuje číslo zákazníka do `laravel.log`**, ani ID správy od spoločnosti Meta či text správy. V úlohe na pozadí, na stránkach modulu, vo webhooku alebo v hooku, ktorý modul pridáva do aplikácie FreeScout, dostane log kódy chyby a miesto, kde nastala, bez hodnôt. V PHP 7.4 a novšom sa každá iná chyba, ktorá vznikne počas behu modulu, zaloguje bez argumentov volaní, ktoré k nej viedli. Na chyby vo vlastnom kóde aplikácie FreeScout mimo modulu sa to nevzťahuje.
- **Udalosť účtu, ktorú Meta pošle znova s novým časom, sa spracuje iba raz** (#58).
- **Prichádzajúca správa sa preskočí ako opakovaná, iba keď je naozaj už uložená.** Keď uloženie správy zlyhalo kvôli duplikátu, modul to považoval za opätovné odoslanie od spoločnosti Meta, aj keď bol duplikát pri zákazníkovi alebo v konverzácii, a správa sa mohla stratiť bez toho, aby o tom niekto vedel. Chybu duplikátu v PostgreSQL modul nepoznal, takže skutočné opakovanie tam úlohu zlyhalo. Teraz sa správa preskočí iba vtedy, keď sa nájde už zaznamenaná, v MySQL aj v PostgreSQL. Všetko ostatné sa skúsi znova a nič zo správy sa nedostane do logu. Nahlásil [@MarkoD](https://github.com/MarkoD).
- **Šablóna odmietnutá preto, že zákazník napísal iba s ID služby WhatsApp, to teraz povie** (#113). Banner hovoril, že nie je uložené telefónne číslo, a odoslanie z bannera alebo zo zoznamu šablón sa odmietlo s tým, že nie je číslo, ktoré by sa dalo určiť, čo mýlilo agentov, ktorí na karte zákazníka číslo videli. To, ktoré odoslania sa odmietnu, sa nemení.
- **Vo FreeScout 1.8.255 a 1.8.256 palubná doska už nenaponúka „Nová konverzácia“ pre mailbox WhatsApp**, ktorá skončila odmietnutím. Vo verzii 1.8.256 si tlačidlo nastavení mailboxu v bočnom paneli drží svoj obvyklý tvar.
- **Modul teraz hovorí aj po slovensky**: obrazovky, poznámky a správy, tento README, príručka pre prispievateľov, bezpečnostná politika a kódex správania, s revíziou od [@MarkoD](https://github.com/MarkoD). Snímky obrazovky sú zatiaľ v angličtine.

Jedna vec, ktorú si možno všimnete: agent, ktorý má FreeScout v inom jazyku, než je jazyk inštalácie, teraz číta poznámky modulu v jazyku inštalácie.

Nahlásil [@MarkoD](https://github.com/MarkoD) v #90, #95, #102, #87, #58, #111, #113 a #114 a navrhol aj podobu opráv #90 a #95.

Nič netreba nastavovať, databáza sa nemení a minimálna verzia FreeScout zostáva 1.8.234. Otestované s FreeScout 1.8.255 a 1.8.256, na MySQL 8.

## Novinky vo verzii 3.7.2

- **Odpoveď alebo šablóna sa odmietne, keď posledná správa zákazníka prišla iba s jeho ID WhatsApp** (#76), bez ohľadu na to, či bol zákazník zmenený. Predtým išla na číslo v profile zákazníka, hoci toto číslo nič nespájalo s osobou, ktorá písala. Poznámka k odpovedi uvádza, že posledná správa nemala telefónne číslo, a žiada odoslať odpoveď znova, keď príde správa od zákazníka s číslom; pruh o zatvorenom okne uvádza, že kontakt má iba ID WhatsApp, a nezobrazí tlačidlo na odoslanie. Posledná správa vyprázdnená po žiadosti o vymazanie osobných údajov dostane obvyklú poznámku pre kontakt bez telefónneho čísla.
- **Poznámky pre zákazníka s viacerými číslami vás už nežiadajú, aby ste jedno z nich odstránili** (#76), čo FreeScout agentovi nijako neumožňuje. Uvádzajú, že odpoveď treba odoslať znova, keď zákazník znova napíše z čísla, ktoré sa má použiť, alebo pri šablóne, že mu môžete odpovedať tam.
- **Výber šablóny pomenuje odmietnuté pole menovkou, ktorú zobrazuje** (#92), napríklad „Hlavička“ alebo „Premenná 1“ namiesto `{{1}}`, a hodnota zložená iba z medzier teraz svoje pole označí.
- **Modré značky začiarknutia znova fungujú po presune konverzácie do iného mailboxu** (#103). Potvrdenie o prečítaní išlo cez účet nového mailboxu, čo Meta pri správe, ktorú prijal iný účet, odmieta, takže od verzie 3.5.0 prestali fungovať; teraz ide cez účet, ktorý správu prijal.
- **Odpoveď, súbor alebo šablóna už neodídu dvakrát, keď sa prekrývajú dva behy toho istého odoslania** (#98). Miesto, ktoré si odoslanie rezervuje, teraz trvá tak dlho ako jeho riadok, a beh, ktorý ho nájde obsadené, skončí bez odoslania. Na to boli potrebné dva procesy spracovania fronty alebo proces, ktorý sa zasekol a jeho úlohu potom prevzal iný; plánovač samotnej aplikácie FreeScout spúšťa jeden.
- **Telefónne číslo zákazníka sa už v dvoch prípadoch nedostane do `laravel.log`** (#98, #77): keď súperia dva behy tej istej odpovede, pretože ho obsahovala chyba duplicitného kľúča z databázy, a keď zlyhá zaznamenanie toho, že Meta správu prijala, pretože ho obsahuje ID správy od spoločnosti Meta.
- **Ďalšie dve miesta už nezapisujú číslo zákazníka do `laravel.log`** (#98, #77): neúspešné odoslanie, ktoré naraz zaznamenajú dva behy, kde ho obsahovala chyba duplicitného kľúča z databázy (beh, ktorý príde druhý, teraz potichu skončí, pretože poznámku zapíše ten prvý), a úloha, ktorú sa nepodarilo vrátiť do fronty a ktorej chyba obsahovala serializovanú úlohu (teraz sa chyba vyhodí znova bez nej).
- **Keď Meta odoslanie prijala a modul ho nedokázal zaznamenať, agent teraz dostane poznámku „nepotvrdené“** (#77) namiesto ticha. Nič sa neodošle znova a poznámka príde s opakovaným pokusom, zhruba o minútu neskôr.
- **Dve odoslania šablóny pre tú istú konverzáciu v rovnakom okamihu už nemôžu odísť obe** (#91), či už pochádzajú od dvoch agentov, alebo z dvoch formulárov. Druhé sa odmietne ako čakajúce. V zriedkavom prípade, keď konverzácia zostane obsadená príliš dlho (vzájomné zablokovanie alebo čakanie, ktorému vyprší čas), si agent prečíta: „Šablóna nebola odoslaná: túto konverzáciu v tej istej chvíli menil niekto iný. Skúste to znova.“
- Hook odpovede už nevloží text do popisu prvého súboru, keď text už má vlastný riadok z predchádzajúceho behu, ktorý žiadny súbor nevidel (#98).

Jedna vec, ktorú si možno všimnete: agenti uvidia viac odmietnutí ako predtým, aj v konverzáciách, v ktorých nikto nezmenil zákazníka. Každé odmietnutie uvádza dôvod.

Nahlásil [@MarkoD](https://github.com/MarkoD) v #76, #92, #103, #98, #91 a #77.

Nič netreba nastavovať. Jediná zmena databázy iba pridáva stĺpec a jeho jedinečný index (FreeScout ju vykoná pri aktualizácii) a minimálna verzia FreeScout zostáva 1.8.234. Otestované až po FreeScout 1.8.254 a na vetve `master`, na MySQL 8.

Staršie vydania nájdete na [stránke vydaní](https://github.com/losimo/freescout-meta-whatsapp/releases).

## Kompatibilita s aplikáciou FreeScout

| Verzia modulu | Očakávaná verzia FreeScout |
|---|---|
| 1.10.0 a novšie | 1.8.234 alebo novšia |
| do 1.9.1 | ľubovoľná 1.8.x |

Otestované až po FreeScout 1.8.256.

Od verzie 1.10.0 modul používa API stavov konverzácie, ktoré FreeScout pridal vo verzii 1.8.234, aby stav pridaný iným modulom pochopil a nezaradil ho medzi neznáme. Na čomkoľvek staršom sa vráti k predchádzajúcemu správaniu, ktoré je tam presne správne, pretože jadro bez tohto API nedokáže niesť ani vlastné stavy. Nič sa nepokazí; obrazovka nastavení kanála vám povie, čo zistila.

Novšia verzia ako 1.8.234 sa oplatí aj sama osebe: verzie 1.8.235, 1.8.236 a 1.8.237 opravili bezpečnostné problémy v aplikácii FreeScout. Verzia 1.8.234 je zároveň tá, v ktorej vlastný HTML sanitizér aplikácie FreeScout začal povoľovať značku `<code>`. Na čomkoľvek staršom formátovanie neproporcionálnym písmom, ktoré tento modul vykresľuje v prichádzajúcom texte WhatsApp (pozrite [Rozsah funkcií](#rozsah-funkcií)), potichu odstráni jadro, nie tento modul.

Verzia 1.8.252 sa oplatí z dôvodu, ktorý sa týka tohto modulu: je to vydanie, v ktorom vlastný bočný panel aplikácie FreeScout prestal ponúkať **Nová konverzácia** v mailboxe, ktorý nie je pripojený, a mailbox WhatsApp je presne taký. Dovtedy modul toto tlačidlo skrýval pravidlom v štýloch a pravidlo sa stále dodáva, pretože modul stále podporuje verzie od 1.8.234; od verzie 1.8.252 sa už na nič nevzťahuje. Verzia 1.8.255 vracia tlačidlo na nové miesto, takže pravidlo sa tam znova uplatní, rovnako ako vo verzii 1.8.256. Ručné založenie konverzácie server aj tak odmietal vo všetkých podporovaných verziách, takže sa tým mení to, čo vidíte, nie to, čo môžete robiť.

**Skôr ako aktualizujete FreeScout na verziu novšiu ako 1.8.253, aktualizujte tento modul.** FreeScout 1.8.254 odstraňuje stĺpec `customers.channel_id`, ktorý verzie modulu do 3.2.0 stále čítajú: na takom jadre im zlyháva obrazovka práva na vymazanie a každé zlúčenie zákazníkov zapíše do logu falošnú chybu. Táto verzia namiesto dôvery v číslo verzie meria databázu, pretože aktualizátor aplikácie FreeScout nahradí súbory skôr, ako spustí migrácie, a funguje na oboch stranách. To isté vydanie rozširuje ID WhatsApp na 191 znakov a modul túto šírku použije hneď, ako ju stĺpec má.

## Inštalácia

Postupujte podľa [oficiálneho návodu FreeScout na inštaláciu vlastných modulov](https://github.com/freescout-help-desk/freescout/wiki/FreeScout-Modules#3-installing-custom-modules):

1. Stiahnite si zip modulu zo [stránky Releases](https://github.com/losimo/freescout-meta-whatsapp/releases) (alebo skopírujte či symbolicky prepojte zdrojový kód modulu) do `Modules/MetaWhatsApp` vo vašej inštalácii FreeScout.

> **Poznámka k ručnej inštalácii**
>
> Ak namiesto zipu zo stránky Releases priamo kopírujete alebo symbolicky prepájate zdrojový kód modulu, pred aktiváciou modulu spustite v koreňovom adresári FreeScout príkaz `composer dump-autoload`. Je to nutné, keď vaša inštalácia používa optimalizovaný alebo uložený autoloading (napr. `composer install --optimize-autoloader`); inak FreeScout triedy modulu nenájde.

2. V aplikácii FreeScout prejdite do časti **Spravovať → Moduly** a aktivujte **MetaWhatsApp**. FreeScout automaticky spustí migrácie modulu a vymaže vyrovnávaciu pamäť.
3. Modul sa používateľom s rolou administrátora zobrazí v časti **Spravovať → WhatsApp**.
4. Overte, či je naozaj dostupný: otvorte v prehliadači `https://vas-freescout/meta-whatsapp/webhook`. Mali by ste vidieť riadok obyčajného textu, ktorý hovorí, že MetaWhatsApp je nainštalovaný a koncový bod je dostupný. Je to tá istá URL, ktorú neskôr vložíte do nastavení na strane Meta, a odpovedá bez prihlásenia, takže funguje, aj keď je niečo v neporiadku s reláciami alebo oprávneniami.

> Ak vám krok 4 namiesto toho zobrazí stránku, ktorá nebola nájdená, trasy modulu sa do aplikácie FreeScout nedostávajú. Skôr ako začnete čokoľvek nastavovať na strane Meta, pozrite [Riešenie problémov](#riešenie-problémov).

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
2. **Telefónne číslo** zaregistrované v produkte WhatsApp.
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
4. V časti **Webhook fields** zapnite aspoň pole **messages**. Pre záznam udalostí účtu zapnite aj `message_template_status_update`, `template_category_update`, `account_update`, `account_alerts`, `phone_number_quality_update` a `account_review_update`; čo každé z nich hlási, nájdete v [matici funkcií](docs/capability-matrix.md).

> **Dôležitá požiadavka**
>
> URL webhooku musí byť verejná, dostupná cez HTTPS a musí mať platný certifikát. Meta neakceptuje vlastnoručne podpísané certifikáty.

Keď je všetko správne nastavené, správa odoslaná na číslo WhatsApp vytvorí konverzáciu v prepojenom mailboxe.

**Zatiaľ sa nezaregistrujte do Marketing Messages API.** Modul cez ňu zatiaľ neodosiela:

- modul odosiela všetky šablóny cez `/messages`, takže registrácia vám zatiaľ nič neprinesie;
- po registrácii Meta predvolene zdieľa aktivitu správ (stav doručenia, prečítanie, kliknutie) ([Onboarding](https://developers.facebook.com/documentation/business-messaging/whatsapp/marketing-messages/onboarding)); dá sa to vypnúť v nastaveniach účtu WhatsApp Business;
- ak je váš účet už zaregistrovaný, nechajte `disable_marketing_messages_on_cloud_api` vypnuté: keď je zapnuté, `/messages` odmieta marketingové šablóny s chybou 131063, takže každá marketingová šablóna odoslaná z aplikácie FreeScout by zlyhala ([Send marketing messages](https://developers.facebook.com/documentation/business-messaging/whatsapp/marketing-messages/send-marketing-messages)).

Táto poznámka zmizne s verziou, ktorá bude odosielať cez Marketing Messages API.

## Každodenná prevádzka

- Prichádzajúce správy vytvoria novú konverzáciu alebo sa pripoja k otvorenej konverzácii zákazníka.
- Identita zákazníka sa určuje podľa telefónneho čísla, ako je opísané nižšie.
- Odpoveď z aplikácie FreeScout sa do WhatsApp odošle **po 15 sekundách** lehoty jadra na vrátenie späť.
- Ak agent v tejto lehote odpoveď vráti späť, nič sa neodošle.
- **Interné poznámky sa zákazníkovi nikdy neodosielajú.**

### Ku komu sa správa priradí

Prichádzajúca správa hľadá osobu, ktorá stojí za číslom, v tomto poradí:

1. Zákazník, ktorý už má toto číslo ako svoj kanál WhatsApp.
2. Zákazník, ktorý už má toto číslo vo svojom profile, či už importované, alebo zadané agentom. Modul tomuto zákazníkovi pridá kanál WhatsApp a zvyšok profilu nechá tak.
3. Inak nový zákazník, pomenovaný podľa telefónneho čísla, alebo podľa ID používateľa v rámci firmy, ak Meta číslo nepošle.

Krok 2 porovnáva číslice presne, takže `+34650387943`, `+34 650 38 79 43` a `0034650387943` zodpovedajú tomu istému odosielateľovi. Číslo uložené **bez predvoľby krajiny sa zámerne nezhoduje**: `650387943` môže byť to španielske mobilné číslo alebo koniec čísla niekde inde a priradenie konverzácie nesprávnej osobe je chyba, ktorú nikto nevidí. Ak chcete, aby sa čísla zhodovali, ukladajte ich vo formáte E.164 (`+34650387943`).

FreeScout nevyžaduje, aby boli telefónne čísla jedinečné. Keď má rovnaké číslo viac zákazníkov, konverzácia pripadne najstaršiemu záznamu a interná poznámka uvedie ostatné, aby ich agent mohol zlúčiť.

Meno profilu od spoločnosti Meta sa zámerne nepoužíva. Často sú to iniciály alebo prezývka, takže vyzerá ako skutočné meno, hoci ním nie je, zatiaľ čo pri zákazníkovi, ktorý sa stále volá `+34...`, je na prvý pohľad jasné, že ho ešte nikto nespároval so záznamom. Meno, ktoré zadal človek, sa tiež nikdy nemení: tento modul zapisuje meno iba zákazníkovi, ktorého sám vytvorí.

**Ak si kontakt zmení telefónne číslo**, WhatsApp to oznámi a modul zmenu nasleduje: prepojenie a správy tejto osoby sa presunú na nové číslo, takže jej história zostane na jednom mieste a odpovede k nej budú naďalej prichádzať. Interná poznámka agentovi oznámi, že sa to stalo, bez uvedenia ktoréhokoľvek z čísel. Ak nové číslo už patrí inému zákazníkovi, nič sa nepresunie, pretože zlúčenie dvoch ľudí nie je rozhodnutie, ktoré by mal modul urobiť sám.

**Jedna osoba s dvoma číslami WhatsApp** je podporovaná: obe čísla vedú k tomu istému zákazníkovi a každé má vlastnú konverzáciu. Práve to bráni tomu, aby odpoveď dorazila na nesprávne číslo, pretože príjemcu určuje posledná prichádzajúca správa samotnej konverzácie. Ak agent odpovie v konverzácii, ktorá nemá vôbec žiadnu prichádzajúcu správu, a zákazník má viac čísel, modul odmietne hádať a oznámi to v konverzácii.

### 24-hodinové okno

Meta Cloud API povoľuje voľné správy iba do 24 hodín od poslednej správy zákazníka.

Každé odoslanie, či už odpoveď, súbor alebo šablóna, odchádza z kanála WhatsApp mailboxu, v ktorom je konverzácia práve teraz, a od verzie 3.9.0 sa okno počíta od poslednej správy zákazníka do tohto kanála, tak ako ho počíta Meta.

Ak sa pokúsite odpovedať mimo okna:

- Meta vráti chybu `131047`.
- Správa sa zaznamená ako neodoslaná.
- Zákazník nedostane nič.

Od verzie 1.3.0 sa dá zatvorené okno ručne obnoviť vopred schválenou šablónou HSM, pozrite nižšie.

Odpočet sa riadi časom, ktorý pre správu zákazníka zaznamenala **Meta**, nie časom, keď správa dorazila do aplikácie FreeScout. Tieto dva časy sa líšia vždy, keď sa niečo oneskorí: zastavená fronta, úloha, ktorá sa opakuje, alebo Meta, ktorá správu doručuje znova, pretože váš koncový bod bol nedostupný. Počítanie od doručenia ukazovalo okno otvorenejšie, než v skutočnosti bolo, a to je nebezpečný smer: odpočet vyzeral v poriadku, odpoveď sa vrátila s chybou `131047` a zákazník nedostal nič.

### Čo účtuje spoločnosť Meta

Od 1. októbra 2026 Meta účtuje servisné správy, teda každú voľnú odpoveď odoslanú v rámci tohto 24-hodinového okna. Po pätnástich mesiacoch, keď boli zadarmo, sa znova účtujú aj pomocné šablóny odoslané v rámci okna. Vlastnými slovami spoločnosti Meta na [jej stránke s cenami správ, ktoré nie sú šablónami](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing/non-template-messages): „Effective October 1, 2026, Meta will charge for service messages, which have not been charged since November 2024.“

Čo Meta stále nikde nezverejňuje, je bezplatný limit. Údaj **1 000 servisných správ na firemné telefónne číslo za mesiac**, ktorý sa každý mesiac obnovuje a neprenáša sa do ďalšieho, pochádza zo zdrojov z odvetvia, ktoré sa na ňom zhodujú, a odovzdávame ho presne ako taký a nič viac.

Dve stránky spoločnosti Meta si stále odporujú. Tá, na ktorú odkazujeme vyššie, uvádza dátum; [stránka so sadzbami](https://whatsappbusiness.com/products/platform-pricing/#rates) naďalej tvrdí, že servisné konverzácie sú zadarmo, a rovnako aj pomocné šablóny v rámci okna. Prvú použite na zistenie, čo sa zmenilo, a druhú na sadzby pre váš trh a menu, kde má každá kategória inú cenu.

Nič z toho nie je zmena modulu. Modul si nič neúčtuje ani neberie žiadnu províziu a jeho ochrany idempotencie zabránia tomu, aby opakovaný pokus z fronty znova odoslal správu, ktorá už odišla.

### Odpočet okna (v2.0.0)

Každá otvorená konverzácia tohto kanála ukazuje, koľko zostáva z 24-hodinového okna, počítané od poslednej správy zákazníka. Vaše odpovede ho nikdy neobnovia. V poslednej hodine sa prepne na varovný štýl. Je čisto informatívny: vždy odráža skutočné pravidlo spoločnosti Meta, nikdy nie interný prah opísaný nižšie.

Od verzie 2.1.0 sa hodiny aj pruh na obnovenie aktualizujú naživo, kým je konverzácia otvorená: odpoveď zákazníka alebo uplynutie okna sa prejaví automaticky, bez potreby znova načítať stránku.

### Obnovenie po uplynutí okna (v1.3.0)

Keď sa okno zákazníka javí ako zatvorené, v konverzácii sa zobrazí pruh, ktorý ponúka odoslanie **jednej vopred schválenej šablóny WhatsApp**, nastavenej pre každý účet (názov + jazyk). Odoslanie je vždy **ručné**: agent klikne na tlačidlo v pruhu a šablóna sa nikdy automaticky neodosiela znova.

- Podporovaná je iba **jedna** šablóna na účet; nie je k dispozícii výber šablóny ani premenné či parametre.
- Či sa pruh zobrazí, určuje nastaviteľný **interný prevádzkový prah** (`template_threshold_minutes`, predvolene **1435 minút**). Tento prah určuje iba to, kedy modul začne považovať okno za zatvorené vo svojom vlastnom rozhraní. Skutočné 24-hodinové pravidlo spoločnosti Meta **nemení**. Pozrite [dokumentáciu spoločnosti Meta](https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages).
- Pred samotným odoslaním server okno znova skontroluje a požiadavku odmietne, ak zákazník medzitým znova napísal (okno sa znova otvorilo) alebo ak už bola pre tú istú konverzáciu v posledných 60 sekundách odoslaná šablóna (ochrana proti dvojitému kliknutiu či dvojitému odoslaniu).
- Správy so šablónami **účtuje Meta** ako akúkoľvek inú šablónu HSM, nezávisle od tohto modulu.

### Neplatný alebo expirovaný token

Ak Meta vráti chybu `190`:

- účet sa prepne do stavu **Neaktívny**,
- kanál prestane správne odosielať a prijímať,
- a prístupový token treba aktualizovať na obrazovke úpravy účtu.
- Odpoveď, ktorú agent napíše, kým je kanál neaktívny, zostane v aplikácii FreeScout, ale cez WhatsApp sa neodošle. Konverzácia dostane poznámku so žiadosťou odoslať ju znova po obnovení pripojenia. Odmietnutá odpoveď sa sama neskôr nikdy neodošle.

### Podpora médií (v1.4.0)

Prichádzajúce správy s obrázkami, videom, zvukom a dokumentmi sa stiahnu z Meta Cloud API a uložia ako bežné prílohy FreeScout vo vlákne konverzácie. Obrázky navyše dostanú náhľad v miniatúre priamo v texte; ostatné typy sa zobrazia ako štandardná príloha na stiahnutie (predvolený riadok súboru v aplikácii FreeScout).

Odchádzajúce médiá sa riadia rovnakým pravidlom ako text: odosielajú sa **iba v otvorenom 24-hodinovom okne zákazníka** (pozrite vyššie). Pre médiá neexistuje náhradné riešenie so šablónou. Keď agent odpovie s prílohami:

- Pre **každú prílohu** sa odošle jedna správa WhatsApp (Meta nepodporuje viac ako jeden mediálny objekt v jednej správe).
- Text odpovede sa odošle ako **popis** (caption) prvej prílohy, okrem prípadu, keď je táto príloha **zvuk** (Meta pri zvuku popisy nepodporuje). Vtedy sa text odošle ako samostatná textová správa.
- Veľkosť každej prílohy sa pred nahraním skontroluje podľa limitov spoločnosti Meta: **5 MB** pre obrázky, **16 MB** pre video a zvuk, **100 MB** pre dokumenty. Príliš veľké prílohy sa neodošlú a zaznamenajú sa ako neodoslané.

Médiá sa ukladajú do existujúceho lokálneho úložiska príloh FreeScout. Žiadny samostatný adaptér úložiska sa nepridáva.

### Odoslanie odpovede aj e-mailom

Pri odpovediach napísaných v chatovej konverzácii mimo režimu chatu zobrazuje FreeScout začiarkavacie políčko **Also send reply to customer by email** (Odoslať odpoveď zákazníkovi aj e-mailom), ktoré je už vopred začiarknuté. V mailboxe WhatsApp to znamená, že tá istá odpoveď môže odísť dvakrát, raz cez WhatsApp a raz e-mailom, bez toho, aby si to agent zvolil.

Modul tomu predvolene zabráni a políčko skryje. Ak chcete túto voľbu v niektorom kanáli mať, zapnite v jeho nastaveniach **Kópia e-mailom**: modul sa potom stiahne a políčko funguje tak, ako to FreeScout zamýšľa. Keď sa zobrazí, je stále predvolene začiarknuté, preto o tom svojich agentov informujte skôr, ako ho zapnete.

Platia pri tom dve podmienky. Prepínač má účinok iba od verzie FreeScout 1.8.251, a či kópia skutočne dorazí, závisí od nastavenia odchádzajúcej pošty vo vašej inštalácii, nie od niečoho, čo robí tento modul. A jedna pasca, o ktorej je dobré vedieť skôr, ako začnete, na ktorú upozornil [@MarkoD](https://github.com/MarkoD): formulár kanála ponúka iba mailboxy bez nastaveného poštového pripojenia, takže ak pripájate WhatsApp k mailboxu, z ktorého chcete aj posielať poštu, **najprv ho priraďte a až potom nastavte pripojenie**, inak ho v zozname nenájdete.

Jadro pridáva vlastné ovládanie toho istého políčka. `APP_CHAT_CONVERSATION_REPLY_BY_EMAIL=false` v súbore `.env` ho odstráni všade a zvyšok podmienky je, že konverzácia nie je v režime chatu, zákazník má e-mailovú adresu a mailbox má aktívne odosielanie (out-active). Predchádzajúca verzia tohto odseku uvádzala, že aktívne odosielanie znamená nastavené poštové pripojenie. Neznamená, a tu na rozdiele záleží: predvolený spôsob odosielania v aplikácii FreeScout je PHP mail, ktorý sa považuje za aktívny aj bez akéhokoľvek nastavenia, takže v mailboxe WhatsApp sa políčko naozaj zobrazí. Odstráni ho práve prepínač tohto modulu. Zmena je vo vetve master aplikácie FreeScout k 25. novembru 2026, po verzii 1.8.252, takže sa dostane do nasledujúceho vydania. Ak ste tento parameter vypli, nastavenia kanála to teraz uvádzajú vedľa **Kópia e-mailom**, pretože keď je táto brána jadra zatvorená, zapnutie prepínača by nič nedosiahlo. To isté sa uvádza, keď samotný mailbox nemá aktívny spôsob odosielania, ktorý táto brána tiež odmieta.

## Osobné údaje

[Čo tento modul o vašich zákazníkoch uchováva, kde a čo sa odstráni, keď vymažete zákazníka alebo konverzáciu](docs/personal-data.md). Dokument otvorene uvádza aj medzery vrátane troch miest, kam vymazanie nedosiahne: súbor podrobného logu, fronta úloh jadra a dva stĺpce kanála, ktoré FreeScout zapisuje k zákazníkovi a nikdy nevymaže. Dokument je v angličtine.

## Známe obmedzenia

Tieto obmedzenia sú známe a v rámci súčasného rozsahu funkcií akceptované:

- Typy správ iné ako text, médiá (vrátane nálepiek), tlačidlo, poloha, reakcia a kontakty (napr. `order`, odpovede zo zoznamu `interactive` alebo čokoľvek, čo Meta doručí ako `unsupported`) sa nedajú zobraziť. Od verzie 3.0.0 sa už nezahadzujú: správa dorazí do konverzácie ako položka **Nepodporovaná správa**, s uvedením druhu, ak ho Meta pomenuje, a do 24-hodinového okna sa počíta ako každá iná. Zobrazí sa tam, kde by bola vlastná správa zákazníka, pretože presne tým je, takže tiež znova otvorí uzatvorenú konverzáciu a upozorní priradeného agenta. Čo zákazník v skutočnosti poslal, je vidieť iba v aplikácii WhatsApp. Oznámenia *o* správe (vymazanie, úprava, pripnutie) sa nezobrazujú a nič znova neotvárajú.
- Zákazník, ktorý píše s **používateľským menom** WhatsApp a bez dostupného telefónneho čísla, sa zaradí správne a od verzie 3.9.0 idú odpovede, súbory a šablóny na jeho ID používateľa v rámci firmy. Meta toto ID neprijme pre každý typ správy: keď niektorú odmietne s chybou `131062`, poznámka agentovi navrhne odoslať šablónu iného typu alebo to oznámiť administrátorovi.
- Prichádzajúce médiá nemajú na strane tohto modulu žiadnu kontrolu veľkosti nad rámec toho, čo vynucuje samotná Meta pred doručením webhooku.
- Žiadne zobrazenie obrázkov či videí v galérii alebo karuseli: každá príloha sa zobrazí ako vlastný riadok alebo miniatúra, rovnako ako ktorákoľvek iná príloha v aplikácii FreeScout.
- Až 5 staticky nastavených šablón na účet alebo ľubovoľná šablóna v stave APPROVED načítaná naživo cez dynamický výber šablóny (pomenované aj pozičné premenné v tele, textová premenná v hlavičke a premenné v tlačidlách s URL; šablóna, ktorú výber šablóny nedokáže vyplniť, sa vypíše s dôvodom a nedá sa z neho odoslať); statický zoznam sa s katalógom spoločnosti Meta automaticky nesynchronizuje ani neukladá do vyrovnávacej pamäte.
- Odoslanie šablóny na obnovenie je vždy **ručné**, spustí ho agent z pruhu v konverzácii; mimo okna neexistuje žiadne automatické opakovanie.
- Stavy `delivered` a `read` sa ukladajú do databázy modulu; vizuálne sa zobrazuje iba `read` (cez natívny indikátor „otvorené“ vo vlákne). Stav `delivered` sa v konverzácii nezobrazuje.
- Ak Meta v jednom doručení zoskupí viac udalostí, každá sa nasmeruje podľa toho, čím v skutočnosti je: správa sa priradí podľa vlastného telefónneho čísla a zahodí sa, ak uvádza iné, kým udalosť na úrovni účtu dostanú všetky aktívne kanály v účte WABA, do ktorého patrí, a zahodí sa, ak uvádza iný účet WABA. Udalosť týkajúca sa jedného firemného telefónneho čísla, napríklad zmena priepustnosti alebo upozornenie, ktoré toto číslo uvádza, ide namiesto toho kanálu, ktorý ho vlastní, a to aj kanálu, ktorý ste vypli, pretože to, ku ktorému kanálu číslo patrí, je otázka identity. V praxi Meta zvyčajne doručuje samostatné webhooky pre každé číslo, ale ak máte viac čísel v tej istej aplikácii (App), majte to na pamäti.
- V režime chatu môže jadro FreeScout pre automatické ukladanie editora nechať v konverzácii **prázdne návrhy**; sú neškodné a dajú sa ručne zahodiť.
- **Technický mailbox** kanála zostáva viditeľný v časti **Spravovať → Mailboxy**.
- Webhook nemá vlastné obmedzenie počtu požiadaviek (rate limiting); hlavnou bariérou je podpis HMAC.
- Vyhľadanie `verify_token` počas overovacieho handshaku neprebieha v konštantnom čase.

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

## Riešenie problémov

| Príznak | Pravdepodobná príčina |
|---|---|
| Meta nedokáže overiť webhook | URL nie je verejne dostupná, certifikát je neplatný alebo je nesprávny overovací token |
| Meta dostáva pri požiadavkách POST na webhook chybu 403 | Neznáme `phone_number_id` alebo WABA, neaktívny účet alebo neplatný podpis HMAC |
| Správy prichádzajú, ale odpovede neodchádzajú | Chyba `131047` (24-hodinové okno) alebo chyba `190` (expirovaný token) |
| Účet zobrazuje `⚠ Mailbox bol odpojený` | Chýba riadok mailboxu. Odstránenie mailboxu tento stav už nespôsobuje, pretože kanál sa odstráni spolu s ním, takže ho čakajte iba po obnove zo zálohy alebo po zmene vykonanej priamo v databáze |
| Nič sa nespracúva | Zastavené spracovanie fronty (`php artisan queue:work`) |
| **Spravovať → WhatsApp** zobrazí „stránka nebola nájdená“ | Trasy modulu sa do aplikácie FreeScout nedostávajú. Otvorte `/meta-whatsapp/webhook`: ak odpovie, trasy fungujú a problém je inde; ak aj tam dostanete 404, nefungujú. Upozorňujeme, že `/meta-whatsapp` je trasa, nie priečinok, takže na disku nie je čo hľadať, a chyba 404 sa nikdy nezapisuje do žiadneho logu, takže prázdny log vám nič nepovie |
| Oprava z aktualizácie modulu sa zdá neúčinná | Spracovanie fronty beží ďalej so starým kódom v pamäti. Reštart cronu ho znova nenačíta; spustite `php artisan queue:restart` |
| Stránky vracajú chybu 500 alebo sa hodiny okna po aktualizácii modulu nikdy neaktualizujú | Poškodený symbolický odkaz na súbory (assets) modulu. Raz otvorte **Spravovať → Moduly**; FreeScout ho automaticky opraví |

Všetky logy modulu majú predponu `[MetaWhatsApp]`.

```bash
grep MetaWhatsApp storage/logs/laravel-$(date +%Y-%m-%d).log
```

Riadok o správe ju označuje pomocou `message_fingerprint`, a nie pomocou ID správy od spoločnosti Meta, pretože toto ID obsahuje telefónne číslo zákazníka a log aplikácie FreeScout je miesto, kam obrazovka vymazania nedosiahne. Odtlačok tvorí `erased-` a za ním hodnota SHA-256 tohto ID, teda rovnaká hodnota, akú si ponechá vymazaný riadok, takže každého, kto má prístup k databáze, stále dovedie ku konverzácii (ak používate predponu tabuliek, pridajte ju):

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

Správu, pre ktorú si modul neuchoval žiadny riadok (správa zo skupiny, správa bez čitateľného odosielateľa, stav zlyhania pre správu odoslanú odinakiaľ), možno dohľadať iba cez podrobný log, ktorý zaznamenáva obsah (payload) presne tak, ako ho Meta poslala.

**Ak chcete dostávať chyby od spoločnosti Meta e-mailom**, prejdite do časti **Nastavenia » Upozornenia**, v časti Monitoring logov začiarknite `metawhatsapp_errors` a vyberte, ako často. Tento log obsahuje každú chybu, ktorú musí opraviť administrátor: odmietnuté alebo neúspešné odoslanie, ktorého kód ukazuje na účet, číslo, šablónu alebo limit, chybu, ktorú Meta hlási pre číslo bez priloženej správy (jednou z nich je limit počtu požiadaviek), zlyhanie pre správu, o ktorej modul nemá záznam, a udalosť účtu vyhodnotenú ako chyba. Každý záznam obsahuje kód a názov chyby od spoločnosti Meta, kanál a číslo konverzácie, nikdy však telefónne číslo, ID WhatsApp ani text správy. Chyba, ktorá sa týka iba jedného zákazníka, napríklad zatvorené 24-hodinové okno, zostáva v poznámke danej konverzácie. Prepínač tohto logu je na stránke nastavení modulu a je zapnutý, kým ho nevypnete; keď je vypnutý, chyba, ktorú Meta hlási pre číslo bez správy, sa stále zobrazuje na paneli stavu kanála, kým neprejde niektoré odoslanie alebo nepríde správa.

## Keď chyba nie je v module

Niektoré veci, ktoré bránia fungovaniu tohto modulu, vôbec nie sú v module: cron, ktorý sa nikdy nespustí, ovládač fronty, ktorý potichu zmení význam slova „odoslané“, priečinok, do ktorého webový server nemôže zapisovať. Obrazovka nastavení ich teraz kontroluje a pomenuje tie, ktoré dokáže nájsť: červenou, keď inštalácia nemôže fungovať, a žltou, keď funguje s výhradou.

Radšej vám dáme diagnózu, než aby sme vás nechali hádať, a na to tieto kontroly slúžia. Čo modul nedokáže, je zmeniť váš server: viaceré z týchto vecí sú nastavenia, ktoré môžete zmeniť iba vy alebo váš poskytovateľ hostingu. Ak ich ten váš zmeniť nemôže, aj tak sa to oplatí vedieť, pretože otázka sa tým presunie od toho, čo možno robíte zle, k tomu, čo hosting dovoľuje.

| Čo vidíte | Čo skontrolovať |
|---|---|
| Nič neodchádza, nič neprichádza a nikde nie je žiadna chyba | Spracovanie fronty. Odpoveď sa zaradí do fronty, takže v konverzácii vyzerá ako odoslaná, no nikdy neodíde. Skontrolujte, či cron každú minútu spúšťa plánovač aplikácie FreeScout a koľko riadkov má tabuľka `jobs` |
| Všetko fungovalo a potom zrazu nič, zvyčajne po presťahovaní na iný server | `APP_KEY` aplikácie FreeScout. Prihlasovacie údaje sú ním zašifrované, takže nový kľúč ich urobí nečitateľnými. Na stránke kanála znova zadajte token a tajný kľúč aplikácie |
| Meta neoverí webhook | URL musí byť presne tá, ktorú vypíše stránka kanála, na https s platným verejným certifikátom a jej doména sa musí zhodovať s `APP_URL` |
| Kanál stíchol hneď po zapnutí podrobného logu | Do `storage/logs` sa nedá zapisovať, zvyčajne po spustení príkazov artisan ako root. Obnovte jeho vlastníka. Modul teraz v takom stave odmietne zapnúť logovanie, namiesto toho, aby zastavil kanál |
| Test pripojenia hlási chybu 60 alebo vyprší časový limit | Balík certifikátov CA (CA bundle) alebo firewall pre odchádzajúce spojenia na vašom hostingu, nie vaše prihlasovacie údaje |
| Test pripojenia alebo odosielanie zlyhá s chybou oprávnení, napríklad `(#10) Viewer cannot access the provided Paid Message Account` alebo `(#200)` | Systémový používateľ, ktorému patrí token, nie vaše prihlasovacie údaje ani modul. Potrebuje aplikáciu a prístup k účtu WhatsApp aj k Messaging account, priradené jeden po druhom v Business Settings (pozrite poznámku o tokene vyššie) |
| Veľké prílohy nikdy nedorazia, malé áno | `memory_limit` v PHP. Prichádzajúce médiá sa držia v pamäti a WhatsApp prijíma dokumenty až do 100 MB. Modul teraz príliš veľký súbor odmietne a správu ponechá, namiesto toho, aby prišiel o oboje |

Ak chcete, aby sme sa na to pozreli, užitočné sú dve veci: text akéhokoľvek upozornenia na obrazovke nastavení a vlastné riadky logu modulu:

```bash
grep MetaWhatsApp storage/logs/laravel-$(date +%Y-%m-%d).log
```

Pred zverejnením z nich, prosím, odstráňte telefónne čísla zákazníkov a texty správ.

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
