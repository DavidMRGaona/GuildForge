---
id: core.panel.analytics
title: Analítica de uso
summary: Mide qué partes de la web y del panel se usan con Umami, sin cookies y sin saber nunca quién hizo qué, y elige las páginas con mapa de calor.
category: site-settings
audience: panel
order: 40
keywords: [errores, fallos de javascript, analítica, estadísticas, umami, visitas, uso, mapa de calor, heatmap, privacidad, no rastrear, seudónimo, medir el panel]
related: [core.panel.site-settings, core.panel.legal-pages]
conditions:
  permissions:
    all: [analytics.configure]
---
La analítica de uso cuenta qué páginas se visitan y qué partes de la web y del panel se usan, para decidir qué mejorar. Los datos se ven en **Umami**, no en el panel. Se ajusta en **Sistema** → **Configuración** → **Analítica**.

> [!IMPORTANT]
> Funciona solo si quien administra el servidor ha configurado Umami en la instalación. Si no, la página lo avisa y sus ajustes no hacen nada.

## Encenderla o apagarla

**Medir el uso del sitio** viene apagado. Mientras esté apagado, la web no carga ningún script de Umami y no se envía nada. Enciéndelo y pulsa **Guardar**.

**Registrar errores del navegador** viene encendido y solo cuenta con el interruptor de arriba encendido. Umami agrupa los fallos de JavaScript que ocurren en la web (y en el panel, si se mide) para saber cuántas veces pasan y en qué páginas. Más abajo se explica qué sale de cada error.

**Medir también el panel** manda las visitas al panel a una web de Umami aparte, para que las del equipo no se mezclen con las del público. Necesita que la instalación tenga configurada esa segunda web.

## Qué se mide

- Cada página que se visita, con su dirección sin la parte de detrás de `?` ni de `#`, la página de la web que es y el módulo al que pertenece.
- Desde qué otra web llega la gente (solo el nombre de la web).
- Si quien mira es un invitado, un miembro, un socio o alguien del equipo.
- Qué filtros se usan en los listados (por ejemplo, qué etiqueta se elige) y cuántos resultados tienen las búsquedas. De un filtro solo salen los valores que la página ofrece y, de uno libre, como un texto o una fecha, solo que se ha usado.
- Que se ha creado una cuenta, se ha iniciado sesión (con la contraseña o con el código), se ha guardado un perfil público (solo cuántas partes cambiaron, no cuáles), se ha enviado una propuesta (de evento o de artículo), se ha activado el aviso del navegador, se ha abierto un aviso (solo de qué tipo), se ha empezado una conversación privada (solo que ocurrió, nunca con quién ni de qué), se ha enviado el formulario de contacto, se ha leído una guía de ayuda (cuál) y a qué calendario se ha añadido un evento (Google, Outlook o archivo). Nunca quién, ni lo escrito.
- Qué se busca en el buscador de la web, pero solo si lo escrito no parece un email, un teléfono, una dirección web ni un código o una clave, y siempre en minúsculas y cortado.

Para enlazar las visitas de un mismo día se usa un **seudónimo** que cambia cada día y con cada sesión. No lleva ningún dato de la cuenta, pero sí el tipo de quien mira (invitado, miembro, socio o equipo).

## Qué no se mide nunca

- Las visitas a las páginas de mensajes privados, ajustes de la cuenta, avisos, inicio de sesión con código, verificación del email y cambio de contraseña, ni los enlaces de los correos.
- Las direcciones de los perfiles públicos: todas cuentan como una sola página.
- Nada mientras alguien está impersonando.
- Nada de quien tiene activado **No rastrear** o el control global de privacidad en su navegador.
- Ningún nombre, email, id de cuenta ni texto escrito por nadie, tampoco en los errores, salvo lo que se busca en el buscador, con las condiciones de arriba.
- Lo que va detrás de `?` en una dirección (filtros, búsquedas, códigos) nunca sale con la dirección.

## Errores del navegador

De cada error solo salen:

- El tipo (`TypeError`, `ChunkLoadError`…).
- Una frase fija si el mensaje es de una forma conocida ("Cannot read properties of undefined"). Si no, nada más que el tipo. **Nunca el texto del mensaje**, que podría llevar un email, un código o algo que escribió alguien.
- El archivo del propio sitio (en el panel, también los de Filament y Livewire), con línea y columna, sin nada de la dirección tras `?` ni `#`.
- La página, el módulo y si quien miraba era invitado, miembro, socio o equipo.

No se registran los errores de extensiones del navegador ni de scripts de otras webs, ni nada en las páginas que nunca se miden, mientras alguien impersona o si el navegador pide **No rastrear**.

Para que un error en bucle no llene Umami, cada pestaña manda como mucho un informe del mismo error en la misma página cada 5 minutos y 20 en total. Umami no ve los errores que ocurren antes de cargar su script ni los de imágenes o archivos que no cargan.

## Mapas de calor

En **Páginas con mapa de calor** escribe una ruta por línea:

- `/eventos` para esa página.
- `/eventos/*` para todas las páginas que cuelgan de ella (las fichas de los eventos, por ejemplo).

En esas páginas Umami graba dónde se pulsa y hasta dónde se baja, y guarda grabaciones de la visita con la dirección completa. Elige pocas páginas públicas. El panel no deja guardar páginas que nunca se miden, perfiles públicos ni páginas cuya dirección lleve un identificador o un código. Cuántas visitas se graban y cuánto se oculta de cada página se ajusta en Umami: deja el enmascarado en el nivel más alto, que oculta todos los textos y formularios.

> [!TIP]
> Al salir de una página con mapa de calor, la siguiente se carga entera. Es normal: así deja de grabarse.

## Datos de la herramienta

Son opcionales y los lee la política de privacidad cada vez que se muestra:

- **Nombre de la herramienta** (por ejemplo, Umami) y **Dónde está alojada**.
- **Proveedor que la sirve**: si lo rellenas, la política lo nombra entre quienes reciben los datos.
- **Puede tratar datos fuera del Espacio Económico Europeo**: si lo marcas y has rellenado el proveedor, la política lo cuenta entre las transferencias internacionales y dice que solo se hace con una decisión de adecuación o con las garantías del artículo 46 del RGPD.
- **Meses que se guardan los datos**: 25 si no dices otra cosa, entre 1 y 120. La política los cita y dice que las reproducciones de visitas se guardan lo mismo.

Cada dato vacío quita su frase del texto. Textos de hasta 80 caracteres, sin formato.

> [!IMPORTANT]
> La web no borra nada dentro de la herramienta. Quien la administre debe programar allí el borrado de lo que pase de esos meses, reproducciones incluidas, o cambiar los meses al plazo que de verdad se aplique. Lo que dice la política y lo que se hace tienen que coincidir.

## La política de privacidad

La política de privacidad tiene un apartado propio, **Estadísticas de uso**, que cuenta lo que hace el código: qué se mide, que la herramienta no usa cookies, el seudónimo diario, que la dirección IP y el navegador sirven para calcular la sesión y el país sin guardar la dirección, las reproducciones de visitas, los errores del navegador sin su texto, la medición del panel, lo que no se mide, el respeto a **No rastrear** y cuánto se guardan los datos. En la política montada a partir de los módulos aparece solo si la web mide su uso, y las líneas de reproducciones, errores y panel solo si están activadas.

Si tu política es un texto propio, revisa que diga lo mismo. Puedes escribir los datos de la herramienta con las etiquetas que explica la guía de **Páginas legales**.
