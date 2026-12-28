---
id: core.panel.manage-users
title: Gestionar usuarios
summary: Busca cuentas, crea usuarios, dales roles, desactívalas y, si hace falta, anonimízalas.
category: users-and-roles
audience: panel
order: 10
keywords: [usuarios, usuario, cuentas, cuenta, crear usuario, dar rol, asignar rol, quitar rol, desactivar, avisar al desactivar, motivo, bloquear, restaurar, anonimizar, borrar cuenta, baja, baja pedida, darse de baja, cancelar baja, cuentas inactivas, cuentas sin uso, falta de uso, inactividad, conservar cuenta, cuentas desactivadas, plazo, rgpd, gdpr, contraseña olvidada, verificación, cambiar correo, cambiar email, correo verificado, perfil público, restablecer perfil, sobre mí, banner, moderar perfil, doble factor, restablecer doble factor, perdió el móvil, códigos de recuperación, 2fa]
related: [core.panel.roles-and-permissions, core.panel.association-role, core.panel.bots, core.panel.personal-data]
conditions:
  permissions:
    all: [users.view_any]
---
Todas las cuentas de {{site_name}} están en **Personas → Usuarios**. Los bots, las cuentas con las que los módulos publican en nombre del sitio, no salen aquí: están en **Personas → Bots**.

## Encontrar una cuenta

Usa el buscador o los filtros de la lista:

- **Roles**: las cuentas con un rol concreto.
- **A punto de anonimizarse**: las cuentas desactivadas de las que la administración ya ha recibido el aviso.
- **Con roles inactivos**: las que tienen roles en pausa.
- **Estado**: activas, desactivadas o todas. Las que tienen la baja pedida están entre las desactivadas.

## Crear una cuenta

1. Pulsa **Crear usuario**.
2. Rellena **Nombre de usuario**, **Correo electrónico** y **Contraseña** (mínimo 8 caracteres). El **Nombre público** es como verán a la persona en la web. Si lo dejas vacío, lo elegirá ella al entrar. Una vez lo tiene, se puede cambiar, pero no dejar vacío.
3. Si puedes, marca sus roles en **Roles y permisos**.
4. Pulsa **Crear**.

A las cuentas que creas aquí no se les pide aceptar los términos y condiciones, así que en ellas no consta que los aceptaran.

La cuenta nace con el correo sin verificar: a la persona le llegan la bienvenida y un enlace para verificarlo. Marca **Marcar el correo como verificado** solo si ya has comprobado que la dirección es suya.

> [!WARNING]
> Un correo verificado permite actuar sobre esa dirección, por ejemplo darla de baja de un boletín. Por eso queda registrado quién marca la casilla.

## Cambiar el correo de alguien

1. Abre la cuenta.
2. Escribe la nueva dirección en **Correo electrónico**.
3. Pulsa **Guardar cambios**.

El correo no cambia en ese momento. A la nueva dirección le llega un enlace, y el cambio se aplica cuando la persona lo pulsa con su sesión iniciada. Hasta entonces la cuenta conserva el correo actual, y bajo el campo verás el cambio pendiente. Queda registrado quién lo pidió.

Si la dirección pendiente es un error, pulsa **Anular el cambio de correo** arriba en la cuenta. La cuenta conserva su correo y el enlace enviado deja de servir. Volver a guardar el correo actual no anula el cambio, para no deshacer uno que haya pedido la propia persona.

## Cambiar los roles de alguien

1. Abre la cuenta.
2. En **Roles y permisos**, marca o desmarca roles.
3. Pulsa **Guardar cambios**.

Toda cuenta tiene siempre el rol "member", el rol base: sale marcado y no se puede desmarcar.

> [!IMPORTANT]
> Solo das lo que tienes. Para cambiar roles necesitas el permiso "Asignar roles a usuarios", y solo puedes dar o quitar roles cuyos permisos tengas tú. Los demás salen marcados o desmarcados, pero bloqueados.

Tampoco puedes editar una cuenta que tenga permisos que tú no tienes. Las cuentas de administración solo las edita otra persona administradora.

Un rol puede salir como inactivo si requiere ser {{association_role}} y la persona no lo es. Vuelve a funcionar cuando lo sea.

## Ayudar con el acceso

En el menú **⋯** de cada fila tienes:

- **Enviar email de verificación**: solo si aún no ha verificado su correo.
- **Enviar email de recuperación**: le llega un enlace para poner una contraseña nueva.

Para cambiarle la contraseña tú, escríbela en **Contraseña** y guarda. Si dejas el campo vacío, la contraseña no cambia.

## Desactivar, restaurar y anonimizar

Están en el mismo menú **⋯** de la fila del usuario:

- **Desactivar**: la persona ya no puede iniciar sesión. Antes eliges si se le avisa: lo explica **Avisar a la persona al desactivar su cuenta**, más abajo. No puedes desactivar tu propia cuenta. Sus datos no se guardan para siempre: lo explica **Cuánto se guarda una cuenta desactivada**, más abajo.
- **Conservar**: solo en cuentas desactivadas. Vuelve a empezar el plazo para borrar sus datos, sin reactivar la cuenta.
- **Restaurar**: reactiva una cuenta desactivada. Si alguno de sus roles ya está al máximo de personas, la cuenta vuelve sin ese rol y te lo avisa. Una cuenta anonimizada no se puede restaurar: si sus datos se borran justo cuando la estás restaurando, no cambia nada y te lo avisa.
- **Anonimizar (GDPR)**: solo en cuentas desactivadas. Borra o anonimiza sus datos personales y conserva su contenido. No borra lo que haya que conservar, un tiempo o sin fecha de fin, por ley o por otro motivo justificado (por ejemplo, el historial de quien ha formado parte de la junta), ni los datos de los módulos que no están en marcha o que no declaran qué guardan. El diálogo nombra esos módulos antes de confirmar: reactívalos o actualízalos primero, porque la anonimización no se puede repetir. Si algo se conserva sin fecha de fin, el aviso que sale al terminar dice qué y por qué. Si alguien restaura la cuenta mientras tienes el diálogo abierto, no se borra nada. Si tiene artículos, eliges entre **Transferir a otro usuario** o **Mantener como "Anónimo"**.

> [!WARNING]
> Anonimizar no se puede deshacer. Úsalo cuando alguien pida que borren sus datos y no pueda darse de baja por su cuenta. Por eso hay que marcar una casilla antes de continuar.

Con el botón **Datos personales** de la ficha, que solo ve la administración, puedes descargar una copia de los datos de esa persona o borrarlos sin desactivar antes la cuenta. Cada cuenta anonimizada queda apuntada en **Personas → Datos personales**.

El diálogo también nombra los módulos que se desinstalaron sin borrar sus datos, porque pueden conservar los de esa persona. Vuelve a instalarlos y habilítalos antes de anonimizar.

La ficha de una cuenta anonimizada se puede abrir para ver su historial, pero ya no se puede editar. Si la tenías abierta de antes y pulsas **Guardar cambios**, no se guarda nada y te lo avisa.

### Avisar a la persona al desactivar su cuenta

Al desactivar una cuenta tienes que elegir:

- **Avisarle por correo, con el motivo**: cuando lo decide la asociación, por ejemplo por no cumplir las normas o porque la cuenta se hace pasar por otra persona. Quien pierde su cuenta tiene derecho a saber por qué. Si los términos y condiciones publicados llevan el texto de la plantilla de la web, prometen decir el motivo por correo cuando la cuenta se desactiva por incumplirlos. En ese caso elige siempre esta opción.
- **No avisarle**: solo cuando no es una decisión sobre lo que ha hecho. Por ejemplo, te lo ha pedido la propia persona, o es una cuenta de prueba o repetida.

Si avisas, el **Motivo** es obligatorio. Elige uno en **Motivo habitual**, que puedes cambiar, o escribe el tuyo. La persona lo lee en un correo, que dice también cómo pedir que se revise: escribiendo al correo de las páginas legales o, si no hay, al de contacto. No dice quién lo ha decidido, y en el motivo no debes nombrar a otras personas.

- El aviso va solo por correo, porque la persona ya no puede entrar a ver la campana. Si el correo del sitio está apagado o ha llegado a su límite, te lo dice al desactivar, para que le avises por otro medio.
- Si restauras la cuenta antes de que salga el correo, no se envía.
- El motivo se ve en la ficha de la cuenta mientras está desactivada, por si la persona pide que se revise. Se borra al restaurarla o al anonimizarla.
- Quien se da de baja por su cuenta, o la pierde por no usarla, recibe su propio correo y no este.

### Cuánto se guarda una cuenta desactivada

Cuando desactivas una cuenta, sus datos se guardan durante la **Inactividad de una cuenta** que hay en **Privacidad** (2 años si nadie la ha cambiado), contada desde el día en que la desactivaste. Después el sitio la anonimiza solo, igual que con **Anonimizar (GDPR)**, y no se puede deshacer.

- **Hasta cuándo se guarda**: lo dice la lista, debajo de **Desactivado**, y también la ficha. Es la fecha más temprana posible, nunca se borra antes. Mientras el aviso no llega, la fecha se retrasa.
- **El aviso**: con la **Antelación del aviso por inactividad** (30 días si nadie la ha cambiado), quien tiene el rol `admin` recibe un aviso con cuántas cuentas son y desde qué día se borrarán. No dice de quién son: su botón abre la lista con el filtro **A punto de anonimizarse**.
- **Para guardar una más tiempo**: usa **Conservar** en el menú **⋯** de la lista o en su ficha. El plazo vuelve a empezar ese día y la cuenta sigue desactivada. Puedes hacerlo las veces que haga falta, pero solo si hay un motivo para guardar esos datos.
- **Para que la persona vuelva**: usa **Restaurar**. Si más adelante la desactivas otra vez, el plazo empieza de cero.

Ninguna cuenta se anonimiza sin que ese aviso haya salido con toda su antelación, tampoco las que ya estaban desactivadas desde hace años. Si el correo no sale, o rebota para todas las personas que lo recibían, no cuenta: se manda otro al día siguiente si no salió, y a los 7 días si rebotó, y la antelación empieza de nuevo. Basta con que le llegue a una persona de la administración, por el medio que haya elegido:

- **Por correo**, que es lo normal. Si esa persona tiene los correos en pausa, el plazo espera: el aviso sale en la revisión siguiente al final de la pausa y la antelación cuenta desde ese día.
- **En la campana**, solo para quien ha apagado el correo de **Bajas de cuentas** en los ajustes de su cuenta. A esa persona la pausa no le afecta.

Si nadie lo recibe por ningún lado, no se anonimiza ninguna cuenta. Cuando hay cuentas esperando por esto, la página **Privacidad** dice cuántas son y qué hacer.

Si el plazo está desactivado en **Privacidad**, las cuentas desactivadas se guardan sin límite de tiempo, y ni la lista ni la ficha muestran una fecha.

### Cuentas con la baja pedida

Cada persona puede darse de baja desde los ajustes de su cuenta. La cuenta se desactiva al momento y sus datos se borran cuando acaba el plazo de gracia que hay en **Privacidad**. Mientras tanto, en la lista sale como **Baja pedida**, y al abrirla se ve hasta cuándo puede cancelarla.

No tienes que hacer nada: el sitio borra los datos solo cuando llega el día. Si alguien se arrepiente y no encuentra el correo para cancelarla, usa **Restaurar**: la baja se cancela y la cuenta vuelve a estar activa.

Mientras la baja está pedida, la persona puede volver por su cuenta con el enlace del correo. Si lo que quieres es que no pueda entrar, usa **Restaurar** y después **Desactivar**. La baja se cancela, el enlace deja de servir y la cuenta pasa a guardarse el tiempo de cualquier cuenta desactivada. Si hay que borrar sus datos antes, usa **Anonimizar (GDPR)**.

Quien tiene el rol `admin` recibe un aviso cuando algo necesita su atención, sin decir nunca de quién es la cuenta:

- **Una baja dejaría datos en algunos módulos**: los que están desactivados y los que se desinstalaron sin borrar sus datos conservarían los de esas cuentas, y los que no declaran qué datos guardan podrían conservar alguno. Activa, vuelve a instalar o actualiza los que nombra el aviso antes de la fecha que dice. Una vez borrada una cuenta, no se puede repetir.
- **Alguien no ha podido darse de baja**: un módulo falla y el sitio no puede decirle qué pasaría con sus datos. Puede que solo le pase a esa persona. El aviso dice qué revisar.
- **Ahora nadie puede darse de baja**: no se pueden leer los plazos de la página **Privacidad**.
- **No se ha podido completar una baja**: el aviso dice qué falla. La cuenta sigue desactivada y el sitio lo vuelve a intentar cada día.
- **Se ha borrado una cuenta, pero pueden quedar datos en algunos módulos**: el aviso nombra los módulos que han conservado los suyos y lo que hay que revisar a mano. Lo explica **Datos que hay que revisar a mano**, más abajo.

- **Cuentas que nadie usa: resumen de hoy**: el sitio ha desactivado cuentas que llevaban demasiado tiempo sin usarse, no ha podido hacerlo o no consta que les haya llegado el aviso.
- **Cuentas desactivadas que se van a anonimizar**: cuántas son y desde qué día. Usa **Conservar** en las que quieras guardar más tiempo.
- **Cuentas desactivadas: resumen de hoy**: ha terminado el plazo de alguna, pero no se han podido borrar sus datos o han quedado algunos en un módulo.

### Datos que hay que revisar a mano

A veces un módulo encuentra datos y no puede saber de quién son, por ejemplo porque dos fichas tienen el mismo email o una está marcada como de uso compartido. Entonces no borra ninguno. Cuando el sitio borra una cuenta de forma automática, el aviso dice en qué apartados ha pasado y en cuántas cuentas, nunca de quién eran.

Revísalo en el módulo de cada apartado: busca las fichas con un email repetido o de uso compartido. Borra solo las que sepas que ya no hacen falta. Algunas pueden ser de otra persona, por ejemplo de un familiar que sigue siendo socio, o hay que conservarlas hasta que acabe su plazo. Si tienes dudas, déjalas como están.

Si el aviso dice que **se ha borrado todo menos una parte**, las fichas de esa persona ya no están. Suele quedar un dato escrito junto a los de otras personas, como un teléfono en una lista. Quítalo solo si sabes que ya no hace falta.

Cuando ya tengas un email, búscalo en **Personas → Datos personales** para ver qué más hay. Esa página solo busca por email: no te dirá qué fichas revisar.

### Cuentas que nadie usa

El sitio da de baja las cuentas que nadie usa durante el tiempo elegido en **Privacidad**, después de avisarlas por correo. Nunca las de los socios actuales ni las que tienen algún rol además del básico. En la lista salen como **Baja pedida**, y al abrirlas pone que es por falta de uso.

- **Para que una cuenta siga**: usa **Restaurar** antes de la fecha en que se borran sus datos. Si después nadie entra en ella, el sitio volverá a avisarla y a darla de baja.
- **Si el aviso no les llega, o no se puede comprobar**: la cuenta sigue activa y se la volverá a avisar más adelante. Mira qué direcciones han rebotado en **Sistema → Configuración → Estadísticas de correo**. Si alguna cuenta ya no hace falta, desactívala y usa **Anonimizar (GDPR)**.

La única persona con el rol `admin` no puede darse de baja hasta que otra cuenta activa tenga ese rol.

## Restablecer un perfil público

Si el "Sobre mí" o el banner del perfil público de alguien no son adecuados, abre la cuenta y pulsa **Restablecer perfil público** arriba. Confirma en el diálogo y marca la casilla.

Se borran el "Sobre mí" y el banner. La dirección del perfil, quién puede verlo y el orden de sus secciones no cambian, y la persona puede volver a escribirlos. Queda registrado quién lo hizo.

> [!IMPORTANT]
> Necesitas el permiso "Restablecer perfiles públicos", que no tiene ningún rol de entrada: se concede en el editor de roles. Además tienes que poder editar esa cuenta, porque la acción está en su página: no sale en cuentas con permisos que tú no tienes, ni en las de administración si tú no eres de la administración.

## Restablecer el doble factor

Si alguien ha perdido el móvil y sus códigos de recuperación, no puede entrar en su cuenta. Abre la cuenta y pulsa **Restablecer el doble factor** arriba. Confirma en el diálogo y marca la casilla **Entiendo que la cuenta quedará sin doble factor**.

Se borran su app de autenticación y sus códigos de recuperación, se cierran todas sus sesiones abiertas y le llega un correo que lo avisa. Entra después solo con su contraseña y puede volver a activarlo desde los ajustes de la cuenta. Si alguno de sus roles exige el doble factor, ese rol queda en pausa hasta entonces. Queda registrado quién lo hizo.

> [!IMPORTANT]
> Antes de hacerlo, comprueba que quien lo pide es esa persona **por otro medio** que no sea el correo ni la contraseña: una llamada, o en persona. Este paso es la única salida cuando se pierde el doble factor, y quien tenga la contraseña de otra persona y un cómplice en el panel podría usarlo para saltárselo.

Solo lo pueden hacer las cuentas del rol `admin`, porque el permiso "Restablecer el doble factor de otras cuentas" está reservado a la administración. La acción solo sale en cuentas que tienen el doble factor activo, no en la tuya (para eso están los ajustes de la cuenta) ni en cuentas anonimizadas. En una impersonación de solo lectura, tampoco.

En la lista de usuarios, la columna **Doble factor** y el filtro **Con doble factor** / **Sin doble factor** te dicen quién lo tiene activo.

### Si la cuenta es la única de administración

Si quien lo pierde es la única cuenta de administración, nadie puede usar el botón. Quien pueda ejecutar comandos de la aplicación ejecuta:

```
php artisan users:reset-two-factor correo@ejemplo.org
```

Pide confirmación antes de quitarlo, salvo con `--force`. Hace lo mismo que el botón y deja constancia.

## Historial de roles

Al final de cada cuenta, **Historial de roles** muestra quién le dio o quitó cada rol y cuándo. Las entradas antiguas se borran pasado el plazo **Registros internos de la administración** de **Sistema → Configuración → Privacidad**, menos la que explica un rol que la persona sigue teniendo.

[[action:filament.admin.resources.users.index|Ver los usuarios]]
