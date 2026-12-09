<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Participantes\MaestroParticipantesConsulta;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\TransversalParticipantesDocumental;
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
 *
 * INC-003-A:
 * - La lectura del maestro la hace `MaestroParticipantesConsulta` (lotes,
 *   alcance de la institución de la carga + globales, normalización),
 *   compartida con `ParticipanteDatosValidator`.
 * - `participante_modo => 'si_existe'` (modo 2): no se exige que el documento
 *   exista; la comparación de nombres la hace `ParticipanteDatosValidator`.
 * - Maestro sin registros en el alcance: un único error
 *   `PARTICIPANTES_MAESTRO_VACIO` por columna, en lugar de dar cada documento
 *   por inexistente (o por válido).
 * - Coordenada física del error (`$mapa`), como el resto de validadores.
 * - Un documento que ya supera la longitud máxima de su columna lo reporta
 *   FormatValidator (contada sin espacios); no se busca en el maestro, para
 *   no generar dos errores por una única causa.
 */
class ParticipantesValidator implements ValidatorInterface
{
    private readonly MaestroParticipantesConsulta $maestro;

    public function __construct(?MaestroParticipantesConsulta $maestro = null, private readonly ?MapaColumnas $mapa = null)
    {
        $this->maestro = $maestro ?? new MaestroParticipantesConsulta();
    }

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

                if ($columnName === null || !in_array($ref, ['num_documento', 'id_participante'], true)) {
                    continue;
                }

                $this->validarColumna(
                    $data[$sheetName],
                    $sheetName,
                    $columnName,
                    $ref,
                    isset($columnDefinition['max_length']) ? (int) $columnDefinition['max_length'] : null,
                    ($columnDefinition['participante_modo'] ?? null) === TransversalParticipantesDocumental::MODO_SI_EXISTE,
                    $result
                );
            }
        }
    }

    private function validarColumna(array $filas, string $sheetName, string $columnName, string $ref, ?int $maxLength, bool $soloSiExiste, PrevalidationResult $result): void
    {
        // Un valor vacío es responsabilidad de CompletenessValidator, y uno que
        // supera la longitud máxima, de FormatValidator.
        $conValor = array_filter($filas, static function ($fila) use ($columnName, $maxLength): bool {
            $documento = MaestroParticipantesConsulta::normalizarDocumento($fila[$columnName] ?? null);

            return $documento !== null && ($maxLength === null || mb_strlen($documento) <= $maxLength);
        });

        if ($conValor === []) {
            return;
        }

        if ($this->maestro->maestroVacio()) {
            $result->addError(new ValidationError(
                code: 'PARTICIPANTES_MAESTRO_VACIO',
                category: 'participante',
                severity: 'error',
                sheet: $sheetName,
                row: 1,
                column: $columnName,
                value: null,
                message: "No fue posible comprobar {$columnName} contra el maestro de Participantes: el maestro no tiene registros disponibles "
                    . 'para la institución de esta carga. Ningún documento se dio por válido ni por inexistente; '
                    . 'se debe cargar el maestro de Participantes antes de prevalidar.',
                cell: $this->mapa?->celda($sheetName, $columnName, 1),
            ));

            return;
        }

        if ($soloSiExiste) {
            return;
        }

        if ($ref === 'num_documento') {
            $this->maestro->cargarDocumentos(array_map(static fn ($fila) => $fila[$columnName] ?? null, $conValor));
        }

        foreach ($conValor as $index => $fila) {
            $valorCrudo = $fila[$columnName];
            $existe = $ref === 'num_documento'
                ? $this->maestro->existeDocumento($valorCrudo)
                : $this->maestro->existeIdParticipante($valorCrudo);

            if ($existe) {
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
                message: "El valor de {$columnName} no se encontró en el maestro de Participantes.",
                cell: $this->mapa?->celda($sheetName, $columnName, $index + 2),
            ));
        }
    }
}
