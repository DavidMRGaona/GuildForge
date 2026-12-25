---
id: core.panel.legal-pages
title: Páginas legales y "Sobre nosotros"
summary: Rellena los datos de la asociación, publica la política de privacidad, el aviso legal y las cookies, y edita la página "Nosotros".
category: content
audience: panel
order: 70
keywords: [páginas legales, aviso legal, política de privacidad, privacidad, cookies, términos y condiciones, rgpd, gdpr, lopd, nosotros, sobre nosotros, quiénes somos, cif, contacto, redes sociales]
related: [core.panel.menu, core.panel.site-settings]
conditions:
  permissions:
    all: [pages.manage]
---
Las dos páginas están en el grupo **Sitio web** del menú lateral: **Páginas legales** y **Nosotros**.

## Datos de la asociación

1. Abre **Sitio web** y elige **Páginas legales**.
2. En la pestaña **Datos de la asociación**, rellena el nombre, el **CIF/NIF**, el **Domicilio social**, el **Email de contacto** y el resto de datos que tengas.
3. Pulsa **Guardar**.

Los textos legales pueden mostrar estos datos sin que los repitas en cada uno: basta con escribirlos aquí una vez.

## Publicar un texto legal

Cada texto tiene su pestaña: **Política de privacidad**, **Aviso legal**, **Política de cookies** y **Términos y condiciones**.

1. Abre su pestaña.
2. Revisa el **Contenido**. Debajo del campo tienes la lista de huecos que puedes usar, como el nombre o el CIF: al publicar, se cambian por los datos de la asociación.
3. Activa **Publicada**.
4. Pulsa **Guardar**.

### Plazos en la política de privacidad

La política de privacidad que trae la web no escribe los plazos de conservación: usa nueve etiquetas, que se escriben con el nombre entre dobles llaves, y se cambian por lo que hayas elegido en **Privacidad** al mostrar la página (si los cambias allí, la política cambia al instante).

| Etiqueta | Qué muestra |
|---|---|
| `plazo_socios` | Una frase sobre la ficha de un exsocio: los años que se guarda y qué pasa al acabar. Si ese plazo está desactivado, dice que se conserva sin fecha de fin. |
| `plazo_baja` | Los días de espera de "Darme de baja". |
| `plazo_inactividad` | Una frase sobre las cuentas inactivas. Si ese plazo está desactivado, no promete ningún borrado. |
| `plazo_invitados` | Una frase sobre los datos de invitados. Si ese plazo está desactivado, dice que se conservan hasta que se pida su supresión. |
| `plazo_correos` | Los días que se guarda el registro de correos enviados. |
| `plazo_cookies` | Los años que se guarda la elección sobre las cookies una vez caducada. |
| `plazo_contactos` | Los años que se guardan las personas de contacto de una organización archivada. |
| `plazo_peticiones` | Los años que se guarda que la administración atendió una petición sobre datos personales. |
| `plazo_registros` | Una frase sobre el historial de roles, los accesos de la administración como otra cuenta y el registro de la moderación del foro. Si ese plazo está desactivado, dice que se conservan sin fecha de fin. |

La medición de uso no lleva etiqueta: la plantilla dice que sus datos, reproducciones de visitas incluidas, se guardan 25 meses. La web no puede borrarlos en la herramienta de medición, así que si la usas, quien la administra debe configurar allí esa limpieza o debes cambiar ese plazo en tu texto.

Puedes escribirlas con espacios o mayúsculas dentro de las llaves, pero no partidas con formato en medio del nombre. Si los plazos no se pueden leer, se muestra una frase sin números.

### Datos vacíos

Si dejas sin rellenar un dato de la asociación, por ejemplo el teléfono, la línea que solo lleva ese dato no sale en la página publicada. Si en la línea hay algo más, por ejemplo un correo escrito a mano, se queda y solo se quita el dato vacío.

### Lo que dicen solas las páginas de cookies y de términos

Las plantillas de la política de cookies y de los términos llevan otras etiquetas, que se rellenan al mostrar la página según los módulos que tengas activos:

| Etiqueta | Qué muestra |
|---|---|
| `tabla_cookies` | La tabla de cookies del sitio, con su tipo, su finalidad y su duración. |
| `tabla_almacenamiento` | La tabla de lo que el sitio guarda en el navegador sin ser cookies. |
| `contenido_incrustado` | El mapa de la página "Nosotros", si has indicado la ubicación, y los servicios de los que el sitio puede mostrar vídeos o publicaciones, o que no hay ninguno. |
| `cambiar_cookies` | Cómo cambiar la elección sobre las cookies, con el enlace si el sitio tiene banner. |
| `denunciar_contenido` | Dónde se puede denunciar un mensaje desde el propio sitio. Si no hay dónde, no muestra nada. |

Las dos tablas salen justo después del párrafo donde escribas su etiqueta. Si el sitio no tiene un banner para elegir cookies, la primera solo lista las necesarias, porque las demás no se guardan. Si alguna no se puede mostrar completa, sale una frase que lo dice en lugar de una tabla a medias.

### Plantilla de la política más nueva

El texto que guardas es tuyo y no cambia solo. Cuando la web trae una versión más nueva de la plantilla de la política de privacidad, en su pestaña aparece un aviso (también si guardaste tu texto hace tiempo) con tres botones:

- **Ver diferencias**: tu texto guardado frente a la plantilla, con los plazos ya rellenados. Si solo cambian el formato o los enlaces, te lo dice.
- **Mantener mi texto**: no vuelve a avisar de esta versión.
- **Aplicar la plantilla nueva**: te pide marcar una casilla y pone la plantilla en el formulario, sin guardarla. Hasta que pulses **Guardar**, sigue publicado tu texto anterior.

Si otra persona guarda la política mientras tienes la página abierta, tu guardado se rechaza y no se pierde nada: recarga la página y repite tus cambios.

> [!IMPORTANT]
> Los textos que trae la web son un punto de partida. Revísalos antes de publicarlos: lo que dicen es responsabilidad de la asociación.

## Avisos en correos

Si algún módulo añade avisos legales a sus correos, verás la pestaña **Avisos en correos**. Edita cada aviso, mira cómo queda con **Vista previa del correo** y vuelve al original con **Restaurar texto por defecto**.

## La página "Nosotros"

1. Abre **Sitio web** y elige **Nosotros**.
2. Rellena sus pestañas: **Hero**, **Contenido**, **Cómo unirse**, **Ubicación**, **Contacto** y **Redes sociales**.
3. Pulsa **Guardar**.

[[action:filament.admin.pages.legal-pages-settings|Abrir las páginas legales]]
[[action:filament.admin.pages.about-page-settings|Editar "Nosotros"]]
