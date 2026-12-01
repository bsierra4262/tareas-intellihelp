// Llamadas a /api/* con la cookie de sesión. Toda escritura lleva X-CSRF-Token (el token vive sólo en memoria).
// 401, o 403 por CSRF (otra pestaña ingresó de nuevo y rotó la sesión, ruling P14) = sesión vencida:
// se avisa a `alNoAutorizado` (guarda borradores y vuelve a ingresar) y la llamada falla con ErrorApi.
// Cada respuesta trae X-Tareas-Version (la huella de los assets del servidor): si difiere de la de esta página hubo
// un deploy, y se avisa una vez a `alVersionNueva(nueva)` (pwa/registro.js ofrece recargar).

const MENSAJE_CSRF = 'CSRF token missing or invalid';

export class ErrorApi extends Error {
  /** `problems`: los del 400 E_MISSING_OR_INVALID_PARAMS (qué campo falló), si vinieron; si no, []. */
  constructor(message, status, code = null, problems = []) {
    super(message);
    this.name = 'ErrorApi';
    this.status = status;
    this.code = code;
    this.problems = problems;
  }
}

let config = { csrf: '', alNoAutorizado: null, version: null, alVersionNueva: null };
let sesionAvisada = false; // varias llamadas que fallan juntas avisan una sola vez
let versionAvisada = null; // la versión nueva ya avisada (cada respuesta la trae: se avisa una vez)

export function configurarApi({ csrf = '', alNoAutorizado = null, version = null, alVersionNueva = null } = {}) {
  config = { csrf, alNoAutorizado, version, alVersionNueva };
  sesionAvisada = false;
  versionAvisada = null;
}

/** Compara el X-Tareas-Version de una respuesta con la versión de esta página. */
function revisarVersion(delServidor) {
  if (!delServidor || !config.version || delServidor === config.version || delServidor === versionAvisada) return;
  versionAvisada = delServidor;
  try { config.alVersionNueva?.(delServidor); } catch (e) { console.error(e); }
}

const esLectura = (metodo) => metodo === 'GET' || metodo === 'HEAD';

function sesionVencida(status, cuerpo) {
  return status === 401 || (status === 403 && cuerpo?.message === MENSAJE_CSRF);
}

/** Interpreta status + texto de respuesta: devuelve el objeto o tira ErrorApi. */
function resolver(status, texto) {
  let cuerpo = {};
  if (texto) {
    try { cuerpo = JSON.parse(texto); } catch { cuerpo = null; }
  }
  if (status >= 200 && status < 300) {
    if (cuerpo === null) throw new ErrorApi('Invalid JSON response', status, 'E_RESPUESTA');
    return cuerpo;
  }
  if (sesionVencida(status, cuerpo) && !sesionAvisada) {
    sesionAvisada = true;
    try { config.alNoAutorizado?.(); } catch (e) { console.error(e); }
  }
  const problemas = Array.isArray(cuerpo?.problems) ? cuerpo.problems.filter((p) => typeof p === 'string') : [];
  throw new ErrorApi(cuerpo?.message || `HTTP ${status}`, status, cuerpo?.code ?? null, problemas);
}

/** Pide `ruta` a la API y devuelve el JSON. `senal` (AbortSignal) cancela; el AbortError se propaga tal cual. */
export async function pedir(metodo, ruta, cuerpo = undefined, { senal } = {}) {
  metodo = metodo.toUpperCase();
  const headers = { Accept: 'application/json' };
  if (!esLectura(metodo)) headers['X-CSRF-Token'] = config.csrf;
  if (cuerpo !== undefined) headers['Content-Type'] = 'application/json';
  let res;
  try {
    res = await fetch(ruta, {
      method: metodo,
      headers,
      body: cuerpo === undefined ? undefined : JSON.stringify(cuerpo),
      credentials: 'same-origin',
      signal: senal,
    });
  } catch (e) {
    if (e?.name === 'AbortError') throw e;
    throw new ErrorApi(e?.message || 'Network error', 0, 'E_RED');
  }
  revisarVersion(res.headers?.get?.('X-Tareas-Version'));
  return resolver(res.status, await res.text());
}

/** POST multipart con progreso (adjuntos, avatares, fondos). `alProgreso(fraccion 0..1)`. */
export function subir(ruta, formData, alProgreso = null) {
  return new Promise((ok, falla) => {
    const xhr = new XMLHttpRequest();
    xhr.open('POST', ruta);
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.setRequestHeader('X-CSRF-Token', config.csrf);
    if (alProgreso) {
      xhr.upload.addEventListener('progress', (e) => { if (e.lengthComputable) alProgreso(e.loaded / e.total); });
    }
    xhr.addEventListener('load', () => {
      revisarVersion(xhr.getResponseHeader('X-Tareas-Version'));
      try { ok(resolver(xhr.status, xhr.responseText)); } catch (e) { falla(e); }
    });
    xhr.addEventListener('error', () => falla(new ErrorApi('Network error', 0, 'E_RED')));
    xhr.addEventListener('abort', () => falla(new DOMException('Upload aborted', 'AbortError')));
    xhr.send(formData);
  });
}
