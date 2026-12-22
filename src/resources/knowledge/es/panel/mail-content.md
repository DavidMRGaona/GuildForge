---
id: core.panel.mail-content
title: Cambiar el contenido de los correos
summary: Adapta el asunto, el texto, la despedida y los botones de los correos que envía la web, por ejemplo para explicar cómo se paga la cuota o añadir un botón al formulario de pago.
category: site-settings
audience: panel
order: 35
keywords: [correos, contenido de los correos, plantillas, asunto, texto del correo, botón, bienvenida, recordatorio, renovación, cuota, pago, personalizar correos]
related: [core.panel.mail, core.panel.media-library]
conditions:
  permissions:
    all: [mail.manage_content]
---
Algunos correos que envía la web se pueden adaptar a tu asociación: por ejemplo, la bienvenida o, con sus módulos, el recordatorio de renovación de socio. Se cambian en **Sistema** → **Configuración** → **Contenido de los correos**.

La lista agrupa los correos por módulo y marca cada uno como **Original**, **Personalizado** o **Revisar**.

## Qué se puede cambiar

Pulsa un correo para editarlo. Según el correo, puedes cambiar:

- **Asunto**.
- **Texto de la asociación**: sustituye las líneas generales del correo, como "ponte en contacto con la asociación". Admite negrita, listas, enlaces e imágenes. Si lo dejas vacío, esas líneas desaparecen.
- **Despedida**.
- **Botón principal**: su texto y adónde lleva. No sale en los correos cuyo botón es lo que da sentido al correo, como el de responder una encuesta.
- **Botones extra**: hasta dos más, por ejemplo uno al formulario de pago.

Lo que no se puede cambiar se mantiene siempre: el saludo, las líneas con datos (fechas, importes, enlaces personales) y el pie con las preferencias de correo.

> [!IMPORTANT]
> Lo que dejes igual que el texto original sigue el texto del módulo, también cuando el módulo lo mejore en una actualización. Cambia solo lo que necesites.

## Marcadores

Los marcadores se sustituyen por los datos de cada persona al enviar el correo: su nombre, una fecha o un enlace. La lista de marcadores de cada correo sale encima del formulario.

- En el asunto y la despedida, escríbelos tal como salen en la lista, con sus llaves dobles. El texto de los botones no admite marcadores.
- En el texto, insértalos con el botón de marcadores de la barra del editor.
- Un botón puede llevar a una dirección `https://`, a una página de la web (empieza por `/`) o a uno de los marcadores de enlace de la lista.

Si escribes un marcador que el correo no ofrece, no se puede guardar.

## Vista previa y prueba

- **Vista previa** enseña el correo con datos de ejemplo y lo que hay en el formulario, aunque no lo hayas guardado. Si el correo tiene versiones (por ejemplo, para quien tiene cuenta y para quien solo dejó su email), salen todas.
- **Enviarme una prueba** manda esa vista previa a tu dirección, con "[Prueba]" delante del asunto.

## Cuando el módulo cambia su texto

Si una actualización cambia el texto original de un correo que has personalizado, el correo sale marcado como **Revisar** y, al abrirlo, se muestra el original nuevo. Se sigue enviando tu versión: revísala por si quieres adaptarla y pulsa **Guardar**.

Si un marcador que usabas deja de existir, esa parte del correo vuelve a salir con el texto original hasta que la corrijas.

## Volver al original

**Restablecer el texto original** borra lo que has personalizado en ese correo. Pide confirmación y no se puede deshacer.

> [!TIP]
> Si algo falla al leer tu versión, el correo sale igualmente con el texto original: nadie se queda sin su correo.
