---
id: core.panel.privacy
title: Plazos de conservación de los datos personales
summary: Elige cuánto tiempo se guardan los datos de invitados, cuentas inactivas, bajas, exsocios, correos enviados, elecciones de cookies, contactos de organizaciones archivadas, peticiones de datos, registros internos de la administración y justificantes de la contabilidad, desactiva los plazos que se pueden desactivar y mira quién los ha cambiado.
category: site-settings
audience: panel
order: 45
keywords: [privacidad, protección de datos, rgpd, gdpr, lopd, lopdgdd, plazos, plazo de conservación, conservación, anonimizar, anonimización, invitados, inactividad, cuentas inactivas, cuentas sin uso, cuentas desactivadas, última actividad, baja, darse de baja, plazo de gracia, exsocios, antiguos socios, correos enviados, registro de correos, cookies, registro de cookies, consentimiento, contactos, personas de contacto, organizaciones archivadas, proveedores, historial de roles, impersonaciones, registros internos, contabilidad, tesorería, justificantes, facturas, desactivar plazo, descargar mis datos, copia de datos, fuente de datos]
related: [core.panel.personal-data, core.panel.legal-pages, core.panel.manage-users, core.panel.roles-and-permissions]
conditions:
  permissions:
    all: [privacy.manage]
---
La política de privacidad promete guardar los datos personales solo el tiempo necesario. En la página **Privacidad** eliges esos plazos: el sitio y los módulos los siguen para anonimizar o borrar los datos cuando toca.

Está en el menú lateral, en **Sistema → Configuración → Privacidad**. Solo la abre la administración: el permiso **Gestionar la privacidad y los datos personales** no lo puede tener ningún otro rol.

## Los plazos

Cada plazo tiene un valor por defecto y un mínimo y un máximo. Si escribes un valor fuera de esos límites, no se guarda.

| Plazo | Por defecto | Mínimo | Máximo | ¿Se puede desactivar? |
|---|---|---|---|---|
| Anonimizar a los invitados tras la actividad | 90 días | 30 días | 730 días | Sí |
| Inactividad de una cuenta | 2 años | 1 año | 10 años | Sí |
| Antelación del aviso por inactividad | 30 días | 7 días | 90 días | No |
| Plazo de gracia de la baja | 14 días | 7 días | 30 días | No |
| Conservación de exsocios | 6 años | 1 año | 15 años | Sí |
| Registro de correos enviados | 90 días | 31 días | 730 días | No |
| Registro de cookies | 3 años | 1 año | 6 años | No |
| Personas de contacto de organizaciones archivadas | 2 años | 1 año | 6 años | No |
| Registro de peticiones de datos | 3 años | 1 año | 6 años | No |
| Registros internos de la administración | 3 años | 1 año | 6 años | Sí |
| Proveedores y justificantes de la contabilidad | 10 años | 6 años | 15 años | Sí |

- **Anonimizar a los invitados tras la actividad**: los datos de quien se apunta sin cuenta (nombre, email, teléfono) se anonimizan este tiempo después de que la actividad acabe o se cancele. Las plazas y las respuestas se quedan, a nombre de "Invitado/a".
- **Inactividad de una cuenta**: una cuenta que no se usa durante este tiempo se da de baja, siempre con un aviso antes. Nunca las de los socios actuales ni las que tienen algún rol además del básico. Lo explica **Cuentas que nadie usa**, más abajo. Es también el tiempo que se guardan las cuentas que desactivas en el panel: lo explica **Cuentas desactivadas desde el panel**.
- **Antelación del aviso por inactividad**: cuánto antes de esa baja se avisa a la cuenta, y cuánto antes de anonimizar una cuenta desactivada se avisa a la administración. Cambiarla no adelanta nada.
- **Plazo de gracia de la baja**: quien se da de baja deja de poder entrar al momento, pero sus datos esperan este tiempo antes de anonimizarse. Hasta entonces puede cancelar la baja desde el correo. El plazo se fija al pedir la baja: si lo cambias después, solo vale para las bajas nuevas.
- **Conservación de exsocios**: la ficha de quien deja de ser socio se bloquea y se anonimiza este tiempo después de la baja. Los periodos y las cuotas se conservan. El mismo plazo vale para otros datos de antiguos socios que guarde la web, como los nombres de antiguos cargos cuya cuenta se borró.
- **Registro de correos enviados**: la web apunta a quién envía cada correo, con su asunto y si llegó. Cada noche borra los que superan este tiempo. Los límites y las estadísticas de correo solo cuentan el mes en curso, así que no cambian.
- **Registro de cookies**: si el sitio usa el banner de cookies, guarda lo que eligió cada visitante para poder demostrarlo. Este tiempo empieza cuando la elección caduca, no cuando se da. Una elección que vale un año se guarda ese año y tres más.
- **Personas de contacto de organizaciones archivadas**: si el sitio lleva un registro de contactos, guarda el nombre, el cargo, el email, el teléfono y las notas de quien atiende a la asociación en otras organizaciones, como tiendas, proveedores o instituciones. Al archivar una organización, esos datos se borran este tiempo después de archivarla, de la última anotación de su historial o de la última persona añadida, lo que sea más reciente. También se quitan del historial y de los demás textos que nombran a esas personas. Si la organización se reactiva antes, no se borra nada. La organización y sus acuerdos se conservan. Si el sitio no lleva contactos, este plazo no hace nada.
- **Registro de peticiones de datos**: la web apunta cada copia de datos y cada borrado que hace la administración, para poder demostrar que atendió la petición. Guarda qué se hizo, cuándo, quién y una huella cifrada del email, nunca la dirección. Este tiempo empieza el día en que se atendió. Lo explica la guía **Atender peticiones de datos personales**.
- **Registros internos de la administración**: la web apunta lo que hace la administración: quién dio o quitó cada rol y qué administrador vio la web como otra cuenta, con su dirección IP y su navegador. Los módulos que llevan un registro de su propia administración siguen este mismo plazo. Cada noche se borran las entradas que lo superan, contando desde la fecha de cada una. Lo explica **Registros internos de la administración**, más abajo.
- **Proveedores y justificantes de la contabilidad**: si el sitio lleva la tesorería, cada noche se borran quién cobró o pagó, las notas y los justificantes de los ejercicios que superan este tiempo, contado desde que se aprueban sus cuentas. Lo explica **Proveedores y justificantes de la contabilidad**, más abajo.

Los plazos de años cuentan años de calendario: dos años después del 10 de marzo es el 10 de marzo, y dos años después de un 29 de febrero es el 28 de febrero.

Mientras nadie cambie nada, valen los valores por defecto. Cada sitio guarda los suyos.

## Cuentas que nadie usa

El sitio apunta cuándo se usó cada cuenta por última vez: al iniciar sesión y, como mucho, una vez al día mientras navega. Las cuentas que ya existían antes de que empezara a apuntarlo cuentan desde ese día, así que ninguna se queda inactiva de golpe. Una vez al día, por la mañana:

1. **Avisa** a las cuentas a las que les queda la **Antelación del aviso por inactividad**, con un correo que les pide iniciar sesión antes de una fecha.
2. **Da de baja** a las que ya recibieron ese aviso, no han vuelto a entrar y han cumplido la **Inactividad de una cuenta**. Es una baja como cualquier otra: la cuenta se desactiva, la persona recibe un enlace para recuperarla y sus datos se borran al acabar el **Plazo de gracia de la baja**.

El plazo cuenta siempre desde el último uso, nunca desde el aviso, y nadie se va sin haber tenido la antelación completa:

- Si acortas la **Inactividad de una cuenta** o la vuelves a activar, las cuentas que queden fuera reciben primero el aviso. Ninguna se da de baja esa noche.
- En cada pasada salen 100 correos como mucho, primero los de las bajas y después los avisos, para no gastar el límite de correos del sitio. Las demás cuentas esperan al día siguiente, y su baja se retrasa lo mismo que su aviso.
- Si el correo no sale, no cuenta como aviso y se vuelve a intentar al día siguiente.
- Si el correo rebota, o el sitio ya no puede saber qué ha sido de él, tampoco cuenta: la cuenta sigue activa y se la vuelve a avisar pasados unos 30 días de la fecha que decía el correo. Para enterarse de los rebotes, el sitio necesita los avisos de Amazon SES o de Resend. Con otro proveedor, un correo que sale cuenta como aviso.
- Si una cuenta avisada no se da de baja en los 30 días siguientes a su fecha, por ejemplo porque falla un módulo, el aviso caduca y se manda otro.
- Mientras el inicio de sesión del sitio esté cerrado, no se avisa ni se da de baja a nadie: no podrían entrar para conservar la cuenta. Al abrirlo de nuevo, los avisos empiezan desde el principio.

### Cómo se sabe quién es socio

Las cuentas de los socios actuales no se tocan. El sitio los reconoce por su rol y, si no lo tienen, por el registro del módulo de socios. Hay dos casos que conviene conocer:

- **El módulo de socios está activo, pero su versión no sabe decir quién es socio o falla al contestar.** Entonces el sitio no avisa ni da de baja a nadie, por si acaso, y lo apunta en el registro del servidor. Se arregla al actualizar el módulo.
- **El módulo de socios está deshabilitado, desinstalado, no arranca o no es compatible con la versión de la web.** El sitio recuerda que llevaba un registro de socios y, como no puede consultarlo, no avisa ni da de baja a nadie por falta de uso. Los avisos que ya se habían enviado dejan de valer: cuando se vuelva a saber quién es socio, se avisa otra vez desde el principio. Esta página lo dice arriba. Se arregla al habilitar o actualizar el módulo.

Si el sitio nunca ha llevado registro de socios, solo cuenta el rol.

### Si la asociación ya no lleva el registro en la web

1. Da el rol de socio a los socios que no lo tengan.
2. En el aviso de arriba, pulsa **Ya no llevamos registro de socios**.
3. Lee el diálogo, marca **Entiendo que las cuentas sin uso de socios que no tengan el rol se podrán dar de baja** y pulsa **Sí, ya no lo llevamos**.

Desde entonces solo cuenta el rol. El aviso solo sale mientras la **Inactividad de una cuenta** está activa.

### Qué recibe la administración

Cuando se desactiva alguna cuenta, no se ha podido o no consta que le haya llegado el aviso, la administración recibe un solo resumen de esa pasada, con cuántas son y nunca de quién. Cuando sus datos se borran, recibe otro si algún módulo ha conservado los suyos o hay algo que revisar a mano. Lo que puedes hacer está en la guía **Gestionar usuarios**.

## Cuentas desactivadas desde el panel

Una cuenta que desactiva la administración se guarda durante la **Inactividad de una cuenta**, contada desde el día en que se desactivó. Al acabar, el sitio la anonimiza y ya no se puede recuperar. No importa si es de un socio o si tiene más roles: ya no se usa.

- **Antes se avisa a la administración**, con la **Antelación del aviso por inactividad**: un solo aviso con cuántas son y desde qué día, nunca de quién. Desde ahí se puede conservar cualquiera, y su plazo vuelve a empezar. Está en la guía **Gestionar usuarios**.
- **Ninguna se anonimiza sin ese aviso completo**: tampoco si acortas el plazo, si lo vuelves a activar o si la cuenta llevaba años desactivada.
- **Si desactivas el plazo**, no se anonimiza ninguna. A partir de la siguiente revisión diaria, los avisos ya dados dejan de valer: cuando lo actives, se avisa de nuevo desde el principio.
- **Si el aviso no llega a nadie** (el correo no sale, rebota, está en pausa o nadie quiere recibirlo), las cuentas esperan y esta página lo dice arriba, con cuántas son. Se manda otro al día siguiente si el correo no salió, y a los 7 días si rebotó, y la antelación empieza de nuevo. Si la administración tiene los correos en pausa, el plazo espera a que termine: quita la pausa con **Reanudar ahora**, en la pestaña **Avisos** de los ajustes de la cuenta, o, si prefieres mantenerla, apaga el correo de **Bajas de cuentas** y deja encendida la campana. Revisa el envío de correos y los avisos de **Bajas de cuentas** en los ajustes de cuenta de quien administra el sitio.
- **Si falla un módulo** al borrar los datos de una cuenta, esa cuenta espera al día siguiente y la administración recibe un aviso. Las demás siguen.
- **Si queda algo por revisar a mano**, porque un módulo no puede saber de quién es, el aviso dice en qué apartado y en cuántas cuentas.

Las bajas que pide cada persona y las que son por falta de uso no siguen este plazo, sino el **Plazo de gracia de la baja**.

## Cambiar un plazo

Escribe el nuevo valor y pulsa **Guardar**. Solo se guarda lo que has cambiado. Si otra persona ha cambiado ese mismo plazo mientras tenías la página abierta, no se guarda nada: la página te avisa y muestra el valor actual para que decidas de nuevo. Pasa lo mismo si la web se ha actualizado mientras tanto y trae un plazo nuevo. El cambio vale desde ese momento: la próxima vez que el sitio revise los datos, usará el plazo nuevo. También vale ya en la política de privacidad que trae la web: el plazo que muestra cambia al instante, sin aviso previo a las personas. Si hace falta avisar, hazlo tú, y si tu sitio tiene un texto propio, revisa que diga lo mismo.

Alargar un plazo se guarda sin preguntar. **Acortarlo**, o volver a activar uno que estaba desactivado, abre un diálogo que dice qué plazo cambia y de cuánto a cuánto. Marca **Entiendo que los datos que queden fuera se perderán y no se podrán recuperar** y pulsa **Acortar y guardar** o, si lo vuelves a activar, **Volver a activar y guardar**.

> [!WARNING]
> Lo que quede fuera se anonimiza o se borra de golpe a partir de la siguiente revisión, que puede ser esa misma noche, y no se puede recuperar. Solo la **Inactividad de una cuenta** avisa antes: a cada persona o, si la cuenta está desactivada, a la administración. Por ejemplo, si bajas el **Registro de correos enviados** de 90 a 31 días, esa noche se borran los correos de más de 31 días.

Hay dos plazos que se acortan sin diálogo, porque no borran nada de lo que ya hay guardado: la **Antelación del aviso por inactividad** y el **Plazo de gracia de la baja**. Quien ya ha pedido la baja conserva la fecha que se le dio.

## Desactivar un plazo

Solo se pueden desactivar **Anonimizar a los invitados tras la actividad**, **Inactividad de una cuenta**, **Conservación de exsocios**, **Registros internos de la administración** y **Proveedores y justificantes de la contabilidad**. Los demás siempre están en marcha: unos protegen a la persona (el aviso y el plazo para arrepentirse), y los de los correos, las cookies, las personas de contacto y las peticiones de datos evitan guardar datos más tiempo del necesario.

1. Apaga **Activo** en el plazo.
2. Pulsa **Guardar**.
3. Lee el diálogo, marca **Entiendo que estos datos se guardarán sin plazo y asumo la responsabilidad** y pulsa **Desactivar y guardar**.

> [!WARNING]
> Con un plazo desactivado, esos datos se guardan sin límite de tiempo, y la responsabilidad es de quien lo desactiva. Revisa que la política de privacidad lo diga. Mientras siga desactivado, la página lo recuerda con un aviso arriba.

El valor que tenía el plazo se guarda: al volver a activarlo, empieza desde ese valor.

### No borrar nunca las fichas de exsocios

Si la asociación quiere conservar el nombre de todas las personas que han pasado por su libro de socios, desactiva **Conservación de exsocios**. Antes, ten en cuenta que:

- Guardas datos personales de quienes ya no son socios sin fecha de fin. La protección de datos pide no conservarlos más tiempo del necesario, así que la asociación tiene que poder justificar por qué lo hace.
- El mismo plazo vale para otros datos de antiguos socios que guarde la web, como los nombres de antiguos cargos cuya cuenta se borró. Tampoco se borrarán.
- Si alguien pide que se borren los suyos, hay que atenderlo igualmente.
- El módulo de socios tiene que estar actualizado. Con una versión que no entienda el plazo desactivado, no se podrá borrar la cuenta de quien tenga ficha de socio, actual o de baja.

> [!WARNING]
> Si lo vuelves a activar, esa misma noche se vacían las fichas de quienes dejaron de ser socios hace más tiempo que el plazo: pierden el nombre, los datos de contacto, la dirección, la fecha de nacimiento y las notas. También se borran los demás datos de antiguos socios que ya hayan cumplido el plazo, como los nombres de antiguos cargos cuya cuenta se borró. No se puede deshacer, y por eso también pide confirmación.

## Registros internos de la administración

El plazo tiene dos detalles que conviene conocer:

- **De un rol que la persona sigue teniendo se conserva la última entrada que lo explica**, aunque tenga más años. Así siempre se sabe quién se lo dio y cuándo. Cuando pierda el rol, esa entrada también se borrará.
- **Si la asociación reconoce a sus socios por el rol**, porque no usa el módulo de socios, el historial de roles es lo único que dice quién era socio en una fecha pasada. Lo que se borra ya no se sabe: en las cifras de esos años saldrá que no hay datos, nunca una cifra equivocada. Volver a alargar el plazo no recupera nada. Quién es socio hoy se sabe siempre.

Las impersonaciones cuentan desde que terminaron. Una que se quedó sin cierre, porque la sesión caducó, cuenta desde que empezó.

## Proveedores y justificantes de la contabilidad

Este plazo solo hace algo si el sitio lleva la tesorería.

**Se borran** el nombre de quien cobró o pagó, las notas de cada entrada y sus justificantes enteros: el fichero, el enlace, el NIF, el número y la fecha de la factura. También del historial de la tesorería. **Se conservan** los importes, las fechas, las partidas, los conceptos y las cuentas aprobadas, que no cambian.

El plazo empieza el día en que las cuentas del ejercicio se marcan como aprobadas en la web. Las entradas de un ejercicio sin aprobar no pierden nada. Algunas cosas esperan más:

- **Lo de una subvención**, con los demás gastos de su actividad, espera también a que esté cerrada y pase el mismo tiempo desde el fin de su plazo de justificación.
- **Lo de un préstamo, una fianza o dinero de otras personas** espera a que no quede nada por devolver.

De una entrada que ya se borró del libro solo queda su historial. Ahí el plazo cuenta desde cada cambio, aunque su ejercicio no esté aprobado o su subvención siga abierta. Solo espera lo escrito después de la última aprobación de cuentas, hasta la siguiente.

Si hay una inspección o un juicio, desactiva el plazo hasta que termine: mientras esté desactivado no se borra nada. Si se vuelve a comprobar una subvención ya cerrada, cambia su estado en la tesorería para que deje de estar cerrada. Si su actividad está archivada, antes hay que recuperarla.

### Cuántos años elegir

Ninguna ley da un número de años para todas las asociaciones. Confírmalo con vuestra gestoría, sobre todo si declaráis el impuesto de sociedades, recibís subvenciones o movéis mucho dinero.

- La Ley de Asociaciones obliga a llevar contabilidad, sin decir cuánto guardarla (artículo 14 de la Ley Orgánica 1/2002).
- Hacienda tiene cuatro años para revisar un impuesto, y diez para comprobar pérdidas o deducciones pendientes (artículos 66 y 66 bis de la Ley 58/2003).
- Los justificantes de una subvención se guardan mientras se puedan comprobar. La devolución prescribe a los cuatro años del fin de la justificación, y ese plazo se puede interrumpir (artículos 14 y 39 de la Ley 38/2003). Algunas convocatorias piden más tiempo.
- El Código de Comercio pide seis años a los empresarios (artículo 30). No está claro que obligue a cualquier asociación, y por eso el mínimo son seis.

> [!WARNING]
> Lo que se borra no se puede recuperar. Si acortas el plazo, esa misma noche se borran los datos de los ejercicios que ya lo superen.

## Historial de cambios

Debajo de los plazos, **Historial de cambios** muestra cada cambio, el más reciente primero: qué plazo, el valor antes y después ("Desactivado" si estaba o quedó desactivado), cuándo y quién lo hizo. En pantallas estrechas, el icono del ojo muestra todas las columnas de una fila.

## Si fallan las copias de "Descargar mis datos"

Cualquier persona puede descargar una copia de sus datos desde los ajustes de su cuenta. Si una parte de la web no puede dar los suyos, no se entrega ninguna copia, para no dar una incompleta que parezca entera.

Cuando pasa, esta página lo dice arriba, con la fecha de la última petición que falló por ese motivo y las **fuentes de datos** que fallan, por su nombre. Si no se puede saber el nombre, sale una clave como `game-tables.participants`: la primera parte es el módulo. Nunca dice de quién era la copia.

- Si nombra una fuente, actualiza ese módulo o avisa a quien lo mantiene. Mientras falle, nadie puede descargar sus datos y tampoco se puede anonimizar ninguna cuenta.
- Si dice que una copia **se paró mientras leía unos datos**, esa parte puede estar bien: lo normal es que una persona tenga ahí tantos datos que se agota la memoria o el tiempo. Los demás pueden seguir descargando los suyos. Avisa a quien administra el servidor.
- Si no nombra ninguna, mira en **Sistema → Errores** y avisa a quien administra el servidor: puede faltar espacio en el disco, estar parada la cola de trabajos o haberse acabado el tiempo al crear el archivo.

El aviso desaparece cuando esas personas consiguen su copia, o a los 7 días.

## Si la página no puede leer los plazos

Si los plazos guardados no se pueden leer, la página lo dice y no deja guardar. Mientras tanto, el sitio no anonimiza ni borra nada por plazo: nunca lo hace con un valor supuesto. Si el aviso no desaparece, avisa a quien administra el servidor.
