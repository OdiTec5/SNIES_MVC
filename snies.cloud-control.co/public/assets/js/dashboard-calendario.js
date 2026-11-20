/**
 * Calendario institucional compacto del dashboard (Sprint "Dashboard
 * institucional"): navegación anterior/siguiente entre los meses ya
 * renderizados por el servidor (sin AJAX, sin librería nueva), más la
 * selección de un día para ver su evento y el botón de "ampliar".
 * Puramente de presentación: todas las fechas/eventos ya vienen
 * calculados desde PHP (`CalendarioInstitucionalService`), este script
 * solo muestra/oculta lo que ya está en el DOM.
 *
 * Petición del usuario ("que aparezca la resolución al darle clic"): un
 * día marcado con `data-evento-oficial` (31 jul / 31 ene) abre el modal
 * `#modal-resolucion-oficial` (mismo patrón `.modal-overlay` /
 * `[data-modal-close]` ya usado en `plantilla-gestion.js`, reimplementado
 * aquí de forma autónoma porque esa otra página no se carga en el
 * dashboard) en vez de solo actualizar el texto de selección.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var calendario = document.getElementById('calendario-institucional');

        if (!calendario) {
            return;
        }

        var meses = Array.prototype.slice.call(calendario.querySelectorAll('[data-calendar-month]'));
        var titulo = calendario.querySelector('[data-calendar-titulo]');
        var seleccion = calendario.querySelector('[data-calendar-seleccion]');
        var indiceActual = 0;

        meses.forEach(function (mes, indice) {
            if (!mes.hasAttribute('hidden')) {
                indiceActual = indice;
            }
        });

        function mostrar(indice) {
            if (meses.length === 0) {
                return;
            }

            indiceActual = (indice + meses.length) % meses.length;

            meses.forEach(function (mes, i) {
                mes.hidden = i !== indiceActual;
            });

            if (titulo) {
                titulo.textContent = meses[indiceActual].getAttribute('data-titulo') || '';
            }

            if (seleccion) {
                seleccion.textContent = 'Seleccione un día para ver sus eventos.';
            }
        }

        var botonAnterior = calendario.querySelector('[data-calendar-prev]');
        var botonSiguiente = calendario.querySelector('[data-calendar-next]');

        if (botonAnterior) {
            botonAnterior.addEventListener('click', function () {
                mostrar(indiceActual - 1);
            });
        }

        if (botonSiguiente) {
            botonSiguiente.addEventListener('click', function () {
                mostrar(indiceActual + 1);
            });
        }

        var modalResolucion = document.getElementById('modal-resolucion-oficial');

        function abrirModalResolucion() {
            if (modalResolucion) {
                modalResolucion.hidden = false;
            }
        }

        function cerrarModalResolucion() {
            if (modalResolucion) {
                modalResolucion.hidden = true;
            }
        }

        calendario.querySelectorAll('[data-evento-titulo]').forEach(function (dia) {
            dia.addEventListener('click', function () {
                if (dia.hasAttribute('data-evento-oficial')) {
                    abrirModalResolucion();

                    return;
                }

                if (seleccion) {
                    seleccion.textContent = dia.getAttribute('data-evento-titulo') || '';
                }
            });
        });

        if (modalResolucion) {
            modalResolucion.querySelectorAll('[data-modal-close]').forEach(function (boton) {
                boton.addEventListener('click', cerrarModalResolucion);
            });

            modalResolucion.addEventListener('click', function (evento) {
                if (evento.target === modalResolucion) {
                    cerrarModalResolucion();
                }
            });

            document.addEventListener('keydown', function (evento) {
                if (evento.key === 'Escape' && !modalResolucion.hidden) {
                    cerrarModalResolucion();
                }
            });
        }

        var botonAmpliar = calendario.querySelector('[data-calendar-expand]');

        if (botonAmpliar) {
            botonAmpliar.addEventListener('click', function () {
                calendario.classList.toggle('calendar--expandido');
            });
        }

        mostrar(indiceActual);
    });
})();
