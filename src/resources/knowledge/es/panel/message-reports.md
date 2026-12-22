---
id: core.panel.message-reports
title: Mensajes denunciados
summary: Revisa los mensajes privados que alguien ha denunciado, ocúltalos, descarta la denuncia o retira los mensajes a quien abusa.
category: users-and-roles
audience: panel
order: 20
keywords: [denuncias, denunciar, mensajes denunciados, moderación, moderar, mensajes privados, ocultar mensaje, retirar mensajes, acoso, spam, insultos, conversaciones]
related: [core.panel.roles-and-permissions, core.panel.manage-users]
conditions:
  permissions:
    all: [messages.moderate]
---
Las conversaciones privadas solo las leen sus participantes: nadie de la administración puede abrirlas. Cuando alguien denuncia un mensaje, la moderación recibe **una copia de ese mensaje y de hasta tres antes y tres después**, tal como estaban al denunciar, y nada más de la conversación.

Esta página la ve quien tiene el permiso **Moderar mensajes privados denunciados** (en el editor de roles, pestaña **Usuarios y roles**). No lo tiene ningún rol por defecto.

## Ver las denuncias

En el menú lateral, abre **Comunicación** y elige **Mensajes denunciados**. El número junto al nombre dice cuántas denuncias esperan respuesta.

- La lista muestra las denuncias **Pendientes**. Cambia el filtro **Estado** a **Resuelta** para ver las ya respondidas.
- Cada fila dice el motivo, quién escribió el mensaje y cuándo se denunció.
- Pulsa la fila, o **Ver la copia denunciada** en el menú **⋯**, para leer la copia: el mensaje denunciado va resaltado, con los de alrededor, el motivo y la nota de quien denunció si la escribió.

Nunca se dice quién ha denunciado. Tampoco ves las denuncias sobre tus propios mensajes: las responde otra persona de la moderación.

Cada denuncia nueva te llega como aviso en la campana. Por correo solo llega la primera denuncia de cada mensaje, para no repetir. Puedes elegir cómo te llegan en **Ajustes de la cuenta → Avisos**, en el tipo **Mensajes privados denunciados**.

## Decidir qué hacer

Todas las decisiones piden marcar una casilla de confirmación. Si otra persona de la moderación responde antes la misma denuncia, la tuya no cambia nada y se te avisa.

- **Ocultar el mensaje**: el texto desaparece para todos y en su lugar se ve "Mensaje ocultado por la moderación". Escribe el motivo: solo lo ve quien escribió el mensaje. Responde a la vez todas las denuncias pendientes de ese mensaje. No se puede deshacer.
- **No hacer nada**: el mensaje se queda como está y la denuncia queda resuelta. Úsalo cuando no hay nada que corregir.
- **Retirar los mensajes privados**: quien escribió el mensaje no puede abrir conversaciones ni escribir en ninguna durante los días que elijas, de 1 a 90. Sigue leyendo las suyas y no se le avisa. Pasado el plazo, vuelve a escribir sin que nadie haga nada. Escribe el motivo, que queda guardado con la retirada. Solo aparece si puedes editar esa cuenta: por ejemplo, a una cuenta de la administración solo le retira los mensajes otra de la administración.

> [!TIP]
> Si el mensaje firma un grupo (por ejemplo, la dirección de una campaña), la copia te dice también qué cuenta lo escribió, para que retires los mensajes a esa persona y no al grupo.

## Privacidad

- La copia guarda los mensajes como estaban al denunciar: si alguien borra uno después, la copia no cambia, pero no muestra el texto de los que ya estaban borrados u ocultos.
- Si se elimina la cuenta de alguien, se borran sus denuncias, las denuncias sobre sus mensajes y sus retiradas, y su texto desaparece de las copias de otras denuncias.
- Las denuncias resueltas y las retiradas que ya terminaron se borran solas pasados 180 días.
- Mientras impersonas a otra cuenta no puedes denunciar mensajes, y en el modo "solo mirar" no puedes tomar decisiones aquí.

[[action:filament.admin.pages.mensajes-denunciados|Ir a los mensajes denunciados]]
