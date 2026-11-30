// Perfil (/perfil): avatar, datos, idioma, tema, avisos (Task 17) y, sólo para administradores, la clave de API.
// Los datos de identidad de usuarios de ITHub (SSO) vienen bloqueados por el servidor (lockedFieldNames) y se
// muestran de sólo lectura. La clave de API se ve una única vez, al generarla: nunca se guarda en el navegador.
import { pedir, subir } from '../nucleo/api.js';
import { h, icono } from '../nucleo/dom.js';
import { t, iniciarIdioma } from '../nucleo/i18n.js';
import { avisar } from '../nucleo/avisos.js';
import { elegirTema, temaElegido } from '../nucleo/tema.js';
import { avatar } from '../componentes/avatar.js';
import { abrirModal } from '../componentes/modal.js';
import { confirmar } from '../componentes/confirmar.js';
import { montarAjustes } from './notificaciones.js';

const enc = encodeURIComponent;
const LADO_MAXIMO = 512; // px del avatar subido
const BYTES_MAXIMOS_ORIGEN = 25 * 1024 * 1024; // imagen de origen: más que esto ni se intenta decodificar
const IDIOMAS_API = { es: 'es-ES', en: 'en-US' };

// ---------------------------------------------------------------------------------------------------- puro

/** Cuadrado central de una imagen w×h: `{sx, sy, lado, destino}` (destino = lado final, máx. 512), o null. */
export function cuadradoCentral(w, hAlto) {
  if (!(w > 0) || !(hAlto > 0)) return null;
  const lado = Math.min(w, hAlto);
  return { sx: Math.floor((w - lado) / 2), sy: Math.floor((hAlto - lado) / 2), lado, destino: Math.min(lado, LADO_MAXIMO) };
}

/** Campos que no se editan: los que bloquea el servidor (usuarios de ITHub) y el correo, que nunca se edita acá. */
export function camposBloqueados(usuario) {
  const lista = new Set(usuario?.lockedFieldNames ?? []);
  return { name: lista.has('name'), username: lista.has('username'), password: lista.has('password'), email: true };
}

/** Texto recortado o null si queda vacío (la API no acepta cadenas vacías en teléfono y organización). */
export function aNuloSiVacio(valor) {
  const v = String(valor ?? '').trim();
  return v === '' ? null : v;
}

/** 'es' | 'en' → código que acepta la API. */
export function codigoIdioma(idioma) {
  return IDIOMAS_API[idioma] ?? IDIOMAS_API.es;
}

/** ¿El usuario parece el de ITHOS (la integración)? Sólo sirve para reforzar el aviso; el aviso general va siempre. */
export function pareceIthos(usuario) {
  return [usuario?.username, usuario?.name, usuario?.email].some((v) => /ithos/i.test(String(v ?? '')));
}

/** Formato de usuario que acepta el servidor (api/usuarios.php regla_username): 3 a 32, letras y números con un . o _ suelto en medio. */
export function usernameValido(v) {
  const x = String(v ?? '');
  return x.length >= 3 && x.length <= 32 && /^[a-zA-Z0-9]+((_|\.)?[a-zA-Z0-9])*$/.test(x);
}

/** Mensaje para un error al guardar datos del usuario. `traducir` = t. */
export function mensajeErrorUsuario(e, traducir = t) {
  const m = String(e?.message ?? '');
  if (e?.status === 409 && /username/i.test(m)) return traducir('perfil.usuarioEnUso');
  if (e?.status === 403 && /current password/i.test(m)) return traducir('perfil.contrasenaMal');
  return traducir('perfil.errorGuardar');
}

// ---------------------------------------------------------------------------------------------------- clave de API

/** Copia `texto` al portapapeles; false si el navegador no deja. */
async function copiar(texto) {
  try {
    await navigator.clipboard.writeText(texto);
    return true;
  } catch {
    return false;
  }
}

/** Muestra la clave recién generada, una sola vez. Se vuelve a pedir sólo regenerando. */
function mostrarClave(clave) {
  const campo = h('input', {
    type: 'text', id: 'clave-api-valor', class: 'clave__valor', value: clave, readOnly: true, autocomplete: 'off',
    spellcheck: false, 'aria-label': t('clave.campo'),
  });
  campo.addEventListener('focus', () => campo.select());
  const boton = h('button', { type: 'button', class: 'boton boton--primario clave__copiar' }, icono('copy'), t('clave.copiar'));
  boton.addEventListener('click', async () => {
    campo.select();
    if (await copiar(clave)) {
      copiada = true;
      boton.replaceChildren(icono('check'), t('clave.copiada'));
      avisar(t('clave.copiadaAviso'));
    } else {
      avisar(t('clave.errorCopiar'), { tipo: 'error' });
    }
  });
  let copiada = false;
  const modal = abrirModal({
    titulo: t('clave.modalTitulo'),
    ancho: 'chico',
    enfocar: campo,
    cerrarFuera: false, // un clic de más afuera no puede tirar la única vez que se ve la clave
    antesDeCerrar: () => copiada || confirmar(t('clave.yaCopiaste'), { peligro: true, titulo: t('clave.modalTitulo'), aceptar: t('clave.cerrarIgual') }),
    contenido: [
      h('p', { class: 'clave__texto' }, t('clave.modalTexto')),
      h('div', { class: 'clave__fila' }, campo, boton),
      h('p', { class: 'clave__aviso', role: 'note' }, icono('triangle-alert'), t('clave.aviso')),
      h('div', { class: 'modal__acciones' }, h('button', { type: 'button', class: 'boton', onClick: () => modal.cerrar() }, t('clave.listo'))),
    ],
    alCerrar: () => { campo.value = ''; },
  });
}

/**
 * Genera (o regenera, con confirmación de peligro) la clave de API de `usuario` y la muestra una vez.
 * Sólo la puede pedir un administrador (el servidor da 404 al resto). Devuelve el usuario actualizado o null.
 */
export async function generarClave(usuario, { store } = {}) {
  const nombre = usuario.name || usuario.username || usuario.email || '';
  const tiene = !!usuario.apiKeyPrefix;
  if (tiene) {
    const ok = await confirmar(t(pareceIthos(usuario) ? 'clave.confirmarIthos' : 'clave.confirmar', { nombre }), {
      peligro: true, titulo: t('clave.regenerar'), aceptar: t('clave.confirmarBoton'),
    });
    if (!ok) return null;
  }
  try {
    const r = await pedir('POST', `/api/users/${enc(String(usuario.id))}/api-key`);
    const clave = r?.included?.apiKey;
    if (!clave) throw new Error('sin clave');
    if (r.item) store?.upsert('users', r.item);
    mostrarClave(clave);
    return r.item ?? null;
  } catch (e) {
    console.error(e);
    avisar(t('clave.error'), { tipo: 'error' });
    return null;
  }
}

/** Bloque "Clave de API" de `usuario` (para Perfil, y para el detalle de Administración). */
export function bloqueClave(usuario, { store }) {
  const estado = h('p', { class: 'clave__estado' });
  const boton = h('button', { type: 'button', class: 'boton', onClick: async () => {
    boton.disabled = true;
    const nuevo = await generarClave(usuario, { store }); // generarClave ya hizo store.upsert
    if (nuevo) {
      Object.assign(usuario, nuevo);
      pintar();
    }
    boton.disabled = false;
  } });
  const ithos = h('p', { class: 'clave__aviso clave__aviso--fuerte', role: 'note' }, icono('triangle-alert'), t('clave.avisoIthos'));
  function pintar() {
    const tiene = !!usuario.apiKeyPrefix;
    estado.textContent = tiene ? t('clave.existe', { prefijo: usuario.apiKeyPrefix }) : t('clave.sin');
    boton.replaceChildren(icono('key'), t(tiene ? 'clave.regenerar' : 'clave.generar'));
    boton.classList.toggle('boton--peligro', tiene);
    ithos.hidden = !(tiene && pareceIthos(usuario));
  }
  pintar();
  return h('section', { class: 'perfil__bloque', 'aria-labelledby': 'clave-titulo' },
    h('h2', { class: 'perfil__subtitulo', id: 'clave-titulo' }, t('clave.titulo')),
    h('p', { class: 'perfil__ayuda' }, t('clave.texto')),
    estado,
    h('p', { class: 'clave__aviso', role: 'note' }, icono('triangle-alert'), t('clave.aviso')),
    ithos,
    h('div', { class: 'perfil__acciones' }, boton));
}

// ---------------------------------------------------------------------------------------------------- avatar

/** Recorta la imagen en cuadrado (canvas) y devuelve el Blob listo para subir. */
async function recortarAvatar(archivo) {
  const imagen = await createImageBitmap(archivo);
  try {
    const c = cuadradoCentral(imagen.width, imagen.height);
    if (!c) throw new Error('imagen vacía');
    const lienzo = document.createElement('canvas');
    lienzo.width = c.destino;
    lienzo.height = c.destino;
    const ctx = lienzo.getContext('2d');
    ctx.drawImage(imagen, c.sx, c.sy, c.lado, c.lado, 0, 0, c.destino, c.destino);
    const conAlfa = /png|gif|webp|svg/.test(archivo.type);
    const tipo = conAlfa ? 'image/png' : 'image/jpeg';
    const blob = await new Promise((ok) => lienzo.toBlob(ok, tipo, 0.9));
    if (!blob) throw new Error('no se pudo recortar');
    return { blob, nombre: conAlfa ? 'avatar.png' : 'avatar.jpg' };
  } finally {
    imagen.close?.();
  }
}

/** Actualiza la foto de la barra superior (el marco no se vuelve a armar al cambiar el avatar). */
function refrescarBarra(usuario) {
  const boton = document.querySelector('.barra__cuenta');
  if (!boton) return;
  boton.replaceChildren(avatar(usuario, { tamano: 'mediano' }));
  boton.setAttribute('aria-label', t('shell.cuenta', { nombre: usuario.name ?? usuario.username ?? '' }));
}

// ---------------------------------------------------------------------------------------------------- pantalla

function campoTexto({ id, etiqueta, valor, bloqueado = false, ayuda = null, tipo = 'text', maximo = 128, autocomplete = 'off' }) {
  const idAyuda = ayuda || bloqueado ? `${id}-ayuda` : null;
  const input = h('input', {
    id, type: tipo, value: valor ?? '', readOnly: bloqueado, maxLength: maximo, autocomplete,
    'aria-describedby': idAyuda,
  });
  const caja = h('div', { class: ['perfil__campo', bloqueado && 'perfil__campo--bloqueado'] },
    h('label', { htmlFor: id }, etiqueta),
    input,
    idAyuda ? h('p', { class: 'perfil__ayuda', id: idAyuda }, bloqueado ? (ayuda ?? t('perfil.bloqueado')) : ayuda) : null);
  return { caja, input };
}

/** /perfil */
export function montar(contenedor, ruta, contexto) {
  const { store, sesion } = contexto;
  const yo = () => store.estado.users.get(String(sesion.usuario.id)) ?? sesion.usuario;
  const usuario = yo();
  const bloq = camposBloqueados(usuario);
  const url = `/api/users/${enc(String(usuario.id))}`;
  const idioma = String(usuario.language ?? '').toLowerCase().startsWith('en') ? 'en' : 'es';

  function aplicarUsuario(item) {
    if (!item) return;
    store.upsert('users', item);
    Object.assign(sesion.usuario, item);
    refrescarBarra(sesion.usuario);
  }

  // --- avatar
  const fotoCaja = h('div', { class: 'perfil__foto' });
  const archivo = h('input', { type: 'file', accept: 'image/*', class: 'perfil__archivo', id: 'perfil-avatar-archivo', tabIndex: -1, 'aria-hidden': 'true' });
  const botonSubir = h('button', { type: 'button', class: 'boton', onClick: () => archivo.click() }, icono('upload'), t('perfil.avatarSubir'));
  const botonQuitar = h('button', { type: 'button', class: 'boton', onClick: quitarAvatar }, icono('trash-2'), t('perfil.avatarQuitar'));
  function pintarFoto() {
    const u = yo();
    fotoCaja.replaceChildren(avatar(u, { tamano: 'grande', etiqueta: t('perfil.avatar') }));
    botonQuitar.hidden = !u.avatar;
  }
  async function conAvatarOcupado(trabajo) {
    botonSubir.disabled = true;
    botonQuitar.disabled = true;
    try { await trabajo(); } finally { botonSubir.disabled = false; botonQuitar.disabled = false; }
  }
  archivo.addEventListener('change', () => {
    const elegido = archivo.files?.[0];
    archivo.value = '';
    if (!elegido) return;
    if (!elegido.type.startsWith('image/')) { avisar(t('perfil.avatarNoImagen'), { tipo: 'error' }); return; }
    if (elegido.size > BYTES_MAXIMOS_ORIGEN) { avisar(t('perfil.avatarGrande'), { tipo: 'error' }); return; }
    conAvatarOcupado(async () => {
      try {
        const { blob, nombre } = await recortarAvatar(elegido);
        if (sesion.maxSubida && blob.size > sesion.maxSubida) { avisar(t('perfil.avatarGrande'), { tipo: 'error' }); return; }
        const datos = new FormData();
        datos.append('file', blob, nombre);
        const r = await subir(`${url}/avatar`, datos);
        aplicarUsuario(r.item);
        pintarFoto();
        avisar(t('perfil.avatarGuardado'));
      } catch (e) {
        console.error(e);
        avisar(t('perfil.avatarError'), { tipo: 'error' });
      }
    });
  });
  async function quitarAvatar() {
    await conAvatarOcupado(async () => {
      try {
        const r = await pedir('PATCH', url, { avatar: null });
        aplicarUsuario(r.item);
        pintarFoto();
        avisar(t('perfil.avatarQuitado'));
      } catch (e) {
        console.error(e);
        avisar(t('perfil.errorGuardar'), { tipo: 'error' });
      }
    });
  }
  pintarFoto();

  // --- datos
  const nombre = campoTexto({ id: 'perfil-nombre', etiqueta: t('perfil.nombre'), valor: usuario.name, bloqueado: bloq.name, autocomplete: 'name' });
  const nombreUsuario = campoTexto({
    id: 'perfil-usuario', etiqueta: t('perfil.usuario'), valor: usuario.username, bloqueado: bloq.username,
    ayuda: bloq.username ? null : t('perfil.usuarioAyuda'), maximo: 32, autocomplete: 'username',
  });
  const clave = campoTexto({
    id: 'perfil-contrasena', etiqueta: t('perfil.contrasenaActual'), valor: '', tipo: 'password',
    ayuda: t('perfil.contrasenaActualAyuda'), maximo: 256, autocomplete: 'current-password',
  });
  clave.caja.hidden = true;
  nombreUsuario.input.addEventListener('input', () => {
    clave.caja.hidden = bloq.username || nombreUsuario.input.value.trim().toLowerCase() === String(usuario.username ?? '').toLowerCase();
  });
  const correo = campoTexto({ id: 'perfil-correo', etiqueta: t('perfil.email'), valor: usuario.email, bloqueado: true, ayuda: t('perfil.emailAyuda'), tipo: 'email', maximo: 255 });
  const telefono = campoTexto({ id: 'perfil-telefono', etiqueta: t('perfil.telefono'), valor: usuario.phone, autocomplete: 'tel' });
  const organizacion = campoTexto({ id: 'perfil-organizacion', etiqueta: t('perfil.organizacion'), valor: usuario.organization, autocomplete: 'organization' });

  const selectIdioma = h('select', { id: 'perfil-idioma' },
    ['es', 'en'].map((v) => h('option', { value: v, selected: v === idioma }, t(`idioma.${v}`))));

  const guardar = h('button', { type: 'submit', class: 'boton boton--primario' }, t('perfil.guardar'));
  const formulario = h('form', { class: 'perfil__formulario', noValidate: true },
    nombre.caja, nombreUsuario.caja, clave.caja, correo.caja, telefono.caja, organizacion.caja,
    h('div', { class: 'perfil__campo' }, h('label', { htmlFor: 'perfil-idioma' }, t('perfil.idioma')), selectIdioma),
    h('div', { class: 'perfil__acciones' }, guardar));

  formulario.addEventListener('submit', async (e) => {
    e.preventDefault();
    const actual = yo();
    const cambios = {};
    if (!bloq.name) {
      const n = nombre.input.value.trim();
      if (n === '') { nombre.input.focus(); avisar(t('perfil.errorGuardar'), { tipo: 'error' }); return; }
      if (n !== (actual.name ?? '')) cambios.name = n;
    }
    const tel = aNuloSiVacio(telefono.input.value);
    if (tel !== (actual.phone ?? null)) cambios.phone = tel;
    const org = aNuloSiVacio(organizacion.input.value);
    if (org !== (actual.organization ?? null)) cambios.organization = org;
    const nuevoUsuario = nombreUsuario.input.value.trim().toLowerCase();
    const cambiaUsuario = !bloq.username && nuevoUsuario !== '' && nuevoUsuario !== String(actual.username ?? '').toLowerCase();
    if (cambiaUsuario && !usernameValido(nuevoUsuario)) {
      nombreUsuario.input.focus();
      avisar(t('perfil.usuarioInvalido'), { tipo: 'error' });
      return;
    }
    const nuevoIdioma = selectIdioma.value;
    const cambiaIdioma = nuevoIdioma !== idioma;
    if (cambiaIdioma) cambios.language = codigoIdioma(nuevoIdioma);
    if (!Object.keys(cambios).length && !cambiaUsuario) { avisar(t('perfil.guardado')); return; }

    guardar.disabled = true;
    let usuarioGuardado = false;
    try {
      // El usuario va primero: es lo que verifica la contraseña actual. Si falla, no se manda nada más.
      if (cambiaUsuario) {
        const cuerpo = { username: nuevoUsuario };
        if (clave.input.value) cuerpo.currentPassword = clave.input.value;
        aplicarUsuario((await pedir('PATCH', `${url}/username`, cuerpo)).item);
        usuarioGuardado = true;
        clave.input.value = '';
        clave.caja.hidden = true;
      }
      if (Object.keys(cambios).length) aplicarUsuario((await pedir('PATCH', url, cambios)).item);
      avisar(t('perfil.guardado'));
      if (cambiaIdioma) {
        // El idioma se lee al arrancar (lo manda el servidor): se recarga con el nuevo.
        iniciarIdioma(nuevoIdioma);
        location.reload();
      }
    } catch (err) {
      console.error(err);
      // Se dice qué parte quedó guardada y cuál no.
      avisar(`${mensajeErrorUsuario(err)} ${t(usuarioGuardado ? 'perfil.soloUsuario' : 'perfil.nadaGuardado')}`, { tipo: 'error' });
    } finally {
      guardar.disabled = false;
    }
  });

  // --- tema
  const temas = h('fieldset', { class: 'perfil__temas' }, h('legend', { class: 'perfil__subtitulo' }, t('perfil.tema')),
    ...['claro', 'oscuro', 'sistema'].map((v) => {
      const id = `perfil-tema-${v}`;
      const radio = h('input', {
        type: 'radio', name: 'perfil-tema', id, value: v, class: 'ajuste__radio', checked: temaElegido() === v,
        onChange: () => elegirTema(v).catch(() => avisar(t('tema.errorGuardar'), { tipo: 'error' })),
      });
      return h('div', { class: 'ajuste' }, radio, h('label', { htmlFor: id, class: 'ajuste__texto' }, t(`tema.${v}`)));
    }));

  // --- avisos (Task 17) y clave de API (sólo administradores)
  const ajustes = h('div', { class: 'perfil__ajustes' });
  const desmontarAjustes = montarAjustes(ajustes, contexto);
  const esAdmin = usuario.role === 'admin';

  contenedor.append(h('div', { class: 'pagina perfil' },
    h('header', {}, h('h1', { class: 'pagina__titulo' }, t('pantalla.perfil')), h('p', { class: 'pagina__texto' }, t('perfil.bajada'))),
    h('section', { class: 'perfil__bloque', 'aria-labelledby': 'perfil-datos' },
      h('h2', { class: 'perfil__subtitulo', id: 'perfil-datos' }, t('perfil.datos')),
      h('div', { class: 'perfil__avatar' }, fotoCaja,
        h('div', { class: 'perfil__avatar-acciones' }, h('div', { class: 'perfil__acciones' }, botonSubir, botonQuitar, archivo),
          h('p', { class: 'perfil__ayuda' }, t('perfil.avatarAyuda')))),
      formulario),
    h('section', { class: 'perfil__bloque', 'aria-labelledby': 'perfil-apariencia' },
      h('h2', { class: 'perfil__subtitulo', id: 'perfil-apariencia' }, t('perfil.apariencia')), temas),
    h('div', { class: 'perfil__bloque' }, ajustes),
    esAdmin ? bloqueClave(yo(), { store }) : null));

  // Otro cambio del usuario (otra pestaña, otro admin): la foto se actualiza; los campos que se están editando no se tocan.
  let fotoVista = yo().avatar?.url ?? null;
  const quitar = store.suscribir(() => {
    const url = yo().avatar?.url ?? null;
    if (url === fotoVista) return;
    fotoVista = url;
    pintarFoto();
  });
  return () => { quitar(); desmontarAjustes(); };
}
