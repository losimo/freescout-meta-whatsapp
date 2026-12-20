# Slovak glossary for MetaWhatsApp

Working glossary for the Slovak (`sk`) translation of the module. MarkoD reviews the translation before each release; his corrections win over this file, and the file is updated with them.

## Sources, in this order

1. **FreeScout's own Slovak** (`resources/lang/sk.json` in the core). When the module says something the core already says, it uses the core's words, so the agent never notices that a module is involved.
2. **Microsoft terminology** and the **Microsoft Slovak style guide** (`slk-svk-StyleGuide.pdf`).
3. **WhatsApp's and Meta's own Slovak**, for WhatsApp concepts the agent also sees on the phone or in WhatsApp Manager.
4. **JÚĽŠ dictionaries** (slovnik.juls.savba.sk) and its **Jazyková poradňa**, for normative doubts.

## Style rules

- **Address the user with "vy"** (plural, polite), as the core does: *skontrolujte*, *nie ste prihlásený*. Microsoft asks for a natural, not stiff, tone: prefer *nájdete* to *nachádza sa*.
- **Buttons and commands: infinitive, capital first letter, no final punctuation** (Microsoft 5.5.2, and the core: *Uložiť*, *Odoslať*, *Zrušiť*). Keep a trailing "…" only if the English has one.
- **Possessives:** *svoj* when it refers to the subject of the sentence, *váš* when the subject is different (Microsoft).
- **"pre" / "na":** *pre* when something is done for someone; *na* for purpose ("na odoslanie"). Avoid *Pre pridanie…*; write *Na pridanie…* (Microsoft).
- **Quotation marks:** „…“.
- **e-mail** with a hyphen (Microsoft, and JÚĽŠ norm). The core mixes *email* and *e-mail*; we follow the norm.
- **Personal data:** *osobné údaje*, never *dáta* (Microsoft).
- **No em dashes** (—) in prose. Rewrite the sentence instead.
- **Placeholders** (`:name`, `:count`, `%s`, HTML tags, Markdown links and code in backticks) are never translated, reordered only when Slovak grammar needs it, and never dropped.
- **Product names stay as they are:** WhatsApp, WhatsApp Business, WhatsApp Manager, Meta, Meta Business Suite, Cloud API, FreeScout, Graph API, Direct Send, Marketing Messages API.

## Terms shared with the FreeScout core (from `sk.json`)

| English | Slovak | Note |
|---|---|---|
| conversation / conversations | konverzácia / konverzácie | |
| mailbox / mailboxes | mailbox / mailboxy | the core keeps the English word |
| customer / customers | zákazník / zákazníci | |
| agent | agent | core: *podporným agentom* |
| user / users | používateľ / používatelia | the core also has *užívateľ* once; we use *používateľ* |
| note | poznámka | *Poznámka pridaná* |
| reply (noun) / reply (button) | odpoveď / Odpovedať | |
| send | odoslať | *Odoslať* |
| save / save settings | Uložiť / Uložiť nastavenia | |
| settings | nastavenia | |
| cancel | Zrušiť | |
| delete | vymazať | |
| undo | vrátiť späť | *Vrátiť späť* |
| retry | Skúsiť znova | |
| status | stav | |
| attachment / attachments | príloha / prílohy | |
| thread | vlákno | |
| draft | návrh | |
| assignee / assigned to | priradený / priradený pre | |
| phone / phone number | telefón / telefónne číslo | |
| number | číslo | |
| message | správa | |
| preview | náhľad | |
| change customer | Zmeniť zákazníka | |
| customer profile | profil zákazníka | |
| new conversation | Nová konverzácia | the core writes *Nová Konverzácia*; Slovak capitalises only the first word |
| show original | Zobraziť originál | same note |
| chat / chat mode | chat / režim chatu | |
| saved replies | uložené odpovede | |
| log / logs | log / logy | the core uses *log* |
| queue / background jobs | fronta / úlohy na pozadí | |
| administrator | administrátor | |
| account | účet | |
| permissions | oprávnenia | |
| dashboard | prehľad | |
| modules | moduly | |
| notifications | notifikácie | |
| closed / pending / active / spam | Uzatvorené / Čaká na zákazníka / Aktívna / Spam | |
| customer viewed :when | Zákazník zobrazil :when | |

## WhatsApp and Meta terms

| English | Slovak | Note |
|---|---|---|
| WhatsApp Business Account (WABA) | účet WhatsApp Business (WABA) | |
| business portfolio | firemné portfólio | Meta's term in Business Suite |
| channel | kanál | |
| WhatsApp number | číslo WhatsApp | |
| phone number ID | ID telefónneho čísla | |
| App ID / App Secret | ID aplikácie / tajný kľúč aplikácie (App Secret) | keep the English label in brackets the first time |
| access token | prístupový token | |
| verify token | overovací token | |
| webhook | webhook | |
| template / approved template | šablóna / schválená šablóna | |
| template picker | výber šablóny | |
| variable / placeholder | premenná | |
| header / body / footer / button | hlavička / telo / päta / tlačidlo | |
| category: utility / marketing / authentication | Meta's labels: pomôcka / marketing / overenie; in running text: pomocná / marketingová / overovacia | confirmed by MarkoD; in technical places keep `UTILITY`, `MARKETING`, `AUTHENTICATION` |
| 24-hour window / customer service window | 24-hodinové okno | **to confirm with MarkoD** |
| the window is open / has closed | okno je otvorené / sa zatvorilo | |
| expired-window banner | pruh o zatvorenom okne | |
| window clock | hodiny okna | |
| delivered / read / failed / sent | doručená / prečítaná / neodoslaná / odoslaná | for a message (feminine, *správa*) |
| read receipt (blue ticks) | potvrdenie o prečítaní; the ticks: modré značky začiarknutia | WhatsApp's official Slovak, confirmed by MarkoD |
| media | médiá | |
| image / video / audio / document | obrázok / video / zvuk / dokument | |
| voice note | hlasová správa | |
| sticker | nálepka | |
| reaction | reakcia | |
| location | poloha | |
| contact card | kontakt | |
| quality rating | hodnotenie kvality | |
| messaging limit | limit správ | |
| business-scoped user ID (BSUID) | ID používateľa v rámci firmy (BSUID) | keep BSUID |
| username | používateľské meno | |
| detailed log (the module's debug switch) | podrobný log | |
| personal data erasure | vymazanie osobných údajov | |
| receipt (of an erasure) | potvrdenie | |
| consent | súhlas | |
| error code | kód chyby | |
| queue worker (`queue:work`) | spracovanie fronty (`queue:work`) | keep the command |
| floor (minimum FreeScout version) | minimálna verzia | |
| release | vydanie | |
| changelog | zoznam zmien | |
| issue (GitHub) | issue, feminine: verejná issue, prepojenej issue | confirmed by MarkoD |
| pull request | pull request | |

## Open points for MarkoD

- The names of the template categories and of the 24-hour window as WhatsApp Manager shows them in Slovak.
- Whether *notifikácie* (core) or *upozornenia* reads better; we follow the core for now.
- Anything in this table that a Slovak agent would say differently.

## MarkoD's review (10-12-2026)

Settled by MarkoD and applied to the files:

| English | Slovak | Note |
|---|---|---|
| product names | not declined: v aplikácii FreeScout, spoločnosti Meta, do GitHub | |
| Meta | feminine: Meta odmietla | |
| window close | uplynutie okna, po uplynutí okna | not "zatvorenie" |
| window threshold | Doba uplynutia okna | |
| Messaging account | Messaging account, Messaging account ID | Meta doesn't translate it |
| Meta dashboard menus | WhatsApp → Nastavenie API, Nastavenia aplikácie → Základné | real Slovak names |
| free-form text | s ľubovoľným textom | |
| unreadable credentials | Nesprávne prístupové údaje | |
| payload | dáta | "nálož" means a bomb |
| subscribe the webhook | Zaregistrovať webhook | |
| how FreeScout shows "you" | „Vy“, with a capital V | |
| one-way hash | jednosmerný hash | not translated in IT |
| erasure request | žiadosť o vymazanie osobných údajov | |
| utility templates (pricing) | pomocné šablóny | |
| self-signed certificates | vlastnoručne podpísané certifikáty | |
| health panel | stavový panel | |
| Credits | Poďakovanie | |
| launch checklist | Kontrolný zoznam pred uvedením do prevádzky | |
| the guards (tests) | Testy ochranných mechanizmov | |
| background jobs | úlohy na pozadí | |
| user | používateľ, masculine for anyone | |
| expired token | expirovaný token | the very official form is "exspirovaný" |
| thousands | 1 000 | |
| a template part the picker can't send | nominative, after a colon: „obsahuje časť, ktorú … nemožno odoslať: :part.“ | the list words are nominative |

Counts before a noun ("Počet dní: :days") are acceptable. The natural forms are 1 deň, 2-4 dni, 5+ dní, if the code ever chooses by number.

