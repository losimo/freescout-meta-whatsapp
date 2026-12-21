# MetaWhatsApp — WhatsApp Business per a FreeScout via Meta Cloud API

[![Darrera versió](https://img.shields.io/github/v/release/losimo/freescout-meta-whatsapp)](https://github.com/losimo/freescout-meta-whatsapp/releases/latest) [![Llicència](https://img.shields.io/github/license/losimo/freescout-meta-whatsapp)](LICENSE) [![Versió del FreeScout](https://img.shields.io/badge/FreeScout-1.8.234%2B-0078D7)](#compatibilitat-amb-freescout) [![Versió de PHP](https://img.shields.io/badge/PHP-7.1%2B-777BB4)](#compatibilitat-amb-freescout)

[Català](README.ca.md) · [English](README.md) · [Castellano](README.es.md) · [Nederlands](README.nl.md) · [Slovenčina](README.sk.md)

> [!NOTE]
> **Comproveu que el vostre compte de WhatsApp Business tingui un mètode de pagament donat d'alta.** Fonts del sector diuen que els comptes que no en tinguin deixen de tenir els missatges de servei entregats, en comptes de rebre'n la factura després. No surt a cap pàgina de Meta, aquest mòdul no ho pot comprovar per vosaltres, i la fallada és silenciosa: els clients continuen escrivint i les respostes deixen d'arribar. Vegeu [Què cobra Meta](#què-cobra-meta).

<!-- Revisar quan Meta publiqui la franquícia, o deixi de contradir-se entre la
     pàgina de tarifes i el changelog. El novembre del 2026 el changelog encara
     diu que les converses de servei són gratis des del novembre del 2024. -->

Mòdul per a FreeScout que integra **WhatsApp Business directament amb la Meta Cloud API**, sense intermediaris de pagament com 1msg.io o Twilio. Els missatges van de Meta a la teva instal·lació de FreeScout, amb control complet de credencials, dades i flux operatiu.

El projecte és públic i porta en ús real de producció des de la v1.0, iterant a partir d'incidències reportades per usuaris en lloc d'un roadmap fixat: plantilles, multimèdia, stickers, contactes, missatges de ubicació i reacció, monitoratge de l'estat de connexió i reactivació guiada de comptes s'han afegit tots en resposta a l'ús real del dia a dia, no planificats per endavant. És estable, però encara evoluciona activament — vegeu [Limitacions conegudes](#limitacions-conegudes) més avall per als buits detectats així que encara no estan resolts.

## Característiques principals

- **Channel-first**: configures un canal WhatsApp, no una bústia de correu.
- **Zero-core**: no modifica cap fitxer del core de FreeScout.
- **Fail-closed**: el webhook rebutja qualsevol petició sense signatura HMAC vàlida.
- **Integració directa amb Meta**: sense passarel·les de tercers.
- **Interfície neta de correu**: a les vistes del canal, el mòdul amaga els artefactes d'email del core (toggle Cc/Bcc, adreça tècnica interna), sense afectar les bústies de correu normals.
- **Compatible amb FreeScout 1.8.x**, que corre sobre Laravel 5.5 i PHP 7.1 o superior.

## Inici ràpid

Cinc passos des d'una instal·lació de FreeScout nova fins a tenir un canal de WhatsApp funcionant. Cada pas enllaça amb el detall complet més avall — és el camí més curt, no un substitut.

1. **Instal·la el mòdul.** Activa **MetaWhatsApp** des de Manage → Modules (o les tres comandes `artisan` si treballes des de la línia de comandes). Vegeu [Instal·lació](#installació).
2. **Prepara Meta.** Necessites una App de tipus Business amb el producte WhatsApp afegit, un número de telèfon registrat, i quatre valors de l'App Dashboard: **Phone Number ID**, **ID del compte de missatgeria** (el camp que Meta encara anomena **WABA ID**), **Access Token**, **App Secret**. Vegeu [Requisits previs a Meta](#requisits-previs-a-meta) — en particular, genera un token permanent en lloc del de 24 hores que Meta mostra per defecte.
3. **Afegeix el canal a FreeScout.** Manage → WhatsApp → Add account, enganxa els quatre valors, desa. Vegeu [Configuració del canal → A FreeScout](#a-freescout).
4. **Apunta Meta cap al webhook.** Enganxa l'URL del webhook i el verify token que la pàgina del compte t'acaba de donar a la pantalla de configuració de Webhook de Meta, i activa el camp `messages`. Si a més voleu que s'ompli el panell d'esdeveniments del compte, activeu-hi també `message_template_status_update`, `template_category_update`, `account_update`, `account_alerts`, `phone_number_quality_update` i `account_review_update`: sense ells Meta no envia res i aquell panell es queda buit per molt que l'activeu al FreeScout. Vegeu [Configuració del canal → A Meta](#a-meta).
5. **Envia un missatge real** al número i confirma que crea una conversa a FreeScout, després respon des de FreeScout i confirma que arriba al telèfon.

Si el pas 5 no funciona, comença per [Resolució de problemes](#resolució-de-problemes) i [Quan no és cosa del mòdul](#quan-no-és-cosa-del-mòdul) abans de donar per fet que el problema és del mòdul — un worker de cues aturat, un URL de webhook que no coincideix del tot, o un problema de certificat expliquen la majoria d'incidències del primer dia.

## Captures de pantalla

<table>
<tr>
<td width="50%" valign="top"><a href="docs/ca/accounts-list.png"><img src="docs/ca/accounts-list.png" alt="Llistat de comptes WhatsApp"></a><br><sub>Llistat de canals WhatsApp configurats</sub></td>
<td width="50%" valign="top"><a href="docs/ca/add-channel.png"><img src="docs/ca/add-channel.png" alt="Formulari d&#x27;alta del canal"></a><br><sub>Alta d'un canal nou (formulari channel-first)</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/ca/conversation-view.png"><img src="docs/ca/conversation-view.png" alt="Vista d&#x27;una conversa de WhatsApp"></a><br><sub>Una conversa de WhatsApp tal com la veu un agent, amb el distintiu de canal que pinta el mateix FreeScout</sub></td>
<td width="50%" valign="top"><a href="docs/ca/account-health.png"><img src="docs/ca/account-health.png" alt="Panell de salut del compte"></a><br><sub>Salut del compte, amb els botons de prova de connexió i subscripció del webhook, i el darrer error que Meta ha comunicat per al número mateix</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/ca/detailed-log.png"><img src="docs/ca/detailed-log.png" alt="Panell del registre detallat"></a><br><sub>Ajustos del mòdul: el registre detallat que s'encén durant una finestra i es conserva uns dies, si es registren els errors que ha d'arreglar un administrador, si els registres d'auditoria desen els identificadors dels clients, i de qui vénen les notes automàtiques</sub></td>
<td width="50%" valign="top"><a href="docs/ca/expired-window-banner.png"><img src="docs/ca/expired-window-banner.png" alt="Avís de finestra caducada"></a><br><sub>Avís a la conversa quan la finestra de 24 hores del client sembla caducada</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/ca/erasure-screen.png"><img src="docs/ca/erasure-screen.png" alt="Pantalla de dret de supressió"></a><br><sub>Atenent una petició de dret de supressió: el que el mòdul guarda d'una persona, abans de decidir eliminar-ho</sub></td>
<td width="50%" valign="top"><a href="docs/ca/template-picker.png"><img src="docs/ca/template-picker.png" alt="Selector de plantilles"></a><br><sub>El selector de plantilles: cada camp amb el nom que li dona Meta i el seu exemple com a pista, i una plantilla que encara no pot enviar, amb el motiu</sub></td>
</tr>
</table>

## Abast de funcionalitats

Actualment cobreix:

- Missatges de **text pla** inbound i outbound.
- Un o més números WhatsApp, cadascun com a compte independent del mòdul.
- Creació automàtica de converses a FreeScout a partir de missatges entrants.
- Resposta des de FreeScout cap a WhatsApp respectant la finestra d'undo del core.
- Actualització best-effort dels estats `delivered` i `read` a la base de dades del mòdul; des de la v1.2.0, l'estat `read` de Meta també marca el thread outbound com a obert, amb l'indicador natiu "obert" de FreeScout. Des de la v2.1.0, un estat `played` (una nota de veu que el client ha escoltat) rep el mateix tractament.
- Des de la v1.3.0, recuperació manual d'una finestra caducada amb una plantilla HSM pre-aprovada — vegeu [Recuperació de finestra caducada](#recuperació-de-finestra-caducada-v130) més avall.
- Des de la v1.4.0, missatges multimèdia (imatge, vídeo, àudio, document): descàrrega i adjunció entrant, previsualització en miniatura d'imatges, enviament sortint limitat a la finestra oberta de 24h — vegeu [Suport multimèdia](#suport-multimèdia-v140) més avall.
- Des de la v1.5.0, missatges entrants d'ubicació i reacció (amb context del missatge citat), i un panell d'estat de connexió per compte (últim inbound/outbound, últim error, botó "Test connection").
- Des de la v1.5.1, els IDs de canal oficials de Meta (`103`/`104`).
- Des de la v1.6.0: fins a 5 plantilles de recuperació configurades estàticament per compte (a més del flux d'una sola plantilla de la v1.3.0), o qualsevol plantilla aprovada per Meta obtinguda en viu via un selector dinàmic; stickers i targetes de contacte entrants; visibilitat de fallades de lliurament asíncrones (s'afegeix una nota si Meta informa que un missatge ha fallat després d'haver estat acceptat inicialment); registre automàtic del webhook des del formulari del compte (sense pas manual al Meta Business Manager).
- Des de la v1.6.1, reactivació guiada d'un compte inactiu directament des de "Test connection", amb traçabilitat (qui/quan) al panell d'estat.
- Des de la v1.7.0: el format de text entrant de WhatsApp es renderitza en lloc de mostrar-se literal; les converses porten el canal informat, de manera que apareixen l'etiqueta de WhatsApp i el botó de Chat Mode propis de FreeScout; l'últim missatge del client es marca com a llegit quan un agent respon; i una fallida de lliurament reobre la conversa citant un extracte del missatge que no ha arribat.
- Una pantalla d'administrador per atendre una petició de dret de supressió: cercar el que el mòdul guarda d'una persona pel número de telèfon o per l'ID de WhatsApp, eliminar-ho, i endur-se'n un comprovant d'un sol ús que també diu què queda fora de l'abast del mòdul.

Queda fora d'abast:

- Transformació o redimensionament d'imatge/vídeo, vistes de galeria o carrusel.
- Un adaptador d'emmagatzematge al núvol (S3, etc.) per a multimèdia — els adjunts usen l'emmagatzematge local ja existent de FreeScout.
- Indicadors visuals de `delivered/read` a la conversa (el `read` només obre el thread — vegeu més amunt).
- Chatbots, automatitzacions avançades o integracions multicanal compartides.
- Vincular un número pel protocol no oficial de dispositiu acompanyant del WhatsApp Web, tal com fan alguns clients d'escriptori. No necessita cap aprovació de la Cloud API, que és justament el que el fa llaminer, i queda fora d'abast a posta: el protocol està fet per enginyeria inversa, Meta el pot trencar quan vulgui, i fer-lo servir pot acabar amb el número suspès. En un compte personal aquella és l'aposta de qui l'assumeix. En la línia d'atenció d'una empresa, una suspensió atura totes les converses de cop, així que el mòdul no correrà aquell risc en nom vostre.

## Novetats a la v3.9.0

- **Ara es pot respondre els clients que escriuen només amb el seu identificador de WhatsApp** (#75). Un client que activa un nom d'usuari de WhatsApp pot deixar d'enviar el seu número de telèfon, i llavors el mòdul només en rep l'identificador d'àmbit de negoci. Fins ara el mòdul arxivava aquestes converses, però refusava la resposta i totes les plantilles. Ara la resposta, els seus fitxers i les plantilles van a aquest identificador, i l'agent no ha de fer res diferent. El número de telèfon continua tenint preferència: l'identificador es fa servir quan l'últim missatge del client va arribar sense número, i s'agafa d'aquell missatge, mai de la fitxa del client.
- **Un missatge d'un altre identificador de WhatsApp obre la seva pròpia conversa** (#75). Si dues persones de la mateixa fitxa de client escriuen amb identificadors diferents, el missatge d'una ja no entra a la conversa de l'altra, perquè la resposta no arribi a qui no toca. Funciona com ja ho feia un missatge d'un altre número de telèfon, i la mateixa persona, o l'historial d'abans dels identificadors, continua entrant com sempre.
- **Quan Meta no accepta un identificador de WhatsApp per a un missatge** (error `131062`), la nota de l'agent ho diu i li proposa enviar una plantilla d'un altre tipus o avisar l'administrador, que també en rep el registre d'error.
- **Les plantilles, l'avís de finestra caducada i el compte enrere fan servir el canal de la bústia** (#103). Les respostes ja sortien del canal de WhatsApp de la bústia on és la conversa, però les plantilles, l'avís i el rellotge agafaven el canal de qualsevol missatge de la conversa, i després de moure-la entre bústies de dos canals podien no coincidir amb la resposta. Ara tots els enviaments surten del canal de la bústia, i la finestra de 24 hores es compta amb l'últim missatge del client a aquell canal, com fa Meta.
- **Un enviament que encara és a la cua quan la conversa es mou no surt de l'antic canal** (#103). Si una resposta, un fitxer o una plantilla encara és a la cua quan la conversa passa a la bústia d'un altre canal, o a una bústia sense canal, no s'envia res i la nota demana a l'agent que el torni a enviar. Passa el mateix amb un enviament posat a la cua per la 3.8.0 des d'un canal que no és el de la bústia. Una plantilla enviada des d'un avís obert abans del moviment, i després de l'actualització, es refusa amb un missatge que demana tornar a carregar la conversa.
- **Els textos d'una conversa sense ningú a qui enviar ara anomenen l'identificador de WhatsApp a més del número de telèfon**, perquè un identificador també compta com a destinatari.
- **Un enviament a un identificador de WhatsApp es desa com un enviament a un número**: l'identificador va on el busca la pantalla del dret de supressió, i un contacte esborrat mentre l'enviament espera a la cua no rep res, igual que amb els números de telèfon.

Una cosa que potser notareu: després de moure una conversa entre bústies de dos canals, el compte enrere pot mostrar menys temps, o la finestra tancada, perquè ara només compta els missatges del client al canal nou. Si el client no ha escrit mai a aquell canal, allà la finestra és tancada: envieu-li una plantilla.

Tots dos canvis segueixen propostes de [@MarkoD](https://github.com/MarkoD) a la #75 i la #103.

No cal configurar res, no hi ha cap canvi a la base de dades, i el FreeScout mínim continua sent la 1.8.234. Provat amb el FreeScout 1.8.255 i 1.8.256, sobre MySQL 8.

## Novetats a la v3.8.0

- **Les notes i els textos desats s'escriuen en l'idioma de la instal·lació** (#90), el que es tria a la configuració general del FreeScout. Abans seguien l'idioma del procés de la cua o de la petició de l'agent, i la feina de notificacions del FreeScout deixa el procés en l'idioma de l'últim destinatari, de manera que una mateixa instal·lació podia tenir notes en diversos idiomes. Afecta les notes del mòdul, inclosa la que s'escriu quan un agent canvia el client, els textos que desa el webhook (l'assumpte d'una conversa nova, els textos que substitueixen fitxers i contactes compartits, les reaccions i semblants) i el nom d'un contacte esborrat. El que es mostra a la pantalla continua seguint l'idioma de cada persona, i els textos ja desats es queden en el seu.
- **El panell de salut del canal diu quan el testimoni d'accés no es pot comprovar** (#95): «No es pot comprovar: les credencials no es poden desxifrar. Vegeu-ho més amunt.» Abans mostrava la data desada a l'última comprovació, d'unes credencials que el mòdul ja no pot llegir. Si torneu a posar l'`APP_KEY` antic, torna a sortir l'estat real.
- **El selector de plantilles no mostra cap botó d'enviar quan el secret del canal no es pot desxifrar** (#87). Amb un testimoni d'accés llegible abans llistava les plantilles, i després es refusava cada enviament; ara mostra el missatge de les credencials. I quan no es poden aturar els esdeveniments d'un canal esborrat, el motiu de Meta que surt a la pantalla ara s'escapa i es talla a 300 caràcters, igual que l'error de Meta i el nom verificat del número després de provar la connexió o de subscriure's als webhooks.
- **Els nivells del registre diuen si algú ha d'actuar** (#102). Un webhook d'un canal que s'ha esborrat o desactivat entre l'arribada i el processament (el que es refusa en arribar continua sent un avís), un esdeveniment de missatge sense `phone_number_id` o d'un canal sense bústia, un registre d'error que el mòdul no ha pogut escriure i un número o identificador que no ha pogut afegir a un client ara són errors, i surten amb `APP_LOG_LEVEL=error`. La línia de cada webhook entrant ara és de depuració (`debug`), i un segon codi d'error de Meta per al mateix missatge ja no té una línia pròpia: va dins la línia de l'error. Si el mòdul no pot desar el codi d'error de Meta, l'agent rep igualment la nota de l'enviament fallit.
- **Una plantilla que no es pot posar a la cua no deixa res enrere.** Abans l'agent veia una pàgina d'error, i les plantilles d'aquella conversa quedaven bloquejades fins a deu minuts. Ara s'esborra el fil d'auditoria, es restableixen el recompte i la previsualització de la conversa, i s'avisa l'agent que no s'ha pogut posar a la cua i se li demana que ho torni a provar; res no impedeix tornar-la a enviar.
- **Un error de la base de dades dins del mòdul ja no escriu a `laravel.log` el número del client**, ni l'identificador del missatge de Meta ni el text. El registre rep els codis de l'error i el lloc on ha passat, sense els valors, tant a les feines de la cua com a les pàgines del mòdul, al webhook i en el codi que el mòdul afegeix a les pantalles i feines del FreeScout. Des del PHP 7.4, qualsevol altre error que es produeixi mentre funciona el mòdul es registra sense els arguments de les crides que hi han portat. Els errors del codi propi del FreeScout, fora del mòdul, no hi entren.
- **Un esdeveniment del compte que Meta torna a enviar amb una hora nova es processa una sola vegada** (#58).
- **Un missatge entrant només s'omet com a repetit quan ja és realment desat.** Quan desar un missatge fallava per un duplicat, el mòdul ho prenia per un reenviament de Meta, fins i tot quan el duplicat era al client o a la conversa, i el missatge es podia perdre sense avisar ningú. L'error de duplicat del PostgreSQL no es reconeixia, de manera que una repetició real hi feia fallar la feina. Ara només s'omet quan el missatge es troba ja registrat, tant amb MySQL com amb PostgreSQL. Qualsevol altra cosa es torna a provar, i res del missatge no va al registre. Ho va reportar [@MarkoD](https://github.com/MarkoD).
- **Una plantilla refusada perquè el client ha escrit només amb el seu identificador de WhatsApp ara ho diu** (#113). El bàner deia que no hi havia cap número de telèfon desat, i un enviament des del bàner o des de la llista de plantilles es refusava dient que no hi havia cap número que es pogués resoldre, cosa que despistava els agents que veien un número a la fitxa del client. Quins enviaments es refusen no canvia.
- **Al FreeScout 1.8.255 i 1.8.256 el tauler ja no ofereix «Nova conversa» per a una bústia de WhatsApp**, que acabava en un refús. A la 1.8.256 el botó de configuració de la bústia manté la seva forma habitual a la barra lateral.
- **El mòdul ara també parla eslovac**: les pantalles, les notes i els missatges, aquest README, la guia de contribució, la política de seguretat i el codi de conducta, amb la revisió d'[@MarkoD](https://github.com/MarkoD). Les captures continuen en anglès de moment.

Una cosa que potser notareu: un agent que té el FreeScout en un idioma diferent del de la instal·lació ara llegeix les notes del mòdul en l'idioma de la instal·lació.

Ho va reportar [@MarkoD](https://github.com/MarkoD) a les #90, #95, #102, #87, #58, #111, #113 i #114, que a més va proposar la forma de les correccions de la #90 i la #95.

No cal configurar res, no hi ha cap canvi a la base de dades, i el FreeScout mínim continua sent la 1.8.234. Provat amb el FreeScout 1.8.255 i 1.8.256, sobre MySQL 8.

## Novetats a la v3.7.2

- **Una resposta o una plantilla es refusa quan l'últim missatge del client només portava el seu identificador de WhatsApp** (#76), tant si s'ha canviat el client com si no. Abans anava al número de la fitxa del client, tot i que res no lligava aquell número amb la persona que havia escrit. La nota de la resposta diu que l'últim missatge no portava cap número de telèfon i demana que la torneu a enviar quan arribi un missatge del client amb el seu número; l'avís de finestra caducada diu que el contacte només té el seu identificador de WhatsApp i no mostra cap botó d'enviar. Un últim missatge buidat després d'una petició de supressió rep la nota habitual d'un contacte sense número de telèfon.
- **Les notes d'un client amb diversos números ja no us demanen que en tragueu un** (#76), cosa que el FreeScout no deixa fer a cap agent. Diuen que torneu a enviar la resposta quan el client torni a escriure des del número que cal fer servir o, si és una plantilla, que li podreu respondre allà.
- **El selector de plantilles anomena el camp refusat amb l'etiqueta que mostra** (#92), com «Capçalera» o «Variable 1» en lloc de `{{1}}`, i un valor fet només d'espais ara marca el seu camp.
- **Les marques blaves tornen a funcionar després de moure una conversa a una altra bústia** (#103). La confirmació de lectura passava pel compte de la bústia nova, i Meta no l'accepta per a un missatge que va rebre un altre compte, de manera que no funcionaven des de la 3.5.0; ara passa pel compte que va rebre el missatge.
- **Una resposta, un fitxer o una plantilla ja no surt dos cops quan es superposen dues execucions del mateix enviament** (#98). El lloc que reserva un enviament ara dura tant com la seva fila, i l'execució que el troba ocupat acaba sense enviar. Calien dos processos de la cua, o un procés encallat la feina del qual es tornava a agafar; el planificador del mateix FreeScout n'executa un de sol.
- **El número de telèfon del client ja no arriba a `laravel.log` en dos casos** (#98, #77): quan dues execucions de la mateixa resposta competeixen, perquè l'error de clau duplicada de la base de dades el portava, i quan falla registrar l'acceptació de Meta, perquè l'identificador del missatge de Meta el porta.
- **Dos llocs més ja no escriuen el número del client a `laravel.log`** (#98, #77): un enviament fallit que registren dues execucions alhora, on l'error de clau duplicada de la base de dades el portava (la segona execució ara acaba sense soroll, perquè l'altra escriu la nota), i una feina que no s'ha pogut tornar a posar a la cua, l'error de la qual portava la feina serialitzada (ara es torna a llançar sense aquesta part).
- **Quan Meta ha acceptat un enviament i el mòdul no ha pogut registrar-lo, l'agent ara rep la nota «no confirmat»** (#77) en lloc de silenci. No es torna a enviar res, i la nota arriba amb el reintent, aproximadament un minut després.
- **Dos enviaments de plantilla a la mateixa conversa en el mateix instant ja no poden sortir tots dos** (#91), tant si els fan dos agents com dos formularis. El segon es refusa com a pendent. En el cas rar que la conversa estigui ocupada massa estona (un bloqueig mutu, o una espera que s'esgota), l'agent llegeix «No s'ha enviat la plantilla: algú altre estava modificant aquesta conversa en aquell mateix moment. Torneu-ho a provar.»
- El ganxo de la resposta ja no posa el text al peu de la primera imatge o fitxer quan el text ja té la seva fila d'una execució anterior que no va veure cap fitxer (#98).

Una cosa que potser notareu: els agents veuran més refusos que abans, també en converses on ningú no ha canviat el client. Cada refús diu per què.

Ho va reportar [@MarkoD](https://github.com/MarkoD) a les #76, #92, #103, #98, #91 i #77.

No cal configurar res, hi ha un canvi a la base de dades que només afegeix una columna i el seu índex únic (el FreeScout l'aplica en actualitzar), i el FreeScout mínim continua sent la 1.8.234. Provat fins al FreeScout 1.8.254, i amb `master`, sobre MySQL 8.

Les versions anteriors són a la [pàgina de releases](https://github.com/losimo/freescout-meta-whatsapp/releases).

## Compatibilitat amb FreeScout

| Versió del mòdul | FreeScout que espera |
|---|---|
| 1.10.0 i posteriors | 1.8.234 o superior |
| fins a la 1.9.1 | qualsevol 1.8.x |

Provat fins al FreeScout 1.8.256.

Des de la 1.10.0 el mòdul fa servir l'API d'estats de conversa que FreeScout va afegir a la 1.8.234, perquè un estat aportat per un altre mòdul s'entengui en comptes de quedar classificat com a desconegut. En versions anteriors torna al comportament de sempre, que allà és exactament el correcte, perquè un nucli sense aquella API tampoc pot tenir estats personalitzats. No es trenca res, i la pantalla de configuració del canal us diu què ha trobat.

Anar per sobre de la 1.8.234 val la pena pel seu compte: les 1.8.235, 1.8.236 i 1.8.237 tanquen problemes de seguretat del propi FreeScout. La 1.8.234 mateixa és també quan el sanititzador d'HTML del propi FreeScout va començar a admetre el tag `<code>`; en qualsevol versió anterior, el format monospace que aquest mòdul renderitza per al text entrant de WhatsApp (vegeu [Abast de funcionalitats](#abast-de-funcionalitats)) l'esborra el core en silenci, no el mòdul.

**Abans d'actualitzar el FreeScout per sobre de la 1.8.253, actualitzeu aquest mòdul.** El FreeScout 1.8.254 treu la columna `customers.channel_id`, que les versions del mòdul fins a la 3.2.0 encara llegeixen: en aquell core la pantalla del dret de supressió falla i cada fusió de clients registra un error que no és cert. Aquesta versió mesura la base de dades en lloc de fiar-se del número de versió, perquè l'actualitzador del FreeScout substitueix els fitxers abans de fer córrer les migracions, i funciona a banda i banda. La mateixa versió eixampla els identificadors de WhatsApp a 191 caràcters, i el mòdul fa servir aquesta amplada tan bon punt la columna la té.

## Instal·lació

Segueix la [guia oficial d'instal·lació de mòduls personalitzats de FreeScout](https://github.com/freescout-help-desk/freescout/wiki/FreeScout-Modules#3-installing-custom-modules):

1. Descarrega el zip del mòdul des de la [pàgina de Releases](https://github.com/losimo/freescout-meta-whatsapp/releases) (o copia/enllaça el codi font) dins de `Modules/MetaWhatsApp` a la instal·lació de FreeScout.

> **Nota per a les instal·lacions manuals**
>
> Si copieu o enllaceu directament el codi font del mòdul en lloc de fer servir el zip de la pàgina de Releases, executeu `composer dump-autoload` des de l'arrel del FreeScout abans d'activar el mòdul. Cal fer-ho quan la instal·lació fa servir la càrrega automàtica optimitzada o en memòria cau (per exemple, `composer install --optimize-autoloader`). Si no, el FreeScout no troba les classes del mòdul.

2. Ves a **Gestionar → Mòduls** a FreeScout i activa **MetaWhatsApp**. FreeScout executa les migracions del mòdul i neteja la memòria cau automàticament.
3. El mòdul apareixerà a **Gestionar → WhatsApp** per a usuaris administradors.
4. Comproveu que hi arriba de debò: obriu `https://el-vostre-freescout/meta-whatsapp/webhook` al navegador. Hi heu de veure una línia de text pla dient que el MetaWhatsApp està instal·lat i que el punt d'entrada respon. És el mateix URL que després enganxareu a Meta, i contesta sense estar identificat, així que funciona encara que hi hagi algun problema de sessions o de permisos.

> Si al pas 4 us surt una pàgina no trobada, les rutes del mòdul no arriben al FreeScout. Mireu [Resolució de problemes](#resolució-de-problemes) abans de configurar res a Meta.

Si prefereixes la línia d'ordres (per exemple, en un servidor sense accés a la interfície del gestor de mòduls), els passos equivalents són:

```bash
php artisan module:enable MetaWhatsApp
php artisan module:migrate MetaWhatsApp
php artisan freescout:clear-cache
```

El mòdul crea tres taules pròpies:

- `meta_whatsapp_accounts`
- `meta_whatsapp_messages`
- `meta_whatsapp_account_events`

No fa cap `ALTER` sobre taules del core de FreeScout.

## Requisits previs a Meta

Abans de configurar el canal a FreeScout, cal tenir preparat un entorn mínim a [Meta for Developers](https://developers.facebook.com):

1. Una **App** de tipus Business amb el producte **WhatsApp** afegit.
2. Un **número de telèfon** registrat al producte WhatsApp.
3. Les dades següents:

| Valor | On trobar-lo |
|---|---|
| **Phone Number ID** | App Dashboard → WhatsApp → API Setup |
| **WABA ID** | App Dashboard → WhatsApp → API Setup |
| **Access Token** | Vegeu la nota sobre token permanent |
| **App Secret** | App Dashboard → App Settings → Basic |
| **App ID** (opcional) | La mateixa pantalla, just al costat de l'App Secret. Amb ell el mòdul us pot dir quan caduca el testimoni d'accés |

> **Important sobre el token**
>
> El token que mostra la pantalla d'**API Setup** és temporal i sol caducar en 24 hores. Per a un entorn real, cal generar un **token permanent de System User** des de Meta Business Manager, amb els permisos:
>
> - `whatsapp_business_messaging`
> - `whatsapp_business_management`
>
> El System User necessita l'App i **els dos** comptes: el **compte de WhatsApp** (el número) i el **compte de missatgeria** (facturació i plantilles). Un System User de tipus Admin ja els té per defecte. Un de tipus Employee, no: a Business Settings → System users → **Assign assets**, assigneu-li l'App i l'accés a cadascun dels dos comptes, un per un, perquè assignar-ne un no assigna l'altre. Sense tots dos, Meta refusa les crides amb un error de permisos com `(#10)` o `(#200)`.

> **Mantén tots els teus números de WhatsApp al mateix portfolio de negoci**
>
> El mòdul admet números d'un sol portfolio de negoci de Meta. Un identificador d'usuari amb àmbit de negoci (BSUID) pertany a un portfolio: una mateixa persona rep el mateix identificador de tots els números del teu portfolio, sigui quin sigui el WABA de cada número, i un identificador diferent en un altre portfolio. Amb els números repartits entre portfolios, el mòdul no pot reconèixer aquella persona com un únic client, i els missatges enviats a un BSUID des d'un número d'un altre portfolio fallen. Els BSUID pare, que Meta ofereix per compartir un identificador entre portfolios, no estan admesos. Consulta la [nota de Meta sobre els BSUID](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-scoped-user-ids/#business-scoped-user-id).

## Configuració del canal

### A FreeScout

Des de **Gestionar → WhatsApp → Afegeix compte**:

1. Introdueix el **nom del canal**.
2. Introdueix el **número de telèfon** en format E.164 (`+34...`).
3. Omple **Phone Number ID**, **ID del compte de missatgeria**, **Access Token** i **App Secret**.

> **Sobre el nom.** Meta està partint el compte de WhatsApp Business en un **WhatsApp account**, que conté un número de telèfon, i un **compte de missatgeria**, que conté les plantilles, la facturació i les subscripcions de webhook. El teu WABA ID d'abans continua com a identificador del compte de missatgeria: el valor no canvia, i tampoc no canvia res del que el mòdul en fa. Les pantalles de Meta encara diuen WABA ID, així que és el nom que es fa servir més avall quan t'indica on mirar.
4. Copia el **token de verificació** generat automàticament.
5. Copia la **URL del webhook** mostrada pel mòdul (sempre té la forma `https://el-teu-domini/meta-whatsapp/webhook`, compartida per tots els comptes).
6. Tria si vols:
   - crear una bústia nova (recomanat), o
   - associar-ne una d'existent compatible (sense servidors de correu configurats i no vinculada a cap altre compte WhatsApp; el desplegable només mostra les vàlides).
7. Desa el compte.

### Treure un canal

Des de **Gestiona → WhatsApp**, esborrar un canal també el treu de la banda de Meta: el mòdul demana a Meta que cancel·li la subscripció del webhook d'aquell número, i els esdeveniments deixen d'arribar. Si Meta ho refusa, per exemple perquè el token ha caducat, el canal s'esborra igualment i el mòdul t'avisa que treguis la subscripció a mà al App Dashboard.

Dues coses se'n van amb el canal, i totes dues a posta:

- **Els registres de missatges del mòdul d'aquell canal.** Contenen el telèfon del contacte i els identificadors de missatge de Meta, i un cop el canal no hi és no es poden arribar des de cap pantalla, així que s'esborren en lloc de quedar-se. Les converses es queden al FreeScout, intactes.
- **Tot el que el mòdul afegeix a la bústia.** La bústia torna a ser una bústia normal: tornen els camps Cc i Bcc, sota el nom hi surt l'adreça tècnica en lloc del telèfon, torna el botó de conversa nova, i desapareixen el compte enrere de la finestra i el botó de plantilles. No hi ha res trencat; simplement ja no és una bústia de WhatsApp.

Esborrar la **bústia** sencera, des de la configuració de bústies del FreeScout, esborra el canal amb ella. Una resposta que ja estigués encolada quan passa qualsevol de les dues coses no s'envia, i l'agent rep una nota a la conversa dient-ho.

### A Meta

Des de **App Dashboard → WhatsApp → Configuration → Webhook**:

1. A **Callback URL**, enganxa la URL del webhook del mòdul.
2. A **Verify Token**, enganxa el token de verificació generat a FreeScout.
3. Prem **Verify and save**.
4. A **Webhook fields**, activa com a mínim el camp **messages**. Per al registre d'esdeveniments del compte, activa-hi també `message_template_status_update`, `template_category_update`, `account_update`, `account_alerts`, `phone_number_quality_update` i `account_review_update`; què reporta cadascun és a la [matriu de capacitats](docs/capability-matrix.md).

> **Requisit important**
>
> La URL del webhook ha de ser pública, accessible per HTTPS i amb certificat vàlid. Meta no accepta certificats autosignats.

Quan la configuració és correcta, un missatge enviat al número de WhatsApp crearà una conversa a la bústia associada.

**No us doneu d'alta encara a la Marketing Messages API.** El mòdul encara no hi envia:

- el mòdul envia totes les plantilles per `/messages`, i per ara l'alta no hi aporta res;
- després de l'alta, Meta comparteix per defecte l'activitat dels missatges (estat d'entrega, llegit, clicat) ([Onboarding](https://developers.facebook.com/documentation/business-messaging/whatsapp/marketing-messages/onboarding)); es pot desactivar a la configuració del compte de WhatsApp Business;
- si el compte ja hi està donat d'alta, deixeu `disable_marketing_messages_on_cloud_api` desactivat: quan està activat, `/messages` refusa les plantilles de màrqueting amb l'error 131063, i totes les plantilles de màrqueting que s'enviessin des del FreeScout fallarien ([Send marketing messages](https://developers.facebook.com/documentation/business-messaging/whatsapp/marketing-messages/send-marketing-messages)).

Aquesta nota desapareixerà amb la versió que enviï per la Marketing Messages API.

## Funcionament diari

- Els missatges entrants creen una conversa nova o s'afegeixen a la conversa activa del mateix client.
- La identitat del client es resol pel seu telèfon, tal com s'explica més avall.
- Respondre des de FreeScout envia la resposta a WhatsApp **després dels 15 segons** de la finestra de desfer del core.
- Si l'agent desfà la resposta dins d'aquest marge, el missatge no s'envia.
- Les **notes internes no s'envien mai** al client.

### A qui s'atribueix el missatge

Un missatge entrant busca la persona que hi ha darrere del número en aquest ordre:

1. Un client que ja tingui aquell número com a canal de WhatsApp.
2. Un client que ja tingui aquell número a la seva fitxa, importat o escrit per un agent. El mòdul li afegeix el canal de WhatsApp i no toca res més de la fitxa.
3. Si no, un client nou, anomenat amb el número de telèfon, o amb l'identificador d'àmbit de negoci quan Meta no envia número.

El pas 2 compara els dígits de manera exacta, així que `+34650387943`, `+34 650 38 79 43` i `0034650387943` són el mateix remitent. Un número desat **sense el prefix de país no hi casa, i és volgut**: `650387943` pot ser aquell mòbil espanyol o la cua d'un número d'un altre lloc, i penjar una conversa de la persona equivocada és una avaria que no es veu. Deseu els números en E.164 (`+34650387943`) si voleu que hi casin.

FreeScout no exigeix que els telèfons siguin únics. Quan diversos clients tenen el mateix número, la conversa va a la fitxa més antiga i una nota interna anomena les altres, perquè un agent les pugui fusionar.

El nom de perfil de Meta no es fa servir a posta. Sovint són inicials o un sobrenom, així que sembla un nom real sense ser-ho, mentre que un client que encara es diu `+34...` es llegeix d'un cop d'ull com algú que ningú no ha casat amb cap fitxa. Un nom escrit per una persona tampoc no es toca mai: aquest mòdul només escriu el nom d'un client que crea ell.

**Si el contacte canvia de número de telèfon**, WhatsApp ho diu i el mòdul ho segueix: l'enllaç i els missatges d'aquella persona es mouen al número nou, així que la seva història es queda en un sol lloc i les respostes li continuen arribant. Una nota interna ho diu a l'agent, sense escriure cap dels dos números. Si el número nou ja és d'un altre client, no es mou res, perquè fusionar dues persones no és una decisió que prengui un mòdul tot sol.

**Una persona amb dos números de WhatsApp** funciona: els dos números apunten al mateix client i cadascun té la seva conversa. És el que evita que una resposta vagi al número equivocat, perquè el destinatari és l'últim missatge entrant de la conversa mateixa. Si un agent respon en una conversa que no té cap missatge entrant i el client té diversos números, el mòdul no endevina: s'absté i ho diu a la conversa.

### Finestra de 24 hores

La Meta Cloud API només permet enviar missatges lliures dins de les 24 hores posteriors a l'últim missatge del client.

Tots els enviaments, siguin respostes, fitxers o plantilles, surten del canal de WhatsApp de la bústia on és ara la conversa, i des de la v3.9.0 la finestra es compta des de l'últim missatge del client a aquell canal, com la compta Meta.

Si s'intenta respondre fora de finestra:

- Meta retorna l'error `131047`.
- El missatge queda registrat com a fallit.
- El client no rep cap resposta.

Des de la v1.3.0, una finestra caducada es pot recuperar manualment amb una plantilla HSM pre-aprovada — vegeu més avall.

El compte enrere va amb l'hora que **Meta** registra del missatge del client, no amb l'hora en què va arribar al FreeScout. Les dues es separen sempre que hi ha un retard: la cua aturada, un job reintentant, o Meta reentregant després que el vostre endpoint hagi estat inabastable. Comptar des de l'arribada ensenyava una finestra més oberta que la real, que és la direcció perillosa: el compte enrere semblava sa i la resposta tornava amb un `131047` sense que el client rebés res.

### Què cobra Meta

Des de l'1 d'octubre del 2026 Meta factura els missatges de servei, és a dir, cada resposta de text lliure enviada dins d'aquella finestra de 24 hores. Les plantilles d'utilitat enviades dins de la finestra també tornen a facturar-se, després de quinze mesos de ser gratuïtes. Ho diu Meta a [la seva pàgina de preus per a missatges que no són plantilla](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing/non-template-messages): "Effective October 1, 2026, Meta will charge for service messages, which have not been charged since November 2024."

El que Meta continua sense publicar enlloc és la franquícia. La xifra de **1.000 missatges de servei per número de telèfon i mes**, que es reinicia cada mes i no s'acumula, la donen coincidint les fonts del sector, i us la traslladem exactament com això i res més.

Dues pàgines de Meta continuen contradient-se. La que hem enllaçat a dalt porta la data; la [pàgina de tarifes](https://whatsappbusiness.com/products/platform-pricing/#rates) continua dient que les converses de servei són gratis, i les plantilles d'utilitat dins de la finestra també. Feu servir la primera per saber què va canviar i la segona per a les tarifes del vostre mercat i la vostra moneda, on cada categoria té un preu diferent.

Res d'això és un canvi del mòdul. El mòdul no cobra res ni rep cap comissió, i les seves guardes d'idempotència eviten que un reintent de la cua torni a enviar un missatge que ja havia sortit.

### Compte enrere de la finestra (v2.0.0)

Cada conversa oberta d'aquest canal mostra quant queda de la finestra de 24 hores, comptant des de l'últim missatge del client — les teves respostes no la reinicien mai. Canvia a estil d'avís durant l'última hora. És purament informatiu: sempre reflecteix la regla real de Meta, mai el llindar intern de més avall.

Des de la v2.1.0, el rellotge i el banner de recuperació també s'actualitzen en viu mentre la conversa es manté oberta: una resposta del client o el tancament de la finestra es reflecteixen automàticament, sense haver de recarregar la pàgina.

### Recuperació de finestra caducada (v1.3.0)

Quan la finestra del client sembla caducada, apareix un banner a la conversa que permet enviar **una única plantilla de WhatsApp pre-aprovada**, configurada per compte (nom + idioma). L'enviament és sempre **manual**: un agent prem el botó del banner; no hi ha cap reintent automàtic de plantilla.

- Només s'admet **una** plantilla per compte; no hi ha selector de plantilles ni variables/paràmetres.
- Que aparegui el banner depèn d'un **llindar operatiu intern configurable** (`template_threshold_minutes`, per defecte **1435 minuts**). Aquest llindar només determina quan el mòdul comença a tractar la finestra com a caducada per a la seva pròpia UI — no canvia la regla real de les 24 hores de Meta. Consulta la [documentació de Meta](https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages).
- Abans d'enviar la plantilla de debò, el servidor torna a comprovar la finestra i rebutja la petició si el client ha tornat a escriure mentrestant (finestra reoberta) o si ja s'ha enviat una plantilla per a la mateixa conversa en els últims 60 segons (protecció contra doble clic / doble enviament).
- Meta **factura** els missatges de plantilla igual que qualsevol altra plantilla HSM, de manera independent a aquest mòdul.

### Token invàlid o caducat

Si Meta retorna l'error `190`:

- el compte passa a estat **Inactiu**,
- el canal deixa d'enviar i rebre correctament,
- i cal actualitzar el token d'accés des de l'edició del compte.
- Una resposta que un agent escrigui amb el canal inactiu es queda al FreeScout, però no s'envia a WhatsApp. La conversa rep una nota que demana tornar-la a enviar quan la connexió estigui restablerta. Una resposta refusada no s'envia mai més tard per si sola.

### Suport multimèdia (v1.4.0)

Els missatges entrants d'imatge, vídeo, àudio i document es descarreguen de la Meta Cloud API i es guarden com a adjunts normals de FreeScout al thread de la conversa. Les imatges, a més, tenen una previsualització en miniatura; la resta de tipus es mostren com un adjunt descarregable estàndard (la fila per defecte de FreeScout).

L'enviament sortint de multimèdia segueix la mateixa regla que el text: només s'envia **dins la finestra oberta de 24h** (vegeu més amunt) — no hi ha alternativa amb plantilla per a multimèdia. Quan un agent respon amb adjunts:

- S'envia un missatge de WhatsApp **per adjunt** (Meta no admet més d'un objecte multimèdia per missatge).
- El text de la resposta viatja com a **caption** del primer adjunt, tret que aquest sigui **àudio** (Meta no admet caption en àudio) — en aquest cas el text s'envia com a missatge de text a part.
- Cada adjunt es valida de mida contra els límits propis de Meta abans de pujar-lo: **5 MB** per a imatges, **16 MB** per a vídeo/àudio, **100 MB** per a documents. Els adjunts massa grans no s'envien i es registren com a fallats.

El multimèdia s'emmagatzema amb l'emmagatzematge local ja existent de FreeScout — no s'introdueix cap adaptador d'emmagatzematge nou.

### Enviar la resposta també per correu

El FreeScout ensenya una casella, **Envia també la resposta al client per correu**, a les respostes escrites en una conversa de xat fora del mode xat, i arriba ja marcada. En una bústia de WhatsApp això vol dir que la mateixa resposta pot sortir dues vegades, una per WhatsApp i una per correu, sense que l'agent ho hagi triat.

El mòdul ho atura per defecte i amaga la casella. Si vols aquesta opció en un canal, activa **Còpia per correu** a la seva configuració: el mòdul s'aparta i la casella funciona com el FreeScout vol. Segueix venint marcada per defecte quan apareix, o sigui que val més avisar els agents abans d'activar-ho.

Hi ha dues condicions. L'interruptor només té efecte a partir del FreeScout 1.8.251, i que la còpia arribi de debò depèn de la configuració de sortida de la teva instal·lació i no de res que faci aquest mòdul. I un parany que val més saber abans de començar, assenyalat per [@MarkoD](https://github.com/MarkoD): el formulari del canal només ofereix bústies sense connexió de correu configurada, així que si vols enganxar el WhatsApp a una bústia des de la qual també vols enviar correu, **associa-la primer i configura la connexió després**, o no la trobaràs a la llista.

El core està afegint els seus propis controls per a la mateixa casella. `APP_CHAT_CONVERSATION_REPLY_BY_EMAIL=false` al `.env` la treu de tot arreu, i la resta de la condició és que la conversa no estigui en mode Chat, que el client tingui adreça de correu i que la bústia tingui la sortida activa. Una versió anterior d'aquesta línia deia que la sortida activa volia dir tenir una connexió de correu configurada; no ho vol dir, i aquí la diferència importa: el mètode de sortida per defecte del FreeScout és PHP mail, que compta com a actiu sense configurar res, així que a una bústia de WhatsApp la casella sí que surt. L'interruptor d'aquest mòdul és el que la treu. El canvi és a la branca master del FreeScout a data del 25 de novembre del 2026, posterior a la 1.8.252, així que arribarà a la versió següent. Si has desactivat aquell paràmetre, la configuració del canal ara ho diu al costat de **Còpia per correu**, perquè amb la porta del core tancada activar l'interruptor no faria res. El mateix es diu quan la bústia no té cap mètode de sortida actiu, que aquella porta també refusa.

## Dades personals

[Què guarda aquest mòdul dels vostres clients, on ho guarda, i què s'esborra quan elimineu un client o una conversa](docs/personal-data.md). També hi diu clarament els forats que té, inclosos els tres llocs on l'esborrat no arriba: el fitxer de registre detallat, la cua de treballs del core, i les dues columnes de canal que el FreeScout escriu en un client i no neteja mai. El document és en anglès.

## Limitacions conegudes

Aquestes limitacions són conegudes i acceptades dins l'abast actual de funcionalitats:

- Els tipus de missatge diferents de text, multimèdia (incl. stickers), botó, ubicació, reacció i contactes (p. ex. `order`, respostes de llista `interactive`, o qualsevol cosa que Meta entregui com a `unsupported`) no es poden representar. Des de la v3.0.0 ja no es descarten: el missatge arriba a la conversa com una entrada **Missatge no compatible**, amb el tipus quan Meta l'anomena, i compta per a la finestra de 24 hores com qualsevol altre. Apareix on hi aniria el missatge del client, perquè és això el que és, així que també reobre una conversa tancada i avisa l'agent assignat. El que ha enviat de debò només es veu al WhatsApp. Els avisos *sobre* un missatge (esborrar-lo, editar-lo, fixar-lo) no es mostren ni reobren res.
- Un client que escriu amb un **nom d'usuari** de WhatsApp i sense telèfon disponible queda arxivat correctament, i des de la v3.9.0 les respostes, els fitxers i les plantilles van al seu identificador d'àmbit de negoci. Meta no accepta aquest identificador per a tots els tipus de missatge: quan en refusa un amb l'error `131062`, la nota de l'agent proposa enviar una plantilla d'un altre tipus o avisar un administrador.
- La descàrrega de multimèdia entrant no té validació de mida pròpia del mòdul més enllà de la que Meta ja aplica abans d'entregar el webhook.
- No hi ha vista de galeria o carrusel per a imatges/vídeos — cada adjunt apareix com una fila/miniatura independent, igual que qualsevol altre adjunt de FreeScout.
- Fins a 5 plantilles configurades estàticament per compte, o qualsevol plantilla APPROVED obtinguda en viu via el selector dinàmic (variables del cos amb nom i posicionals, una variable de text a la capçalera i variables de botons d'URL; una plantilla que el selector no pot omplir surt a la llista amb el motiu i no s'hi pot enviar); sense sincronització/cache automàtica de la llista estàtica des del catàleg de Meta.
- L'enviament de la plantilla de recuperació és sempre **manual**, iniciat per un agent des del banner de la conversa; no hi ha reintent automàtic fora de finestra.
- Els estats `delivered` i `read` s'actualitzen a la base de dades del mòdul; només el `read` es mostra visualment (via l'indicador natiu "obert" del thread) — el `delivered` no es mostra a la conversa.
- Si Meta agrupa diversos esdeveniments en un sol enviament de webhook, cadascun s'encamina segons què és realment: un missatge s'atribueix pel seu propi número de telèfon i es descarta si en porta un altre; un fet de nivell de compte arriba a tots els canals actius de la WABA a què pertany, i es descarta si porta una altra WABA. Un fet d'un sol número de telèfon de l'empresa, com un canvi de cabal o una alerta que anomena aquell número, va al canal que n'és propietari, també si el teniu apagat, perquè de qui és un número és una pregunta d'identitat. En la pràctica Meta sol enviar webhooks separats per número, però amb diversos números sota la mateixa App convé tenir-ho present.
- En mode xat, el core de FreeScout pot generar **esborranys buits** a la conversa per l'autodesat de l'editor; són innocus i es poden descartar manualment.
- La **bústia tècnica** del canal continua sent visible a **Gestionar → Bústies**.
- El webhook no implementa rate limiting propi; la barrera principal és la signatura HMAC.
- El lookup del `verify_token` al handshake no és constant-time.

## Checklist per passar a compte real

Abans de fer el pas de proves a producció:

1. ☐ Comprova que la instal·lació és accessible públicament per HTTPS.
2. ☐ Fes servir un certificat vàlid.
3. ☐ Genera un **token permanent de System User**, amb l'App, el compte de WhatsApp i el compte de missatgeria assignats a aquest System User.
4. ☐ Elimina comptes i converses de prova si ja no et calen.
5. ☐ Crea el compte real al mòdul amb les credencials definitives.
6. ☐ Configura el webhook real a Meta amb la URL i el verify token correctes.
7. ☐ Verifica que la subscripció al camp `messages` està activa.
8. ☐ Envia un missatge real al número i comprova que entra a FreeScout.
9. ☐ Respon des de FreeScout dins de la finestra de 24 hores i comprova que arriba al mòbil.
10. ☐ Verifica que el worker de cues està funcionant de manera contínua.
11. ☐ Revisa els logs després de les primeres proves reals.

## Resolució de problemes

| Símptoma | Causa probable |
|---|---|
| Meta no verifica el webhook | URL no accessible públicament, certificat invàlid o verify token incorrecte |
| Meta retorna 403 als POST del webhook | `phone_number_id` o WABA desconegut, compte inactiu o signatura HMAC invàlida |
| Els missatges entren però no surten | Error `131047` per finestra de 24 hores o error `190` per token caducat |
| El compte surt com a `⚠ Bústia desvinculada` | Falta la fila de la bústia. Esborrar una bústia ja no deixa aquest estat, perquè el canal se'n va amb ella, així que només es veurà després d'una restauració o d'un canvi fet directament a la base de dades |
| No es processa res | El worker de cues està aturat (`php artisan queue:work`) |
| **Gestionar → WhatsApp** dona "pàgina no trobada" | Les rutes del mòdul no arriben al FreeScout. Obriu `/meta-whatsapp/webhook`: si respon, les rutes són vives i el problema és un altre; si també dona 404, no hi arriben. Tingueu present que `/meta-whatsapp` és una ruta i no una carpeta, així que no hi ha res a buscar al disc, i que un 404 no s'escriu mai a cap registre, per tant un registre buit no vol dir res |
| Un fix d'una actualització del mòdul no sembla aplicar-se | El worker de cues continua executant codi antic en memòria. Reiniciar el cron no el recarrega; cal `php artisan queue:restart` |
| Les pàgines donen 500, o el rellotge de finestra mai s'actualitza després d'una actualització del mòdul | Un symlink dels assets del mòdul trencat. Obriu **Gestiona → Mòduls** un cop; el FreeScout el repara automàticament |

Tots els logs del mòdul porten el prefix `[MetaWhatsApp]`.

```bash
grep MetaWhatsApp storage/logs/laravel-$(date +%Y-%m-%d).log
```

Una línia sobre un missatge l'anomena per `message_fingerprint` i no per l'identificador de missatge de Meta, perquè aquest identificador porta el telèfon del client i el log del FreeScout és un lloc on la pantalla d'esborrat no arriba. L'empremta és `erased-` seguit del SHA-256 de l'identificador, el mateix valor que guarda una fila esborrada, així que qui tingui accés a la base de dades encara pot arribar a la conversa (afegiu-hi el prefix de taules si en feu servir):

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

Un missatge del qual el mòdul no ha guardat cap fila (un missatge de grup, un sense remitent llegible, un estat de fallada d'un missatge enviat des d'un altre lloc) només es pot seguir amb el registre detallat, que desa la càrrega tal com l'envia Meta.

**Perquè us arribin per correu els errors de Meta**, aneu a **Configuració » Alertes**, marqueu `metawhatsapp_errors` a la monitorització de registres i trieu cada quant. Aquest registre recull tots els errors que ha d'arreglar un administrador: un enviament refusat o fallit amb un codi que apunta al compte, al número, a una plantilla o a un límit, un error que Meta comunica per al número sense cap missatge associat (el límit de cabal n'és un), una fallada d'un missatge del qual el mòdul no té registre, i un esdeveniment del compte classificat com a error. Cada registre porta el codi i el títol de Meta, el canal i el número de la conversa, i mai un número de telèfon, un identificador de WhatsApp o el text d'un missatge. Un error que afecta un sol client, com la finestra de 24 hores tancada, es queda a la nota d'aquella conversa. L'interruptor d'aquest registre és a la pàgina de configuració del mòdul i està activat tret que el desactiveu; si el desactiveu, un error que Meta comunica per al número sense cap missatge es continua veient al panell de salut del canal fins que un enviament passa o arriba un missatge.

## Quan no és cosa del mòdul

Part del que impedeix que aquest mòdul funcioni no és al mòdul: un cron que no s'executa mai, un controlador de cues que canvia en silenci què vol dir "enviat", un directori on el servidor web no pot escriure. La pantalla de configuració ara les comprova i diu les que troba, en vermell quan la instal·lació no pot funcionar i en groc quan funciona amb un matís.

Preferim donar-vos el diagnòstic que deixar-vos endevinant, i per això hi són aquestes comprovacions. El que el mòdul no pot fer és canviar el vostre servidor: unes quantes d'aquestes són opcions que només podeu tocar vosaltres o el vostre proveïdor d'allotjament. Si el vostre no les pot canviar, val la pena saber-ho igualment, perquè mou la pregunta de què esteu fent malament a què permet l'allotjament.

| Què veieu | Què cal mirar |
|---|---|
| No surt ni entra res, i no hi ha cap error enlloc | El worker de cua. Una resposta s'encua, així que sembla enviada a la conversa i no surt mai. Comproveu que el cron executi el planificador del FreeScout cada minut, i quantes files té la taula `jobs` |
| Tot anava bé i de cop res, normalment després de canviar de servidor | L'`APP_KEY` del FreeScout. Les credencials s'hi xifren, o sigui que una clau nova les fa il·legibles. Torneu a introduir el token i el secret a la pàgina del canal |
| Meta no verifica el webhook | La URL ha de ser exactament la que surt a la pàgina del canal, en https amb certificat públic vàlid, i el domini ha de coincidir amb l'`APP_URL` |
| El canal ha emmudit just després d'engegar el registre detallat | El `storage/logs` no és escrivible, normalment després d'executar comandes artisan com a root. Restaureu-ne el propietari. El mòdul ara es nega a engegar el registre en aquest estat en comptes d'aturar el canal |
| El test de connexió dona error 60, o esgota el temps | El CA bundle o un tallafocs de sortida del vostre allotjament, no les credencials |
| El test de connexió o els enviaments fallen amb un error de permisos com `(#10) Viewer cannot access the provided Paid Message Account` o `(#200)` | El System User del token, no les credencials ni el mòdul. Necessita l'App i l'accés al compte de WhatsApp i al compte de missatgeria, assignats un per un a Business Settings (vegeu la nota del token més amunt) |
| Els adjunts grossos no arriben mai i els petits sí | El `memory_limit` del PHP. El mèdia entrant es guarda en memòria i WhatsApp accepta documents de fins a 100 MB. El mòdul ara refusa un fitxer massa gros i conserva el missatge, en comptes de perdre'ls tots dos |

Si voleu que hi mirem, les dues coses útils són el text de qualsevol avís de la pantalla de configuració i les línies de registre del mòdul:

```bash
grep MetaWhatsApp storage/logs/laravel-$(date +%Y-%m-%d).log
```

Traieu-ne els telèfons dels clients i el text dels missatges abans de publicar-les.

## Tests

La suite de tests del mòdul es pot executar amb:

```bash
vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php Modules/MetaWhatsApp/Tests
```

Els tests treballen contra la base de dades de la instal·lació amb rollback per test i no deixen dades persistents.

## Llicència

AGPL-3.0, igual que FreeScout.

## Marques

WhatsApp i Meta són marques de Meta Platforms, Inc. Aquest mòdul és un projecte
independent, no hi està afiliat ni compta amb el seu suport, i fa servir
aquests noms només per dir a quin servei es connecta.

## Credits

L'auricular de la icona del mòdul és de Font Awesome Free 6.7.2, de
Fonticons, Inc., amb llicència [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).
L'hem recolorat de blanc i posat damunt d'un camp blau de FreeScout.
