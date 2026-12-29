# Resolución de problemas de MetaWhatsApp

[Volver al README](../../README.es.md) · [Configuración](setup.md) · [Uso diario](daily-use.md)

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

**Para recibir por correo los errores de Meta**, id a **Configuración » Alertas**, marcad `metawhatsapp_errors` en el monitoreo de registros y elegid cada cuánto. Ese registro recoge todos los errores que tiene que arreglar un administrador: un envío rechazado o fallido con un código que apunta a la cuenta, al número, a una plantilla o a un límite, un error que Meta comunica para el número sin ningún mensaje asociado (el límite de caudal es uno), un fallo de un mensaje del que el módulo no tiene registro, y un evento de la cuenta clasificado como error. Cada registro lleva el código y el título de Meta, el canal y el número de la conversación, y nunca un número de teléfono, un identificador de WhatsApp o el texto de un mensaje. También avisa cuando un webhook de Meta no se ha podido procesar después de todos los intentos, y dice cuántos mensajes fallidos, como mínimo, se han quedado sin nota. Ese registro solo lleva el canal, el recuento y los códigos de Meta; el motivo está en el registro de la aplicación. Un error que afecta a un solo cliente, como la ventana de 24 horas cerrada, se queda en la nota de esa conversación. El interruptor de este registro está en la página de configuración del módulo y está activado salvo que lo desactivéis; si lo desactiváis, un error que Meta comunica para el número sin ningún mensaje se sigue viendo en el panel de salud del canal hasta que un envío pasa o llega un mensaje.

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
| El test de conexión o los envíos fallan con un error de permisos como `(#10) Viewer cannot access the provided Paid Message Account` o `(#200)` | El System User del token, no las credenciales ni el módulo. Necesita la App y el acceso a la WhatsApp account y a la cuenta de mensajes, asignadas una por una en Business Settings (consultad la [nota del token](setup.md#requisitos-previos-en-meta)) |
| Los envíos fallan con `133010`, aunque el test de conexión funciona | El número de teléfono todavía no está registrado en la Cloud API. No basta con verificarlo en WhatsApp Manager: consulta [Registra el número de teléfono](setup.md#registra-el-numero) |
| Los adjuntos grandes no llegan nunca y los pequeños sí | El `memory_limit` de PHP. El contenido entrante se guarda en memoria y WhatsApp acepta documentos de hasta 100 MB. El módulo ahora rechaza un archivo demasiado grande y conserva el mensaje, en lugar de perder ambos |

Si quiere que lo miremos, las dos cosas útiles son el texto de cualquier aviso de la pantalla de configuración y las líneas de registro del módulo:

```bash
grep MetaWhatsApp storage/logs/laravel-$(date +%Y-%m-%d).log
```

Quite los teléfonos de los clientes y el texto de los mensajes antes de publicarlas.
