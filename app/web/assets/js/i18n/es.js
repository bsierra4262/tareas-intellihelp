// Español rioplatense (idioma por defecto). Mismas claves que en.js (lo verifica test/js/i18n.test.js).
export default {
  app: {
    nombre: 'Tareas IntelliHelp',
    cargando: 'Cargando…',
  },
  accion: {
    guardar: 'Guardar',
    cancelar: 'Cancelar',
    cerrar: 'Cerrar',
    editar: 'Editar',
    borrar: 'Borrar',
    agregar: 'Agregar',
    aceptar: 'Aceptar',
    reintentar: 'Reintentar',
    volver: 'Volver',
  },
  error: {
    generico: 'Algo salió mal. Probá de nuevo.',
    red: 'No hay conexión con el servidor.',
    sesionVencida: 'Tu sesión venció. Te llevamos a ingresar de nuevo.',
    sinPermiso: 'No tenés permiso para hacer esto.',
    noEncontrado: 'No encontramos lo que buscás.',
  },
  pantalla: {
    inicio: 'Inicio',
    misTarjetas: 'Mis tarjetas',
    buscar: 'Buscar',
    notificaciones: 'Notificaciones',
    perfil: 'Perfil',
    admin: 'Administración',
    noEncontrada: 'Esta página no existe.',
  },
  tarjeta: {
    vence: 'Vence el {fecha}',
    vencida: 'Venció el {fecha}',
    cantidad: {
      one: '{n} tarjeta',
      other: '{n} tarjetas',
    },
  },
  lista: {
    cantidad: {
      one: '{n} lista',
      other: '{n} listas',
    },
  },
};
