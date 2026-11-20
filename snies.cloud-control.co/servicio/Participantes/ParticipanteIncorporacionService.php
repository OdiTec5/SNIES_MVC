<?php

declare(strict_types=1);

namespace Servicio\Participantes;

use Nucleo\Database;

/**
 * Incorporación ACUMULATIVA de participantes al maestro, a partir de una
 * carga real ya prevalidada (sprint "Incorporación acumulativa de
 * participantes al maestro desde la plantilla oficial").
 *
 * Deliberadamente DISTINTA de `ParticipanteImportService` (Sprint 4F):
 * esa clase hace un REEMPLAZO COMPLETO de las filas globales
 * (`DELETE ... WHERE institucion_id IS NULL` + reinserción), diseñada
 * para refrescar el maestro nacional completo desde su fuente externa
 * autoritativa vía un script de CLI (`scripts/importar_participantes.php`),
 * fuera del flujo de cargas/prevalidación — nunca se invoca desde la
 * aplicación web. Esta clase NUNCA borra: solo añade participantes que
 * todavía no existen, exactamente lo que pide este sprint. No se
 * modificó `ParticipanteImportService` porque su comportamiento de
 * reemplazo sigue siendo el correcto para su propio caso de uso (refresco
 * periódico desde la fuente nacional autoritativa).
 *
 * Mecanismo declarativo (igual principio que `participante_ref`/
 * `comparar_con_participante` en los validadores existentes): una
 * definición de plantilla declara, a nivel raíz,
 * `'incorporar_participantes' => true`, y cada columna relevante declara
 * `'incorporar_participante' => 'id_participante'` (o 'num_documento',
 * 'primer_nombre', 'segundo_nombre', 'primer_apellido',
 * 'segundo_apellido'). Si la definición no declara el flag raíz, este
 * servicio no hace nada — la aplicabilidad depende solo de la
 * configuración de cada plantilla, nunca de su slug ni de coincidencias
 * accidentales de encabezados (ver docblock de `validate()`).
 *
 * Identidad de un participante (ver comentario real en
 * database/schema.sql sobre la tripleta institucion_id/id_participante/
 * num_documento): esta clase incorpora SIEMPRE con `institucion_id =
 * NULL` (maestro nacional, mismo alcance que ParticipanteImportService —
 * la plantilla oficial "Participante" no reporta institución, igual que
 * la fuente "Participantes uno a uno"). La UNIQUE KEY de la tabla NO
 * protege las filas con institucion_id NULL (confirmado en Sprint 4F,
 * documentado en schema.sql) — por eso la deduplicación contra el
 * maestro existente se hace aquí, en la aplicación, consultando primero.
 *
 * "Ya existe" se decide EXCLUSIVAMENTE por el par (id_participante,
 * num_documento) — la misma clave de identidad que ya usa
 * ParticipanteImportService para su propia deduplicación dentro de un
 * archivo. No se inventa ninguna regla adicional para decidir que dos
 * filas son la misma persona (p. ej. no se compara por nombre): el
 * esquema real documenta que un mismo ID_PARTICIPANTE puede tener más de
 * un NUM_DOCUMENTO de forma legítima (21 740 casos reales, tránsito de
 * tipo de documento) — tratar eso como conflicto sería un error.
 *
 * Conflicto (caso 5 del sprint): se bloquea e informa ÚNICAMENTE cuando,
 * DENTRO DEL MISMO ARCHIVO, el mismo par (id_participante, num_documento)
 * aparece más de una vez con primer_nombre o primer_apellido
 * contradictorios — ahí no hay ninguna fuente de verdad para decidir cuál
 * insertar, así que no se inserta ninguna de las dos versiones y se
 * reporta. Si el par ya existe en el maestro (sea cual sea el nombre
 * registrado), es el caso 3 ("ya existente"): se omite en silencio, sin
 * sobrescribir — nunca se modifica un registro ya persistido.
 *
 * ID_PARTICIPANTE generado internamente (Sprint "Ajuste funcional —
 * validación transversal según los campos disponibles en cada
 * plantilla", sección 5): la auditoría de esa tarea encontró que el
 * archivo oficial real de "Participante" (la plantilla maestra real) NO
 * tiene columna ID_PARTICIPANTE, mientras que `participantes.id_participante`
 * es NOT NULL. En vez de exigir esa columna en el Excel (que no existe) o
 * inventar una regla de identidad no autorizada, esta clase genera el
 * identificador ELLA MISMA, únicamente cuando la definición de la
 * plantilla NO mapea ninguna columna a `incorporar_participante =>
 * 'id_participante'`: usa `'web-' . num_documento`. El prefijo `web-` es
 * deliberado y permanente: distingue estos registros de los importados
 * por la fuente nacional autoritativa (`ParticipanteImportService`, que
 * usa el prefijo real `snies-`), para que nunca puedan confundirse ni
 * colisionar. Si la definición SÍ mapea una columna a `id_participante`
 * (como ya hace `ParticipanteIncorporacionDemoTemplate`), ese valor del
 * archivo se respeta sin cambios — este mecanismo es un *fallback*, nunca
 * sobrescribe un valor real presente en el archivo.
 */
class ParticipanteIncorporacionService
{
    private const CAMPOS_VALIDOS = [
        'id_participante',
        'num_documento',
        'primer_nombre',
        'segundo_nombre',
        'primer_apellido',
        'segundo_apellido',
    ];

    private const CAMPOS_OBLIGATORIOS = ['id_participante', 'num_documento', 'primer_nombre', 'primer_apellido'];

    /**
     * @param array<string, list<array<string, mixed>>> $datos Datos YA adaptados (misma forma que reciben los validadores del motor).
     * @param array<string, mixed> $definicion Definición de la plantilla (misma que usa PrevalidationEngine).
     * @return array{aplica:bool, filas_leidas:int, nuevos:int, ya_existentes:int, omitidos_incompletos:int, conflictos:list<array{id_participante:string,num_documento:string,detalle:string}>}
     */
    public function incorporar(array $datos, array $definicion): array
    {
        $vacio = [
            'aplica' => false,
            'filas_leidas' => 0,
            'nuevos' => 0,
            'ya_existentes' => 0,
            'omitidos_incompletos' => 0,
            'conflictos' => [],
        ];

        // Aplicabilidad puramente declarativa: si la plantilla no pide
        // explícitamente incorporar participantes, esta clase no hace
        // nada — ni siquiera abre una transacción. No hay detección por
        // nombre de slug ni por parecido de columnas.
        if (($definicion['incorporar_participantes'] ?? false) !== true) {
            return $vacio;
        }

        $filas = $this->extraerFilas($datos, $definicion);

        if ($filas === []) {
            return $vacio;
        }

        [$candidatos, $omitidosIncompletos, $conflictos] = $this->resolverCandidatos($filas);

        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            $nuevos = 0;
            $yaExistentes = 0;

            foreach ($candidatos as $candidato) {
                if ($this->existeEnMaestro($pdo, $candidato['id_participante'], $candidato['num_documento'])) {
                    $yaExistentes++;

                    continue;
                }

                $this->insertar($pdo, $candidato);
                $nuevos++;
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }

        return [
            'aplica' => true,
            'filas_leidas' => count($filas),
            'nuevos' => $nuevos,
            'ya_existentes' => $yaExistentes,
            'omitidos_incompletos' => $omitidosIncompletos,
            'conflictos' => $conflictos,
        ];
    }

    /**
     * Reúne, de TODAS las hojas de la definición que declaren columnas
     * `incorporar_participante`, las filas con sus valores normalizados
     * por campo lógico. No asume un nombre de hoja fijo — recorre
     * `$definicion['sheets']` igual que los demás mecanismos declarativos
     * del proyecto (ParticipantesValidator, ParticipanteDatosValidator).
     *
     * @param array<string, list<array<string, mixed>>> $datos
     * @return list<array<string, ?string>>
     */
    private function extraerFilas(array $datos, array $definicion): array
    {
        $filas = [];

        foreach ($definicion['sheets'] ?? [] as $sheetDefinition) {
            $sheetName = $sheetDefinition['name'] ?? null;

            if ($sheetName === null || !array_key_exists($sheetName, $datos)) {
                continue;
            }

            $columnasPorCampo = [];

            foreach ($sheetDefinition['columns'] ?? [] as $columna) {
                $campo = $columna['incorporar_participante'] ?? null;
                $nombre = $columna['name'] ?? null;

                if ($nombre !== null && in_array($campo, self::CAMPOS_VALIDOS, true)) {
                    $columnasPorCampo[$campo] = $nombre;
                }
            }

            if ($columnasPorCampo === []) {
                continue;
            }

            // Fallback declarativo (no por slug): si esta hoja no mapea
            // ninguna columna a 'id_participante', se genera a partir de
            // num_documento — ver docblock de la clase.
            $generarIdDesdeDocumento = !isset($columnasPorCampo['id_participante']);

            foreach ($datos[$sheetName] as $fila) {
                $extraida = [];

                foreach (self::CAMPOS_VALIDOS as $campo) {
                    $columnName = $columnasPorCampo[$campo] ?? null;
                    $extraida[$campo] = $columnName === null ? null : $this->normalizar($fila[$columnName] ?? null);
                }

                if ($generarIdDesdeDocumento && $extraida['num_documento'] !== null) {
                    $extraida['id_participante'] = 'web-' . $extraida['num_documento'];
                }

                $filas[] = $extraida;
            }
        }

        return $filas;
    }

    /**
     * Resuelve, dentro del archivo, cuáles pares (id_participante,
     * num_documento) son candidatos consistentes a incorporar y cuáles
     * son conflictivos (mismo par, nombre distinto dentro del mismo
     * archivo) — antes de tocar la base de datos.
     *
     * @param list<array<string, ?string>> $filas
     * @return array{0: list<array{id_participante:string,num_documento:string,primer_nombre:string,segundo_nombre:?string,primer_apellido:string,segundo_apellido:?string}>, 1: int, 2: list<array{id_participante:string,num_documento:string,detalle:string}>}
     */
    private function resolverCandidatos(array $filas): array
    {
        $omitidosIncompletos = 0;
        /** @var array<string, array{id_participante:string,num_documento:string,primer_nombre:string,segundo_nombre:?string,primer_apellido:string,segundo_apellido:?string}> $porClave */
        $porClave = [];
        /** @var array<string, true> $clavesConflictivas */
        $clavesConflictivas = [];
        $conflictos = [];

        foreach ($filas as $fila) {
            $incompleta = false;

            foreach (self::CAMPOS_OBLIGATORIOS as $campo) {
                if (($fila[$campo] ?? null) === null) {
                    $incompleta = true;

                    break;
                }
            }

            if ($incompleta) {
                $omitidosIncompletos++;

                continue;
            }

            $clave = $fila['id_participante'] . '|' . $fila['num_documento'];
            $candidato = [
                'id_participante' => $fila['id_participante'],
                'num_documento' => $fila['num_documento'],
                'primer_nombre' => $fila['primer_nombre'],
                'segundo_nombre' => $fila['segundo_nombre'],
                'primer_apellido' => $fila['primer_apellido'],
                'segundo_apellido' => $fila['segundo_apellido'],
            ];

            if (!isset($porClave[$clave])) {
                $porClave[$clave] = $candidato;

                continue;
            }

            $previo = $porClave[$clave];

            if ($previo['primer_nombre'] !== $candidato['primer_nombre'] || $previo['primer_apellido'] !== $candidato['primer_apellido']) {
                $clavesConflictivas[$clave] = true;

                continue;
            }

            // Mismo par, mismos primer_nombre/primer_apellido: repetición
            // exacta dentro del archivo (p. ej. la fila aparece dos
            // veces) — no es un conflicto, se conserva una sola vez.
        }

        $candidatos = [];

        foreach ($porClave as $clave => $candidato) {
            if (isset($clavesConflictivas[$clave])) {
                $conflictos[] = [
                    'id_participante' => $candidato['id_participante'],
                    'num_documento' => $candidato['num_documento'],
                    'detalle' => 'El archivo trae más de un primer_nombre/primer_apellido para el mismo '
                        . 'id_participante + num_documento; no se incorpora ninguna de las versiones.',
                ];

                continue;
            }

            $candidatos[] = $candidato;
        }

        return [$candidatos, $omitidosIncompletos, $conflictos];
    }

    private function existeEnMaestro(\PDO $pdo, string $idParticipante, string $numDocumento): bool
    {
        $stmt = $pdo->prepare(
            'SELECT 1 FROM participantes
             WHERE institucion_id IS NULL AND id_participante = :id_participante AND num_documento = :num_documento
             LIMIT 1'
        );
        $stmt->execute(['id_participante' => $idParticipante, 'num_documento' => $numDocumento]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param array{id_participante:string,num_documento:string,primer_nombre:string,segundo_nombre:?string,primer_apellido:string,segundo_apellido:?string} $candidato
     */
    private function insertar(\PDO $pdo, array $candidato): void
    {
        $stmt = $pdo->prepare(
            'INSERT INTO participantes
                (institucion_id, id_participante, num_documento, primer_nombre, segundo_nombre, primer_apellido, segundo_apellido)
             VALUES (NULL, :id_participante, :num_documento, :primer_nombre, :segundo_nombre, :primer_apellido, :segundo_apellido)'
        );
        $stmt->execute($candidato);
    }

    private function normalizar(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }
}
