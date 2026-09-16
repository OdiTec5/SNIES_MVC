<?php
/** @var array{id:int,nombre:string,email:string} $user */
/** @var array<int,array{nombre:string,slug:string}> $roles */
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Panel — Prevalidador SNIES/HECAA</title>
</head>
<body>
    <h1>Panel</h1>

    <p><strong>Nombre:</strong> <?= e($user['nombre']) ?></p>
    <p><strong>Correo:</strong> <?= e($user['email']) ?></p>
    <p>
        <strong>Rol(es):</strong>
        <?= $roles === [] ? 'Sin roles asignados' : e(implode(', ', array_column($roles, 'nombre'))) ?>
    </p>

    <p><a href="<?= e(url('modulos')) ?>">Módulos</a></p>
    <p><a href="<?= e(url('cargas')) ?>">Mis cargas</a></p>

    <form method="post" action="logout">
        <?= csrf_field() ?>
        <button type="submit">Cerrar sesión</button>
    </form>
</body>
</html>
