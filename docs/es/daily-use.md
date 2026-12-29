# MetaWhatsApp en el día a día

[Volver al README](../../README.es.md) · [Configuración](setup.md) · [Resolución de problemas](troubleshooting.md)

## Funcionamiento diario

- Los mensajes entrantes crean una conversación nueva o se añaden a la conversación activa del mismo cliente.
- La identidad del cliente se resuelve por su teléfono, tal como se explica más abajo.
- Responder desde FreeScout envía la respuesta a WhatsApp **pasados los 15 segundos** de la ventana de deshacer del core.
- Si el agente deshace la respuesta dentro de ese margen, el mensaje no se envía.
- Las **notas internas nunca se envían** al cliente.
- El formato del texto de WhatsApp (negrita, cursiva, monoespaciado) se ve como formato y no como símbolos, y una reacción cita el mensaje al que se refiere cuando el módulo puede encontrarlo.
- Cuando el cliente lee una respuesta, o escucha una nota de voz, queda marcada como abierta con el indicador del propio FreeScout.
- Cuando un agente responde, el último mensaje del cliente se marca como leído en WhatsApp.
- Las conversaciones llevan la etiqueta de WhatsApp y el botón de modo chat del propio FreeScout.
- En los buzones de WhatsApp se ocultan los campos Cc y Bcc y la dirección técnica del buzón. Los buzones de correo no cambian.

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

Todos los envíos, sean respuestas, archivos o plantillas, salen del canal de WhatsApp del buzón en el que está ahora la conversación, y desde la v3.9.0 la ventana se cuenta desde el último mensaje del cliente a ese canal, como la cuenta Meta.

La ventana es del cliente con vuestro número, y no de cada conversación. Si el cliente ha escrito al mismo número en otra conversación durante las últimas 24 horas, en esta la ventana también sale abierta. Entonces podéis responder con un mensaje normal, y una plantilla se rechaza. Cuando una conversación tiene mensajes de dos personas, la ventana es la de quien ha escrito el último, porque es quien recibirá la respuesta.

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

Cuando la ventana del cliente parece caducada, aparece un banner en la conversación que permite enviar una **plantilla de WhatsApp preaprobada**. El envío es siempre **manual**: un agente pulsa el botón del banner; no hay ningún reintento automático de plantilla.

- Cada cuenta puede tener hasta **5** plantillas fijas, o el agente puede elegir cualquier plantilla que Meta le haya aprobado y rellenar sus variables. Si el selector no puede enviar alguna, sale en la lista con el motivo.
- Que aparezca el banner depende de un **umbral operativo interno configurable** (`template_threshold_minutes`, por defecto **1435 minutos**). Este umbral solo determina cuándo el módulo empieza a tratar la ventana como caducada para su propia UI — no cambia la regla real de las 24 horas de Meta. Consulta la [documentación de Meta](https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages).
- Antes de enviar la plantilla de verdad, el servidor vuelve a comprobar la ventana y rechaza la petición si el cliente ha vuelto a escribir mientras tanto (ventana reabierta) o si ya se ha enviado una plantilla para la misma conversación en los últimos 60 segundos (protección contra doble clic / doble envío).
- Meta **factura** los mensajes de plantilla igual que cualquier otra plantilla HSM, de forma independiente a este módulo.

### Token inválido o caducado

Si Meta devuelve el error `190`:

- la cuenta pasa a estado **Inactivo**,
- el canal deja de enviar y recibir correctamente,
- y hay que actualizar el token de acceso desde la edición de la cuenta.
- Una respuesta que un agente escriba con el canal inactivo se queda en FreeScout, pero no se envía a WhatsApp. La conversación recibe una nota que pide volver a enviarla cuando la conexión esté restablecida. Una respuesta rechazada nunca se envía más tarde por sí sola.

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

## Limitaciones conocidas

Estas limitaciones son conocidas y aceptadas dentro del alcance actual de funcionalidades:

- Los tipos de mensaje distintos de texto, multimedia (incl. stickers), botón, ubicación, reacción y contactos (p. ej. `order`, respuestas de lista `interactive`, o cualquier cosa que Meta entregue como `unsupported`) no se pueden representar. Desde la v3.0.0 ya no se descartan: el mensaje llega a la conversación como una entrada **Mensaje no compatible**, con el tipo cuando Meta lo nombra, y cuenta para la ventana de 24 horas como cualquier otro. Aparece donde iría el mensaje del cliente, porque es lo que es, así que también reabre una conversación cerrada y avisa al agente asignado. Lo que envió realmente solo se ve en WhatsApp. Los avisos *sobre* un mensaje (borrarlo, editarlo, fijarlo) no se muestran ni reabren nada. Tampoco se muestra el mensaje `album` vacío que Meta envía antes de varias fotos enviadas juntas: las fotos llegan por separado.
- Un cliente que escribe con un **nombre de usuario** de WhatsApp y sin teléfono disponible queda archivado correctamente, y desde la v3.9.0 las respuestas, los archivos y las plantillas van a su identificador de ámbito de negocio. Meta no acepta ese identificador para todos los tipos de mensaje: cuando rechaza uno con el error `131062`, la nota del agente propone enviar una plantilla de otro tipo o avisar a un administrador.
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
