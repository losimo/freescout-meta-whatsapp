# Configurar el MetaWhatsApp

[Torna al README](../../README.ca.md) · [Ús diari](daily-use.md) · [Resolució de problemes](troubleshooting.md)

Tot el detall de l'[inici ràpid](../../README.ca.md#inici-ràpid), en l'ordre en què us caldrà.

## Instal·lació

Segueix la [guia oficial d'instal·lació de mòduls personalitzats de FreeScout](https://github.com/freescout-help-desk/freescout/wiki/FreeScout-Modules#3-installing-custom-modules):

1. Descarrega el zip del mòdul des de la [pàgina de Releases](https://github.com/losimo/freescout-meta-whatsapp/releases) (o copia/enllaça el codi font) dins de `Modules/MetaWhatsApp` a la instal·lació de FreeScout.

> **Nota per a les instal·lacions manuals**
>
> Si copieu o enllaceu directament el codi font del mòdul en lloc de fer servir el zip de la pàgina de Releases, executeu `composer dump-autoload` des de l'arrel del FreeScout abans d'activar el mòdul. Cal fer-ho quan la instal·lació fa servir la càrrega automàtica optimitzada o en memòria cau (per exemple, `composer install --optimize-autoloader`). Si no, el FreeScout no troba les classes del mòdul.

2. Ves a **Gestionar → Mòduls** a FreeScout i activa **MetaWhatsApp**. FreeScout executa les migracions del mòdul i neteja la memòria cau automàticament.
3. El mòdul apareixerà a **Gestionar → WhatsApp** per a usuaris administradors.
4. Comproveu que hi arriba de debò: obriu `https://el-vostre-freescout/meta-whatsapp/webhook` al navegador. Hi heu de veure una línia de text pla dient que el MetaWhatsApp està instal·lat i que el punt d'entrada respon. És el mateix URL que després enganxareu a Meta, i contesta sense estar identificat, així que funciona encara que hi hagi algun problema de sessions o de permisos.

> Si al pas 4 us surt una pàgina no trobada, les rutes del mòdul no arriben al FreeScout. Mireu [Resolució de problemes](troubleshooting.md) abans de configurar res a Meta.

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
2. Un **número de telèfon** afegit, verificat i [registrat](#registra-el-numero) al producte WhatsApp.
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

> **Ja feu servir el número a l'aplicació WhatsApp o WhatsApp Business?**
>
> Per utilitzar-lo amb aquest mòdul, primer heu d'eliminar aquell compte a l'aplicació. **Se'n perdrà l'historial de converses**, i el número no funcionarà a l'aplicació WhatsApp Business mentre sigui a la Cloud API. Feu abans una còpia de seguretat de les converses o utilitzeu un altre número. [Meta n'explica els passos](https://developers.facebook.com/documentation/business-messaging/whatsapp/solution-providers/migrate-existing-whatsapp-number-to-a-business-account).

<a id="registra-el-numero"></a>

> **Registra el número de telèfon**
>
> No n'hi ha prou d'afegir el número i verificar-lo al WhatsApp Manager: Meta també vol que estigui registrat a la Cloud API, i [diu](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-phone-numbers/registration) que només es pot fer amb una crida a l'API, no des de les seves pantalles. Sense aquest pas, els enviaments fallen amb `133010`. Si el teu número ja envia per la Cloud API, no cal que ho facis. Si no, executa això un sol cop des d'un terminal, amb el teu Phone Number ID, el teu token d'accés i un PIN de 6 dígits:
>
> ```bash
> curl 'https://graph.facebook.com/v27.0/PHONE_NUMBER_ID/register' \
>   -H 'Content-Type: application/json' \
>   -H 'Authorization: Bearer ACCESS_TOKEN' \
>   -d '{"messaging_product": "whatsapp", "pin": "123456"}'
> ```
>
> Meta està retirant aquest PIN, número a número. Si el WhatsApp Manager ja no mostra la pestanya **Two-step verification** (verificació en dos passos) per al teu, serveixen 6 dígits qualssevol: Meta encara els demana, però [no els té en compte](https://developers.facebook.com/documentation/business-messaging/whatsapp/account-model-evolution/#2fa-pin). Si la pestanya hi és, fes servir el PIN actual o, si la verificació està desactivada, tria 6 dígits propis i desa'ls en un lloc segur, perquè seran el PIN. Meta respon `{"success": true}`, i permet 10 intents per número cada 72 hores.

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
4. A **Webhook fields**, activa com a mínim el camp **messages**. Per al registre d'esdeveniments del compte, activa-hi també `message_template_status_update`, `template_category_update`, `account_update`, `account_alerts`, `phone_number_quality_update` i `account_review_update`; què reporta cadascun és a la [matriu de capacitats](../capability-matrix.md).

> **Requisit important**
>
> La URL del webhook ha de ser pública, accessible per HTTPS i amb certificat vàlid. Meta no accepta certificats autosignats.

Quan la configuració és correcta, un missatge enviat al número de WhatsApp crearà una conversa a la bústia associada.

**No us doneu d'alta encara a la Marketing Messages API.** El mòdul encara no hi envia:

- el mòdul envia totes les plantilles per `/messages`, i per ara l'alta no hi aporta res;
- després de l'alta, Meta comparteix per defecte l'activitat dels missatges (estat d'entrega, llegit, clicat) ([Onboarding](https://developers.facebook.com/documentation/business-messaging/whatsapp/marketing-messages/onboarding)); es pot desactivar a la configuració del compte de WhatsApp Business;
- si el compte ja hi està donat d'alta, deixeu `disable_marketing_messages_on_cloud_api` desactivat: quan està activat, `/messages` refusa les plantilles de màrqueting amb l'error 131063, i totes les plantilles de màrqueting que s'enviessin des del FreeScout fallarien ([Send marketing messages](https://developers.facebook.com/documentation/business-messaging/whatsapp/marketing-messages/send-marketing-messages)).

Aquesta nota desapareixerà amb la versió que enviï per la Marketing Messages API.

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

## Compatibilitat amb FreeScout

| Versió del mòdul | FreeScout que espera |
|---|---|
| 1.10.0 i posteriors | 1.8.234 o superior |
| fins a la 1.9.1 | qualsevol 1.8.x |

Provat fins al FreeScout 1.8.256.

Des de la 1.10.0 el mòdul fa servir l'API d'estats de conversa que FreeScout va afegir a la 1.8.234, perquè un estat aportat per un altre mòdul s'entengui en comptes de quedar classificat com a desconegut. En versions anteriors torna al comportament de sempre, que allà és exactament el correcte, perquè un nucli sense aquella API tampoc pot tenir estats personalitzats. No es trenca res, i la pantalla de configuració del canal us diu què ha trobat.

Anar per sobre de la 1.8.234 val la pena pel seu compte: les 1.8.235, 1.8.236 i 1.8.237 tanquen problemes de seguretat del propi FreeScout. La 1.8.234 mateixa és també quan el sanititzador d'HTML del propi FreeScout va començar a admetre el tag `<code>`; en qualsevol versió anterior, el format monospace que aquest mòdul renderitza per al text entrant de WhatsApp (vegeu [Abast de funcionalitats](../../README.ca.md#funcions)) l'esborra el core en silenci, no el mòdul.

**Abans d'actualitzar el FreeScout per sobre de la 1.8.253, actualitzeu aquest mòdul.** El FreeScout 1.8.254 treu la columna `customers.channel_id`, que les versions del mòdul fins a la 3.2.0 encara llegeixen: en aquell core la pantalla del dret de supressió falla i cada fusió de clients registra un error que no és cert. Aquesta versió mesura la base de dades en lloc de fiar-se del número de versió, perquè l'actualitzador del FreeScout substitueix els fitxers abans de fer córrer les migracions, i funciona a banda i banda. La mateixa versió eixampla els identificadors de WhatsApp a 191 caràcters, i el mòdul fa servir aquesta amplada tan bon punt la columna la té.
