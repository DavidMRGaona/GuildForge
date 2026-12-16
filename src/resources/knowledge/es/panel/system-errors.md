---
id: core.panel.system-errors
title: Errores del servidor
summary: Mira qué falla en el servidor, cuántas veces y en qué módulo, recibe un aviso con cada error nuevo y márcalos como resueltos o ignóralos.
category: site-settings
audience: panel
order: 30
keywords: [errores, error, fallos, fallo, error del servidor, error 500, excepciones, avisos de errores, registro, log, resuelto, ignorar, módulo que falla]
related: [core.panel.maintenance, core.panel.modules, core.panel.roles-and-permissions]
conditions:
  permissions:
    all: [system_errors.view]
---
Cuando algo falla en el servidor (una página que da error, una tarea en segundo plano que no termina), el error queda apuntado en la página **Errores**. Así sabes qué falla sin esperar a que alguien lo cuente.

Esta página la ve quien tiene el permiso **Ver los errores del servidor y recibir sus avisos** (en el editor de roles, pestaña **Sitio**, sección **Errores del servidor**). No lo tiene ningún rol por defecto.

## Qué se guarda y qué no

Cada error se agrupa por su tipo y por el sitio del código donde ocurre: si el mismo error se repite cien veces, ves una sola fila con el número de veces.

De cada error se guarda el tipo, el archivo y la línea (y, si falló dentro de una librería, también dónde), el módulo (o «core» si es del propio sitio), dónde ocurrió (la ruta, la tarea o la orden, solo por su nombre), cuántas veces, la primera y la última vez, y su estado.

**Nunca se guarda el texto del error**, ni los datos de la petición, de la sesión o de la cuenta que lo provocó: el texto puede llevar datos personales o contraseñas. Para el detalle completo está el registro del servidor, que lo mira quien lo administra.

Si el error ocurre dentro de una librería, cuenta también la línea de la librería: tras una actualización que cambie ese archivo, un error que ya se repetía puede aparecer como nuevo y avisar otra vez.

Un formulario con datos que no valen, una página que no existe o un acceso sin permiso no cuentan: no son fallos del servidor.

## Ver los errores

En el menú lateral, abre **Sistema** y elige **Errores**. El número junto al nombre dice cuántos errores están abiertos.

- La lista muestra los errores **Abiertos**, el más reciente primero. Cambia el filtro **Estado** para ver los resueltos o los ignorados, o el filtro **Módulo** para ver solo los de un módulo.
- En pantallas estrechas, **Ver detalles** en el menú **⋯** muestra todo lo guardado de un error.

## Avisos

Te llega un aviso en la campana y por correo:

- cuando aparece un error que no se había visto antes;
- cuando vuelve a ocurrir un error que habías marcado como resuelto;
- una vez al día, un resumen de los errores abiertos que se han repetido desde el resumen anterior y cuántas veces.

Las repeticiones de un error abierto no avisan una a una. Si en una hora aparecen más de diez errores nuevos (por ejemplo, porque algo se ha caído), recibes un único aviso de «muchos errores nuevos» en lugar de uno por cada uno. Los que lleguen durante el resto de esa hora tampoco avisan: míralos en esta página. Todos ellos salen en el siguiente resumen diario.

Los avisos solo dicen el tipo, el módulo, el archivo y la línea, y te llevan a esta página. Puedes elegir cómo te llegan en **Ajustes de la cuenta → Avisos**, en el tipo **Errores del servidor**.

## Marcar como resuelto, ignorar o volver a abrir

En el menú **⋯** de cada error:

- **Marcar como resuelto**: cuando ya está arreglado. Si vuelve a ocurrir, se abre otra vez y te llega un aviso.
- **Ignorar**: para un error que no merece la pena arreglar. Se sigue contando, pero no vuelve a avisar.
- **Volver a abrir**: devuelve un error resuelto o ignorado a la lista de abiertos.

Los errores resueltos o ignorados que no se repiten en 90 días se borran solos. Los abiertos se quedan hasta que los resuelvas o los ignores.

> [!TIP]
> Mientras impersonas a otra cuenta, en cualquier modo, ves la lista pero no puedes cambiar el estado de los errores.
