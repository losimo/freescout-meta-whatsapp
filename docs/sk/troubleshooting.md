# Riešenie problémov s modulom MetaWhatsApp

[Späť na README](../../README.sk.md) · [Nastavenie](setup.md) · [Každodenné používanie](daily-use.md)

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

**Ak chcete dostávať chyby od spoločnosti Meta e-mailom**, prejdite do časti **Nastavenia » Upozornenia**, v časti Monitoring logov začiarknite `metawhatsapp_errors` a vyberte, ako často. Tento log obsahuje každú chybu, ktorú musí opraviť administrátor: odmietnuté alebo neúspešné odoslanie, ktorého kód ukazuje na účet, číslo, šablónu alebo limit, chybu, ktorú Meta hlási pre číslo bez priloženej správy (jednou z nich je limit počtu požiadaviek), zlyhanie pre správu, o ktorej modul nemá záznam, a udalosť účtu vyhodnotenú ako chyba. Každý záznam obsahuje kód a názov chyby od spoločnosti Meta, kanál a číslo konverzácie, nikdy však telefónne číslo, ID WhatsApp ani text správy. Oznamuje aj to, že webhook od spoločnosti Meta sa nepodarilo spracovať ani po všetkých pokusoch, a koľko neúspešných správ prinajmenšom zostalo bez poznámky. Tento záznam obsahuje iba kanál, počet a kódy od spoločnosti Meta; dôvod je v logu aplikácie. Chyba, ktorá sa týka iba jedného zákazníka, napríklad zatvorené 24-hodinové okno, zostáva v poznámke danej konverzácie. Prepínač tohto logu je na stránke nastavení modulu a je zapnutý, kým ho nevypnete; keď je vypnutý, chyba, ktorú Meta hlási pre číslo bez správy, sa stále zobrazuje na paneli stavu kanála, kým neprejde niektoré odoslanie alebo nepríde správa.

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
| Test pripojenia alebo odosielanie zlyhá s chybou oprávnení, napríklad `(#10) Viewer cannot access the provided Paid Message Account` alebo `(#200)` | Systémový používateľ, ktorému patrí token, nie vaše prihlasovacie údaje ani modul. Potrebuje aplikáciu a prístup k účtu WhatsApp aj k Messaging account, priradené jeden po druhom v Business Settings (pozrite [poznámku o tokene](setup.md#požiadavky-na-strane-meta)) |
| Odosielanie zlyhá s chybou `133010`, hoci test pripojenia funguje | Telefónne číslo ešte nie je zaregistrované pre Cloud API. Overiť ho vo WhatsApp Manageri nestačí: pozrite [Zaregistrujte telefónne číslo](setup.md#registracia-cisla) |
| Veľké prílohy nikdy nedorazia, malé áno | `memory_limit` v PHP. Prichádzajúce médiá sa držia v pamäti a WhatsApp prijíma dokumenty až do 100 MB. Modul teraz príliš veľký súbor odmietne a správu ponechá, namiesto toho, aby prišiel o oboje |

Ak chcete, aby sme sa na to pozreli, užitočné sú dve veci: text akéhokoľvek upozornenia na obrazovke nastavení a vlastné riadky logu modulu:

```bash
grep MetaWhatsApp storage/logs/laravel-$(date +%Y-%m-%d).log
```

Pred zverejnením z nich, prosím, odstráňte telefónne čísla zákazníkov a texty správ.
