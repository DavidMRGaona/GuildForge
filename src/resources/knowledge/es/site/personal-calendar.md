---
id: core.events.personal-calendar
title: Tu calendario personal
summary: Mira en el calendario solo aquello en lo que estás inscrito y llévalo a Google Calendar, Apple Calendar u Outlook.
category: events-and-games
audience: site
order: 20
keywords: [mi calendario, mis inscripciones, inscrito, apuntado, mis partidas, suscripción, suscribirme, google calendar, apple calendar, outlook, ical, ics, webcal, android, icsx5, davx5, móvil, sincronizar, actualizar, frecuencia, agenda]
related: [core.events.find-events, core.account.complete-profile]
conditions:
  capabilities: [core.personal_calendar]
---
Tu calendario personal reúne los eventos, partidas y torneos de {{site_name}} en los que tienes plaza confirmada o que diriges. Lo pendiente, la lista de espera y lo cancelado no aparecen.

## Ver solo lo tuyo en el calendario

1. Abre **Calendario** en el menú principal.
2. Activa **Solo en lo que estoy inscrito**.
3. Desactívalo para volver a verlo todo.

Si estás inscrito en un evento y en una de sus partidas, la partida aparece dentro del evento, con su nombre y su hora. Si estás en más de tres, salen las tres primeras y cuántas más tienes (por ejemplo, **+2 más**). Si solo estás en la partida, sale sola, con el nombre del evento debajo.

## Suscribirte desde tu aplicación de calendario

1. Pulsa tu nombre en la cabecera y elige **Ajustes de la cuenta**.
2. Abre la pestaña **Mi calendario** y pulsa **Crear dirección de suscripción**.
3. En **Suscribirte desde**, pulsa el botón de tu aplicación:
   - **Apple Calendar (iPhone y Mac)** abre la app Calendario para que confirmes la suscripción.
   - **Google Calendar** y **Outlook** abren la web de cada uno con la suscripción lista para añadir.

Si prefieres hacerlo a mano, copia la dirección: la que empieza por `webcal://` para Apple Calendar y Outlook, y la que empieza por `https://` para Google Calendar (pulsa **+** junto a **Otros calendarios**, elige **Desde URL** y pégala).

> [!IMPORTANT]
> En iPhone, solo Safari abre la app Calendario desde la web. Con Chrome u otro navegador, abre la página en Safari o copia la dirección `webcal://` y añádela en **Ajustes → Apps → Calendario → Cuentas de calendario → Añadir cuenta → Otra → Añadir calendario suscrito**.

### En Android

Android no trae ninguna aplicación que se suscriba a una dirección, así que el botón **Apple Calendar (iPhone y Mac)** no hace nada hasta que instales una. Tienes dos caminos:

- **Con Google Calendar**: suscríbete con el botón **Google Calendar**, o a mano desde calendar.google.com en un ordenador. El calendario aparece después en la app de Google Calendar del móvil. Si no lo ves, entra en los ajustes de la app, toca el calendario y activa **Sincronizar**.
- **Con ICSx⁵** (Google Play o F-Droid): instálala, pulsa **+** y pega cualquiera de las dos direcciones. Con ICSx⁵ instalada, el botón **Apple Calendar (iPhone y Mac)** también te lleva a ella. El calendario se ve luego en cualquier app de calendario del móvil.

Tu aplicación añade sola las nuevas inscripciones, los cambios de hora y las cancelaciones. El calendario suscrito abarca desde 30 días atrás hasta 12 meses vista.

> [!WARNING]
> La dirección es privada: quien la tenga verá en qué estás inscrito. No la compartas. Solo se muestra al crearla. Si la pierdes, crea una nueva.

## Cada cuánto se actualiza

{{site_name}} pide a las aplicaciones que consulten tu calendario cada hora, pero cada una decide por su cuenta:

- **Calendar en Mac**: al suscribirte, en **Actualizar automáticamente** elige **Cada hora** (o **Cada 15 minutos**). Por defecto propone **Cada semana**.
- **iPhone y iPad**: sigue el ajuste de **Ajustes → Apps → Calendario → Cuentas de calendario → Obtener datos**.
- **Google Calendar**: actualiza por su cuenta, normalmente varias veces al día, y no se puede cambiar.
- **Outlook**: actualiza cada pocas horas.
- **ICSx⁵**: elige el intervalo en sus ajustes.

> [!TIP]
> Si acabas de inscribirte y aún no lo ves en tu aplicación, el filtro **Solo en lo que estoy inscrito** del calendario de la web siempre está al día.

## Cambiar o quitar la dirección

En **Ajustes de la cuenta**, pestaña **Mi calendario**:

- **Crear una dirección nueva** retira la anterior. Tendrás que suscribirte otra vez con la nueva en cada aplicación.
- **Revocar dirección** la desactiva y las aplicaciones suscritas dejan de recibir tu calendario.

[[action:profile.show?tab=calendar|Abrir mi calendario]]
