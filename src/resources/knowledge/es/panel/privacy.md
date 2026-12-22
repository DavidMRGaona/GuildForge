---
id: core.panel.privacy
title: Plazos de conservación de los datos personales
summary: Elige cuánto tiempo se guardan los datos de invitados, cuentas inactivas, bajas y exsocios, desactiva los plazos que se pueden desactivar y mira quién los ha cambiado.
category: site-settings
audience: panel
order: 45
keywords: [privacidad, protección de datos, rgpd, gdpr, lopd, lopdgdd, plazos, plazo de conservación, conservación, anonimizar, anonimización, invitados, inactividad, cuentas inactivas, baja, darse de baja, plazo de gracia, exsocios, antiguos socios, desactivar plazo, descargar mis datos, copia de datos, fuente de datos]
related: [core.panel.legal-pages, core.panel.manage-users, core.panel.roles-and-permissions]
conditions:
  permissions:
    all: [privacy.manage]
---
La política de privacidad promete guardar los datos personales solo el tiempo necesario. En la página **Privacidad** eliges esos plazos: el sitio y los módulos los siguen para anonimizar o borrar los datos cuando toca.

Está en el menú lateral, en **Sistema → Configuración → Privacidad**. Solo la abre la administración: el permiso **Gestionar los plazos de conservación de datos personales** no lo puede tener ningún otro rol.

## Los plazos

Cada plazo tiene un valor por defecto y un mínimo y un máximo. Si escribes un valor fuera de esos límites, no se guarda.

| Plazo | Por defecto | Mínimo | Máximo | ¿Se puede desactivar? |
|---|---|---|---|---|
| Anonimizar a los invitados tras la actividad | 90 días | 30 días | 730 días | Sí |
| Inactividad de una cuenta | 2 años | 1 año | 10 años | Sí |
| Antelación del aviso por inactividad | 30 días | 7 días | 90 días | No |
| Plazo de gracia de la baja | 14 días | 7 días | 30 días | No |
| Conservación de exsocios | 6 años | 1 año | 15 años | No |

- **Anonimizar a los invitados tras la actividad**: los datos de quien se apunta sin cuenta (nombre, email, teléfono) se anonimizan este tiempo después de que la actividad acabe o se cancele. Las plazas y las respuestas se quedan, a nombre de «Invitado/a».
- **Inactividad de una cuenta**: una cuenta que no se usa durante este tiempo recibe un aviso y, si no responde, se da de baja. Nunca las de los socios actuales ni las que tienen algún rol además del básico.
- **Antelación del aviso por inactividad**: cuánto antes de esa baja se avisa a la cuenta.
- **Plazo de gracia de la baja**: quien se da de baja deja de poder entrar al momento, pero sus datos esperan este tiempo antes de anonimizarse. Hasta entonces puede cancelar la baja desde el correo.
- **Conservación de exsocios**: la ficha de quien deja de ser socio se bloquea y se anonimiza este tiempo después de la baja. Los periodos y las cuotas se conservan.

Los plazos de años cuentan años de calendario: dos años después del 10 de marzo es el 10 de marzo, y dos años después de un 29 de febrero es el 28 de febrero.

Mientras nadie cambie nada, valen los valores por defecto. Cada sitio guarda los suyos.

## Cambiar un plazo

Escribe el nuevo valor y pulsa **Guardar**. Solo se guarda lo que has cambiado. Si otra persona ha cambiado ese mismo plazo mientras tenías la página abierta, no se guarda nada: la página te avisa y muestra el valor actual para que decidas de nuevo. El cambio vale desde ese momento: la próxima vez que el sitio revise los datos, usará el plazo nuevo. Si acortas un plazo, los datos que ya lo hayan superado se anonimizarán o borrarán en esa revisión.

## Desactivar un plazo

Solo se pueden desactivar **Anonimizar a los invitados tras la actividad** e **Inactividad de una cuenta**. Los demás protegen a la persona (el aviso y el plazo para arrepentirse) o los pide la ley, y siempre están en marcha.

1. Apaga **Activo** en el plazo.
2. Pulsa **Guardar**.
3. Lee el diálogo, marca **Entiendo que estos datos se guardarán sin plazo y asumo la responsabilidad** y pulsa **Desactivar y guardar**.

> [!WARNING]
> Con un plazo desactivado, esos datos se guardan sin límite de tiempo, y la responsabilidad es de quien lo desactiva. Revisa que la política de privacidad lo diga. Mientras siga desactivado, la página lo recuerda con un aviso arriba.

El valor que tenía el plazo se guarda: al volver a activarlo, empieza desde ese valor.

## Historial de cambios

Debajo de los plazos, **Historial de cambios** muestra cada cambio, el más reciente primero: qué plazo, el valor antes y después («Desactivado» si estaba o quedó desactivado), cuándo y quién lo hizo. En pantallas estrechas, el icono del ojo muestra todas las columnas de una fila.

## Si fallan las copias de «Descargar mis datos»

Cualquier persona puede descargar una copia de sus datos desde los ajustes de su cuenta. Si una parte de la web no puede dar los suyos, no se entrega ninguna copia, para no dar una incompleta que parezca entera.

Cuando pasa, esta página lo dice arriba, con la fecha de la última petición que falló y las **fuentes de datos** que fallan, por ejemplo `game-tables.participants`: la primera parte es el módulo. Nunca dice de quién era la copia.

- Si nombra una fuente, actualiza ese módulo o avisa a quien lo mantiene. Mientras falle, nadie puede descargar sus datos y tampoco se puede anonimizar ninguna cuenta.
- Si no nombra ninguna, mira en **Sistema → Errores** y avisa a quien administra el servidor: puede faltar espacio en el disco, estar parada la cola de trabajos o tener la cuenta tantos datos que la copia agote la memoria o el tiempo.

El aviso desaparece cuando esas personas consiguen su copia, o a los 7 días.

## Si la página no puede leer los plazos

Si los plazos guardados no se pueden leer, la página lo dice y no deja guardar. Mientras tanto, el sitio no anonimiza ni borra nada por plazo: nunca lo hace con un valor supuesto. Si el aviso no desaparece, avisa a quien administra el servidor.
