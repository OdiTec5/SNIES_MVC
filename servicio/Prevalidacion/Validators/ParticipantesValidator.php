<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Nucleo\Database;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

/**
 * Validación transversal contra el maestro de Participantes (Sprint 4F).
 *
 * Regla funcional (deliberadamente simple, ver Sprint 4F sección 2): una
 * columna de la definición puede declarar `'participante_ref' => 'num_documento'`
 * (o `'id_participante'`). Para cada fila de esa columna, se comprueba si
 * el valor EXISTE en `participantes`. Si existe: válido, sin efecto. Si no
 * existe: error `PARTICIPANTE_NO_ENCONTRADO`.
 *
 * Deliberadamente NO intenta: resolver identidad de personas, decidir cuál
 * de varios ID_PARTICIPANTE es el correcto, detectar conflictos de
 * documento compartido, ni ninguna otra regla — eso está fuera de alcance
 * (ver Sprint 4E, secciones G/H/I).
 *
 * No hardcodea ningún nombre de hoja ni de columna: recorre
 * `$definition['sheets']` igual que los demás validadores (StructureValidator,
 * CompletenessValidator, ConsistencyValidator), así que funciona para
 * cualquier plantilla cuya definición use esta propiedad, sin cambios aquí.
 */
class ParticipantesValidator implements ValidatorInterface
{
    private const CAMPO_POR_REF = [
        'num_documento' => 'num_documento',
        'id_participante' => 'id_participante',
    ];

    /** @var array<string, bool> Memoria de esta ejecución: "campo:valor" => existe. */
    private array $cache = [];

    public function validate(array $data, array $definition, PrevalidationResult $result): void
    {
        foreach ($definition['sheets'] ?? [] as $sheetDefinition) {
            $sheetName = $sheetDefinition['name'] ?? null;

            if ($sheetName === null || !array_key_exists($sheetName, $data)) {
                continue;
            }

            foreach ($sheetDefinition['columns'] ?? [] as $columnDefinition) {
                $columnName = $columnDefinition['name'] ?? null;
                $ref = $columnDefinition['participante_ref'] ?? null;

                if ($columnName === null || $ref === null || !isset(self::CAMPO_POR_REF[$ref])) {
                    continue;
                }

                $this->validarColumna($data[$sheetName], $sheetName, $columnName, self::CAMPO_POR_REF[$ref], $result);
            }
        }
    }

    private function validarColumna(array $filas, string $sheetName, string $columnName, string $campo, PrevalidationResult $result): void
    {
        foreach ($filas as $index => $fila) {
            $valorCrudo = $fila[$columnName] ?? null;
            $valor = $this->normalizar($valorCrudo);

            // Un valor vacío es responsabilidad de CompletenessValidator,
            // no de este validador (mismo criterio que ConsistencyValidator
            // usa para sus propias claves — ver buildKey()).
            if ($valor === null) {
                continue;
            }

            if ($this->existeEnParticipantes($campo, $valor)) {
                continue;
            }

            $result->addError(new ValidationError(
                code: 'PARTICIPANTE_NO_ENCONTRADO',
                category: 'participante',
                severity: 'error',
                sheet: $sheetName,
                row: $index + 2,
                column: $columnName,
                value: $valorCrudo,
                message: "El valor de {$columnName} no se encontró en el maestro de Participantes."
            ));
        }
    }

    private function normalizar(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }

    private function existeEnParticipantes(string $campo, string $valor): bool
    {
        $clave = $campo . ':' . $valor;

        if (isset($this->cache[$clave])) {
            return $this->cache[$clave];
        }

        $stmt = Database::getConnection()->prepare(
            "SELECT 1 FROM participantes WHERE {$campo} = :valor LIMIT 1"
        );
        $stmt->execute(['valor' => $valor]);

        return $this->cache[$clave] = ($stmt->fetchColumn() !== false);
    }
}
