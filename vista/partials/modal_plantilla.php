<?php
/**
 * Modal de confirmación de "Eliminar" para las pantallas de gestión de
 * plantillas oficiales (catálogo admin y lista de versiones). Se incluye
 * una sola vez por página; los botones que lo abren usan atributos
 * `data-delete-*` (ver public/assets/js/plantilla-gestion.js), así que
 * esta vista no necesita saber cuántos botones lo activan ni a qué
 * versión corresponde cada uno.
 */
?>
<div class="modal-overlay" id="modal-eliminar" hidden>
    <div class="modal modal--sm" role="dialog" aria-modal="true" aria-labelledby="modal-eliminar-titulo">
        <div class="modal__header">
            <h2 class="modal__title" id="modal-eliminar-titulo">Eliminar versión</h2>
            <button type="button" class="modal__close" data-modal-close aria-label="Cerrar">&times;</button>
        </div>
        <div class="modal__body">
            <p id="eliminar-descripcion"></p>
            <p class="helper-text">
                Si la versión tiene cargas de usuarios asociadas, el sistema no la eliminará: deberá
                desactivarla en su lugar desde el botón "Desactivar".
            </p>
        </div>
        <div class="modal__footer">
            <button type="button" class="btn btn-secondary" data-modal-close>Cancelar</button>
            <form method="post" id="form-eliminar">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-danger">Confirmar eliminación</button>
            </form>
        </div>
    </div>
</div>

<script src="<?= e(url('assets/js/plantilla-gestion.js')) ?>" defer></script>
