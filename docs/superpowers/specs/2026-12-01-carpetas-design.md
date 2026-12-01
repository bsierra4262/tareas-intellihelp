# Carpetas de proyectos en el menú lateral (diseño)

Fecha: 01/12/2026 · Aprobado por Brian ("Si", "copy paste de trello literal").

## Por qué
ITHOS crea un proyecto por mes ("Julio 2026", "Agosto 2026", …). El menú lateral los muestra sueltos y
ordenados por nombre (Agosto, Diciembre, Julio…). Brian quiere todo dentro de una carpeta "Tareas ITHOS",
con los meses en orden y los meses pasados plegados — y que se use igual que los espacios de trabajo del
menú lateral de Trello (bloque con flechita que se pliega/despliega, menú "…", mover).

## Objetivos
- Carpetas compartidas (todos ven las mismas) que agrupan proyectos en el menú lateral.
- Dentro de una carpeta: proyectos del más nuevo al más viejo (createdAt desc). El más nuevo desplegado,
  los demás plegados por defecto. Cada usuario puede plegar/desplegar carpetas y proyectos; se recuerda
  en su navegador (localStorage, con try/catch).
- Crear, renombrar, borrar carpeta; "Mover a carpeta…" / "Quitar de la carpeta" en el menú del proyecto.
- Un proyecto nuevo entra solo a la carpeta del proyecto anterior de su mismo creador (así los meses que
  crea ITHOS caen en "Tareas ITHOS" sin tocar ITHOS).

## No objetivos / anti-objetivos
- No cambia la API compatible con Planka (respuestas de /api/projects etc. iguales). Todo va bajo /api/x.
- No es "copiar Trello": comportamiento igual, estética IntelliHelp (paleta, tipografía e íconos actuales).
- Proyectos fuera de carpetas se ven como hoy (mismo orden: favoritos primero, luego por nombre).

## Decisiones
- Datos: `x_carpeta(id BIGINT UNSIGNED PK [nuevo_id], nombre VARCHAR(128), posicion DOUBLE, created_at,
  updated_at)` y `x_carpeta_proyecto(project_id PK, carpeta_id, created_at)`; migración 009.
  Borrar un proyecto borra su fila; borrar una carpeta deja sus proyectos sueltos.
- Permisos: crear/renombrar/borrar carpetas y ordenarlas: admin o projectOwner (rol global).
  Mover un proyecto: admin o manager de ese proyecto. Ver: una carpeta se lista si contiene al menos un
  proyecto visible para el usuario, o si el usuario puede administrar carpetas.
- API: `GET /api/x/folders` → `{items:[{id,name,position}], included:{projectFolders:[{projectId,folderId}]}}`
  (sólo proyectos visibles); `POST /api/x/folders {name, position?}`; `PATCH /api/x/folders/:id
  {name?, position?}`; `DELETE /api/x/folders/:id`; `PUT /api/x/projects/:id/folder {folderId|null}`.
  Ocultas de la doc pública como el resto de /api/x.
- Cambios en vivo: emitir al feed de cambios para que las otras pestañas se actualicen, siguiendo el
  patrón que ya usan las extensiones que emiten (si ninguna aplica, que el lateral recargue carpetas en el
  resync).
- Auto-ubicación: al crear un proyecto (POST /api/projects), si el proyecto anterior más reciente del mismo
  creador está en una carpeta, el nuevo va a esa carpeta.

## Lo que queda al implementador
Marcado, clases CSS y textos dentro de la estética actual; detalles de accesibilidad (aria-expanded,
teclado) al nivel del resto del lateral.
