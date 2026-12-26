---
id: core.panel.message-reports
title: Mensajes denunciados
summary: Revisa los mensajes privados que alguien ha denunciado, ocúltalos, descarta la denuncia o retira los mensajes a quien abusa, y di a la persona por qué.
category: users-and-roles
audience: panel
order: 20
keywords: [denuncias, denunciar, mensajes denunciados, moderación, moderar, mensajes privados, ocultar mensaje, retirar mensajes, devolver mensajes, motivo, avisar, revisión, acoso, spam, insultos, conversaciones]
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

- **Ocultar el mensaje**: el texto desaparece para todos y en su lugar se ve "Mensaje ocultado por la moderación". Quien lo escribió recibe un aviso con el motivo. Responde a la vez todas las denuncias pendientes de ese mensaje. No se puede deshacer.
- **No hacer nada**: el mensaje se queda como está y la denuncia queda resuelta. Úsalo cuando no hay nada que corregir.
- **Retirar los mensajes privados**: quien escribió el mensaje no puede abrir conversaciones ni escribir en ninguna durante los días que elijas, de 1 a 90. Sigue leyendo las suyas. Recibe un aviso con el motivo y hasta cuándo. Pasado el plazo, vuelve a escribir sin que nadie haga nada. Solo aparece si puedes editar esa cuenta: por ejemplo, a una cuenta de la administración solo le retira los mensajes otra de la administración.

- **Devolver los mensajes privados**: termina la retirada antes de tiempo y la persona puede volver a escribir en ese momento. Solo aparece mientras los tiene retirados. Está en el menú **⋯** de cualquier denuncia sobre sus mensajes, también de las resueltas. Si ya no queda ninguna, la retirada termina sola en su fecha.

> [!TIP]
> Si el mensaje firma un grupo (por ejemplo, la dirección de una campaña), la copia te dice también qué cuenta lo escribió, para que retires los mensajes a esa persona y no al grupo.

## Qué se le dice a la persona

Al ocultar un mensaje o retirar los mensajes privados tienes que escribir el **Motivo**. Elige uno en **Motivo habitual**, que puedes cambiar, o escribe el tuyo. **Lo va a leer la persona**, en la campana y por correo, así que explica qué ha pasado.

- El aviso dice qué se ha decidido, el motivo y cómo pedir que se revise: escribiendo al correo de las páginas legales o, si no hay, al de contacto.
- No dice quién lo ha decidido, que hubo una denuncia, quién la hizo ni qué ponía el mensaje. **Tampoco lo digas tú en el motivo**: en una conversación entre dos, cualquier detalle puede señalar a quien denunció.
- Estos avisos no se pueden desactivar. Si devuelves los mensajes antes de que salga el aviso de la retirada, no se envía ninguno de los dos.
- No se avisa a cuentas desactivadas o anonimizadas, ni a quien ya había borrado el mensaje.

Los motivos de las retiradas anteriores a esta función eran notas internas y no se enseñan a nadie. Si devuelves los mensajes a alguien que no recibió el aviso de la retirada, tampoco recibe el de la devolución.

## Privacidad

- El motivo sale en la copia de los datos de la persona y se borra si se elimina su cuenta.
- La copia guarda los mensajes como estaban al denunciar: si alguien borra uno después, la copia no cambia, pero no muestra el texto de los que ya estaban borrados u ocultos.
- Si se elimina la cuenta de alguien, se borran sus denuncias, las denuncias sobre sus mensajes y sus retiradas con sus motivos, y su texto desaparece de las copias de otras denuncias.
- Las denuncias resueltas y las retiradas que ya terminaron se borran solas pasados 180 días.
- Mientras impersonas a otra cuenta no puedes denunciar mensajes, y en el modo "solo mirar" no puedes tomar decisiones aquí.

[[action:filament.admin.pages.mensajes-denunciados|Ir a los mensajes denunciados]]
