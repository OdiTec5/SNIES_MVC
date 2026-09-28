<?php

declare(strict_types=1);

// Script de mantenimiento (CLI, Sprint 4F). Ejecutar con:
//   C:\xampp\php\php.exe scripts\importar_participantes.php <ruta.xlsx> [limite_filas]
//
// Reemplaza por completo las filas globales del maestro de Participantes
// (institucion_id IS NULL). No se ejecuta a través del navegador: no hay
// controlador ni ruta asociada, deliberadamente, porque este sprint no
// construye una UI de administración para este proceso.

require dirname(__DIR__) . '/vendor/autoload.php';

use Nucleo\Env;
use Servicio\Participantes\ParticipanteImportService;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este script solo puede ejecutarse desde línea de comandos.');
}

Env::load(dirname(__DIR__) . '/.env');

$rutaArchivo = $argv[1] ?? null;
$limiteFilas = isset($argv[2]) ? (int) $argv[2] : null;

if ($rutaArchivo === null) {
    fwrite(STDERR, "Uso: php scripts/importar_participantes.php <ruta.xlsx> [limite_filas]\n");
    exit(1);
}

echo "Importando participantes desde: {$rutaArchivo}\n";
echo $limiteFilas !== null ? "Límite de filas (prueba controlada): {$limiteFilas}\n" : "Sin límite de filas (carga completa)\n";

$resultado = (new ParticipanteImportService())->importar($rutaArchivo, $limiteFilas);

echo "\n=== Resultado ===\n";
foreach ($resultado as $clave => $valor) {
    echo "  {$clave}: {$valor}\n";
}
