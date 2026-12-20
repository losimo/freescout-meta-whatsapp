# Príručka pre prispievateľov

[Català](CONTRIBUTING.ca.md) · [English](CONTRIBUTING.md) · [Castellano](CONTRIBUTING.es.md) · [Slovenčina](CONTRIBUTING.sk.md)

MetaWhatsApp je otvorený projekt so zodpovednou údržbou. Vychádzame z dobrej viery, ale otvorenosť neznamená, že prijmeme akúkoľvek zmenu bez rozmyslu. Projekt má jasne určenú architektúru, jasný rozsah MVP a niekoľko červených čiar, ktoré treba rešpektovať.

## Filozofia

Chceme príspevky, ktoré sú užitočné, dobre zdôvodnené a ľahko udržiavateľné. Malé a zjavné zmeny sú vítané; zmeny, ktoré sa dotýkajú architektúry, bezpečnosti, UX jadra FreeScout alebo funkčného rozsahu, treba najprv prediskutovať.

Najhoršie pre všetkých je, keď treba zamietnuť veľký a starostlivo pripravený PR pre rozhodnutie, ktoré sa dalo vyjasniť už v issue.

## Skôr než začnete

Vyberte správny kanál:

| Máte... | Urobte toto... |
|---|---|
| Chybu, ktorú sa dá zopakovať | Otvorte issue s nahlásením chyby. |
| Otázku k používaniu | Otvorte issue s otázkou. |
| Návrh zmeny alebo funkcie | Otvorte issue s návrhom. |
| Zraniteľnosť | Nikdy nie verejná issue; použite súkromný bezpečnostný kanál. |

Pri malých a zjavných chybách je priamy PR vítaný. Pri čomkoľvek, čo sa môže dotknúť architektúry, bezpečnosti, UX jadra alebo rozsahu, otvorte issue skôr, než začnete na PR pracovať.

## Čo je vítané

- Opravy chýb s regresným testom.
- Vylepšenia dokumentácie a preklady.
- Ďalšie testy existujúceho správania.
- Vylepšenia UX v rámci súčasného rozsahu.
- Kompatibilita s novými verziami FreeScout, pokiaľ nemení model modulu.

## Čo si vyžaduje predchádzajúcu diskusiu

Predchádzajúca diskusia je povinná pri:

- nových funkciách, aj keď sú malé;
- zmenách schémy databázy;
- nových závislostiach;
- refaktoringu, ktorý sa dotýka viac ako jedného komponentu;
- akejkoľvek zmene citlivých oblastí opísaných nižšie.

## Červené čiary

O týchto bodoch sa cez priamy PR nevyjednáva:

1. Zero-core: jadro FreeScout sa nikdy neupravuje.
2. Bezpečnosť sa nikdy neoslabuje kvôli jednoduchšiemu UX.
3. Model fail-closed webhooku sa nikdy neporušuje.
4. Bez predchádzajúcej dohody sa nepridáva žiadna funkcia mimo MVP.
5. Bez silného zdôvodnenia sa nezavádzajú predčasné závislosti ani abstrakcie.

## Citlivé zmeny

Tieto oblasti si vždy vyžadujú predchádzajúcu diskusiu, aj keď sa úprava môže zdať malá:

- Webhook a overovanie HMAC.
- Práca s prístupovými údajmi a tajnými kľúčmi.
- Úlohy na pozadí (jobs) a fronta.
- Čokoľvek, čo závisí od sémantiky jadra FreeScout, napríklad hooky, okno na vrátenie späť (undo), typy konverzácií alebo `customer_channel`.

Priame PR v týchto oblastiach bez prepojenej issue môžeme zatvoriť bez zlúčenia. Nie je to nedôvera. V týchto oblastiach sa chyby nie vždy ukážu v diffe, ale až v produkcii.

## Minimálne požiadavky na PR

Každý PR by mal obsahovať:

- jasný opis zmeny;
- motiváciu;
- funkčný dopad;
- dopad na bezpečnosť, ak je to relevantné;
- testy, ktoré zmenu pokrývajú, alebo výslovné zdôvodnenie, prečo chýbajú;
- aktualizovanú dokumentáciu, ak je to potrebné;
- kód v súlade s existujúcim štýlom.

Ak zmena mení niektoré zdokumentované obmedzenie alebo očakávanie, treba aktualizovať aj dokumentáciu.

## Jazyk

**Pracovným jazykom tohto kódu je angličtina**: správy commitov, komentáre v kóde, názvy testov, správy v logoch aj diskusia v issues. Prekladajú sa len texty, ktoré vidí používateľ. Nájdete ich v `Resources/lang/` (angličtina, katalánčina, španielčina, holandčina a slovenčina) a nikdy nie sú napevno v kóde.

**Váš jazyk je vítaný a nemusíte kvôli nemu písať v PHP.** FreeScout má zabudovanú obrazovku na preklady, ktorá načíta aj komunitné moduly: prejdite do Spravovať » Preklady, kliknite na Import Translations, vyberte skupinu MetaWhatsApp a prekladajte priamo v prehliadači. Postup krok za krokom opisuje [návod](https://github.com/freescout-help-desk/freescout/wiki/Translate) priamo od FreeScout. Výsledok nám pošlite tak, ako vám to vyhovuje, cez issue, pull request alebo e-mail, a vyjde v nasledujúcom vydaní.

Nové texty pribúdajú najprv v angličtine a jazyk, ktorý ich ešte nemá, zobrazí na obrazovke angličtinu, nikdy nie holý kľúč. Preklad teda nikdy nič neblokuje a nikdy nie je pokazený, nanajvýš je menej úplný, než by mohol byť.

**Kto sa stará o ktorý jazyk.** Angličtinu, katalánčinu, španielčinu a slovenčinu udržiavajú autori modulu, slovenčinu s kontrolou od [@MarkoD](https://github.com/MarkoD). Holandčinu udržiava [@jeroenedig](https://github.com/jeroenedig). Pre jazyk, ktorý udržiava niekto iný, preklady nepíšeme, ani jediný reťazec, aj keď už máme súbor otvorený: o tom, ako text znie, rozhoduje ten, kto daným jazykom hovorí. Ak sa niektorého jazyka ujmete, uvedieme tu vaše meno.

Starší kód obsahuje komentáre a názvy testov v katalánčine, z čias, keď projekt ešte nemal prispievateľov zvonku. Nahrádzajú sa postupne, keď sa jednotlivé súbory upravujú, nie naraz, takže sa ešte istý čas stretnete s oboma jazykmi. Nový kód má byť celý v angličtine.

## Pravidlá diskusie

Tieto prípady vždy držte oddelene:

- Chyba.
- Otázka.
- Návrh.
- Zraniteľnosť.

Konverzácie tak zostanú prehľadné a rozhoduje sa rýchlejšie.

## Tón údržby

Recenzie budú jasné, úprimné a zamerané na produkt. Návrhy prijímame podľa ich dopadu, nie podľa vynaloženého úsilia. O nezhodách sa dá diskutovať, ale treba priniesť nové a konkrétne argumenty.

## Čísla verzií

Tento modul sa riadi [sémantickým verziovaním](https://semver.org): prvé číslo sa mení, keď niečo, na čom závisíte, prestane fungovať tak ako predtým, druhé, keď pribudne funkcia bez toho, aby sa pokazilo to, čo už bolo, a tretie pri spätne kompatibilných opravách.

Semver necháva v strede voľný priestor. Rozhodujeme ho otázkou, čo číslo povie tomu, kto zvažuje aktualizáciu: *ak aktualizujem, čo sa mi stane?* Čo si nevšimnete, ide do tretieho čísla. Čo bude vyzerať alebo sa správať inak, ide do druhého. A ak môže zmiznúť niečo, na čo sa spoliehate, ide to do prvého. Aj oprava si tak môže vyslúžiť druhé číslo. Ak sa pre chybu na obrazovke zobrazovalo nesprávne meno, jej odstránenie je oprava, a rozdiel aj tak uvidíte.

## Testy

Sadu testov spustíte takto:

```bash
vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php Modules/MetaWhatsApp/Tests
```

Testy bežia nad databázou inštalácie, po každom teste sa zmeny vrátia (rollback) a nezostanú po nich žiadne trvalé údaje.

### Testy ochranných mechanizmov

Väčšina sady testuje správanie. Jeden súbor nie: `Tests/RegressionGuardsTest.php` číta zdrojový kód samotného modulu a zlyhá, keď sa poruší niektoré pravidlo o jeho tvare. Za každú vec, ktorú nám niekto nahlásil, je tu jedno pravidlo, a takmer všetky hovoria to isté inými slovami: o niečom rozhoduje jedno miesto a všetky ostatné sa ho pýtajú. Rovnaká kontrola pred odoslaním bola kedysi skopírovaná v troch úlohách na pozadí a opravovala sa úloha po úlohe. Preto sa vrátila a nahlásili ju štyrikrát (#18, #25, #28, #29).

Ak niektorý z nich zlyhá vo vašom pull requeste, nie je to výhrada k štýlu. Docblock nad zlyhaným testom uvádza hlásenie, ktoré si toto pravidlo vyžiadalo. Ak je chybné samotné pravidlo, napíšte to v pull requeste a zmeníme ho alebo ho zrušíme. Stať by sa nemalo to, že sa kontrola v teste oslabí, až kým neprejde.

S týmito sa stretnete najpravdepodobnejšie:

- nové volanie cURL: nikde v module žiadne `curl_close()` (#69);
- nová úloha, ktorá odosiela: kontrolu účtu, kontrolu cesty ku kontaktu, spracovanie zlyhaní aj odoslanie čakajúcich notifikácií deleguje, namiesto toho, aby mala vlastnú kópiu;
- poznámka v konverzácii: zapisuje ju `Support/ConversationNote` a nič iné (#43, #55);
- odmietnutie doručiť: zapisuje sa do logu na úrovni error, nie warning, aby sa zachovalo aj pri `log_level` nastavenom vyššie ako warning (#18);
- text viditeľný pre používateľa vrátane prekladov: žiadne dlhé pomlčky (#20).

Dve ďalšie pravidlá kontroluje súbor, ktorý nezverejňujeme, pretože vaša práca nemôže porušiť ani jedno z nich: katalánsky text, ktorý sa dostane do riadku logu (pravidlo je zoznam katalánskych slov), a tabuľka dátumov, keď Graph API prestáva podporovať jednotlivé verzie. Tá zastaráva s kalendárom, nie preto, že by niekto niečo zmenil.

## Záverečná poznámka

Ak si nie ste istí, či nápad zapadá do MVP, či sa dotýka citlivej oblasti alebo či môže mať bezpečnostné dôsledky, otvorte issue skôr, než začnete programovať.
