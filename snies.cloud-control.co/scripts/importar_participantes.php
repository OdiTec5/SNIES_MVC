<?php

declare(strict_types=1);

// Script de mantenimiento (CLI, Sprint 4F). Ejecutar con:
//   C:\xampp\php\php.exe scripts\importar_participantes.php <ruta.xlsx> [limite_filas] [--confirmar]
//
// Reemplaza por completo las filas globales del maestro de Participantes
// (institucion_id IS NULL). INC-PROD-002: sin --confirmar solo simula; con
// --confirmar se detiene igualmente si hay registros locales o el archivo
// está vacío. No se ejecuta a través del navegador: no hay
// controlador ni ruta asociada, deliberadamente, porque este sprint no
// construye una UI de administración para este proceso.

require dirname(__DIR__) . '/vendor/autoload.php';

use Nucleo\Env;
use Servicio\Participantes\ImportacionMaestroBloqueada;
use Servicio\Prevalidacion\Excel\ExcelReadException;
use Servicio\Participantes\MaestroParticipantesOcupado;
use Servicio\Participantes\ParticipanteImportService;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este script solo puede ejecutarse desde línea de comandos.');
}

Env::load(dirname(__DIR__) . '/.env');

// INC-PROD-002: sin --confirmar solo se simula (no se escribe nada).
$argumentos = array_values(array_filter(array_slice($argv, 1), static fn (string $a) => $a !== '--confirmar'));
$confirmar = in_array('--confirmar', $argv, true);
$rutaArchivo = $argumentos[0] ?? null;
$limiteFilas = isset($argumentos[1]) ? (int) $argumentos[1] : null;

if ($rutaArchivo === null) {
    fwrite(STDERR, "Uso: php scripts/importar_participantes.php <ruta.xlsx> [limite_filas] [--confirmar]\n");
    exit(1);
}

echo "Importando participantes desde: {$rutaArchivo}\n";
echo $limiteFilas !== null ? "Límite de filas (prueba controlada): {$limiteFilas}\n" : "Sin límite de filas (carga completa)\n";

// INC-PROD-002 (D4): simulación previa obligatoria; el reemplazo se detiene sin escribir si
// eliminaría registros locales, si el archivo está vacío o si el maestro está ocupado.
try {
    $servicio = new ParticipanteImportService();
    $simulacion = $servicio->simular($rutaArchivo, $limiteFilas);

    echo "\n=== Simulación (no se escribió nada) ===\n";
    foreach ($simulacion as $clave => $valor) {
        echo "  {$clave}: {$valor}\n";
    }

    if (!$confirmar) {
        echo "\nPara reemplazar el maestro, revise la simulación y repita el comando con --confirmar.\n";
        exit(0);
    }

    $resultado = $servicio->importar($rutaArchivo, $limiteFilas);
} catch (ImportacionMaestroBloqueada|MaestroParticipantesOcupado|ExcelReadException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}

echo "\n=== Resultado ===\n";
foreach ($resultado as $clave => $valor) {
    echo "  {$clave}: {$valor}\n";
}
