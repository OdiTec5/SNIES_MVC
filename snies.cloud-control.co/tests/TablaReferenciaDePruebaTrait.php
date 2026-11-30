<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Servicio\Prevalidacion\DominiosReferencia;

/**
 * INC-004-A: registra en `snies_mvc_test` (nunca en la base operativa) una
 * tabla de referencia CINE de prueba, como la publicaría un administrador en
 * Tablas de referencia, y la elimina al terminar. Por defecto es un extracto
 * SINTÉTICO (incluye el código 11 que usan los libros válidos de
 * `LibroOficialTrait`); las pruebas del catálogo completo pasan el contenido
 * del CSV institucional registrado en el aplicativo.
 */
trait TablaReferenciaDePruebaTrait
{
    /** @var list<array{id: int, ruta: string}> */
    private array $tablasDePrueba = [];

    private function registrarTablaCine(?string $contenido = null, string $fechaFinal = ''): void
    {
        $contenido ??= "ID_CINE_CAMPO_DETALLADO;ID_CINE_CAMPO_AMPLIO;ID_CINE_CAMPO_ESPECIFICO;DESC_CINE_CAMPO_DETALLADO;FECHA_INICIAL;FECHA_FINAL\n"
            . "11;0;1;\"Prueba 11\";01/01/1900;{$fechaFinal}\n731;7;73;\"Prueba 731\";01/01/1900;\n732;7;73;\"Prueba 732\";01/01/1900;\n1088;10;108;\"Prueba 1088\";01/01/1900;\n";
        $relativa = 'storage/tablas_referencia/phpunit_inc004_' . bin2hex(random_bytes(4)) . '.csv';
        @mkdir(dirname(base_path($relativa)), 0775, true);
        file_put_contents(base_path($relativa), $contenido);

        $pdo = Database::getConnection();
        $pdo->prepare("INSERT INTO documentos_ayuda (titulo, tipo, archivo_path, activo, created_at) VALUES (?, 'tabla_referencia', ?, 1, NOW())")
            ->execute(['phpunit-inc004 Cine_Campo_Detallado', $relativa]);
        $this->tablasDePrueba[] = ['id' => (int) $pdo->lastInsertId(), 'ruta' => base_path($relativa)];
        DominiosReferencia::olvidar();
    }

    private function eliminarTablasDePrueba(): void
    {
        foreach ($this->tablasDePrueba as $tabla) {
            Database::getConnection()->prepare("DELETE FROM documentos_ayuda WHERE id = ? AND titulo LIKE 'phpunit-inc004%'")->execute([$tabla['id']]);
            @unlink($tabla['ruta']);
        }

        $this->tablasDePrueba = [];
        DominiosReferencia::olvidar();
    }
}
