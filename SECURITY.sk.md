# Bezpečnostná politika

[Català](SECURITY.ca.md) · [English](SECURITY.md) · [Castellano](SECURITY.es.md) · [Slovenčina](SECURITY.sk.md)

MetaWhatsApp sa už zo svojej podstaty dotýka najcitlivejších častí inštalácie FreeScoutu: prihlasovacích údajov k API od Meta, verejne dostupného webhooku, front úloh a externej integrácie, ktorou prechádzajú súkromné konverzácie so zákazníkmi. Zodpovedné hlásenia bezpečnostných problémov sú preto pre tento projekt mimoriadne dôležité a berieme ich vážne.

## Podporované verzie

| Verzia | Bezpečnostná podpora |
|---|---|
| Najnovšie vydanie | Áno |
| Staršie verzie | Nie |

Tento modul je určený pre FreeScout 1.8.x. Zraniteľnosti vo verziách FreeScoutu, ktoré pôvodný projekt (upstream) už nepodporuje, sú mimo rozsahu tohto projektu.

## Ako nahlásiť zraniteľnosť

Bezpečnostné zraniteľnosti nehláste cez verejné issues ani pull requesty. Zverejnenie skôr, ako existuje oprava, ohrozuje všetky inštalácie, ktoré modul používajú.

Súkromné kanály v poradí podľa preferencie:

1. GitHub → Security → Report a vulnerability, v tomto repozitári.
2. E-mail: albert@losimo.cat

## Čo by malo hlásenie obsahovať

Uveďte, prosím, aspoň:

- Verziu modulu, verziu FreeScoutu a verziu PHP.
- Jasný popis zraniteľnosti a jej dopadu.
- Postup na reprodukciu alebo proof of concept, ak ho máte.
- Akúkoľvek konfiguráciu potrebnú na reprodukciu.

Neposielajte tajné kľúče, tokeny, heslá ani súkromné údaje, ktoré nie sú nevyhnutne potrebné.

## Čo sľubujeme

Projekt udržiavame vo voľnom čase. Formálne SLA nesľubujeme, ale zaväzujeme sa:

- Potvrdiť prijatie hlásenia, zvyčajne do týždňa.
- Urobiť prvotné posúdenie a navrhnúť postup, zvyčajne do 30 dní.
- Pred akýmkoľvek verejným oznámením dohodnúť opravu a jej zverejnenie s tým, kto problém nahlásil.

## Čo považujeme za zraniteľnosť

Za bezpečnostný problém považujeme okrem iného:

- Akékoľvek obídenie overenia HMAC pri webhooku.
- Únik prihlasovacích údajov, tokenov alebo tajných kľúčov v logoch, odpovediach HTTP alebo výnimkách.
- Injekciu alebo manipuláciu cez obsah (payload) webhooku.
- Nesprávne priradenie alebo krížovú injekciu medzi účtami či kanálmi.
- Obídenie autorizácie na administrátorských obrazovkách.
- CSRF pri citlivých administrátorských akciách.

## Mimo rozsahu

Samy osebe nepovažujeme za zraniteľnosti tohto projektu:

- Zraniteľnosti jadra FreeScoutu (nahláste ich v [freescout-helpdesk/freescout](https://github.com/freescout-helpdesk/freescout)).
- Nezabezpečene nasadené inštalácie, napríklad bez HTTPS v produkcii.
- Interné správanie samotného Meta Cloud API.
- Obmedzenia, ktoré sú už opísané v README a neznamenajú obídenie zabezpečenia.

Ak si nie ste istí, či ide o bezpečnostný alebo funkčný problém, radšej použite súkromný bezpečnostný kanál.
