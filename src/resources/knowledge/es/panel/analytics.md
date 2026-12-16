---
id: core.panel.analytics
title: Analítica de uso
summary: Mide qué partes de la web y del panel se usan con Umami, sin cookies y sin saber nunca quién hizo qué, y elige las páginas con mapa de calor.
category: site-settings
audience: panel
order: 40
keywords: [analítica, estadísticas, umami, visitas, uso, mapa de calor, heatmap, privacidad, no rastrear, seudónimo, medir el panel]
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

**Medir también el panel** manda las visitas al panel a una web de Umami aparte, para que las del equipo no se mezclen con las del público. Necesita que la instalación tenga configurada esa segunda web.

## Qué se mide

- Cada página que se visita, con su dirección sin la parte de detrás de `?` ni de `#`, la página de la web que es y el módulo al que pertenece.
- Desde qué otra web llega la gente (solo el nombre de la web).
- Si quien mira es un invitado, un miembro, un socio o alguien del equipo.

Para enlazar las visitas de un mismo día se usa un **seudónimo** que cambia cada día y con cada sesión, y que nunca se envía junto a ningún dato de la cuenta.

## Qué no se mide nunca

- Los mensajes privados, los ajustes de la cuenta, los avisos, el inicio de sesión con código, la verificación del email, el cambio de contraseña ni los enlaces de los correos.
- Las direcciones de los perfiles públicos: todas cuentan como una sola página.
- Nada mientras alguien está impersonando.
- Nada de quien tiene activado **No rastrear** o el control global de privacidad en su navegador.
- Ningún nombre, email, id de cuenta ni texto escrito por nadie.

## Mapas de calor

En **Páginas con mapa de calor** escribe una ruta por línea:

- `/eventos` para esa página.
- `/eventos/*` para todas las páginas que cuelgan de ella (las fichas de los eventos, por ejemplo).

En esas páginas Umami graba dónde se pulsa y hasta dónde se baja, y guarda grabaciones de la visita con la dirección completa. Elige pocas páginas públicas. El panel no deja guardar páginas que nunca se miden, perfiles públicos ni páginas cuya dirección lleve un identificador o un código. Cuántas visitas se graban y cuánto se oculta de cada página se ajusta en Umami: deja el enmascarado en el nivel más alto, que oculta todos los textos y formularios.

> [!TIP]
> Al salir de una página con mapa de calor, la siguiente se carga entera. Es normal: así deja de grabarse.

## La política de privacidad

Cuéntalo en tu política de privacidad, en **Sitio web** → **Páginas legales**: que la web mide su uso con estadísticas sin cookies, con un seudónimo que cambia cada día, que algunas páginas graban dónde se pulsa con los textos ocultos y que se respeta **No rastrear**.
