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
2. Revisa el **Contenido**. Debajo del campo tienes la tabla plegable **Datos que se rellenan solos**, con las etiquetas que puedes usar, como el nombre o el CIF. Cada fila tiene un botón para copiar la etiqueta, qué es y lo que mostraría ahora mismo. Si falta el dato, lo dice y te lleva a donde se rellena. Al publicar, las etiquetas se cambian por los datos.
3. Activa **Publicada**.
4. Pulsa **Guardar**.

### Plazos en la política de privacidad

Las etiquetas de plazos y de estadísticas de uso solo valen en la política de privacidad. La que trae la web no escribe los plazos de conservación: usa diez etiquetas, que se escriben con el nombre entre dobles llaves, y se cambian por lo que hayas elegido en **Privacidad** al mostrar la página (si los cambias allí, la política cambia al instante).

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
| `plazo_contabilidad` | Una frase sobre quién cobró o pagó, las notas y los justificantes de la contabilidad, con lo que espera más tiempo. Si ese plazo está desactivado, dice que se conservan sin fecha de fin. |
| `plazo_propuestas` | Los días que se guardan las propuestas rechazadas, según **Propuestas**. |

La medición de uso tiene su apartado, **Estadísticas de uso**, y cuatro etiquetas más, que se cambian por lo que hayas escrito en **Analítica** → **Datos de la herramienta**. Cada una es una frase entera, y si el dato está vacío o no se puede leer, la frase desaparece.

| Etiqueta | Qué muestra |
|---|---|
| `estadisticas_herramienta` | El nombre de la herramienta, dónde está alojada y quién la sirve, una frase por cada dato rellenado. |
| `estadisticas_proveedor` | El proveedor que sirve la herramienta, entre quienes reciben los datos. |
| `estadisticas_transferencias` | Que ese proveedor puede tratar datos fuera del Espacio Económico Europeo, con las garantías. Solo si lo has marcado y hay proveedor. |
| `estadisticas_conservacion` | Los meses que se guardan los datos de medición, reproducciones de visitas incluidas (25 si no dices otra cosa). |

La web no puede borrar los datos dentro de la herramienta de medición: quien la administra debe configurar allí esa limpieza para los meses que hayas puesto.

Puedes escribirlas con espacios o mayúsculas dentro de las llaves, pero no partidas con formato en medio del nombre. Si los plazos no se pueden leer, se muestra una frase sin números.

### Datos vacíos

Si dejas sin rellenar un dato de la asociación, por ejemplo el teléfono, la línea que solo lleva ese dato no sale en la página publicada. Si en la línea hay algo más, por ejemplo un correo escrito a mano, se queda y solo se quita el dato vacío.

### Lo que dicen solas las páginas de cookies y de términos

Las plantillas de la política de cookies y de los términos llevan otras etiquetas, que se rellenan al mostrar la página según los módulos que tengas activos. Las cuatro primeras salen en la tabla **Datos que se rellenan solos** de la política de cookies, y la última en la de los términos:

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

## Historial de versiones

Cada vez que cambia lo que muestra una página legal, o si está publicada, la web guarda una versión. Cuenta un texto nuevo, pero también un cambio en los datos de la asociación que el texto rellena y el interruptor **Publicada**. Una vez al día la web comprueba si algo ha cambiado por otro camino, como un plazo de **Privacidad**, y guarda una versión sin autor.

Las versiones sirven para demostrar qué decía cada página en una fecha. Nadie las borra. La fecha de la primera versión de cada página es la de cuando se anotó, no la de desde cuándo estaba publicada.

1. En **Páginas legales**, pulsa **Historial de versiones**. Se abre en otra pestaña, así que lo que hayas escrito sin guardar en el editor no se pierde.
2. Elige la página en el selector. La lista dice qué pasó, cuándo y quién, y si estaba publicada.
3. En el menú de cada fila tienes **Ver el texto**, **Comparar con el actual** y **Restaurar en el editor**. Arriba, solo para la administración, está **Tapar un dato personal**.

**Ver el texto** enseña la página con los datos ya rellenados, tal como la veían las visitas si la versión estaba publicada. **Comparar con el actual** marca el texto que ahora es nuevo y el que ya no está, con colores y también con subrayado y tachado. Si las palabras son las mismas pero cambia un enlace, una imagen o el formato, te lo dice.

### Restaurar una versión

**Restaurar en el editor** abre la versión en el editor de su página. No guarda ni publica nada. Revisa el texto, cámbialo si hace falta y pulsa **Guardar**. Si no lo cambias, la versión queda anotada como restaurada. Si lo retocas antes de guardar, queda como "Guardado en el editor". Si ya tenías el editor abierto en otra pestaña, ahí no se toca nada. El interruptor **Publicada** no cambia solo. Si restauras la política de privacidad, la web vuelve a ofrecerte la plantilla más nueva, aunque antes la hubieras aplicado o descartado.

### Tapar un dato personal

Un texto antiguo puede nombrar algo que no debía, como una dirección privada o un nombre. Puedes quitar ese dato sin borrar la versión. No se puede deshacer.

1. En **Historial de versiones**, pulsa **Tapar un dato personal**.
2. Escribe el dato y pulsa **Buscar**. Se busca en todas las versiones de todas las páginas legales. Da igual si está en mayúsculas, con tildes, partido por una negrita o, en los números, con otros separadores.
3. Mira la lista. Cada frase enseña resaltado el trozo exacto que se quitará. Las frases iguales salen una sola vez, con el número de versiones donde están, y puedes ver de qué fecha son.
4. Marca solo lo que sea el dato. Nada viene marcado, porque la búsqueda también enseña lo que se parece: "Ana" sale dentro de "ciudadana", y un teléfono puede salir dentro de un número de registro.
5. Marca que entiendes que no se puede deshacer y pulsa **Tapar lo marcado**.

Donde estaba el dato, la versión dirá "[dato retirado]". Un enlace marcado pierde su dirección y conserva su texto. Lo que no marques se queda igual. Cada versión guarda el texto escrito en el editor y lo que mostraba la página. Lo normal es que salgan juntos y se tapen a la vez. Si una fila dice que es solo uno de los dos y ves que es el mismo sitio que otra fila, marca las dos. Si algo ha cambiado desde que buscaste, no se tapa nada y tienes que buscar otra vez.

Para quitar también el prefijo de un teléfono, escríbelo con él. Así solo salen los sitios donde está con prefijo, de modo que busca después sin él para ver los demás.

En dos sitios el dato se enseña, pero no se puede marcar:

- **La última versión de cada página**, porque es lo que la página dice ahora. Quita el dato en el editor y guarda. Se crea una versión nueva y la anterior ya se puede tapar.
- **Donde quitarlo rompería el texto**, como la dirección de una imagen.

Al terminar, el aviso dice cuántos sitios se han tapado y cuántos quedan. Revisa los textos por si el dato está escrito de otra manera, por ejemplo una fecha con el mes en letra o un DNI sin la letra.

La versión guarda el día y quién lo hizo cada vez, nunca el dato ni lo que se buscó. Lo ves en **Ver el texto**.

> [!IMPORTANT]
> Las copias de seguridad hechas antes conservan el dato. Si hay que borrarlo del todo, habla con quien las lleva.

Si restauras una versión con un dato retirado, el editor te recuerda que sustituyas "[dato retirado]" antes de publicar.

Solo puede hacerlo quien tiene el permiso de **Privacidad**, que es exclusivo de la administración. No se puede hacer mientras impersonas a otra cuenta.

## Avisos en correos

Si algún módulo añade avisos legales a sus correos, verás la pestaña **Avisos en correos**. Edita cada aviso, mira cómo queda con **Vista previa del correo** y vuelve al original con **Restaurar texto por defecto**.

## La página "Nosotros"

1. Abre **Sitio web** y elige **Nosotros**.
2. Rellena sus pestañas: **Hero**, **Contenido**, **Cómo unirse**, **Ubicación**, **Contacto** y **Redes sociales**.
3. Pulsa **Guardar**.

[[action:filament.admin.pages.legal-pages-settings|Abrir las páginas legales]]
[[action:filament.admin.pages.about-page-settings|Editar "Nosotros"]]
