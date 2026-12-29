# El MetaWhatsApp en el dia a dia

[Torna al README](../../README.ca.md) · [Configuració](setup.md) · [Resolució de problemes](troubleshooting.md)

## Funcionament diari

- Els missatges entrants creen una conversa nova o s'afegeixen a la conversa activa del mateix client.
- La identitat del client es resol pel seu telèfon, tal com s'explica més avall.
- Respondre des de FreeScout envia la resposta a WhatsApp **després dels 15 segons** de la finestra de desfer del core.
- Si l'agent desfà la resposta dins d'aquest marge, el missatge no s'envia.
- Les **notes internes no s'envien mai** al client.
- El format del text de WhatsApp (negreta, cursiva, monoespai) es veu com a format i no com a símbols, i una reacció cita el missatge al qual es refereix quan el mòdul el pot trobar.
- Quan el client llegeix una resposta, o escolta una nota de veu, queda marcada com a oberta amb l'indicador del mateix FreeScout.
- Quan un agent respon, l'últim missatge del client es marca com a llegit al WhatsApp.
- Les converses porten l'etiqueta de WhatsApp i el botó de mode xat del mateix FreeScout.
- A les bústies de WhatsApp s'amaguen els camps Cc i Bcc i l'adreça tècnica de la bústia. Les bústies de correu no canvien.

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

La finestra és del client amb el vostre número, i no de cada conversa. Si el client ha escrit al mateix número en una altra conversa durant les últimes 24 hores, en aquesta la finestra també surt oberta. Llavors podeu respondre amb un missatge normal, i una plantilla es refusa. Quan una conversa té missatges de dues persones, la finestra és la de qui ha escrit l'últim, perquè és qui rebrà la resposta.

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

Quan la finestra del client sembla caducada, apareix un banner a la conversa que permet enviar una **plantilla de WhatsApp aprovada prèviament**. L'enviament és sempre **manual**: un agent prem el botó del banner; no hi ha cap reintent automàtic de plantilla.

- Cada compte pot tenir fins a **5** plantilles fixes, o l'agent pot triar qualsevol plantilla que Meta li hagi aprovat i omplir-ne les variables. Si el selector no en pot enviar alguna, surt a la llista amb el motiu.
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

## Limitacions conegudes

Aquestes limitacions són conegudes i acceptades dins l'abast actual de funcionalitats:

- Els tipus de missatge diferents de text, multimèdia (incl. stickers), botó, ubicació, reacció i contactes (p. ex. `order`, respostes de llista `interactive`, o qualsevol cosa que Meta entregui com a `unsupported`) no es poden representar. Des de la v3.0.0 ja no es descarten: el missatge arriba a la conversa com una entrada **Missatge no compatible**, amb el tipus quan Meta l'anomena, i compta per a la finestra de 24 hores com qualsevol altre. Apareix on hi aniria el missatge del client, perquè és això el que és, així que també reobre una conversa tancada i avisa l'agent assignat. El que ha enviat de debò només es veu al WhatsApp. Els avisos *sobre* un missatge (esborrar-lo, editar-lo, fixar-lo) no es mostren ni reobren res. Tampoc no es mostra el missatge `album` buit que Meta envia abans d'unes quantes fotos enviades juntes: les fotos arriben per separat.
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
