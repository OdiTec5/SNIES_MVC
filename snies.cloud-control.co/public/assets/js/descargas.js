/**
 * Sprint 5: indicador global de descargas.
 *
 * Un único componente para todos los enlaces marcados con `data-descarga`.
 * Los enlaces conservan su href: sin JavaScript, con Ctrl/Cmd/Mayús/Alt +
 * clic o con clic central la descarga sigue siendo la nativa del navegador.
 *
 *   data-descarga            descarga supervisada: fetch a la MISMA ruta,
 *                            con lectura progresiva de la respuesta.
 *   data-descarga="nativa"   la descarga la gestiona el navegador; solo se
 *                            informa que se solicitó (p. ej. el maestro de
 *                            participantes, CSV en flujo sin longitud).
 *
 * Solo se atienden rutas internas de descarga conocidas (RUTAS), del mismo
 * origen. No se crean rutas ni tokens: la petición lleva la misma cookie de
 * sesión y pasa por los mismos controles de permisos del servidor.
 *
 * El porcentaje se muestra solo con un Content-Length fiable (sin
 * Content-Encoding) y bytes reales recibidos. Sin longitud fiable, el
 * indicador es indeterminado y se informa la cantidad recibida.
 */
(function () {
    'use strict';

    /** Máximo de bytes que el componente acumula en memoria (50 MiB). */
    var LIMITE_BYTES = 50 * 1024 * 1024;

    /** Rutas internas de descarga (sin el subdirectorio base). */
    var RUTAS = [
        /^\/plantillas\/versiones\/\d+\/descargar$/,
        /^\/cargas\/\d+\/descargar$/,
        /^\/cargas\/\d+\/prevalidacion\/descargar$/,
        /^\/cargas\/\d+\/prevalidaciones\/\d+\/descargar$/,
        /^\/participantes\/maestro\/descargar$/,
        /^\/manuales\/prevalidador$/,
        /^\/manuales\/(validacion|conceptos)\/descargar$/,
        /^\/normatividad\/resolucion-[123]\/descargar$/,
        /^\/tablas-referencia\/\d+\/descargar$/
    ];

    /** Rutas cuyo archivo genera el servidor en cada petición (Excel anotado). */
    var GENERADAS = /^\/cargas\/\d+\/prevalidacion(es\/\d+)?\/descargar$/;

    var REVOCAR_TRAS_MS = 60000;

    var MENSAJES_ERROR = {
        sesion: 'Su sesión expiró o no es válida. Recargue la página e inicie sesión nuevamente.',
        403: 'No tiene permisos para descargar este archivo.',
        404: 'El archivo solicitado no está disponible.',
        422: 'El archivo no se puede generar en el estado actual de la solicitud.',
        500: 'El servidor no pudo preparar el archivo. Intente nuevamente más tarde.',
        inesperada: 'El servidor no devolvió un archivo descargable. Recargue la página e intente nuevamente.',
        conexion: 'Se interrumpió la conexión antes de recibir el archivo completo. Intente nuevamente.',
        incompleta: 'El archivo se recibió incompleto. Intente nuevamente.'
    };

    var base = calcularBase();
    var ui = null;
    var actual = null;          // intento supervisado en curso o el último mostrado
    var estado = 'inactivo';
    var origen = null;          // control que abrió el indicador (para devolverle el foco)
    var urlsPendientes = [];

    if (base === null || !window.fetch || !window.AbortController || !window.URL || !URL.createObjectURL) {
        return; // Sin soporte: los enlaces siguen con su comportamiento nativo.
    }

    document.addEventListener('click', alHacerClic);
    window.addEventListener('keydown', alPulsarTecla, true);
    window.addEventListener('pagehide', function () {
        if (esActivo()) {
            actual.controlador.abort();
        }

        urlsPendientes.forEach(function (u) { URL.revokeObjectURL(u); });
        urlsPendientes = [];
    });

    // ---------- Selección de enlaces ----------

    function calcularBase() {
        var script = document.currentScript;
        var marca = '/assets/js/descargas.js';

        if (!script || !script.src) {
            return null;
        }

        var ruta = new URL(script.src, location.href).pathname;
        var i = ruta.lastIndexOf(marca);

        return i === -1 ? null : ruta.slice(0, i);
    }

    /** URL de una descarga interna autorizada, o null si el enlace no se administra. */
    function urlInterna(href) {
        var url;

        try {
            url = new URL(href, location.href);
        } catch (e) {
            return null;
        }

        if (url.origin !== location.origin || url.pathname.indexOf(base + '/') !== 0) {
            return null;
        }

        var ruta = url.pathname.slice(base.length);

        return RUTAS.some(function (r) { return r.test(ruta); }) ? url : null;
    }

    function alHacerClic(evento) {
        if (evento.defaultPrevented || evento.button !== 0
            || evento.ctrlKey || evento.metaKey || evento.shiftKey || evento.altKey) {
            return;
        }

        var enlace = evento.target && evento.target.closest ? evento.target.closest('a[data-descarga]') : null;
        var url = enlace ? urlInterna(enlace.href) : null;

        if (!url || (enlace.target && enlace.target !== '_self')) {
            return;
        }

        if (esActivo()) {
            evento.preventDefault();
            avisarEnCurso();

            return;
        }

        if (enlace.getAttribute('data-descarga') === 'nativa') {
            // El navegador sigue el href; aquí solo se informa.
            origen = enlace;
            mostrarNativa();

            return;
        }

        evento.preventDefault();
        origen = enlace;
        iniciar(url);
    }

    // ---------- Descarga supervisada ----------

    function esActivo() {
        return estado === 'preparando' || estado === 'descargando';
    }

    function iniciar(url) {
        var intento = {
            url: url,
            generada: GENERADAS.test(url.pathname.slice(base.length)),
            controlador: new AbortController(),
            partes: [],
            recibidos: 0,
            total: null,
            nombre: null,
            tipo: '',
            lector: null,
            motivo: null,
            pintado: false
        };

        actual = intento;
        marcarOrigen(true);
        mostrar('preparando');

        fetch(url.href, {
            credentials: 'same-origin',
            redirect: 'manual',
            cache: 'no-store',
            signal: intento.controlador.signal
        }).then(function (respuesta) {
            return recibir(intento, respuesta);
        }).catch(function (e) {
            if (intento !== actual || !esActivo()) {
                return;
            }

            descartar(intento);

            if (e && e.name === 'AbortError') {
                mostrar('cancelado');
            } else {
                fallar('conexion');
            }
        });
    }

    function recibir(intento, respuesta) {
        if (intento !== actual) {
            return null;
        }

        if (respuesta.type === 'opaqueredirect' || respuesta.status === 401) {
            return fallar('sesion', intento);
        }

        if (respuesta.status !== 200) {
            return fallar(MENSAJES_ERROR[respuesta.status] ? respuesta.status : 'otro', intento, respuesta.status);
        }

        var disposicion = respuesta.headers.get('Content-Disposition') || '';

        if (!/^\s*attachment\s*(;|$)/i.test(disposicion)) {
            return fallar('inesperada', intento);
        }

        intento.nombre = nombreDeArchivo(disposicion);
        intento.tipo = (respuesta.headers.get('Content-Type') || '').split(';')[0].trim();
        intento.total = longitudFiable(respuesta.headers);

        if (intento.total !== null && intento.total > LIMITE_BYTES) {
            // Se conoce antes de leer el cuerpo: no se acumula ningún byte.
            return exceder(intento, false);
        }

        if (!respuesta.body || !respuesta.body.getReader) {
            return exceder(intento, false, true);
        }

        intento.lector = respuesta.body.getReader();
        mostrar('descargando');

        return leer(intento);
    }

    function leer(intento) {
        return intento.lector.read().then(function (paso) {
            if (intento !== actual || !esActivo()) {
                return null;
            }

            if (paso.done) {
                if (intento.total !== null && intento.recibidos !== intento.total) {
                    return fallar('incompleta', intento);
                }

                return entregar(intento);
            }

            var bloque = paso.value;

            if (intento.recibidos + bloque.byteLength > LIMITE_BYTES) {
                return exceder(intento, true);
            }

            intento.partes.push(bloque);
            intento.recibidos += bloque.byteLength;

            if (intento.total !== null && intento.recibidos > intento.total) {
                intento.total = null; // La longitud declarada no era fiable.
            }

            programarPintado(intento);

            return leer(intento);
        });
    }

    /** Content-Length solo si es un entero y no hay compresión que lo haga incomparable. */
    function longitudFiable(cabeceras) {
        var longitud = cabeceras.get('Content-Length');
        var codificacion = (cabeceras.get('Content-Encoding') || '').trim().toLowerCase();

        if (longitud === null || !/^\d+$/.test(longitud.trim()) || (codificacion !== '' && codificacion !== 'identity')) {
            return null;
        }

        return parseInt(longitud, 10);
    }

    function entregar(intento) {
        var blob = new Blob(intento.partes, intento.tipo ? { type: intento.tipo } : {});
        var direccion = URL.createObjectURL(blob);
        var ancla = document.createElement('a');

        intento.partes = [];
        intento.lector = null;
        ancla.href = direccion;
        ancla.download = intento.nombre;
        ancla.hidden = true;
        document.body.appendChild(ancla);
        ancla.click();
        ancla.remove();

        urlsPendientes.push(direccion);
        setTimeout(function () {
            URL.revokeObjectURL(direccion);
            urlsPendientes = urlsPendientes.filter(function (u) { return u !== direccion; });
        }, REVOCAR_TRAS_MS);

        marcarOrigen(false);
        mostrar('entregado');

        return null;
    }

    function exceder(intento, parcial, sinFlujo) {
        descartar(intento);
        intento.motivo = sinFlujo ? 'sinFlujo' : (parcial ? 'parcial' : 'declarado');
        mostrar('excedido');

        return null;
    }

    function fallar(causa, intento, codigo) {
        intento = intento || actual;
        descartar(intento);
        intento.motivo = causa;
        intento.codigo = codigo || null;
        mostrar('error');

        return null;
    }

    function cancelar() {
        if (!esActivo()) {
            return;
        }

        descartar(actual);
        mostrar('cancelado');
    }

    /** Libera el flujo y los bloques acumulados del intento. */
    function descartar(intento) {
        if (intento.lector) {
            intento.lector.cancel().catch(function () {});
            intento.lector = null;
        }

        intento.controlador.abort();
        intento.partes = [];
        marcarOrigen(false);
    }

    function continuarNativa() {
        var ancla = document.createElement('a');

        ancla.href = actual.url.href;
        ancla.hidden = true;
        document.body.appendChild(ancla);
        ancla.click(); // Sin data-descarga: este clic no lo vuelve a interceptar el componente.
        ancla.remove();
        mostrarNativa();
    }

    function marcarOrigen(ocupado) {
        if (!origen) {
            return;
        }

        if (ocupado) {
            origen.setAttribute('aria-disabled', 'true');
        } else {
            origen.removeAttribute('aria-disabled');
        }
    }

    // ---------- Nombre de archivo ----------

    /** Nombre de Content-Disposition (filename* tiene prioridad), saneado. */
    function nombreDeArchivo(disposicion) {
        var nombre = null;
        var extendido = /filename\*\s*=\s*([^']*)'[^']*'([^;]+)/i.exec(disposicion);
        var simple = /filename\s*=\s*(?:"((?:[^"\\]|\\.)*)"|([^;]+))/i.exec(disposicion);

        if (extendido && /^utf-8$/i.test(extendido[1].trim())) {
            try {
                nombre = decodeURIComponent(extendido[2].trim());
            } catch (e) {
                nombre = null;
            }
        }

        if (nombre === null && simple) {
            nombre = simple[1] !== undefined ? simple[1].replace(/\\(.)/g, '$1') : simple[2].trim();
        }

        return sanearNombre(nombre);
    }

    function sanearNombre(nombre) {
        var limpio = String(nombre || '').split(/[\\/]/).pop();

        limpio = limpio.replace(/[\u0000-\u001f\u007f<>:"|?*]/g, '_').replace(/^[\s.]+|[\s.]+$/g, '');

        if (limpio.length > 180) {
            var punto = limpio.lastIndexOf('.');
            var ext = punto > 0 && limpio.length - punto <= 10 ? limpio.slice(punto) : '';

            limpio = limpio.slice(0, 180 - ext.length) + ext;
        }

        return limpio !== '' ? limpio : 'descarga';
    }

    // ---------- Interfaz ----------

    function crearInterfaz() {
        var capa = elemento('div', 'descarga-overlay');
        var dialogo = elemento('div', 'modal modal--sm descarga');
        var cabecera = elemento('div', 'modal__header');
        var cuerpo = elemento('div', 'modal__body');

        capa.hidden = true;
        dialogo.setAttribute('role', 'dialog');
        dialogo.setAttribute('aria-modal', 'true');
        dialogo.setAttribute('aria-labelledby', 'descarga-titulo');
        dialogo.setAttribute('aria-describedby', 'descarga-mensaje');
        dialogo.tabIndex = -1;

        var titulo = elemento('h2', 'modal__title');
        titulo.id = 'descarga-titulo';

        var archivo = elemento('p', 'descarga__archivo');
        var barra = elemento('progress', 'descarga__barra');
        barra.max = 100;
        barra.setAttribute('aria-labelledby', 'descarga-titulo');

        var cantidad = elemento('p', 'descarga__cantidad');
        var mensaje = elemento('p', 'descarga__mensaje');
        mensaje.id = 'descarga-mensaje';

        var aviso = elemento('p', 'descarga__aviso');
        aviso.hidden = true;

        var anuncio = elemento('div', 'descarga__anuncio');
        anuncio.setAttribute('aria-live', 'polite');
        anuncio.setAttribute('aria-atomic', 'true');

        var pie = elemento('div', 'modal__footer');

        cabecera.appendChild(titulo);
        [archivo, barra, cantidad, mensaje, aviso, anuncio].forEach(function (n) { cuerpo.appendChild(n); });
        [cabecera, cuerpo, pie].forEach(function (n) { dialogo.appendChild(n); });
        capa.appendChild(dialogo);
        document.body.appendChild(capa);

        return {
            capa: capa, dialogo: dialogo, titulo: titulo, archivo: archivo, barra: barra,
            cantidad: cantidad, mensaje: mensaje, aviso: aviso, anuncio: anuncio, pie: pie
        };
    }

    function elemento(etiqueta, clase) {
        var n = document.createElement(etiqueta);
        n.className = clase;

        return n;
    }

    function boton(texto, clase, accion) {
        var b = elemento('button', 'btn ' + clase);
        b.type = 'button';
        b.textContent = texto;
        b.addEventListener('click', accion);

        return b;
    }

    function mostrarNativa() {
        actual = null;
        mostrar('nativa');
    }

    function mostrar(nuevo) {
        var abierto;
        var t;

        ui = ui || crearInterfaz();
        abierto = !ui.capa.hidden;
        estado = nuevo;
        t = textos(nuevo);

        ui.titulo.textContent = t.titulo;
        ui.mensaje.textContent = t.mensaje;
        ui.mensaje.hidden = t.mensaje === '';
        ui.aviso.hidden = true;
        ui.aviso.textContent = '';
        ui.dialogo.setAttribute('data-estado', nuevo);
        ui.dialogo.setAttribute('aria-busy', esActivo() ? 'true' : 'false');

        var nombre = actual && actual.nombre ? actual.nombre : '';
        ui.archivo.hidden = nombre === '';
        ui.archivo.textContent = nombre;

        ui.barra.hidden = !(nuevo === 'preparando' || nuevo === 'descargando' || nuevo === 'entregado');
        pintarProgreso();

        ui.pie.textContent = '';
        t.botones.forEach(function (b) { ui.pie.appendChild(b); });

        anunciar(t.mensaje === '' ? t.titulo + '.' : t.titulo + '. ' + t.mensaje);

        if (!abierto) {
            ui.capa.hidden = false;
            ui.dialogo.focus();
        } else if (!ui.dialogo.contains(document.activeElement)) {
            ui.dialogo.focus();
        }
    }

    function textos(nuevo) {
        var cerrar = boton('Cerrar', 'btn-primary', cerrarIndicador);
        var reintentar = function () {
            return boton('Reintentar', 'btn-secondary', function () { iniciar(actual.url); });
        };
        var limite = formatoBytes(LIMITE_BYTES);

        switch (nuevo) {
        case 'preparando':
            return {
                titulo: 'Preparando archivo',
                mensaje: 'El servidor está preparando su archivo. Por favor, no cierre esta ventana.',
                botones: [boton('Cancelar descarga', 'btn-secondary', cancelar)]
            };
        case 'descargando':
            return {
                titulo: 'Descargando archivo',
                mensaje: 'Recibiendo el archivo desde el servidor. Puede cancelar con el botón o la tecla Escape.',
                botones: [boton('Cancelar descarga', 'btn-secondary', cancelar)]
            };
        case 'entregado':
            return {
                titulo: 'Descarga completada',
                mensaje: '', // Solo nombre y cantidad recibida.
                botones: [cerrar]
            };
        case 'cancelado':
            return {
                titulo: 'Descarga cancelada',
                mensaje: 'Se detuvo la transferencia en este navegador. Si el servidor ya estaba preparando el '
                    + 'archivo, es posible que termine de procesarlo.',
                botones: [reintentar(), cerrar]
            };
        case 'excedido':
            return {
                titulo: actual.motivo === 'sinFlujo' ? 'Descarga supervisada no disponible' : 'Archivo demasiado grande',
                mensaje: (actual.motivo === 'sinFlujo'
                    ? 'Este navegador no permite supervisar el progreso de la descarga.'
                    : 'El archivo supera el tamaño admitido para la descarga supervisada (' + limite + ').')
                    + ' Puede continuar con la descarga directa del navegador, que mostrará su avance en el '
                    + 'gestor de descargas.'
                    + (actual.generada ? ' El servidor volverá a generar el archivo, lo que puede tardar.' : ''),
                botones: [boton('Continuar con descarga directa', 'btn-primary', continuarNativa),
                    boton('Cerrar', 'btn-secondary', cerrarIndicador)]
            };
        case 'nativa':
            return {
                titulo: 'Descarga solicitada al navegador',
                mensaje: 'El navegador gestiona esta descarga directamente. Consulte su gestor de descargas para '
                    + 'ver el avance. Cerrar este aviso no cancela la descarga.',
                botones: [cerrar]
            };
        default:
            return {
                titulo: 'No se pudo completar la descarga',
                mensaje: actual.motivo === 'otro'
                    ? 'El servidor respondió de forma inesperada (código ' + actual.codigo + '). Intente nuevamente.'
                    : MENSAJES_ERROR[actual.motivo],
                botones: actual.motivo === 'sesion'
                    ? [boton('Recargar página', 'btn-primary', function () { location.reload(); }),
                        boton('Cerrar', 'btn-secondary', cerrarIndicador)]
                    : [reintentar(), cerrar]
            };
        }
    }

    function programarPintado(intento) {
        if (intento.pintado) {
            return;
        }

        intento.pintado = true;
        window.requestAnimationFrame(function () {
            intento.pintado = false;

            if (intento === actual && estado === 'descargando') {
                pintarProgreso();
            }
        });
    }

    function pintarProgreso() {
        var a = actual;
        var texto = '';

        if (estado === 'descargando' && a && a.total) {
            var pct = Math.floor(a.recibidos * 100 / a.total);
            ui.barra.value = pct;
            texto = formatoBytes(a.recibidos) + ' de ' + formatoBytes(a.total) + ' (' + pct + ' %)';
        } else if (estado === 'entregado') {
            ui.barra.value = 100;
            texto = formatoBytes(a.recibidos) + ' recibidos';
        } else {
            ui.barra.removeAttribute('value'); // Indeterminado.

            if (estado === 'descargando' && a) {
                texto = formatoBytes(a.recibidos) + ' recibidos';
            }
        }

        ui.cantidad.hidden = texto === '';
        ui.cantidad.textContent = texto;
    }

    function formatoBytes(n) {
        if (n < 1024) {
            return n + ' B';
        }

        var kb = n / 1024;

        if (kb < 1024) {
            return kb.toLocaleString('es-CO', { maximumFractionDigits: 0 }) + ' KB';
        }

        return (kb / 1024).toLocaleString('es-CO', { maximumFractionDigits: 1 }) + ' MB';
    }

    function anunciar(texto) {
        // Solo cambios de estado; nunca por cada bloque recibido.
        ui.anuncio.textContent = '';
        window.setTimeout(function () { ui.anuncio.textContent = texto; }, 50);
    }

    function avisarEnCurso() {
        ui.aviso.textContent = 'Ya hay una descarga en curso. Espere a que termine o cancélela antes de iniciar otra.';
        ui.aviso.hidden = false;
        anunciar(ui.aviso.textContent);
        ui.dialogo.focus();
    }

    function cerrarIndicador() {
        if (esActivo() || !ui) {
            return;
        }

        ui.capa.hidden = true;
        estado = 'inactivo';

        if (origen && document.contains(origen)) {
            origen.focus();
        }

        origen = null;
    }

    function alPulsarTecla(evento) {
        if (!ui || ui.capa.hidden) {
            return;
        }

        if (evento.key === 'Escape') {
            evento.preventDefault();
            evento.stopPropagation(); // Que no cierre también otros modales de la página.

            if (esActivo()) {
                cancelar();
            } else {
                cerrarIndicador();
            }

            return;
        }

        if (evento.key === 'Tab') {
            var botones = ui.pie.querySelectorAll('button');
            var primero = botones[0];
            var ultimo = botones[botones.length - 1];

            if (!primero) {
                return;
            }

            if (evento.shiftKey && (document.activeElement === primero || document.activeElement === ui.dialogo)) {
                evento.preventDefault();
                ultimo.focus();
            } else if (!evento.shiftKey && (document.activeElement === ultimo || !ui.dialogo.contains(document.activeElement))) {
                evento.preventDefault();
                primero.focus();
            }
        }
    }
})();
