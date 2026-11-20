/**
 * Modal de confirmación de "Eliminar" para las pantallas de gestión de
 * plantillas oficiales. Sin dependencias nuevas: JS plano, igual que
 * theme.js. El formulario se envía como un POST real (con token CSRF ya
 * embebido en el HTML del modal) al hacer clic en "Confirmar
 * eliminación"; esta capa solo decide CUÁNDO mostrarlo y a qué versión
 * apunta, nunca intercepta ni simula el envío.
 */
(function () {
    'use strict';

    function abrirModal(modal) {
        modal.hidden = false;
    }

    function cerrarModal(modal) {
        modal.hidden = true;
    }

    document.addEventListener('DOMContentLoaded', function () {
        var modalEliminar = document.getElementById('modal-eliminar');

        if (modalEliminar) {
            configurarEliminacion(modalEliminar);
        }

        document.querySelectorAll('[data-modal-close]').forEach(function (boton) {
            boton.addEventListener('click', function () {
                var modal = boton.closest('.modal-overlay');

                if (modal) {
                    cerrarModal(modal);
                }
            });
        });

        document.querySelectorAll('.modal-overlay').forEach(function (overlay) {
            overlay.addEventListener('click', function (evento) {
                if (evento.target === overlay) {
                    cerrarModal(overlay);
                }
            });
        });

        document.addEventListener('keydown', function (evento) {
            if (evento.key !== 'Escape') {
                return;
            }

            document.querySelectorAll('.modal-overlay').forEach(function (overlay) {
                if (!overlay.hidden) {
                    cerrarModal(overlay);
                }
            });
        });
    });

    function configurarEliminacion(modal) {
        var descripcion = document.getElementById('eliminar-descripcion');
        var formulario = document.getElementById('form-eliminar');

        document.querySelectorAll('[data-delete-trigger]').forEach(function (boton) {
            boton.addEventListener('click', function () {
                var plantilla = boton.getAttribute('data-delete-plantilla');
                var version = boton.getAttribute('data-delete-version');

                descripcion.textContent = 'Va a eliminar definitivamente la versión "' + version
                    + '" de la plantilla "' + plantilla + '". Esta acción no se puede deshacer.';
                formulario.setAttribute('action', boton.getAttribute('data-delete-action'));

                abrirModal(modal);
            });
        });
    }
})();
