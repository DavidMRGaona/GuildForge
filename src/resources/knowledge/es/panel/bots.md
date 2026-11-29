---
id: core.panel.bots
title: Bots
summary: Mira las cuentas que usan los módulos para publicar en nombre del sitio y cámbiales el nombre o el avatar.
category: users-and-roles
audience: panel
order: 40
keywords: [bots, bot, cuenta automática, cuenta del sistema, publicador, foro, nombre del bot, avatar del bot, quién publica, mensajes automáticos]
related: [core.panel.manage-users, core.panel.roles-and-permissions]
conditions:
  permissions:
    all: [bots.manage]
---
Un bot es una cuenta que no es una persona. La crean los módulos para publicar en nombre de {{site_name}}: por ejemplo, el foro firma con su bot los temas que abre solo al publicarse una mesa o un evento.

Los bots están en **Personas → Bots**, nunca en **Usuarios**. Además:

- no inician sesión ni tienen contraseña que nadie conozca;
- no tienen roles, ni perfil público, ni reciben correos o avisos;
- no cuentan para logros ni estadísticas de personas;
- en la web llevan la etiqueta **Bot** junto a su nombre y no abren ninguna ficha.

## Qué ves en la lista

| Columna | Qué indica |
|---------|------------|
| Nombre | Cómo aparece el bot en la web. Debajo, qué es (por ejemplo, «Publicador del foro»). |
| Módulo | El módulo al que pertenece. |
| Estado del módulo | **Activo**, **Desactivado** o **Desinstalado**. Con el módulo fuera, el bot deja de publicar, pero sus mensajes antiguos siguen firmados por él. |
| Qué hace | La descripción que da el módulo. |
| Creado | Cuándo se creó la cuenta. |

En pantallas estrechas algunas columnas se ocultan: abre el menú **⋯** y pulsa **Ver detalles**.

## Cambiar el nombre o el avatar

1. Pulsa la fila del bot (o **⋯ → Editar**).
2. Escribe el **nombre** con el que quieres que aparezca. Si lo dejas **vacío**, usa el nombre del sitio, y lo sigue si un día cambia.
3. Sube un **avatar** si quieres, o quita el que tiene.
4. Pulsa **Guardar**.

El cambio se ve en todos sus mensajes, también en los antiguos: el nombre y el avatar se leen cada vez.

## Lo que no se puede hacer aquí

- **Crear o borrar bots**: los crea su módulo cuando los necesita. Borrar uno dejaría sus mensajes sin autor.
- **Impersonar a un bot**: no inicia sesión, así que no hay nada que ver como él.
- **Darle roles**: un bot nunca tiene roles.

## Quién puede

Hace falta el permiso **Gestionar bots**, que no tiene ningún rol de entrada. La administración lo da en **Personas → Roles**, pestaña **Usuarios y roles**.
