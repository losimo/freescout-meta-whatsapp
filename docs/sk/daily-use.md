# Každodenné používanie modulu MetaWhatsApp

[Späť na README](../../README.sk.md) · [Nastavenie](setup.md) · [Riešenie problémov](troubleshooting.md)

## Každodenná prevádzka

- Prichádzajúce správy vytvoria novú konverzáciu alebo sa pripoja k otvorenej konverzácii zákazníka.
- Identita zákazníka sa určuje podľa telefónneho čísla, ako je opísané nižšie.
- Odpoveď z aplikácie FreeScout sa do WhatsApp odošle **po 15 sekundách** lehoty jadra na vrátenie späť.
- Ak agent v tejto lehote odpoveď vráti späť, nič sa neodošle.
- **Interné poznámky sa zákazníkovi nikdy neodosielajú.**
- Formátovanie textu WhatsApp (tučné písmo, kurzíva, neproporcionálne písmo) sa zobrazí ako formátovanie, nie ako symboly, a reakcia cituje správu, na ktorú sa vzťahuje, ak ju modul dokáže nájsť.
- Keď si zákazník odpoveď prečíta alebo si vypočuje hlasovú správu, označí sa ako otvorená vlastným indikátorom aplikácie FreeScout.
- Keď agent odpovie, posledná správa zákazníka sa vo WhatsApp označí ako prečítaná.
- Konverzácie majú štítok WhatsApp a tlačidlo režimu chatu z aplikácie FreeScout.
- V mailboxoch WhatsApp sú skryté polia Cc a Bcc a technická adresa mailboxu. E-mailové mailboxy sa nemenia.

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

Okno patrí zákazníkovi a vášmu číslu, nie jednej konverzácii. Ak zákazník napísal na to isté číslo v inej konverzácii za posledných 24 hodín, aj táto ukazuje okno otvorené. Vtedy môžete odpovedať bežnou správou a šablóna sa odmietne. Ak sú v konverzácii správy od dvoch ľudí, platí okno toho, kto napísal ako posledný, pretože vaša odpoveď pôjde jemu.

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

Keď sa okno zákazníka javí ako zatvorené, v konverzácii sa zobrazí pruh, ktorý ponúka odoslanie **vopred schválenej šablóny WhatsApp**. Odoslanie je vždy **ručné**: agent klikne na tlačidlo v pruhu a šablóna sa nikdy automaticky neodosiela znova.

- Každý účet môže mať až **5** pevných šablón alebo si agent môže vybrať ktorúkoľvek šablónu, ktorú preň schválila Meta, a vyplniť jej premenné. Šablóna, ktorú výber nedokáže odoslať, sa vypíše aj s dôvodom.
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

## Známe obmedzenia

Tieto obmedzenia sú známe a v rámci súčasného rozsahu funkcií akceptované:

- Typy správ iné ako text, médiá (vrátane nálepiek), tlačidlo, poloha, reakcia a kontakty (napr. `order`, odpovede zo zoznamu `interactive` alebo čokoľvek, čo Meta doručí ako `unsupported`) sa nedajú zobraziť. Od verzie 3.0.0 sa už nezahadzujú: správa dorazí do konverzácie ako položka **Nepodporovaná správa**, s uvedením druhu, ak ho Meta pomenuje, a do 24-hodinového okna sa počíta ako každá iná. Zobrazí sa tam, kde by bola vlastná správa zákazníka, pretože presne tým je, takže tiež znova otvorí uzatvorenú konverzáciu a upozorní priradeného agenta. Čo zákazník v skutočnosti poslal, je vidieť iba v aplikácii WhatsApp. Oznámenia *o* správe (vymazanie, úprava, pripnutie) sa nezobrazujú a nič znova neotvárajú. Nezobrazuje sa ani prázdna správa `album`, ktorú Meta posiela pred niekoľkými fotografiami odoslanými naraz: fotografie prídu samostatne.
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
