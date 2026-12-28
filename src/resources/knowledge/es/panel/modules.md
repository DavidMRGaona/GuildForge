---
id: core.panel.modules
title: Instalar, habilitar y configurar módulos
summary: Añade funciones a la web con módulos, como torneos o reservas, actívalos y ajusta sus opciones.
category: modules
audience: panel
order: 10
keywords: [módulos, módulo, instalar módulo, habilitar, activar módulo, deshabilitar, desactivar módulo, desinstalar, configurar módulo, ajustes del módulo, zip, extensiones, funciones nuevas]
related: [core.panel.updates, core.panel.maintenance, core.panel.roles-and-permissions]
conditions:
  permissions:
    any: [modules.manage, modules.configure]
---
Los módulos añaden funciones a la web, como torneos, partidas o reservas. Están en **Sistema → Módulos**.

Cada módulo sale en una tarjeta con su versión, su autor y sus dependencias. Usa **Todos**, **Habilitados** y **Deshabilitados** o el buscador para encontrar uno.

## Configurar un módulo

1. En la tarjeta de un módulo habilitado, pulsa **Configuración**.
2. Cambia sus opciones.
3. Guarda los cambios.

Si el módulo tiene una página propia de ajustes en **Sistema → Configuración**, el botón te lleva allí. Esa página pide el permiso de ajustes del propio módulo: si no lo tienes, el botón no sale. Si no la tiene, sus opciones se cambian en una página de **Módulos**.

Tus ajustes se conservan cuando el módulo se actualiza. Solo los módulos con opciones tienen este botón.

> [!TIP]
> Si solo puedes configurar módulos, **Configuración** es la única acción que verás, y solo en los módulos sin página propia de ajustes. Para los que la tienen necesitas además el permiso de ese módulo. Instalar, habilitar y deshabilitar necesita otro permiso.

## Habilitar o deshabilitar

- **Habilitar**: activa el módulo. La primera vez prepara sus datos. Si sale la marca **Incompatible**, no se puede habilitar: deja el ratón sobre el botón para ver por qué.
- **Deshabilitar**: lo apaga sin borrar nada. Sus datos siguen ahí para cuando lo vuelvas a habilitar. Si el módulo deja algo pendiente, o no se ha podido comprobar, antes te lo dice y te pide que lo confirmes.

Un módulo que otros necesitan sale con **Requerido por**: deshabilita antes los que dependen de él.

> [!IMPORTANT]
> Habilitar un módulo no da sus permisos a nadie. Después, en **Roles**, marca en la pestaña del módulo lo que debe poder hacer cada rol.

## Instalar o actualizar desde un archivo

1. Activa el modo mantenimiento.
2. Pulsa **Instalar / actualizar**, arriba a la derecha.
3. Sube el **Archivo ZIP** del módulo (hasta 50 MB).
4. Confirma con **Instalar / actualizar**.
5. Habilita el módulo si es nuevo y desactiva el modo mantenimiento.

**Descubrir** busca módulos que ya están en la instalación pero que aún no salen en la lista.

## Desinstalar

Solo se puede desinstalar un módulo deshabilitado.

1. Pulsa **Desinstalar** en su tarjeta.
2. Decide si marcas **Eliminar también los datos del módulo**. Si el módulo no va a volver, lo mejor es borrarlos.
3. Si el módulo avisa de que se pierde algo pendiente, léelo y marca **He leído el aviso y quiero eliminar los datos**. La casilla solo sale si vas a borrar los datos.
4. Pulsa **Sí, desinstalar**.

> [!WARNING]
> Desinstalar borra el módulo y sus archivos. Si marcas la casilla, también borra sus datos. No se puede deshacer.

### Si conservas los datos

Los datos personales que guardaba el módulo siguen en la web, pero nadie puede exportarlos ni borrarlos hasta que vuelvas a instalar y habilitar el módulo. Mientras tanto, la web nombra el módulo al exportar o borrar los datos de una persona, para que sepas que falta esa parte.

Para borrarlos más adelante:

1. Instala otra vez el módulo, mejor en la misma versión que tenías. No hace falta habilitarlo.
2. Pulsa **Desinstalar** y marca **Eliminar también los datos del módulo**.

Si el panel avisa de que no se ha borrado ninguna tabla, la web seguirá nombrando el módulo. Puede ser por dos motivos:

- **La versión que has instalado ya no sabe borrar las tablas antiguas.** Repite los pasos con la versión que tenías. No lo habilites solo para que deje de salir: las tablas seguirían ahí.
- **El módulo nunca tuvo tablas.** Instálalo, habilítalo, deshabilítalo y desinstálalo otra vez marcando la casilla.

### Si un módulo no se deja deshabilitar o desinstalar

Antes de hacerlo, el panel pregunta al módulo qué deja pendiente. Si el módulo está roto, la pregunta puede fallar y verás un error en lugar del diálogo.

1. Vuelve a intentarlo una vez, por si era algo pasajero.
2. Si pasa lo mismo, pide a quien administre el servidor que ejecute uno de estos comandos con el nombre del módulo. `php artisan module:list` muestra los nombres.

Para deshabilitarlo:

```
php artisan module:disable nombre-del-modulo --without-asking
```

Para desinstalarlo, cuando ya está deshabilitado:

```
php artisan module:uninstall nombre-del-modulo --without-asking
```

Este último conserva los datos y anota que pueden ser personales. Para borrarlos también hay que añadir `--delete-data`, y no se puede deshacer. Como no se le pregunta al módulo, no se sabe si dejaba algo pendiente.

[[action:filament.admin.pages.modules-page|Ver los módulos]]
