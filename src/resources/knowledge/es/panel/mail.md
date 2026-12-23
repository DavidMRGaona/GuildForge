---
id: core.panel.mail
title: Configurar el correo y ver estadísticas
summary: Elige cómo se envían los correos de la web, pruébalo y revisa qué correos han salido y cuáles han fallado.
category: site-settings
audience: panel
order: 30
keywords: [webhook, avisos de resend, correo, email, correos, envío de correos, remitente, resumen diario, hora del resumen, smtp, cifrado, tls, ssl, starttls, no llegan los correos, correo de prueba, estadísticas de correo, fallidos, rebotados, límites, cuotas]
related: [core.panel.site-settings, core.panel.dashboard-settings]
conditions:
  permissions:
    any: [mail.configure, mail.view_stats]
---
La web envía correos para verificar cuentas, recuperar contraseñas y avisar de novedades. Hay dos pantallas en **Sistema → Configuración**: **Correo electrónico**, para configurarlo, y **Estadísticas de correo**, para ver lo enviado. Cada una necesita su propio permiso.

## Configurar el envío

1. Abre **Sistema → Configuración** y elige **Correo electrónico**.
2. En **General**:
   - Deja activado **Envío de correos activado**.
   - Elige el **Driver de correo**: el servicio que envía los correos. **La del servidor** es la que viene elegida si nunca se ha guardado otra: usa el servicio con el que se instaló la web, que sale entre paréntesis, y no hay que rellenar nada más. Puedes volver a ella cuando quieras.
   - Escribe la **Dirección del remitente** y, si quieres, el **Nombre del remitente**. Si lo dejas vacío, se usa "{{site_name}}".
   - Elige la **Hora del resumen diario**: a esa hora sale, cada día, el correo con los avisos que cada persona eligió recibir juntos. Por defecto son las 08:00.
3. Abre la pestaña del servicio que elegiste (**SMTP**, **Amazon SES** o **Resend**) y rellena los datos que te da tu proveedor de correo.
   - Con SMTP, el **Cifrado** sigue lo que diga tu proveedor: **SSL (TLS desde el principio)** suele ir con el puerto 465 y **TLS (STARTTLS)** con el 587. Con este último, si el servidor no ofrece cifrado, el correo no sale. **Ninguno** no lo exige, pero la conexión se cifra igualmente si el servidor lo ofrece. Con el puerto 465 la conexión va siempre cifrada desde el principio, elijas lo que elijas.
4. Pulsa **Guardar**.

> [!WARNING]
> Si desactivas **Envío de correos activado**, no sale ningún correo: tampoco los de verificación ni los de recuperar la contraseña. Los que se paran así no se envían después, salvo el resumen diario, que espera hasta una semana a que lo actives. Tampoco salen los correos de prueba.

## Comprobar que funciona

Las pruebas usan la configuración guardada, así que guarda antes.

1. Abre la pestaña **Pruebas**.
2. Con SMTP, pulsa **Probar conexión**.
3. Escribe tu correo en **Destinatario de prueba** y pulsa **Enviar email de prueba**.

## Límites

En **Límites y cuotas** puedes fijar un **Límite diario** y un **Límite mensual** (0 es sin límite). El **Umbral de alerta (%)** marca cuándo avisar de que te acercas al límite.

## Ver qué correos han salido

1. Abre **Sistema → Configuración** y elige **Estadísticas de correo**.
2. La tabla muestra cada correo con su **Destinatario**, su **Asunto**, su **Estado** y su **Fecha**.
3. Filtra por **Estado** para ver los **Fallido** o los **Rebotado**. La columna **Error** dice qué pasó, si se sabe.

Un correo sale como **Fallido** cuando el servicio de correo no lo acepta o no responde a tiempo, o cuando Resend avisa de que lo aceptó y luego no pudo enviarlo. Los que se envían en segundo plano se intentan varias veces: solo cuentan, y una vez, cuando ya no se va a intentar más.

Un correo pasa a **Rebotado** o a **Queja** cuando Resend o Amazon SES avisan a la web de que no se pudo entregar o de que alguien lo marcó como no deseado. Hace falta tener configurados esos avisos en el proveedor (con Resend, como se explica abajo). Con SMTP de otro proveedor, el correo se queda como **Enviado**. Los rebotados cuentan para los límites, porque el proveedor los cobra igual, y bajan la tasa de entrega.

La tabla guarda cada correo durante el tiempo elegido en **Sistema → Configuración → Privacidad**, 90 días si nadie lo cambia. Si se borran los datos de una persona, sus correos siguen contando, pero salen sin destinatario ni asunto.

### Activar los avisos de Resend

1. En **Correo electrónico**, abre la pestaña **Resend**. Sale si es el driver elegido o el que usa el servidor. Debajo de **Clave de firma de los avisos** está la dirección que tienes que dar a Resend.
2. En la página de webhooks de Resend, añade uno con esa dirección y elige los eventos `email.bounced`, `email.complained`, `email.suppressed` y `email.failed`.
3. Copia la clave de firma que te da Resend (empieza por `whsec_`), pégala en **Clave de firma de los avisos** y pulsa **Guardar**.

Solo cambian los correos enviados a partir de la versión de la web que lo permite: los anteriores se quedan como estaban.

En la misma pantalla que las estadísticas, **Bajas por categoría de correo** cuenta, para cada tipo de correo opcional, cuántas cuentas lo han desactivado y, en los que lo permiten, cuántas lo reciben en el resumen diario. Los tipos con el correo apagado por defecto lo indican bajo su nombre, con las cuentas que lo han activado. Solo son números: nunca dice quién.

El escritorio también puede mostrar el estado del correo y sus estadísticas.

[[action:filament.admin.configuracion.pages.mail-settings|Configurar el correo|if=mail.configure]]
[[action:filament.admin.configuracion.pages.mail-statistics-page|Ver las estadísticas|if=mail.view_stats]]
