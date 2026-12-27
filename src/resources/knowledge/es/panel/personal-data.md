---
id: core.panel.personal-data
title: Atender peticiones de datos personales
summary: Busca los datos de una persona por su email, tenga cuenta o no, descarga una copia para ella o bórralos, y mira qué peticiones se han atendido.
category: users-and-roles
audience: panel
order: 15
keywords: [datos personales, protección de datos, rgpd, gdpr, lopd, lopdgdd, derecho de acceso, portabilidad, supresión, derecho al olvido, borrar datos, borrar cuenta, anonimizar, exportar datos, copia de datos, descargar datos, invitados, persona sin cuenta, petición, solicitud, aepd, registro de peticiones, email compartido]
related: [core.panel.privacy, core.panel.manage-users, core.panel.legal-pages]
conditions:
  permissions:
    all: [privacy.manage]
---
Cualquier persona puede pedir a la asociación una copia de sus datos o que se borren, aunque nunca haya tenido cuenta. Hay **un mes** para contestar. En la página **Datos personales** atiendes esas peticiones.

Está en el menú lateral, en **Personas → Datos personales**. Solo la abre la administración: el permiso **Gestionar la privacidad y los datos personales** no lo puede tener ningún otro rol.

Quien tiene cuenta puede hacerlo sin ayuda desde los ajustes de su cuenta, con **Descargar mis datos** y **Darme de baja**. Esta página es para el resto y para quien no puede entrar en su cuenta.

> [!WARNING]
> Antes de nada, comprueba que la petición es de esa persona. Lo más fácil es que te escriba desde el mismo email que vas a buscar. Si escribe desde otro, contesta al que vas a buscar y espera su respuesta.

## Buscar a la persona

1. Escribe su email completo y pulsa **Buscar**. También puedes entrar desde la ficha de un usuario, con el botón **Datos personales**.
2. Lee el primer aviso, que dice de quién son los datos:
   - **Es el email verificado de una cuenta**: salen los datos de la cuenta y los que dejó con ese email sin iniciar sesión.
   - **Ninguna cuenta ha verificado este email**: salen solo los que se guardaron con ese email, por ejemplo de alguien que se apuntó como invitado.
   - **Solo los datos de la cuenta**: has entrado desde la ficha de una cuenta con el email sin verificar. Lo guardado con ese email no se incluye, porque nada demuestra que sea suyo.
3. Mira **Dónde hay datos**: cada parte de la web con lo que guarda. La página dice cuánto hay, nunca qué.

Si otra cuenta tiene ese email sin confirmar, la página la nombra y no incluye sus datos.

Si la persona ha usado varios emails, búscalos uno a uno, también los antiguos. La web no guarda las direcciones que tuvo antes una cuenta.

## Descargar una copia

1. Pulsa **Descargar una copia**.
2. Deja marcada **Avisar a la persona por correo**, salvo que haya un motivo para no hacerlo, como un requerimiento de un juzgado. Así, si alguien ha pedido los datos en su nombre, se entera.
3. Escribe tu contraseña y, si tienes el doble factor activo, un código.

Se descarga un archivo ZIP, igual que el de **Descargar mis datos**: una página para leer y los mismos datos en JSON. En el servidor no queda ninguna copia.

Si la persona ha enviado archivos a la web, van dentro mientras la copia no pase de 20 MB. Los que no caben salen en la página con su nombre y su tamaño, y un aviso te dice cuántos son. Si la persona los quiere, envíaselos aparte. Si tiene cuenta, también puede pedir la copia desde sus ajustes, donde caben hasta 200 MB de archivos.

Por ahora la copia no lleva la foto de perfil, el banner ni el texto y las imágenes de las propuestas. Si la persona los pide, envíaselos aparte.

Envíala solo a la persona a la que pertenece y borra después el archivo de tu dispositivo.

## Borrar los datos

1. Pulsa **Borrar los datos** o, si es una cuenta, **Borrar la cuenta y sus datos**.
2. Lee el diálogo. Dice qué se borra, qué se conserva, por qué y hasta cuándo. Si pone **Al menos hasta el**, todavía no se sabe la fecha exacta: por ejemplo, porque la persona sigue siendo socia.
3. Si la persona ha escrito artículos, elige si pasan a otra cuenta o se quedan con el nombre anónimo.
4. Escribe tu contraseña, y un código si tienes el doble factor activo. Marca la casilla y pulsa **Borrar para siempre**.

> [!WARNING]
> No se puede deshacer. Una cuenta se cierra y se anonimiza al momento, sin el plazo para arrepentirse que tiene quien se da de baja por su cuenta.

Si la cuenta tiene el email sin verificar, el borrado no incluye lo que se guardara con ese email sin iniciar sesión. Búscalo antes aparte o apúntalo, porque después de borrar la cuenta ya no lo verás.

Si algo cambia mientras tienes el diálogo abierto, no se borra nada y la página te lo dice. Ábrelo de nuevo y vuelve a leerlo.

No puedes borrar tu propia cuenta desde aquí, ni la última cuenta de administración.

Al terminar, la página te da un texto con lo que se ha hecho y lo que se conserva. **Cópialo para contestar a la persona**, porque no se le envía ningún correo: uno nuevo volvería a guardar su dirección. El texto desaparece al salir de la página.

## Cuando no se sabe de quién es algo

A veces varias personas comparten un email, como en una familia. Entonces el módulo no entrega ni borra nada.

Otras veces solo hay dudas con una parte, como un teléfono escrito junto a los de otras personas. Entonces se borra todo lo demás, y el diálogo lo pone en **Se borra todo menos una parte**. Aclara esa parte antes de borrar, porque después puede que ya no se encuentre.

Si la página dice **Pendiente de revisar**, la petición todavía no está atendida del todo. Busca a la persona en ese módulo y aclara de quién es cada ficha, por ejemplo corrigiendo el email de las demás. Después repite la búsqueda aquí.

Lo que pone después de **Solo para ti** te dice qué se ha encontrado y dónde se aclara. La persona no lo ve en ningún sitio.

Algunos módulos aún no usan ese aviso y lo cuentan como algo que se conserva. Lee siempre el motivo.

## Los módulos que no están activos

Un módulo desactivado, o desinstalado sin borrar sus datos, puede guardar datos de la persona que esta página no ve. Los nombra antes de descargar y de borrar. Actívalos primero si puedes, sobre todo antes de borrar una cuenta: después su email ya no estará y no se podrán encontrar.

Si una parte de la web falla, no se descarga ni se borra nada, y la página dice cuál es. Avisa a quien administra el servidor.

Si la página da un error al buscar, descargar o borrar, vuelve a entrar. Cuando pone **La web se paró al consultar datos personales**, dice en qué parte estaba. Suele pasar si una persona tiene muchísimos datos ahí. Avisa a quien administra el servidor y dile qué parte es. El aviso se quita solo a los siete días.

## Peticiones atendidas

La tabla de abajo muestra cada copia descargada y cada borrado: qué se hizo, con quién, qué quedó, cuándo y quién lo hizo. También salen aquí las cuentas anonimizadas desde **Personas → Usuarios**.

Sirve para demostrar que se atendió una petición, así que se conserva aunque se borre todo lo demás. No guarda el email, solo una huella cifrada. Si alguien reclama, busca su email: la tabla muestra lo que se hizo con esa dirección.

Cada línea se borra sola pasado el plazo **Registro de peticiones de datos**, que eliges en **Sistema → Configuración → Privacidad**.

[[action:filament.admin.pages.datos-personales|Ir a datos personales]]
