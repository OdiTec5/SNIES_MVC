<?php

declare(strict_types=1);

namespace Servicio\Participantes;

use Nucleo\Database;
use PDO;
use Servicio\Prevalidacion\Validators\CondicionPorFila;

/**
 * INC-003-A: única lectura del maestro de Participantes durante una
 * prevalidación, compartida por `ParticipantesValidator` (existencia) y
 * `ParticipanteDatosValidator` (nombre y apellido).
 *
 * - Lotes de `TAMANO_LOTE` documentos distintos del archivo (índice
 *   `idx_participantes_institucion_documento`); nunca carga el maestro
 *   completo: solo guarda nombre y apellido de los documentos del archivo.
 * - Alcance (D4): registros globales (`institucion_id IS NULL`) y los de la
 *   institución de la carga. Nunca los de otra institución.
 * - Cada documento es una fila del maestro: un participante con varios
 *   documentos se encuentra por cualquiera de ellos; un documento con varios
 *   registros devuelve todos (la coincidencia conjunta la decide el validador).
 * - Normalización (D2), solo para comparar: mayúsculas y tildes; en el
 *   documento se ignoran todos los espacios (como hace FormatValidator al
 *   medir su longitud) y en los nombres se colapsan los espacios sobrantes.
 *   Nunca modifica el archivo ni el maestro; no hay coincidencia aproximada.
 *   La consulta SQL usa el documento sin espacios; el cotejamiento de la
 *   columna (utf8mb4_unicode_ci) ya ignora mayúsculas y tildes.
 * - Un fallo de conexión o de SQL lanza `MaestroParticipantesNoDisponible`.
 * - `maestroVacio()` distingue un maestro sin registros en el alcance de un
 *   documento legítimamente no encontrado.
 */
final class MaestroParticipantesConsulta
{
    public const TAMANO_LOTE = 500;

    /** Tildes, diéresis y la tilde de la Ñ (el maestro no las registra), en mayúsculas. */
    private const SIN_TILDES = [
        'Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Ã' => 'A',
        'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
        'Í' => 'I', 'Ì' => 'I', 'Î' => 'I', 'Ï' => 'I',
        'Ó' => 'O', 'Ò' => 'O', 'Ô' => 'O', 'Ö' => 'O', 'Õ' => 'O',
        'Ú' => 'U', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
        'Ñ' => 'N',
    ];

    /** @var array<string, list<array{primer_nombre: ?string, primer_apellido: ?string}>> clave normalizada => registros */
    private array $registros = [];

    /** @var array<string, true> claves normalizadas ya consultadas (con o sin resultado) */
    private array $consultadas = [];

    /** @var array<string, bool> */
    private array $idsParticipante = [];

    private ?bool $vacio = null;

    private int $consultas = 0;

    private float $segundosSql = 0.0;

    public function __construct(private readonly ?int $institucionId = null, private ?PDO $pdo = null)
    {
    }

    public function institucionId(): ?int
    {
        return $this->institucionId;
    }

    /** Forma de comparación de nombres (D2): espacios colapsados, mayúsculas, sin tildes. Vacío -> null. */
    public static function normalizar(mixed $valor): ?string
    {
        $texto = self::espacios($valor);

        return $texto === null ? null : strtr(mb_strtoupper($texto, 'UTF-8'), self::SIN_TILDES);
    }

    /** Forma de comparación del documento (D2): sin ningún espacio, mayúsculas, sin tildes. Vacío -> null. */
    public static function normalizarDocumento(mixed $valor): ?string
    {
        $texto = self::sinEspacios($valor);

        return $texto === null ? null : strtr(mb_strtoupper($texto, 'UTF-8'), self::SIN_TILDES);
    }

    /**
     * Consulta, en lotes, los documentos que aún no se han consultado.
     *
     * @param iterable<mixed> $valores
     */
    public function cargarDocumentos(iterable $valores): void
    {
        $pendientes = [];

        foreach ($valores as $valor) {
            $texto = self::sinEspacios($valor);

            if ($texto === null) {
                continue;
            }

            $clave = (string) self::normalizarDocumento($texto);

            if (!isset($this->consultadas[$clave])) {
                $pendientes[$clave] = $texto;
            }
        }

        foreach (array_chunk($pendientes, self::TAMANO_LOTE, true) as $lote) {
            $marcadores = implode(',', array_fill(0, count($lote), '?'));
            [$alcance, $parametros] = $this->alcance();
            $filas = $this->ejecutar(
                "SELECT num_documento, primer_nombre, primer_apellido FROM participantes WHERE num_documento IN ({$marcadores}) AND {$alcance}",
                [...array_values($lote), ...$parametros]
            );

            foreach ($filas as $fila) {
                $this->registros[(string) self::normalizarDocumento($fila['num_documento'])][] = [
                    'primer_nombre' => $fila['primer_nombre'],
                    'primer_apellido' => $fila['primer_apellido'],
                ];
            }

            foreach (array_keys($lote) as $clave) {
                $this->consultadas[(string) $clave] = true;
            }
        }
    }

    /** @return list<array{primer_nombre: ?string, primer_apellido: ?string}> registros del documento (vacío si no existe) */
    public function registros(mixed $documento): array
    {
        $clave = self::normalizarDocumento($documento);

        if ($clave === null) {
            return [];
        }

        if (!isset($this->consultadas[$clave])) {
            $this->cargarDocumentos([$documento]);
        }

        return $this->registros[$clave] ?? [];
    }

    public function existeDocumento(mixed $documento): bool
    {
        return $this->registros($documento) !== [];
    }

    /** Referencia `id_participante` (sin uso en plantillas oficiales): misma regla de alcance. */
    public function existeIdParticipante(mixed $valor): bool
    {
        $texto = self::espacios($valor);

        if ($texto === null) {
            return false;
        }

        if (!isset($this->idsParticipante[$texto])) {
            [$alcance, $parametros] = $this->alcance();
            $this->idsParticipante[$texto] = $this->ejecutar(
                "SELECT 1 FROM participantes WHERE id_participante = ? AND {$alcance} LIMIT 1",
                [$texto, ...$parametros]
            ) !== [];
        }

        return $this->idsParticipante[$texto];
    }

    /** Sin ningún registro en el alcance de la carga: la existencia no se puede comprobar. */
    public function maestroVacio(): bool
    {
        if ($this->vacio === null) {
            [$alcance, $parametros] = $this->alcance();
            $this->vacio = $this->ejecutar("SELECT 1 FROM participantes WHERE {$alcance} LIMIT 1", $parametros) === [];
        }

        return $this->vacio;
    }

    public function consultas(): int
    {
        return $this->consultas;
    }

    public function segundosSql(): float
    {
        return $this->segundosSql;
    }

    private static function espacios(mixed $valor): ?string
    {
        if ($valor === null || is_array($valor) || is_object($valor)) {
            return null;
        }

        $texto = (string) $valor;
        $colapsado = preg_replace('/' . CondicionPorFila::ESPACIOS . '+/u', ' ', $texto);
        $texto = trim($colapsado ?? $texto);

        return $texto === '' ? null : $texto;
    }

    private static function sinEspacios(mixed $valor): ?string
    {
        $texto = self::espacios($valor);

        return $texto === null ? null : (preg_replace('/' . CondicionPorFila::ESPACIOS . '+/u', '', $texto) ?? $texto);
    }

    /** @return array{0: string, 1: list<int>} */
    private function alcance(): array
    {
        return $this->institucionId === null
            ? ['institucion_id IS NULL', []]
            : ['(institucion_id IS NULL OR institucion_id = ?)', [$this->institucionId]];
    }

    /**
     * @param list<mixed> $parametros
     * @return list<array<string, mixed>>
     */
    private function ejecutar(string $sql, array $parametros): array
    {
        $inicio = microtime(true);

        try {
            $this->pdo ??= Database::getConnection();
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($parametros);
            $filas = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            throw new MaestroParticipantesNoDisponible('No fue posible consultar el maestro de Participantes.', 0, $e);
        } finally {
            $this->consultas++;
            $this->segundosSql += microtime(true) - $inicio;
        }

        return $filas;
    }
}
