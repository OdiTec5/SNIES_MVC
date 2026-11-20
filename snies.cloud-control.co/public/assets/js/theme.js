/**
 * Selector de tema Claro / Oscuro / Automático.
 * Preferencia puramente visual, guardada en localStorage del navegador
 * (nunca en el servidor): "light" | "dark" | ausente (= automático,
 * sigue prefers-color-scheme vía CSS sin necesitar JS para aplicarse).
 */
(function () {
    'use strict';

    var STORAGE_KEY = 'snies_mvc_theme';
    var root = document.documentElement;

    function leerPreferencia() {
        try {
            var valor = localStorage.getItem(STORAGE_KEY);

            return (valor === 'light' || valor === 'dark') ? valor : 'auto';
        } catch (e) {
            return 'auto';
        }
    }

    function guardarPreferencia(preferencia) {
        try {
            if (preferencia === 'auto') {
                localStorage.removeItem(STORAGE_KEY);
            } else {
                localStorage.setItem(STORAGE_KEY, preferencia);
            }
        } catch (e) {
            // localStorage no disponible (navegación privada, etc.): el
            // tema elegido sigue aplicándose en esta carga, solo no persiste.
        }
    }

    function aplicarPreferencia(preferencia) {
        if (preferencia === 'light' || preferencia === 'dark') {
            root.setAttribute('data-theme', preferencia);
        } else {
            root.removeAttribute('data-theme');
        }
    }

    // Aplicar de inmediato (antes de que el usuario pueda interactuar).
    aplicarPreferencia(leerPreferencia());

    document.addEventListener('DOMContentLoaded', function () {
        var botones = document.querySelectorAll('[data-theme-choice]');

        if (botones.length === 0) {
            return;
        }

        function marcarActivo(preferencia) {
            botones.forEach(function (boton) {
                boton.classList.toggle(
                    'is-active',
                    boton.getAttribute('data-theme-choice') === preferencia
                );
            });
        }

        marcarActivo(leerPreferencia());

        botones.forEach(function (boton) {
            boton.addEventListener('click', function () {
                var elegido = boton.getAttribute('data-theme-choice');

                guardarPreferencia(elegido);
                aplicarPreferencia(elegido);
                marcarActivo(elegido);
            });
        });
    });
})();
