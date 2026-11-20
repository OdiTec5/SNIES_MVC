/**
 * Menú lateral "recogido" (franja angosta de solo iconos) / expandido.
 * Preferencia puramente visual, guardada en localStorage del navegador
 * (nunca en el servidor) — mismo patrón que theme.js: se aplica de
 * inmediato, antes de que el usuario pueda interactuar, para evitar un
 * parpadeo del ancho correcto al cargar la página.
 */
(function () {
    'use strict';

    var STORAGE_KEY = 'snies_mvc_sidebar_collapsed';
    var root = document.documentElement;

    function leerPreferencia() {
        try {
            return localStorage.getItem(STORAGE_KEY) === '1';
        } catch (e) {
            return false;
        }
    }

    function guardarPreferencia(colapsado) {
        try {
            if (colapsado) {
                localStorage.setItem(STORAGE_KEY, '1');
            } else {
                localStorage.removeItem(STORAGE_KEY);
            }
        } catch (e) {
            // localStorage no disponible (navegación privada, etc.): el
            // estado elegido sigue aplicándose en esta carga, solo no persiste.
        }
    }

    function aplicar(colapsado) {
        root.classList.toggle('sidebar-collapsed', colapsado);
    }

    // Aplicar de inmediato (antes de que el usuario pueda interactuar).
    aplicar(leerPreferencia());

    document.addEventListener('DOMContentLoaded', function () {
        var boton = document.querySelector('[data-sidebar-toggle]');

        if (!boton) {
            return;
        }

        boton.addEventListener('click', function () {
            var colapsado = !root.classList.contains('sidebar-collapsed');

            aplicar(colapsado);
            guardarPreferencia(colapsado);
        });

        // Un grupo desplegable (Mensajería/Configuración) no tiene espacio
        // para mostrar su submenú mientras el menú está recogido: en ese
        // caso, en vez de intentar desplegarlo sin texto visible, se
        // expande el menú completo y se abre el grupo.
        document.querySelectorAll('.app-sidebar__group > summary').forEach(function (summary) {
            summary.addEventListener('click', function (evento) {
                if (!root.classList.contains('sidebar-collapsed')) {
                    return;
                }

                evento.preventDefault();
                aplicar(false);
                guardarPreferencia(false);

                var detalle = summary.closest('details');

                if (detalle) {
                    detalle.open = true;
                }
            });
        });
    });
})();
