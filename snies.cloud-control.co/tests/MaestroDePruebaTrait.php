<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\PrevalidationEngine;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\TransversalParticipantesDocumental;

/**
 * INC-003-A: aislamiento de las pruebas de OTRAS reglas sobre plantillas
 * oficiales. Sus libros sintéticos usan documentos que no existen en el
 * maestro de `snies_mvc_test` (vacío), y desde INC-003 esas hojas se validan
 * contra el maestro. En lugar de desactivar la validación transversal, se
 * registran temporalmente como participantes GLOBALES (prefijo
 * `phpunit-inc003-`) los documentos del archivo, con el nombre y apellido de
 * su misma fila: la validación transversal se ejecuta de verdad y pasa, y la
 * prueba sigue comprobando su propia regla. Un centinela evita el estado
 * «maestro vacío». Todo se borra al terminar; el maestro real no se toca.
 */
trait MaestroDePruebaTrait
{
    /** @var list<int> */
    private array $maestroDePrueba = [];

    private function validarConMaestroDePrueba(PrevalidationEngine $motor, array $datos, array $definicion): PrevalidationResult
    {
        try {
            $this->sembrarMaestroDePrueba($datos, $definicion);

            return $motor->validate($datos, $definicion);
        } finally {
            $this->limpiarMaestroDePrueba();
        }
    }

    /** Siembra desde la definición (hojas con `participante_ref`) y los datos ya adaptados. */
    private function sembrarMaestroDePrueba(array $datos, array $definicion): void
    {
        $this->sembrarCentinela();

        foreach ($definicion['sheets'] ?? [] as $hoja) {
            $columnas = ['doc' => null, 'nombre' => null, 'apellido' => null];

            foreach ($hoja['columns'] ?? [] as $columna) {
                match (true) {
                    ($columna['participante_ref'] ?? null) === 'num_documento' => $columnas['doc'] = $columna['name'],
                    ($columna['comparar_con_participante'] ?? null) === 'primer_nombre' => $columnas['nombre'] = $columna['name'],
                    ($columna['comparar_con_participante'] ?? null) === 'primer_apellido' => $columnas['apellido'] = $columna['name'],
                    default => null,
                };
            }

            if ($columnas['doc'] !== null) {
                $this->sembrarFilas($datos[$hoja['name']] ?? [], $columnas);
            }
        }
    }

    /** Para el recorrido real en subproceso: siembra desde el archivo, por las hojas oficiales declaradas. */
    private function sembrarMaestroDesdeArchivo(string $ruta): void
    {
        $this->sembrarCentinela();

        foreach ((new ExcelReader())->read($ruta) as $nombreHoja => $hoja) {
            if (TransversalParticipantesDocumental::para((string) $nombreHoja) === null) {
                continue;
            }

            $indices = array_flip(array_map(static fn ($h) => trim((string) $h), $hoja['headers']));
            $filas = array_map(static fn (array $fila) => [
                'NUM_DOCUMENTO' => $fila[$indices['NUM_DOCUMENTO'] ?? -1] ?? null,
                'PRIMER_NOMBRE' => $fila[$indices['PRIMER_NOMBRE'] ?? -1] ?? null,
                'PRIMER_APELLIDO' => $fila[$indices['PRIMER_APELLIDO'] ?? -1] ?? null,
            ], $hoja['rows']);
            $this->sembrarFilas($filas, [
                'doc' => 'NUM_DOCUMENTO',
                'nombre' => isset($indices['PRIMER_NOMBRE']) ? 'PRIMER_NOMBRE' : null,
                'apellido' => isset($indices['PRIMER_APELLIDO']) ? 'PRIMER_APELLIDO' : null,
            ]);
        }
    }

    private function limpiarMaestroDePrueba(): void
    {
        if ($this->maestroDePrueba === []) {
            return;
        }

        $marcadores = implode(',', array_fill(0, count($this->maestroDePrueba), '?'));
        Database::getConnection()->prepare("DELETE FROM participantes WHERE id IN ({$marcadores}) AND id_participante LIKE 'phpunit-inc003-%'")
            ->execute($this->maestroDePrueba);
        $this->maestroDePrueba = [];
    }

    private function sembrarCentinela(): void
    {
        $this->insertarParticipante('__phpunit_inc003_centinela__', 'CENTINELA', 'PRUEBA');
    }

    /** @param array{doc: ?string, nombre: ?string, apellido: ?string} $columnas */
    private function sembrarFilas(array $filas, array $columnas): void
    {
        $vistos = [];

        foreach ($filas as $fila) {
            // Igual que el maestro real: el documento se registra sin espacios.
            $documento = (string) preg_replace('/[\s\p{Z}\x{0085}]+/u', '', (string) ($fila[$columnas['doc']] ?? ''));
            $nombre = $columnas['nombre'] === null ? 'PRUEBA' : trim((string) ($fila[$columnas['nombre']] ?? ''));
            $apellido = $columnas['apellido'] === null ? 'PRUEBA' : trim((string) ($fila[$columnas['apellido']] ?? ''));

            // Solo valores que caben en el maestro; los demás quedan como inexistentes (error genuino).
            if ($documento === '' || mb_strlen($documento) > 30 || mb_strlen($nombre) > 100 || mb_strlen($apellido) > 100) {
                continue;
            }

            $clave = "{$documento}|{$nombre}|{$apellido}";

            if (!isset($vistos[$clave])) {
                $vistos[$clave] = true;
                $this->insertarParticipante($documento, $nombre, $apellido);
            }
        }
    }

    private function insertarParticipante(string $documento, string $nombre, string $apellido): void
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO participantes (institucion_id, id_participante, num_documento, primer_nombre, primer_apellido) VALUES (NULL, ?, ?, ?, ?)')
            ->execute(['phpunit-inc003-' . bin2hex(random_bytes(6)), $documento, $nombre, $apellido]);
        $this->maestroDePrueba[] = (int) $pdo->lastInsertId();
    }
}
