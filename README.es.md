<div align="center">

<img src="Public/img/icon.svg" alt="" width="96">

# MetaWhatsApp

Responded a los clientes de WhatsApp Business desde FreeScout

[![Última versión](https://img.shields.io/github/v/release/losimo/freescout-meta-whatsapp)](https://github.com/losimo/freescout-meta-whatsapp/releases/latest) [![Licencia](https://img.shields.io/github/license/losimo/freescout-meta-whatsapp)](LICENSE) [![Versión de FreeScout](https://img.shields.io/badge/FreeScout-1.8.234%2B-0078D7)](docs/es/setup.md#compatibilidad-con-freescout) [![Versión de PHP](https://img.shields.io/badge/PHP-7.1%2B-777BB4)](docs/es/setup.md#compatibilidad-con-freescout)

[Català](README.ca.md) · [English](README.md) · [Castellano](README.es.md) · [Nederlands](README.nl.md) · [Slovenčina](README.sk.md)

**[Inicio rápido](#inicio-rápido) · [Funciones](#funciones) · [Límites](#límites) · [Resolución de problemas](docs/es/troubleshooting.md) · [Seguridad](SECURITY.es.md) · [Versiones](https://github.com/losimo/freescout-meta-whatsapp/releases)**

</div>

El módulo conecta FreeScout **directamente con la Cloud API de Meta**, con vuestra propia cuenta de Meta y sin ningún intermediario de pago. Cuando un mensaje no se puede entregar, le dice el motivo al agente.

<a href="docs/es/conversation-view.png"><img src="docs/es/conversation-view.png" alt="Una conversación de WhatsApp en FreeScout, tal como la ve un agente"></a>

> [!NOTE]
> **Comprobad que vuestra cuenta de WhatsApp Business tenga un método de pago dado de alta.** Fuentes del sector afirman que las cuentas que no lo tengan dejan de tener sus mensajes de servicio entregados, en lugar de recibir la factura después. No aparece en ninguna página de Meta, este módulo no lo puede comprobar por vosotros, y el fallo es silencioso: los clientes siguen escribiendo y las respuestas dejan de llegar. Ver [Qué cobra Meta](docs/es/daily-use.md#qué-cobra-meta).

<!-- Revisar cuando Meta publique la franquicia, o deje de contradecirse entre
     la página de tarifas y el changelog. En noviembre de 2026 el changelog
     sigue diciendo que las conversaciones de servicio son gratis desde
     noviembre de 2024. -->

> **Última versión: 3.11.0.** La ventana de 24 horas ahora tiene en cuenta los mensajes del cliente en todas las conversaciones con el mismo número. Consultad las [versiones](https://github.com/losimo/freescout-meta-whatsapp/releases) y el [registro de cambios](CHANGELOG.md) completo, en inglés.

## Inicio rápido

**Qué necesitáis:** FreeScout 1.8.234 o posterior (probado hasta la 1.8.256), PHP 7.1 o posterior, una dirección HTTPS pública, el cron de FreeScout en marcha y un número de teléfono para WhatsApp. Más detalle sobre las [versiones](docs/es/setup.md#compatibilidad-con-freescout).

> **¿Ya usáis el número en la aplicación WhatsApp o WhatsApp Business?** Primero tenéis que eliminar esa cuenta en la aplicación, y **se perderá su historial de conversaciones**. Haced una copia de seguridad o usad otro número. [Qué hay que saber antes](docs/es/setup.md#requisitos-previos-en-meta).

1. **Instalad el módulo.** Descargad el zip de la [página de versiones](https://github.com/losimo/freescout-meta-whatsapp/releases), descomprimidlo en `Modules/MetaWhatsApp` y activadlo en **Administrar → Módulos**. [Instalación](docs/es/setup.md#instalación)
2. **Preparad Meta.** Cread una App de tipo Business con el producto WhatsApp, [registrad el número de teléfono](docs/es/setup.md#registra-el-numero) y obtened el Phone Number ID, el ID de la cuenta de mensajes (Meta sigue llamándolo **WABA ID**), un token de acceso permanente y el App Secret. [Requisitos previos](docs/es/setup.md#requisitos-previos-en-meta)
3. **Añadid el canal.** En **Administrar → WhatsApp → Añadir cuenta**, pegad esos cuatro valores y guardad. [En FreeScout](docs/es/setup.md#en-freescout)
4. **Conectad el webhook.** Copiad en Meta la URL del webhook y el token de verificación de la página de la cuenta, y activad el campo `messages`. [En Meta](docs/es/setup.md#en-meta)
5. **Probadlo.** Escribid al número desde un teléfono, responded desde FreeScout y comprobad que la respuesta llega.

Si el paso 5 no funciona, id a [Resolución de problemas](docs/es/troubleshooting.md). Antes de usarlo con clientes, repasad la [lista para pasar a producción](docs/es/setup.md#checklist-para-pasar-a-cuenta-real).

## Funciones

| Área | Qué hace |
|---|---|
| **Mensajes** | Recibe texto, imágenes, vídeo, audio, documentos, stickers, ubicaciones, contactos y reacciones. Envía texto y archivos. Lo que no puede mostrar llega como "Mensaje no compatible", y así nadie pasa por alto que el cliente ha escrito. |
| **Ventana de 24 horas** | Una cuenta atrás en directo en la conversación. Cuando la ventana se cierra, un aviso ofrece una plantilla aprobada. [Más información](docs/es/daily-use.md#ventana-de-24-horas) |
| **Plantillas** | Hasta 5 fijas por cuenta, o un selector con las plantillas que Meta ha aprobado, con sus variables. Siempre las envía un agente. |
| **Mensajes fallidos** | El agente recibe una nota con el motivo y la conversación se reabre. Los errores que tiene que arreglar un administrador también pueden llegar por correo. |
| **Varios números** | Cada número es un canal propio, y las respuestas salen del canal del buzón de la conversación. |
| **Clientes** | Se identifican por el teléfono o por el ID de WhatsApp, nunca por el nombre del perfil. Si alguien cambia de número, el módulo lo sigue. [Más información](docs/es/daily-use.md#a-quién-se-atribuye-el-mensaje) |
| **Salud de la cuenta** | Prueba de conexión, última actividad, último error y un registro opcional de lo que Meta comunica sobre la cuenta. |
| **Datos personales** | Una pantalla para encontrar y eliminar lo que el módulo guarda de una persona, con comprobante. [Qué se guarda y dónde](docs/personal-data.md) (en inglés) |
| **Seguridad** | Se rechazan las llamadas al webhook sin una firma válida de Meta. Las credenciales se guardan cifradas. |
| **FreeScout** | No se modifica ningún archivo del núcleo, y los buzones de correo funcionan como siempre. En español, inglés, catalán, neerlandés y eslovaco. |

La [matriz de capacidades](docs/capability-matrix.md) tiene el detalle de cada tipo, en inglés.

## Capturas de pantalla

<table>
<tr>
<td width="50%" valign="top"><a href="docs/es/accounts-list.png"><img src="docs/es/accounts-list.png" alt="Listado de cuentas de WhatsApp"></a><br><sub>Listado de canales de WhatsApp configurados</sub></td>
<td width="50%" valign="top"><a href="docs/es/add-channel.png"><img src="docs/es/add-channel.png" alt="Formulario de alta del canal"></a><br><sub>Alta de un canal nuevo (formulario channel-first)</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/es/account-health.png"><img src="docs/es/account-health.png" alt="Panel de salud de la cuenta"></a><br><sub>Salud de la cuenta, con los botones de prueba de conexión y suscripción del webhook, y el último error que Meta ha comunicado para el propio número</sub></td>
<td width="50%" valign="top"><a href="docs/es/detailed-log.png"><img src="docs/es/detailed-log.png" alt="Panel del registro detallado"></a><br><sub>Ajustes del módulo: el registro detallado que se enciende durante una ventana y se conserva unos días, si se registran los errores que tiene que arreglar un administrador, si los registros de auditoría guardan los identificadores de los clientes, y de quién vienen las notas automáticas</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/es/expired-window-banner.png"><img src="docs/es/expired-window-banner.png" alt="Aviso de ventana caducada"></a><br><sub>Aviso en la conversación cuando la ventana de 24 horas del cliente parece caducada</sub></td>
<td width="50%" valign="top"><a href="docs/es/erasure-screen.png"><img src="docs/es/erasure-screen.png" alt="Pantalla de derecho de supresión"></a><br><sub>Atendiendo una solicitud de derecho de supresión: lo que el módulo guarda de una persona, antes de decidir eliminarlo</sub></td>
</tr>
<tr>
<td width="50%" valign="top"><a href="docs/es/template-picker.png"><img src="docs/es/template-picker.png" alt="Selector de plantillas"></a><br><sub>El selector de plantillas: cada campo con el nombre que le da Meta y su ejemplo como pista, y una plantilla que todavía no puede enviar, con el motivo</sub></td>
<td width="50%"></td>
</tr>
</table>

## Límites

- **El cliente escribe primero.** Un agente todavía no puede empezar una conversación de WhatsApp desde FreeScout.
- **Fuera de la ventana de 24 horas, solo plantillas.** Es la norma de Meta, y también vale para los archivos.
- **Las plantillas con una imagen, un vídeo, un documento o una ubicación en la cabecera** todavía no se pueden enviar.
- **Marketing Messages API:** no os deis de alta todavía, porque el módulo no envía a través de ella. [Por qué](docs/es/setup.md#en-meta)
- **Los números, en un solo portafolio empresarial.** No se admiten números de varios portafolios de Meta. [Por qué](docs/es/setup.md#requisitos-previos-en-meta)

[Todas las limitaciones conocidas](docs/es/daily-use.md#limitaciones-conocidas)

Lo que no hacemos a propósito: chatbots, campañas masivas y automatizaciones, ni conectarnos con el protocolo no oficial de WhatsApp Web. Ese protocolo está hecho por ingeniería inversa y puede acabar con el número suspendido, algo que en una línea de atención detiene todas las conversaciones a la vez.

## Directamente con Meta o con un intermediario

Hay dos maneras de conectar un servicio de atención con WhatsApp. Este módulo usa la primera. La otra os puede ir mejor si preferís que alguien os ayude con la parte de Meta.

| | Directamente con Meta (este módulo) | Con un intermediario |
|---|---|---|
| **Qué pagáis** | Las tarifas de Meta. El módulo es gratuito y no cobra comisión | Las tarifas de Meta más la cuota del intermediario, por mes o por mensaje¹ |
| **Por dónde pasan los mensajes** | Entre Meta y vuestro FreeScout | También pasan por el intermediario |
| **Cuenta y acceso** | Vuestra cuenta de Meta y vuestro token de acceso | Dais acceso a vuestra cuenta al intermediario, o usáis una que os facilita² |
| **Puesta en marcha** | Creáis la App de Meta, el token y el webhook, con nuestra [guía](docs/es/setup.md) | Normalmente más sencilla, con el soporte del intermediario² |
| **Mantener el número en la aplicación WhatsApp Business** | No es posible | Posible con algunos socios de Meta³ |

<sub>Comprobado el 27 de diciembre de 2026. ¹ Por ejemplo, [Twilio](https://www.twilio.com/en-us/whatsapp/pricing) cobra 0,005 $ por mensaje, recibido o enviado, y [1msg.io](https://1msg.io/), 39 $ por canal al mes. ² Según la misma página de 1msg.io y la [guía de alta de Twilio](https://www.twilio.com/docs/whatsapp/self-sign-up). ³ [Página de Meta sobre el traslado de un número](https://developers.facebook.com/documentation/business-messaging/whatsapp/solution-providers/migrate-existing-whatsapp-number-to-a-business-account).</sub>

**Si necesitáis otra cosa**, estos proyectos de código abierto también usan la API oficial de Meta:

- [wacrm](https://github.com/ArnasDon/wacrm): un CRM de WhatsApp, para embudos de venta, campañas y automatizaciones.
- [libredesk](https://github.com/abhinavxd/libredesk): un servicio de atención con WhatsApp, para equipos que no usan FreeScout.

## Documentación

- [Configuración](docs/es/setup.md): instalación, Meta, el canal, la lista para pasar a producción y la compatibilidad
- [Uso diario](docs/es/daily-use.md): cómo se identifican los clientes, la ventana de 24 horas, qué cobra Meta, archivos y plantillas
- [Resolución de problemas](docs/es/troubleshooting.md): síntomas, registros y [cuando no es cosa del módulo](docs/es/troubleshooting.md#cuando-no-es-cosa-del-módulo)
- En inglés: [datos personales](docs/personal-data.md) · [matriz de capacidades](docs/capability-matrix.md) · [registro de cambios](CHANGELOG.md)

## Comunidad

Las preguntas, los errores y las ideas son bienvenidos en las [issues](https://github.com/losimo/freescout-meta-whatsapp/issues). Para participar, consultad la [guía de contribución](CONTRIBUTING.es.md) y el [código de conducta](docs/conduct.es.md). Para informar de una vulnerabilidad en privado, consultad la [política de seguridad](SECURITY.es.md).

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
