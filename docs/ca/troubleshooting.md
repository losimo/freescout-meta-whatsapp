# Resolució de problemes del MetaWhatsApp

[Torna al README](../../README.ca.md) · [Configuració](setup.md) · [Ús diari](daily-use.md)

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

**Perquè us arribin per correu els errors de Meta**, aneu a **Configuració » Alertes**, marqueu `metawhatsapp_errors` a la monitorització de registres i trieu cada quant. Aquest registre recull tots els errors que ha d'arreglar un administrador: un enviament refusat o fallit amb un codi que apunta al compte, al número, a una plantilla o a un límit, un error que Meta comunica per al número sense cap missatge associat (el límit de cabal n'és un), una fallada d'un missatge del qual el mòdul no té registre, i un esdeveniment del compte classificat com a error. Cada registre porta el codi i el títol de Meta, el canal i el número de la conversa, i mai un número de telèfon, un identificador de WhatsApp o el text d'un missatge. També avisa quan un webhook de Meta no s'ha pogut processar després de tots els intents, i diu quants missatges fallats, com a mínim, han quedat sense nota. Aquest registre només porta el canal, el recompte i els codis de Meta; el motiu és al registre de l'aplicació. Un error que afecta un sol client, com la finestra de 24 hores tancada, es queda a la nota d'aquella conversa. L'interruptor d'aquest registre és a la pàgina de configuració del mòdul i està activat tret que el desactiveu; si el desactiveu, un error que Meta comunica per al número sense cap missatge es continua veient al panell de salut del canal fins que un enviament passa o arriba un missatge.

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
| El test de connexió o els enviaments fallen amb un error de permisos com `(#10) Viewer cannot access the provided Paid Message Account` o `(#200)` | El System User del token, no les credencials ni el mòdul. Necessita l'App i l'accés al compte de WhatsApp i al compte de missatgeria, assignats un per un a Business Settings (vegeu la [nota del token](setup.md#requisits-previs-a-meta)) |
| Els enviaments fallen amb `133010`, tot i que el test de connexió funciona | El número de telèfon encara no està registrat a la Cloud API. No n'hi ha prou de verificar-lo al WhatsApp Manager: vegeu [Registra el número de telèfon](setup.md#registra-el-numero) |
| Els adjunts grossos no arriben mai i els petits sí | El `memory_limit` del PHP. El mèdia entrant es guarda en memòria i WhatsApp accepta documents de fins a 100 MB. El mòdul ara refusa un fitxer massa gros i conserva el missatge, en comptes de perdre'ls tots dos |

Si voleu que hi mirem, les dues coses útils són el text de qualsevol avís de la pantalla de configuració i les línies de registre del mòdul:

```bash
grep MetaWhatsApp storage/logs/laravel-$(date +%Y-%m-%d).log
```

Traieu-ne els telèfons dels clients i el text dels missatges abans de publicar-les.
