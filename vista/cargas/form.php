<?php
/** @var array<int,array<string,mixed>> $versiones */
/** @var array<int,array<string,mixed>> $periodos */
/** @var array<int,array<string,mixed>> $dependencias */
/** @var int $dependenciaUsuario */
/** @var array<string,mixed> $valores */
/** @var array<string,string> $errores */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Nueva carga — Prevalidador SNIES/HECAA</title>
</head>
<body>
    <p><a href="<?= e(url('cargas')) ?>">&larr; Mis cargas</a></p>
    <h1>Nueva carga</h1>

    <form method="post" action="<?= e(url('cargas')) ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>

        <p>
            <label>Plantilla y versión<br>
                <select name="plantilla_version_id" required>
                    <option value="">-- Seleccione --</option>
                    <?php foreach ($versiones as $version): ?>
                        <option value="<?= (int) $version['id'] ?>"
                            <?= ((int) ($valores['plantilla_version_id'] ?? 0) === (int) $version['id']) ? 'selected' : '' ?>>
                            <?= e($version['plantilla_nombre']) ?> — v<?= e($version['version']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if (isset($errores['plantilla_version_id'])): ?>
                <br><span role="alert"><?= e($errores['plantilla_version_id']) ?></span>
            <?php endif; ?>
        </p>

        <p>
            <label>Período<br>
                <select name="periodo_id" required>
                    <option value="">-- Seleccione --</option>
                    <?php foreach ($periodos as $periodo): ?>
                        <option value="<?= (int) $periodo['id'] ?>"
                            <?= ((int) ($valores['periodo_id'] ?? 0) === (int) $periodo['id']) ? 'selected' : '' ?>>
                            <?= e($periodo['nombre']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if (isset($errores['periodo_id'])): ?>
                <br><span role="alert"><?= e($errores['periodo_id']) ?></span>
            <?php endif; ?>
        </p>

        <p>
            <label>Dependencia<br>
                <select name="dependencia_id" required>
                    <option value="">-- Seleccione --</option>
                    <?php foreach ($dependencias as $dependencia): ?>
                        <?php
                        $seleccionada = (int) ($valores['dependencia_id'] ?? $dependenciaUsuario) === (int) $dependencia['id'];
                        ?>
                        <option value="<?= (int) $dependencia['id'] ?>" <?= $seleccionada ? 'selected' : '' ?>>
                            <?= e($dependencia['nombre']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if (isset($errores['dependencia_id'])): ?>
                <br><span role="alert"><?= e($errores['dependencia_id']) ?></span>
            <?php endif; ?>
        </p>

        <p>
            <label>Archivo (.xlsx o .xls)<br>
                <input type="file" name="archivo" accept=".xlsx,.xls" required>
            </label>
            <?php if (isset($errores['archivo'])): ?>
                <br><span role="alert"><?= e($errores['archivo']) ?></span>
            <?php endif; ?>
        </p>

        <button type="submit">Subir carga</button>
    </form>
</body>
</html>
