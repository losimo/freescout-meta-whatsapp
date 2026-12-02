# MetaWhatsApp — WhatsApp Business para FreeScout vía Meta Cloud API

[![Última versión](https://img.shields.io/github/v/release/losimo/freescout-meta-whatsapp)](https://github.com/losimo/freescout-meta-whatsapp/releases/latest) [![Licencia](https://img.shields.io/github/license/losimo/freescout-meta-whatsapp)](LICENSE) [![Versión de FreeScout](https://img.shields.io/badge/FreeScout-1.8.234%2B-0078D7)](#compatibilidad-con-freescout) [![Versión de PHP](https://img.shields.io/badge/PHP-7.1%2B-777BB4)](#compatibilidad-con-freescout)

[Català](README.ca.md) · [English](README.md) · [Castellano](README.es.md) · [Nederlands](README.nl.md)

> [!NOTE]
> **Comprobad que vuestra cuenta de WhatsApp Business tenga un método de pago dado de alta.** Fuentes del sector afirman que las cuentas que no lo tengan dejan de tener sus mensajes de servicio entregados, en lugar de recibir la factura después. No aparece en ninguna página de Meta, este módulo no lo puede comprobar por vosotros, y el fallo es silencioso: los clientes siguen escribiendo y las respuestas dejan de llegar. Ver [Qué cobra Meta](#qué-cobra-meta).

<!-- Revisar cuando Meta publique la franquicia, o deje de contradecirse entre
     la página de tarifas y el changelog. En noviembre de 2026 el changelog
     sigue diciendo que las conversaciones de servicio son gratis desde
     noviembre de 2024. -->

Módulo para FreeScout que integra **WhatsApp Business directamente con la Meta Cloud API**, sin intermediarios de pago como 1msg.io o Twilio. Los mensajes van de Meta a tu instalación de FreeScout, con control completo de credenciales, datos y flujo operativo.

El proyecto es público y lleva en uso real de producción desde la v1.0, iterando a partir de incidencias reportadas por usuarios en lugar de un roadmap fijado: plantillas, multimedia, stickers, contactos, mensajes de ubicación y reacción, monitorización del estado de conexión y reactivación guiada de cuentas se han añadido en respuesta al uso real del día a día, no planificados de antemano. Es estable, pero sigue evolucionando activamente — ver [Limitaciones conocidas](#limitaciones-conocidas) más abajo para los huecos detectados así que aún no están resueltos.

## Características principales

- **Channel-first**: configuras un canal de WhatsApp, no un buzón de correo.
- **Zero-core**: no modifica ningún fichero del core de FreeScout.
- **Fail-closed**: el webhook rechaza cualquier petición sin firma HMAC válida.
- **Integración directa con Meta**: sin pasarelas de terceros.
- **Interfaz limpia de correo**: en las vistas del canal, el módulo oculta los artefactos de email del core (toggle Cc/Bcc, dirección técnica interna) sin afectar a los buzones de correo normales.
- **Compatible con FreeScout 1.8.x**, que corre sobre Laravel 5.5 y PHP 7.1 o superior.

## Inicio rápido

Cinco pasos desde una instalación de FreeScout nueva hasta tener un canal de WhatsApp funcionando. Cada paso enlaza con el detalle completo más abajo — es el camino más corto, no un sustituto.

1. **Instala el módulo.** Activa **MetaWhatsApp** desde Manage → Modules (o los tres comandos `artisan` si trabajas desde la línea de comandos). Ver [Instalación](#instalación).
2. **Prepara Meta.** Necesitas una App de tipo Business con el producto WhatsApp añadido, un número de teléfono registrado, y cuatro valores del App Dashboard: **Phone Number ID**, **ID de la cuenta de mensajes** (el campo que Meta sigue llamando **WABA ID**), **Access Token**, **App Secret**. Ver [Requisitos previos en Meta](#requisitos-previos-en-meta) — en particular, genera un token permanente en lugar del de 24 horas que Meta muestra por defecto.
3. **Añade el canal en FreeScout.** Manage → WhatsApp → Add account, pega los cuatro valores, guarda. Ver [Configuración del canal → En FreeScout](#en-freescout).
4. **Apunta Meta hacia el webhook.** Pega la URL del webhook y el verify token que la página de la cuenta te acaba de dar en la pantalla de configuración de Webhook de Meta, y activa el campo `messages`. Si además quieres que se llene el panel de eventos de la cuenta, activa ahí también `message_template_status_update`, `template_category_update`, `account_update`, `account_alerts`, `phone_number_quality_update` y `account_review_update`: sin ellos Meta no envía nada y ese panel se queda vacío por mucho que lo activéis en FreeScout. Ver [Configuración del canal → En Meta](#en-meta).
5. **Envía un mensaje real** al número y confirma que crea una conversación en FreeScout, luego responde desde FreeScout y confirma que llega al teléfono.

Si el paso 5 no funciona, empieza por [Resolución de problemas](#resolución-de-problemas) y [Cuando no es cosa del módulo](#cuando-no-es-cosa-del-módulo) antes de asumir que el problema es del módulo — un worker de colas detenido, una URL de webhook que no coincide del todo, o un problema de certificado explican la mayoría de incidencias del primer día.

## Capturas de pantalla

<table>
<tr>
<td width="50%" valign="top"><a href="docs/es/accounts-list.png"><img src="docs/es/accounts-list.png" alt="Listado de cuentas de WhatsApp"></a><br><sub>Listado de canales de WhatsApp configurados</sub></td>
<td width="50%" valign="top"><a href="docs/es/add-channel.png"><img src="docs/es/add-channel.png" alt="Formulario de alta del canal"></a><br><sub>Alta de un canal nuevo (formulario channel-first)</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/es/conversation-view.png"><img src="docs/es/conversation-view.png" alt="Vista de una conversación de WhatsApp"></a><br><sub>Una conversación de WhatsApp tal como la ve un agente, con el distintivo de canal que pinta el propio FreeScout</sub></td>
<td width="50%" valign="top"><a href="docs/es/account-health.png"><img src="docs/es/account-health.png" alt="Panel de salud de la cuenta"></a><br><sub>Salud de la cuenta, con los botones de prueba de conexión y suscripción del webhook, y el último error que Meta ha comunicado para el propio número</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/es/detailed-log.png"><img src="docs/es/detailed-log.png" alt="Panel del registro detallado"></a><br><sub>Ajustes del módulo: el registro detallado que se enciende durante una ventana y se conserva unos días, si se registran los errores que tiene que arreglar un administrador, si los registros de auditoría guardan los identificadores de los clientes, y de quién vienen las notas automáticas</sub></td>
<td width="50%" valign="top"><a href="docs/es/expired-window-banner.png"><img src="docs/es/expired-window-banner.png" alt="Aviso de ventana caducada"></a><br><sub>Aviso en la conversación cuando la ventana de 24 horas del cliente parece caducada</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/es/erasure-screen.png"><img src="docs/es/erasure-screen.png" alt="Pantalla de derecho de supresión"></a><br><sub>Atendiendo una solicitud de derecho de supresión: lo que el módulo guarda de una persona, antes de decidir eliminarlo</sub></td>
<td width="50%" valign="top"><a href="docs/es/template-picker.png"><img src="docs/es/template-picker.png" alt="Selector de plantillas"></a><br><sub>El selector de plantillas: cada campo con el nombre que le da Meta y su ejemplo como pista, y una plantilla que todavía no puede enviar, con el motivo</sub></td>
</tr>
</table>

## Alcance de funcionalidades

Actualmente cubre:

- Mensajes de **texto plano** entrantes y salientes.
- Uno o más números de WhatsApp, cada uno como cuenta independiente del módulo.
- Creación automática de conversaciones en FreeScout a partir de mensajes entrantes.
- Respuesta desde FreeScout hacia WhatsApp respetando la ventana de deshacer del core.
- Actualización best-effort de los estados `delivered` y `read` en la base de datos del módulo; desde la v1.2.0, un `read` de Meta también marca el thread outbound como abierto, con el indicador nativo "abierto" de FreeScout. Desde la v2.1.0, un estado `played` (una nota de voz que el cliente ha escuchado) recibe el mismo tratamiento.
- Desde la v1.3.0, recuperación manual de una ventana caducada con una plantilla HSM preaprobada — ver [Recuperación de ventana caducada](#recuperación-de-ventana-caducada-v130) más abajo.
- Desde la v1.4.0, mensajes multimedia (imagen, vídeo, audio, documento): descarga y adjunción entrante, previsualización en miniatura de imágenes, envío saliente limitado a la ventana abierta de 24h — ver [Soporte multimedia](#soporte-multimedia-v140) más abajo.
- Desde la v1.5.0, mensajes entrantes de ubicación y reacción (incluyendo contexto del mensaje citado), y un panel de estado de conexión por cuenta (último inbound/outbound, último error, botón "Test connection").
- Desde la v1.5.1, los IDs de canal oficiales de Meta (`103`/`104`).
- Desde la v1.6.0: hasta 5 plantillas de recuperación configuradas estáticamente por cuenta (además del flujo de una sola plantilla de la v1.3.0), o cualquier plantilla aprobada por Meta obtenida en vivo mediante un selector dinámico; stickers y tarjetas de contacto entrantes; visibilidad de fallos de entrega asíncronos (se añade una nota si Meta informa de que un mensaje ha fallado tras haber sido aceptado inicialmente); registro automático del webhook desde el formulario de la cuenta (sin paso manual en Meta Business Manager).
- Desde la v1.6.1, reactivación guiada de una cuenta inactiva directamente desde "Test connection", con trazabilidad (quién/cuándo) en el panel de estado.
- Desde la v1.7.0: el formato de texto entrante de WhatsApp se renderiza en lugar de mostrarse literal; las conversaciones llevan el canal informado, de modo que aparecen la etiqueta de WhatsApp y el botón de Chat Mode propios de FreeScout; el último mensaje del cliente se marca como leído cuando un agente responde; y un fallo de entrega reabre la conversación citando un extracto del mensaje que no ha llegado.
- Una pantalla de administrador para atender una solicitud de derecho de supresión: buscar lo que el módulo guarda de una persona por el número de teléfono o por el ID de WhatsApp, eliminarlo, y llevarse un comprobante de un solo uso que también indica qué queda fuera del alcance del módulo.

Queda fuera de alcance:

- Transformación o redimensionado de imagen/vídeo, vistas de galería o carrusel.
- Un adaptador de almacenamiento en la nube (S3, etc.) para multimedia — los adjuntos usan el almacenamiento local ya existente de FreeScout.
- Indicadores visuales de `delivered/read` en la conversación (el `read` solo abre el thread — ver arriba).
- Chatbots, automatizaciones avanzadas o integraciones multicanal compartidas.
- Vincular un número por el protocolo no oficial de dispositivo acompañante de WhatsApp Web, como hacen algunos clientes de escritorio. No necesita aprobación de la Cloud API, que es justo lo que lo hace tentador, y queda fuera de alcance a propósito: el protocolo está hecho por ingeniería inversa, Meta puede romperlo cuando quiera, y usarlo puede acabar con el número suspendido. En una cuenta personal esa es la apuesta de quien la asume. En la línea de atención de una empresa, una suspensión detiene todas las conversaciones a la vez, así que el módulo no va a correr ese riesgo en su nombre.

## Novedades en la v3.4.0

- **Las plantillas con variables con nombre ahora funcionan desde el selector** (#83). Una plantilla escrita como `Hola, {{nombre}}` no mostraba ningún campo y salía sin el valor. Ahora cada campo lleva el mismo nombre que le da Meta.
- **El selector lee todas las plantillas aprobadas** (#84). Solo leía las 100 primeras entradas, y cada idioma cuenta como una, así que en una cuenta con muchas plantillas había algunas que no salían nunca, y nada lo decía. Ahora las lee página a página, hasta 1.000 entradas o 15 segundos, y avisa cuando la lista puede estar incompleta. Una lista leída se guarda dos minutos; **Actualizar la lista** vuelve a preguntar a Meta.
- **Las variables de la cabecera y de los botones tienen campo propio** (#85): una variable de texto en la cabecera y la variable del final de un botón de URL. El ejemplo de Meta para cada campo sale en gris como pista y no se envía nunca: todos los valores los escribe el agente.
- **Lo que el selector todavía no puede enviar, lo dice** (#85). Una plantilla con una imagen, un vídeo, un documento o una ubicación en la cabecera, una variable con nombre en la cabecera, un botón que el selector no puede rellenar, o variables que no puede leer con seguridad, sale en la lista con una línea que dice por qué, y sin botón de enviar.
- **El servidor solo envía lo que la plantilla tiene.** El formulario del selector lleva una descripción firmada de cada plantilla, así que un valor para un campo que la plantilla no tiene se rechaza, y antes de poner nada en la cola se comprueban la longitud y los caracteres de cada valor.
- **Los envíos de plantillas se esperan entre agentes** (#86). Cuando un agente envía una plantilla, los demás la ven aparecer en la conversación sin recargar la página, y sus botones de enviar esperan, diciendo quién la envió y cuándo, hasta que Meta la ha aceptado y ha pasado un minuto. Si Meta la rechaza, pueden volver a enviar enseguida. El botón de enviar también vuelve a desactivarse al primer clic: la política de seguridad de FreeScout bloqueaba el código que lo hacía.
- **Una plantilla rechazada desde el banner ahora dice por qué** en la página de la conversación. Antes la página se recargaba y no pasaba nada.
- **Un canal con unas credenciales que no se pueden leer se explica en todas partes** (#87): el selector, **Probar conexión**, **Suscribir webhook**, guardar el canal y las dos maneras de enviar una plantilla dicen qué hacer en lugar de una página de error, y una respuesta que ya estaba en la cola falla enseguida con una nota que dice que un administrador tiene que volver a introducir el token y el secreto.
- **El secreto de la app ya no viaja en una URL** (#88). La comprobación del token lo envía en una cabecera, como ya hacían todas las demás peticiones.

Cuatro cosas que quizá notaréis. Una página del selector abierta antes de actualizar no puede enviar: volved a abrirla. Ahora se quitan los espacios del principio y del final de los valores, y se rechaza un valor vacío, un salto de línea o más de cuatro espacios seguidos; el valor de un botón de URL se mide una vez codificado, así que los acentos y los emojis cuentan más. Una plantilla que Meta todavía no ha contestado bloquea otra hasta diez minutos, y una que ha esperado casi todo ese tiempo en una cola parada no se envía: el agente recibe una nota para que lo compruebe y la vuelva a enviar. Y si Meta tarda más de 15 segundos en contestar la primera página de plantillas, el selector muestra un error en lugar de esperar.

No hace falta configurar nada, y el FreeScout mínimo sigue siendo la 1.8.234. Probado con FreeScout 1.8.252, 1.8.253 y `master`.

## Novedades en la v3.3.1

- **Una conversación que una respuesta fallida vuelve a abrir ahora cuenta en el lateral** (#80). Volvía a Activas, pero los contadores de las carpetas se quedaban como estaban hasta que otra cosa del buzón los volvía a contar. Lo encontró [@MarkoD](https://github.com/MarkoD).
- **El estado de entrega del panel de salud sale en vuestro idioma** para enviado, entregado, leído y fallido, y no solo para *aún sin confirmar* (#77).
- **Tres textos corregidos** (#60, #81). Desactivar «Guarda los identificadores de los clientes en los registros de auditoría» conserva los identificadores ya escritos hasta que se vacía el registro, y FreeScout vacía ese registro entero, nunca una fila sola. Cualquier usuario que pueda ver un cliente puede editar su lista de teléfonos, no solo un administrador. Y los campos del webhook se activan en el panel de la app de Meta: suscribirse no activa ninguno.
- Toda la interfaz en castellano trata ahora al lector de vosotros, como este README.

No hace falta configurar nada, y el FreeScout mínimo sigue siendo la 1.8.234. Probado con FreeScout 1.8.252, 1.8.253 y `master`.

## Novedades en la v3.3.0

- **Actualizad este módulo antes de actualizar FreeScout más allá de la 1.8.253** (#78). La próxima versión de FreeScout quita una columna que la 3.2.0 todavía lee: con ese núcleo la pantalla del derecho de supresión no puede responder ninguna solicitud, y cada fusión de clientes registra un fallo que no ha ocurrido. Esta versión pregunta a la base de datos si la columna existe en lugar de fiarse del número de versión, y se ha probado con el `master` de FreeScout y también con la 1.8.253 y la 1.8.252. Lo encontró [@MarkoD](https://github.com/MarkoD) el mismo día que el cambio llegó al núcleo.
- **Una respuesta que Meta ha aceptado no se envía nunca dos veces** (#74, #77). El registro de un envío ahora se escribe antes de que salga la petición, así que un fallo después de la respuesta de Meta ya no hace que el worker vuelva a enviar el mensaje. Cuando la petición ha salido y no ha vuelto ninguna respuesta clara, el módulo no adivina: el agente recibe una nota para que lo compruebe con el cliente, y el panel de salud del canal dice *aún sin confirmar*. Un cambio que quizá notaréis: una sobrecarga breve de Meta que antes se resolvía sola reintentando ahora pide a un agente que lo compruebe, que es el precio de no enviar nunca el mismo mensaje dos veces. Diseñado por [@MarkoD](https://github.com/MarkoD).
- **La nota del agente para un error de Meta ahora dice qué hacer** (#67). Lleva el código de Meta, su título y su explicación, y termina con una de estas: enviad una plantilla, volved a enviarlo más tarde, revisad el archivo, no hace falta hacer nada, o esperad a un administrador. Antes decía que se leyera el registro del servidor, algo que un agente normalmente no puede hacer.
- **Un registro nuevo para los administradores, `metawhatsapp_errors`**, que podéis marcar en **Configuración » Alertas** para recibirlo por correo. Van ahí los errores que apuntan a la cuenta, al número, a una plantilla o a un límite; los fallos de mensajes de los que el módulo no tiene registro (#65); las restricciones y los bloqueos de la cuenta; un mensaje perdido porque este FreeScout no puede guardar el identificador de WhatsApp de quien lo envía (#75); y una entrega firmada con un secreto que no tiene ningún canal, que es como se manifiesta un secreto de la app que ha cambiado (#58). Cada registro lleva el código y el título de Meta y nada que identifique a un cliente. Tiene su propio interruptor en la página de configuración del módulo, activado por defecto.
- **Un error que Meta reporta del propio número**, como el `130429`, el límite de velocidad, se descartaba sin ninguna línea en el registro (#62). Ahora se registra, y el panel de salud del canal lo muestra como *Último error del número* hasta que un envío pasa o llega un mensaje.
- **Cambiar el cliente ahora se lleva el número de WhatsApp** (#76). Cuando un agente pasa una conversación de WhatsApp a otro cliente, el número que ha escrito y su identificador de WhatsApp pasan al cliente que el agente ha elegido, la lista de teléfonos de ese cliente añade el número si no estaba, y una nota lo dice. El siguiente mensaje de ese número llega al cliente elegido, y volver atrás lo vuelve a mover. El cliente anterior conserva su lista de teléfonos y sus otras conversaciones; esa parte queda abierta en la #76.
- **Las peticiones a Meta pasan por el proxy y los tiempos de espera de FreeScout** (#72). Detrás de `APP_PROXY` antes no se enviaba nada. La comprobación de certificados sigue activa, así que detrás de un proxy que inspecciona TLS hay que añadir su certificado al almacén de confianza del servidor.
- **El registro de FreeScout ya no lleva el identificador de mensaje de Meta** (#71), que contiene el número de teléfono del cliente. En su lugar va una huella, y el README explica cómo pasar de ella a la conversación. Lo que envía Meta se escribe solo en el registro detallado que activéis.
- **Una cuenta de WhatsApp compartida con una segunda app** ya no ve rechazados los eventos de la cuenta (#58), y **los módulos que ajustan las conversaciones con los filtros de FreeScout** ahora llegan también a las conversaciones de WhatsApp (#56).
- Correcciones menores: la vista previa de imágenes sale solo bajo los archivos de WhatsApp (#50), cada página pregunta el canal a la base de datos una sola vez (#54), los eventos de caudal que Meta no documenta son avisos (#66), la tarjeta del módulo enlaza a este repositorio (#70), y la página de configuración conserva lo que habéis elegido cuando un guardado vuelve atrás.

Casi todo lo que hay aquí lo encontró o diseñó [@MarkoD](https://github.com/MarkoD). La lista completa está en el [CHANGELOG](CHANGELOG.md).

Las versiones anteriores están en la [página de releases](https://github.com/losimo/freescout-meta-whatsapp/releases).

## Compatibilidad con FreeScout

| Versión del módulo | FreeScout que espera |
|---|---|
| 1.10.0 y posteriores | 1.8.234 o superior |
| hasta la 1.9.1 | cualquier 1.8.x |

Desde la 1.10.0 el módulo usa la API de estados de conversación que FreeScout añadió en la 1.8.234, para que un estado aportado por otro módulo se entienda en lugar de quedar clasificado como desconocido. En versiones anteriores vuelve al comportamiento de siempre, que allí es exactamente el correcto, porque un núcleo sin esa API tampoco puede tener estados personalizados. No se rompe nada, y la pantalla de configuración del canal os dice qué ha encontrado.

Ir por encima de la 1.8.234 vale la pena por su cuenta: las 1.8.235, 1.8.236 y 1.8.237 cierran problemas de seguridad del propio FreeScout. La propia 1.8.234 es también cuando el sanitizador de HTML de FreeScout empezó a admitir la etiqueta `<code>`; en cualquier versión anterior, el formato monoespaciado que este módulo renderiza para el texto entrante de WhatsApp (ver [Alcance de funcionalidades](#alcance-de-funcionalidades)) lo borra el core en silencio, no el módulo.

**Antes de actualizar FreeScout por encima de la 1.8.253, actualizad este módulo.** La versión posterior a la 1.8.253 quita la columna `customers.channel_id`, que las versiones del módulo hasta la 3.2.0 todavía leen: en ese core la pantalla del derecho de supresión falla y cada fusión de clientes registra un error que no es cierto. Esta versión mide la base de datos en lugar de fiarse del número de versión, porque el actualizador de FreeScout sustituye los archivos antes de ejecutar las migraciones, y funciona a ambos lados. La misma versión ensancha los identificadores de WhatsApp a 191 caracteres, y el módulo usa esa anchura en cuanto la columna la tiene.

## Instalación

Sigue la [guía oficial de instalación de módulos personalizados de FreeScout](https://github.com/freescout-help-desk/freescout/wiki/FreeScout-Modules#3-installing-custom-modules):

1. Descarga el zip del módulo desde la [página de Releases](https://github.com/losimo/freescout-meta-whatsapp/releases) (o copia/enlaza el código fuente) dentro de `Modules/MetaWhatsApp` en la instalación de FreeScout.
2. Ve a **Gestionar → Módulos** en FreeScout y activa **MetaWhatsApp**. FreeScout ejecuta las migraciones del módulo y limpia la caché automáticamente.
3. El módulo aparecerá en **Gestionar → WhatsApp** para usuarios administradores.
4. Comprobad que llega de verdad: abrid `https://vuestro-freescout/meta-whatsapp/webhook` en el navegador. Tenéis que ver una línea de texto plano diciendo que MetaWhatsApp está instalado y que el punto de entrada responde. Es la misma URL que después pegaréis en Meta, y contesta sin estar identificado, así que funciona aunque haya algún problema de sesiones o de permisos.

> Si en el paso 4 os sale una página no encontrada, las rutas del módulo no llegan a FreeScout. Mirad la sección de resolución de problemas antes de configurar nada en Meta.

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
2. Un **número de teléfono** registrado en el producto WhatsApp.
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
> El token que muestra la pantalla de **API Setup** es temporal y suele caducar en 24 horas. Para un entorno real, genera un **token permanente de System User** desde Meta Business Manager, asignándole la App y el WABA, con los permisos:
>
> - `whatsapp_business_messaging`
> - `whatsapp_business_management`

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
4. En **Webhook fields**, activa como mínimo el campo **messages**. Para el registro de eventos de la cuenta, activa ahí también `message_template_status_update`, `template_category_update`, `account_update`, `account_alerts`, `phone_number_quality_update` y `account_review_update`; qué reporta cada uno está en la [matriz de capacidades](docs/capability-matrix.md).

> **Requisito importante**
>
> La URL del webhook debe ser pública, accesible por HTTPS y con certificado válido. Meta no acepta certificados autofirmados.

Cuando la configuración es correcta, un mensaje enviado al número de WhatsApp creará una conversación en el buzón asociado.

## Funcionamiento diario

- Los mensajes entrantes crean una conversación nueva o se añaden a la conversación activa del mismo cliente.
- La identidad del cliente se resuelve por su teléfono, tal como se explica más abajo.
- Responder desde FreeScout envía la respuesta a WhatsApp **pasados los 15 segundos** de la ventana de deshacer del core.
- Si el agente deshace la respuesta dentro de ese margen, el mensaje no se envía.
- Las **notas internas nunca se envían** al cliente.

### A quién se atribuye el mensaje

Un mensaje entrante busca a la persona que hay detrás del número en este orden:

1. Un cliente que ya tenga ese número como canal de WhatsApp.
2. Un cliente que ya tenga ese número en su ficha, importado o escrito por un agente. El módulo le añade el canal de WhatsApp y no toca nada más de la ficha.
3. Si no, un cliente nuevo, nombrado con el número de teléfono, o con el identificador de ámbito de negocio cuando Meta no envía número.

El paso 2 compara los dígitos de forma exacta, así que `+34650387943`, `+34 650 38 79 43` y `0034650387943` son el mismo remitente. Un número guardado **sin el prefijo de país no casa, y es deliberado**: `650387943` puede ser ese móvil español o la cola de un número de otro sitio, y colgar una conversación de la persona equivocada es una avería que no se ve. Guarde los números en E.164 (`+34650387943`) si quiere que casen.

FreeScout no exige que los teléfonos sean únicos. Cuando varios clientes tienen el mismo número, la conversación va a la ficha más antigua y una nota interna nombra las demás, para que un agente pueda fusionarlas.

El nombre de perfil de Meta no se usa a propósito. A menudo son iniciales o un apodo, así que parece un nombre real sin serlo, mientras que un cliente que todavía se llama `+34...` se lee de un vistazo como alguien que nadie ha emparejado con ninguna ficha. Un nombre escrito por una persona tampoco se toca nunca: este módulo solo escribe el nombre de un cliente que crea él.

**Si el contacto cambia de número de teléfono**, WhatsApp lo dice y el módulo lo sigue: el enlace y los mensajes de esa persona se mueven al número nuevo, así que su historia se queda en un solo sitio y las respuestas le siguen llegando. Una nota interna se lo dice al agente, sin escribir ninguno de los dos números. Si el número nuevo ya es de otro cliente, no se mueve nada, porque fusionar dos personas no es una decisión que tome un módulo por su cuenta.

**Una persona con dos números de WhatsApp** funciona: los dos números apuntan al mismo cliente y cada uno tiene su conversación. Es lo que evita que una respuesta vaya al número equivocado, porque el destinatario es el último mensaje entrante de la conversación misma. Si un agente responde en una conversación que no tiene ningún mensaje entrante y el cliente tiene varios números, el módulo no adivina: se abstiene y lo dice en la conversación.

### Ventana de 24 horas

La Meta Cloud API solo permite enviar mensajes libres dentro de las 24 horas posteriores al último mensaje del cliente.

Si se intenta responder fuera de ventana:

- Meta devuelve el error `131047`.
- El mensaje queda registrado como fallido.
- El cliente no recibe ninguna respuesta.

Desde la v1.3.0, una ventana caducada se puede recuperar manualmente con una plantilla HSM preaprobada — ver más abajo.

La cuenta atrás va con la hora que **Meta** registra del mensaje del cliente, no con la hora en que llegó a FreeScout. Las dos se separan siempre que hay un retraso: la cola parada, un job reintentando, o Meta reentregando después de que su endpoint haya estado inalcanzable. Contar desde la llegada mostraba una ventana más abierta que la real, que es la dirección peligrosa: la cuenta atrás parecía sana y la respuesta volvía con un `131047` sin que el cliente recibiera nada.

### Qué cobra Meta

Desde el 1 de octubre de 2026 Meta factura los mensajes de servicio, es decir, cada respuesta de texto libre enviada dentro de esa ventana de 24 horas. Las plantillas de utilidad enviadas dentro de la ventana también vuelven a facturarse, tras quince meses siendo gratuitas. Lo dice Meta en [su página de precios para mensajes que no son plantilla](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing/non-template-messages): "Effective October 1, 2026, Meta will charge for service messages, which have not been charged since November 2024."

Lo que Meta sigue sin publicar en ninguna parte es la franquicia. La cifra de **1.000 mensajes de servicio por número de teléfono y mes**, que se reinicia cada mes y no se acumula, la dan coincidiendo las fuentes del sector, y os la trasladamos exactamente como eso y nada más.

Dos páginas de Meta siguen contradiciéndose. La enlazada arriba lleva la fecha; la [página de tarifas](https://whatsappbusiness.com/products/platform-pricing/#rates) continúa diciendo que las conversaciones de servicio son gratis, y las plantillas de utilidad dentro de la ventana también. Usad la primera para saber qué cambió y la segunda para las tarifas de vuestro mercado y vuestra moneda, donde cada categoría tiene un precio distinto.

Nada de esto es un cambio del módulo. El módulo no cobra nada ni recibe ninguna comisión, y sus guardas de idempotencia evitan que un reintento de la cola vuelva a enviar un mensaje que ya había salido.

### Cuenta atrás de la ventana (v2.0.0)

Cada conversación abierta de este canal muestra cuánto queda de la ventana de 24 horas, contando desde el último mensaje del cliente — tus respuestas nunca la reinician. Cambia a estilo de aviso durante la última hora. Es puramente informativo: siempre refleja la regla real de Meta, nunca el umbral interno de más abajo.

Desde la v2.1.0, el reloj y el banner de recuperación también se actualizan en vivo mientras la conversación permanece abierta: una respuesta del cliente o el cierre de la ventana se reflejan automáticamente, sin tener que recargar la página.

### Recuperación de ventana caducada (v1.3.0)

Cuando la ventana del cliente parece caducada, aparece un banner en la conversación que permite enviar **una única plantilla de WhatsApp preaprobada**, configurada por cuenta (nombre + idioma). El envío es siempre **manual**: un agente pulsa el botón del banner; no hay ningún reintento automático de plantilla.

- Solo se admite **una** plantilla por cuenta; no hay selector de plantillas ni variables/parámetros.
- Que aparezca el banner depende de un **umbral operativo interno configurable** (`template_threshold_minutes`, por defecto **1435 minutos**). Este umbral solo determina cuándo el módulo empieza a tratar la ventana como caducada para su propia UI — no cambia la regla real de las 24 horas de Meta. Consulta la [documentación de Meta](https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages).
- Antes de enviar la plantilla de verdad, el servidor vuelve a comprobar la ventana y rechaza la petición si el cliente ha vuelto a escribir mientras tanto (ventana reabierta) o si ya se ha enviado una plantilla para la misma conversación en los últimos 60 segundos (protección contra doble clic / doble envío).
- Meta **factura** los mensajes de plantilla igual que cualquier otra plantilla HSM, de forma independiente a este módulo.

### Token inválido o caducado

Si Meta devuelve el error `190`:

- la cuenta pasa a estado **Inactivo**,
- el canal deja de enviar y recibir correctamente,
- y hay que actualizar el token de acceso desde la edición de la cuenta.
- Una respuesta que un agente escriba con el canal inactivo **no se descarta**. La conversación recibe una nota que lo dice, y la respuesta sale cuando alguien vuelva a responder en esa conversación con el canal restablecido, así que volver a escribirla enviaría la misma respuesta dos veces.

### Soporte multimedia (v1.4.0)

Los mensajes entrantes de imagen, vídeo, audio y documento se descargan de la Meta Cloud API y se guardan como adjuntos normales de FreeScout en el thread de la conversación. Las imágenes, además, tienen una previsualización en miniatura; el resto de tipos se muestran como un adjunto descargable estándar (la fila por defecto de FreeScout).

El envío saliente de multimedia sigue la misma regla que el texto: solo se envía **dentro de la ventana abierta de 24h** (ver arriba) — no hay alternativa con plantilla para multimedia. Cuando un agente responde con adjuntos:

- Se envía un mensaje de WhatsApp **por adjunto** (Meta no admite más de un objeto multimedia por mensaje).
- El texto de la respuesta viaja como **caption** del primer adjunto, salvo que este sea **audio** (Meta no admite caption en audio) — en ese caso el texto se envía como mensaje de texto aparte.
- Cada adjunto se valida de tamaño contra los límites propios de Meta antes de subirlo: **5 MB** para imágenes, **16 MB** para vídeo/audio, **100 MB** para documentos. Los adjuntos demasiado grandes no se envían y se registran como fallidos.

El multimedia se almacena con el almacenamiento local ya existente de FreeScout — no se introduce ningún adaptador de almacenamiento nuevo.

### Enviar la respuesta también por correo

FreeScout muestra una casilla, **Enviar también la respuesta al cliente por correo**, en las respuestas escritas en una conversación de chat fuera del modo chat, y llega ya marcada. En un buzón de WhatsApp eso significa que la misma respuesta puede salir dos veces, una por WhatsApp y otra por correo, sin que el agente lo haya elegido.

El módulo lo detiene por defecto y oculta la casilla. Si quieres esa opción en un canal, activa **Copia por correo** en su configuración: el módulo se aparta y la casilla funciona como FreeScout quiere. Sigue viniendo marcada por defecto cuando aparece, así que conviene avisar a los agentes antes de activarlo.

Hay dos condiciones. El interruptor solo tiene efecto a partir de FreeScout 1.8.251, y que la copia llegue realmente depende de la configuración de salida de tu instalación y no de nada que haga este módulo. Y una trampa que conviene saber antes de empezar, señalada por [@MarkoD](https://github.com/MarkoD): el formulario del canal solo ofrece buzones sin conexión de correo configurada, así que si quieres asociar WhatsApp a un buzón desde el que también quieras enviar correo, **asócialo primero y configura la conexión después**, o no lo encontrarás en la lista.

El core está añadiendo sus propios controles para la misma casilla. `APP_CHAT_CONVERSATION_REPLY_BY_EMAIL=false` en el `.env` la quita de todas partes, y el resto de la condición es que la conversación no esté en modo Chat, que el cliente tenga dirección de correo y que el buzón tenga la salida activa. Una versión anterior de esta línea decía que la salida activa significaba tener una conexión de correo configurada; no lo significa, y aquí la diferencia importa: el método de salida por defecto de FreeScout es PHP mail, que cuenta como activo sin configurar nada, así que en un buzón de WhatsApp la casilla sí aparece. El interruptor de este módulo es lo que la quita. El cambio está en la rama master de FreeScout a fecha del 25 de noviembre de 2026, posterior a la 1.8.252, así que llegará en la versión siguiente. Si has desactivado ese parámetro, la configuración del canal ahora lo dice junto a **Copia por correo**, porque con la puerta del core cerrada activar el interruptor no haría nada. Lo mismo se dice cuando el buzón no tiene ningún método de salida activo, que esa puerta también rechaza.

## Datos personales

[Qué guarda este módulo de vuestros clientes, dónde lo guarda, y qué se borra cuando eliminéis un cliente o una conversación](docs/personal-data.md). También dice claramente los huecos que tiene, incluidos los tres sitios donde el borrado no llega: el archivo de registro detallado, la cola de trabajos del core, y las dos columnas de canal que FreeScout escribe en un cliente y nunca limpia. El documento está en inglés.

## Limitaciones conocidas

Estas limitaciones son conocidas y aceptadas dentro del alcance actual de funcionalidades:

- Los tipos de mensaje distintos de texto, multimedia (incl. stickers), botón, ubicación, reacción y contactos (p. ej. `order`, respuestas de lista `interactive`, o cualquier cosa que Meta entregue como `unsupported`) no se pueden representar. Desde la v3.0.0 ya no se descartan: el mensaje llega a la conversación como una entrada **Mensaje no compatible**, con el tipo cuando Meta lo nombra, y cuenta para la ventana de 24 horas como cualquier otro. Aparece donde iría el mensaje del cliente, porque es lo que es, así que también reabre una conversación cerrada y avisa al agente asignado. Lo que envió realmente solo se ve en WhatsApp. Los avisos *sobre* un mensaje (borrarlo, editarlo, fijarlo) no se muestran ni reabren nada.
- Un cliente que escribe con un **nombre de usuario** de WhatsApp y sin teléfono disponible queda archivado correctamente, pero **no se le puede responder**: este módulo envía solo por número de teléfono. La respuesta se rechaza con una nota visible en la conversación. Meta documenta el envío a un identificador de ámbito de negocio; este módulo todavía no lo implementa.
- La descarga de multimedia entrante no tiene validación de tamaño propia del módulo más allá de la que Meta ya aplica antes de entregar el webhook.
- No hay vista de galería o carrusel para imágenes/vídeos — cada adjunto aparece como una fila/miniatura independiente, igual que cualquier otro adjunto de FreeScout.
- Hasta 5 plantillas configuradas estáticamente por cuenta, o cualquier plantilla APPROVED obtenida en vivo mediante el selector dinámico (variables del cuerpo con nombre y posicionales, una variable de texto en la cabecera y variables de botones de URL; una plantilla que el selector no puede rellenar sale en la lista con el motivo y no se puede enviar desde él); sin sincronización/caché automática de la lista estática desde el catálogo de Meta.
- El envío de la plantilla de recuperación es siempre **manual**, iniciado por un agente desde el banner de la conversación; no hay reintento automático fuera de ventana.
- Los estados `delivered` y `read` se actualizan en la base de datos del módulo; solo el `read` se muestra visualmente (vía el indicador nativo "abierto" del thread) — el `delivered` no se muestra en la conversación.
- Si Meta agrupa varios eventos en un solo envío de webhook, cada uno se encamina según lo que realmente es: un mensaje se atribuye por su propio número de teléfono y se descarta si nombra uno distinto, mientras que un hecho de nivel de cuenta llega a todos los canales activos de la WABA a la que pertenece, y se descarta si nombra otra WABA. Un hecho de un solo número de teléfono de la empresa, como un cambio de caudal o una alerta que nombra ese número, va al canal que es su propietario, también si lo tenéis apagado, porque de quién es un número es una pregunta de identidad. En la práctica Meta suele enviar webhooks separados por número, pero conviene tenerlo presente con varios números bajo la misma App.
- En modo chat, el core de FreeScout puede generar **borradores vacíos** en la conversación por el autoguardado del editor; son inocuos y se pueden descartar manualmente.
- El **buzón técnico** del canal sigue siendo visible en **Gestionar → Buzones**.
- El webhook no implementa rate limiting propio; la barrera principal es la firma HMAC.
- El lookup del `verify_token` en el handshake no es constant-time.

## Checklist para pasar a cuenta real

Antes de pasar de pruebas a producción:

1. ☐ Comprueba que la instalación es accesible públicamente por HTTPS.
2. ☐ Usa un certificado válido.
3. ☐ Genera un **token permanente de System User**.
4. ☐ Elimina cuentas y conversaciones de prueba si ya no las necesitas.
5. ☐ Crea la cuenta real en el módulo con las credenciales definitivas.
6. ☐ Configura el webhook real en Meta con la URL y el verify token correctos.
7. ☐ Verifica que la suscripción al campo `messages` está activa.
8. ☐ Envía un mensaje real al número y comprueba que entra en FreeScout.
9. ☐ Responde desde FreeScout dentro de la ventana de 24 horas y comprueba que llega al móvil.
10. ☐ Verifica que el worker de colas funciona de manera continua.
11. ☐ Revisa los logs después de las primeras pruebas reales.

## Resolución de problemas

| Síntoma | Causa probable |
|---|---|
| Meta no verifica el webhook | URL no accesible públicamente, certificado inválido o verify token incorrecto |
| Meta recibe 403 en los POST del webhook | `phone_number_id` o WABA desconocido, cuenta inactiva o firma HMAC inválida |
| Los mensajes entran pero no salen | Error `131047` por ventana de 24 horas o error `190` por token caducado |
| La cuenta aparece como `⚠ Buzón desvinculado` | Falta la fila del buzón. Eliminar un buzón ya no deja este estado, porque el canal se va con él, así que solo se verá tras una restauración o un cambio hecho directamente en la base de datos |
| No se procesa nada | El worker de colas está parado (`php artisan queue:work`) |
| **Gestionar → WhatsApp** da "página no encontrada" | Las rutas del módulo no llegan a FreeScout. Abrid `/meta-whatsapp/webhook`: si responde, las rutas están vivas y el problema es otro; si también da 404, no llegan. Tened presente que `/meta-whatsapp` es una ruta y no una carpeta, así que no hay nada que buscar en el disco, y que un 404 no se escribe nunca en ningún registro, por lo que un registro vacío no significa nada |
| Un fix de una actualización del módulo no parece aplicarse | El worker de colas sigue ejecutando código antiguo en memoria. Reiniciar el cron no lo recarga; hace falta `php artisan queue:restart` |
| Las páginas dan 500, o el reloj de ventana nunca se actualiza tras una actualización del módulo | Un symlink de los assets del módulo roto. Abre **Gestionar → Módulos** una vez; FreeScout lo repara automáticamente |

Todos los logs del módulo llevan el prefijo `[MetaWhatsApp]`.

```bash
grep MetaWhatsApp storage/logs/laravel-$(date +%Y-%m-%d).log
```

Una línea sobre un mensaje lo nombra por `message_fingerprint` y no por el identificador de mensaje de Meta, porque ese identificador lleva el teléfono del cliente y el log de FreeScout es un lugar al que la pantalla de borrado no llega. La huella es `erased-` seguido del SHA-256 del identificador, el mismo valor que guarda una fila borrada, así que quien tenga acceso a la base de datos aún puede llegar a la conversación (añadid el prefijo de tablas si lo usáis):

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

Un mensaje del que el módulo no ha guardado ninguna fila (un mensaje de grupo, uno sin remitente legible, un estado de fallo de un mensaje enviado desde otro sitio) solo se puede seguir con el registro detallado, que guarda la carga tal como la envía Meta.

**Para recibir por correo los errores de Meta**, id a **Configuración » Alertas**, marcad `metawhatsapp_errors` en el monitoreo de registros y elegid cada cuánto. Ese registro recoge todos los errores que tiene que arreglar un administrador: un envío rechazado o fallido con un código que apunta a la cuenta, al número, a una plantilla o a un límite, un error que Meta comunica para el número sin ningún mensaje asociado (el límite de caudal es uno), un fallo de un mensaje del que el módulo no tiene registro, y un evento de la cuenta clasificado como error. Cada registro lleva el código y el título de Meta, el canal y el número de la conversación, y nunca un número de teléfono, un identificador de WhatsApp o el texto de un mensaje. Un error que afecta a un solo cliente, como la ventana de 24 horas cerrada, se queda en la nota de esa conversación. El interruptor de este registro está en la página de configuración del módulo y está activado salvo que lo desactivéis; si lo desactiváis, un error que Meta comunica para el número sin ningún mensaje se sigue viendo en el panel de salud del canal hasta que un envío pasa o llega un mensaje.

## Cuando no es cosa del módulo

Parte de lo que impide que este módulo funcione no está en el módulo: un cron que no se ejecuta nunca, un controlador de colas que cambia en silencio qué significa "enviado", un directorio donde el servidor web no puede escribir. La pantalla de configuración ahora las comprueba y nombra las que encuentra, en rojo cuando la instalación no puede funcionar y en amarillo cuando funciona con un matiz.

Preferimos darle el diagnóstico a dejarle adivinando, y para eso están estas comprobaciones. Lo que el módulo no puede hacer es cambiar su servidor: varias de estas son opciones que solo pueden tocar usted o su proveedor de alojamiento. Si el suyo no puede cambiarlas, vale la pena saberlo igualmente, porque mueve la pregunta de qué está haciendo mal a qué permite el alojamiento.

| Qué ve | Qué comprobar |
|---|---|
| No sale ni entra nada, y no hay ningún error en ninguna parte | El worker de cola. Una respuesta se encola, así que parece enviada en la conversación y no sale nunca. Compruebe que el cron ejecute el planificador de FreeScout cada minuto, y cuántas filas tiene la tabla `jobs` |
| Todo iba bien y de golpe nada, normalmente tras cambiar de servidor | El `APP_KEY` de FreeScout. Las credenciales se cifran con él, o sea que una clave nueva las hace ilegibles. Vuelva a introducir el token y el secreto en la página del canal |
| Meta no verifica el webhook | La URL tiene que ser exactamente la que aparece en la página del canal, en https con certificado público válido, y el dominio tiene que coincidir con `APP_URL` |
| El canal ha enmudecido justo tras activar el registro detallado | `storage/logs` no es escribible, normalmente tras ejecutar comandos artisan como root. Restaure su propietario. El módulo ahora se niega a activar el registro en ese estado en lugar de detener el canal |
| El test de conexión da error 60, o agota el tiempo | El CA bundle o un cortafuegos de salida de su alojamiento, no las credenciales |
| Los adjuntos grandes no llegan nunca y los pequeños sí | El `memory_limit` de PHP. El contenido entrante se guarda en memoria y WhatsApp acepta documentos de hasta 100 MB. El módulo ahora rechaza un archivo demasiado grande y conserva el mensaje, en lugar de perder ambos |

Si quiere que lo miremos, las dos cosas útiles son el texto de cualquier aviso de la pantalla de configuración y las líneas de registro del módulo:

```bash
grep MetaWhatsApp storage/logs/laravel-$(date +%Y-%m-%d).log
```

Quite los teléfonos de los clientes y el texto de los mensajes antes de publicarlas.

## Tests

La suite de tests del módulo se puede ejecutar con:

```bash
vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php Modules/MetaWhatsApp/Tests
```

Los tests trabajan contra la base de datos de la instalación con rollback por test y no dejan datos persistentes.

## Licencia

AGPL-3.0, igual que FreeScout.

## Marcas

WhatsApp y Meta son marcas de Meta Platforms, Inc. Este módulo es un proyecto
independiente, no está afiliado a Meta Platforms, Inc. ni cuenta con su
respaldo, y usa esos nombres solo para decir a qué servicio se conecta.

## Créditos

El auricular del icono del módulo es de Font Awesome Free 6.7.2, de
Fonticons, Inc., con licencia [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).
Lo hemos recoloreado de blanco y puesto sobre un campo azul de FreeScout.
