# Configurar MetaWhatsApp

[Volver al README](../../README.es.md) · [Uso diario](daily-use.md) · [Resolución de problemas](troubleshooting.md)

Todo el detalle del [inicio rápido](../../README.es.md#inicio-rápido), en el orden en que lo necesitaréis.

## Instalación

Sigue la [guía oficial de instalación de módulos personalizados de FreeScout](https://github.com/freescout-help-desk/freescout/wiki/FreeScout-Modules#3-installing-custom-modules):

1. Descarga el zip del módulo desde la [página de Releases](https://github.com/losimo/freescout-meta-whatsapp/releases) (o copia/enlaza el código fuente) dentro de `Modules/MetaWhatsApp` en la instalación de FreeScout.

> **Nota para las instalaciones manuales**
>
> Si copiáis o enlazáis directamente el código fuente del módulo en lugar de usar el zip de la página de Releases, ejecutad `composer dump-autoload` desde la raíz de FreeScout antes de activar el módulo. Hay que hacerlo cuando la instalación usa la carga automática optimizada o en caché (por ejemplo, `composer install --optimize-autoloader`). Si no, FreeScout no encuentra las clases del módulo.

2. Ve a **Gestionar → Módulos** en FreeScout y activa **MetaWhatsApp**. FreeScout ejecuta las migraciones del módulo y limpia la caché automáticamente.
3. El módulo aparecerá en **Gestionar → WhatsApp** para usuarios administradores.
4. Comprobad que llega de verdad: abrid `https://vuestro-freescout/meta-whatsapp/webhook` en el navegador. Tenéis que ver una línea de texto plano diciendo que MetaWhatsApp está instalado y que el punto de entrada responde. Es la misma URL que después pegaréis en Meta, y contesta sin estar identificado, así que funciona aunque haya algún problema de sesiones o de permisos.

> Si en el paso 4 os sale una página no encontrada, las rutas del módulo no llegan a FreeScout. Mirad [Resolución de problemas](troubleshooting.md) antes de configurar nada en Meta.

Si prefieres la línea de comandos (por ejemplo, en un servidor sin acceso a la interfaz del gestor de módulos), los pasos equivalentes son:

```bash
php artisan module:enable MetaWhatsApp
php artisan module:migrate MetaWhatsApp
php artisan freescout:clear-cache
```

El módulo crea tres tablas propias:

- `meta_whatsapp_accounts`
- `meta_whatsapp_messages`
- `meta_whatsapp_account_events`

No hace ningún `ALTER` sobre tablas del core de FreeScout.

## Requisitos previos en Meta

Antes de configurar el canal en FreeScout, prepara un entorno mínimo en [Meta for Developers](https://developers.facebook.com):

1. Una **App** de tipo Business con el producto **WhatsApp** añadido.
2. Un **número de teléfono** añadido, verificado y [registrado](#registra-el-numero) en el producto WhatsApp.
3. Los datos siguientes:

| Valor | Dónde encontrarlo |
|---|---|
| **Phone Number ID** | App Dashboard → WhatsApp → API Setup |
| **WABA ID** | App Dashboard → WhatsApp → API Setup |
| **Access Token** | Ver la nota sobre el token permanente |
| **App Secret** | App Dashboard → App Settings → Basic |
| **App ID** (opcional) | La misma pantalla, justo al lado del App Secret. Con él el módulo os puede decir cuándo caduca el token de acceso |

> **Importante sobre el token**
>
> El token que muestra la pantalla de **API Setup** es temporal y suele caducar en 24 horas. Para un entorno real, genera un **token permanente de System User** desde Meta Business Manager, con los permisos:
>
> - `whatsapp_business_messaging`
> - `whatsapp_business_management`
>
> El System User necesita la App y **las dos** cuentas: la **WhatsApp account** (el número) y la **cuenta de mensajes** (facturación y plantillas). Un System User de tipo Admin ya las tiene por defecto. Uno de tipo Employee, no: en Business Settings → System users → **Assign assets**, asígnale la App y el acceso a cada una de las dos cuentas, una por una, porque asignar una no asigna la otra. Sin las dos, Meta rechaza las llamadas con un error de permisos como `(#10)` o `(#200)`.

> **¿Ya usáis el número en la aplicación WhatsApp o WhatsApp Business?**
>
> Para usarlo con este módulo, primero tenéis que eliminar esa cuenta en la aplicación. **Se perderá su historial de conversaciones**, y el número no funcionará en la aplicación WhatsApp Business mientras esté en la Cloud API. Haced antes una copia de seguridad de las conversaciones o usad otro número. [Meta explica los pasos](https://developers.facebook.com/documentation/business-messaging/whatsapp/solution-providers/migrate-existing-whatsapp-number-to-a-business-account).

<a id="registra-el-numero"></a>

> **Registra el número de teléfono**
>
> No basta con añadir el número y verificarlo en WhatsApp Manager: Meta también quiere que esté registrado en la Cloud API, y [dice](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-phone-numbers/registration) que solo se puede hacer con una llamada a la API, no desde sus pantallas. Sin este paso, los envíos fallan con `133010`. Si tu número ya envía por la Cloud API, no hace falta que lo hagas. Si no, ejecuta esto una sola vez desde un terminal, con tu Phone Number ID, tu token de acceso y un PIN de 6 dígitos:
>
> ```bash
> curl 'https://graph.facebook.com/v27.0/PHONE_NUMBER_ID/register' \
>   -H 'Content-Type: application/json' \
>   -H 'Authorization: Bearer ACCESS_TOKEN' \
>   -d '{"messaging_product": "whatsapp", "pin": "123456"}'
> ```
>
> Meta está retirando este PIN, número a número. Si WhatsApp Manager ya no muestra la pestaña **Two-step verification** (verificación en dos pasos) para el tuyo, sirven 6 dígitos cualesquiera: Meta todavía los pide, pero [no los tiene en cuenta](https://developers.facebook.com/documentation/business-messaging/whatsapp/account-model-evolution/#2fa-pin). Si la pestaña está ahí, usa el PIN actual o, si la verificación está desactivada, elige 6 dígitos propios y guárdalos en un lugar seguro, porque serán el PIN. Meta responde `{"success": true}`, y permite 10 intentos por número cada 72 horas.

> **Mantén todos tus números de WhatsApp en el mismo portfolio de negocio**
>
> El módulo admite números de un solo portfolio de negocio de Meta. Un identificador de usuario con ámbito de negocio (BSUID) pertenece a un portfolio: una misma persona recibe el mismo identificador desde todos los números de tu portfolio, sea cual sea el WABA de cada número, y un identificador distinto en otro portfolio. Con los números repartidos entre portfolios, el módulo no puede reconocer a esa persona como un único cliente, y los mensajes enviados a un BSUID desde un número de otro portfolio fallan. Los BSUID padre, que Meta ofrece para compartir un identificador entre portfolios, no están admitidos. Consulta la [nota de Meta sobre los BSUID](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-scoped-user-ids/#business-scoped-user-id).

## Configuración del canal

### En FreeScout

Desde **Gestionar → WhatsApp → Añadir cuenta**:

1. Introduce el **nombre del canal**.
2. Introduce el **número de teléfono** en formato E.164 (`+34...`).
3. Rellena **Phone Number ID**, **ID de la cuenta de mensajes**, **Access Token** y **App Secret**.

> **Sobre el nombre.** Meta está dividiendo la cuenta de WhatsApp Business en una **WhatsApp account**, que contiene un número de teléfono, y una **cuenta de mensajes**, que contiene las plantillas, la facturación y las suscripciones de webhook. Tu WABA ID de siempre continúa como identificador de la cuenta de mensajes: el valor no cambia, y tampoco cambia nada de lo que el módulo hace con él. Las pantallas de Meta siguen diciendo WABA ID, así que es el nombre que se usa más abajo cuando te indica dónde mirar.
4. Copia el **token de verificación** generado automáticamente.
5. Copia la **URL del webhook** mostrada por el módulo (siempre tiene la forma `https://tu-dominio/meta-whatsapp/webhook`, compartida por todas las cuentas).
6. Elige si quieres:
   - crear un buzón nuevo (recomendado), o
   - asociar uno existente compatible (sin servidores de correo configurados y no vinculado a otra cuenta de WhatsApp; el desplegable solo muestra los válidos).
7. Guarda la cuenta.

### Quitar un canal

Desde **Gestionar → WhatsApp**, eliminar un canal también lo quita del lado de Meta: el módulo pide a Meta que cancele la suscripción del webhook de ese número, y los eventos dejan de llegar. Si Meta lo rechaza, por ejemplo porque el token ha caducado, el canal se elimina igualmente y el módulo te avisa de que quites la suscripción a mano en el App Dashboard.

Dos cosas se van con el canal, y las dos a propósito:

- **Los registros de mensajes del módulo de ese canal.** Contienen el teléfono del contacto y los identificadores de mensaje de Meta, y una vez el canal no está no se puede llegar a ellos desde ninguna pantalla, así que se eliminan en lugar de quedarse. Las conversaciones se quedan en FreeScout, intactas.
- **Todo lo que el módulo añade al buzón.** El buzón vuelve a ser un buzón normal: vuelven los campos Cc y Bcc, bajo el nombre aparece la dirección técnica en lugar del teléfono, vuelve el botón de conversación nueva, y desaparecen la cuenta atrás de la ventana y el botón de plantillas. No hay nada roto; simplemente ya no es un buzón de WhatsApp.

Eliminar el **buzón** entero, desde la configuración de buzones de FreeScout, elimina el canal con él. Una respuesta que ya estuviera en la cola cuando ocurre cualquiera de las dos cosas no se envía, y el agente recibe una nota en la conversación diciéndolo.

### En Meta

Desde **App Dashboard → WhatsApp → Configuration → Webhook**:

1. En **Callback URL**, pega la URL del webhook del módulo.
2. En **Verify Token**, pega el token de verificación generado en FreeScout.
3. Pulsa **Verify and save**.
4. En **Webhook fields**, activa como mínimo el campo **messages**. Para el registro de eventos de la cuenta, activa ahí también `message_template_status_update`, `template_category_update`, `account_update`, `account_alerts`, `phone_number_quality_update` y `account_review_update`; qué reporta cada uno está en la [matriz de capacidades](../capability-matrix.md).

> **Requisito importante**
>
> La URL del webhook debe ser pública, accesible por HTTPS y con certificado válido. Meta no acepta certificados autofirmados.

Cuando la configuración es correcta, un mensaje enviado al número de WhatsApp creará una conversación en el buzón asociado.

**No os deis de alta todavía en la Marketing Messages API.** El módulo aún no envía por ella:

- el módulo envía todas las plantillas por `/messages`, así que por ahora el alta no aporta nada;
- después del alta, Meta comparte por defecto la actividad de los mensajes (estado de entrega, leído, clicado) ([Onboarding](https://developers.facebook.com/documentation/business-messaging/whatsapp/marketing-messages/onboarding)); se puede desactivar en la configuración de la cuenta de WhatsApp Business;
- si la cuenta ya está dada de alta, dejad `disable_marketing_messages_on_cloud_api` desactivado: cuando está activado, `/messages` rechaza las plantillas de marketing con el error 131063, y todas las plantillas de marketing que se enviaran desde FreeScout fallarían ([Send marketing messages](https://developers.facebook.com/documentation/business-messaging/whatsapp/marketing-messages/send-marketing-messages)).

Esta nota desaparecerá con la versión que envíe por la Marketing Messages API.

## Checklist para pasar a cuenta real

Antes de pasar de pruebas a producción:

1. ☐ Comprueba que la instalación es accesible públicamente por HTTPS.
2. ☐ Usa un certificado válido.
3. ☐ Genera un **token permanente de System User**, con la App, la WhatsApp account y la cuenta de mensajes asignadas a ese System User.
4. ☐ Elimina cuentas y conversaciones de prueba si ya no las necesitas.
5. ☐ Crea la cuenta real en el módulo con las credenciales definitivas.
6. ☐ Configura el webhook real en Meta con la URL y el verify token correctos.
7. ☐ Verifica que la suscripción al campo `messages` está activa.
8. ☐ Envía un mensaje real al número y comprueba que entra en FreeScout.
9. ☐ Responde desde FreeScout dentro de la ventana de 24 horas y comprueba que llega al móvil.
10. ☐ Verifica que el worker de colas funciona de manera continua.
11. ☐ Revisa los logs después de las primeras pruebas reales.

## Compatibilidad con FreeScout

| Versión del módulo | FreeScout que espera |
|---|---|
| 1.10.0 y posteriores | 1.8.234 o superior |
| hasta la 1.9.1 | cualquier 1.8.x |

Probado hasta FreeScout 1.8.256.

Desde la 1.10.0 el módulo usa la API de estados de conversación que FreeScout añadió en la 1.8.234, para que un estado aportado por otro módulo se entienda en lugar de quedar clasificado como desconocido. En versiones anteriores vuelve al comportamiento de siempre, que allí es exactamente el correcto, porque un núcleo sin esa API tampoco puede tener estados personalizados. No se rompe nada, y la pantalla de configuración del canal os dice qué ha encontrado.

Ir por encima de la 1.8.234 vale la pena por su cuenta: las 1.8.235, 1.8.236 y 1.8.237 cierran problemas de seguridad del propio FreeScout. La propia 1.8.234 es también cuando el sanitizador de HTML de FreeScout empezó a admitir la etiqueta `<code>`; en cualquier versión anterior, el formato monoespaciado que este módulo renderiza para el texto entrante de WhatsApp (ver [Alcance de funcionalidades](../../README.es.md#funciones)) lo borra el core en silencio, no el módulo.

**Antes de actualizar FreeScout por encima de la 1.8.253, actualizad este módulo.** FreeScout 1.8.254 quita la columna `customers.channel_id`, que las versiones del módulo hasta la 3.2.0 todavía leen: en ese core la pantalla del derecho de supresión falla y cada fusión de clientes registra un error que no es cierto. Esta versión mide la base de datos en lugar de fiarse del número de versión, porque el actualizador de FreeScout sustituye los archivos antes de ejecutar las migraciones, y funciona a ambos lados. La misma versión ensancha los identificadores de WhatsApp a 191 caracteres, y el módulo usa esa anchura en cuanto la columna la tiene.
