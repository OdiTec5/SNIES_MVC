<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

/**
 * INC-001: único lugar donde se decide qué papel cumple cada hoja de una
 * plantilla oficial y qué identidad declara su hoja INFO.
 *
 * Separa tres preguntas que antes compartían `required`:
 * - `must_exist`: ¿la hoja o el encabezado debe existir físicamente?
 * - `required`/`required_when`: ¿la celda debe tener contenido? (sin cambios)
 * - `role`: ¿la hoja contiene registros o es informativa?
 *
 * Papeles:
 * - `datos`: hoja oficial con registros. Todas sus columnas `must_exist`.
 * - `informacion`: hoja oficial INFO. Debe existir, pero no tiene columnas
 *   declaradas, así que ningún validador de registros la recorre.
 * - Hoja `Errores` (única adicional permitida): no aparece en la definición
 *   ni llega a los datos. `ExcelReader` la reconoce por el rango con nombre
 *   que crea `ExcelAnnotator`, nunca por su título, así que una hoja oficial
 *   renombrada como "Errores" no se beneficia de la excepción.
 * - Cualquier otra hoja: desconocida (`StrictStructureValidator`).
 *
 * Puro: sin BD, sin lectura de archivos, sin estado. Idempotente. Sin
 * reglas por plantilla: la estructura sale del archivo oficial (o de la
 * definición curada), nunca del archivo que sube el usuario.
 *
 * INFO identifica la plantilla, pero no es una firma de autenticidad: no
 * sustituye a la comprobación de hojas y encabezados.
 */
final class EstructuraOficialDefinicion
{
    public const HOJA_INFO = 'INFO';

    public const ROL_DATOS = 'datos';

    public const ROL_INFORMACION = 'informacion';

    public const MOTIVO_ARCHIVO = 'archivo_oficial_no_disponible_o_ilegible';

    public const MOTIVO_ESTRUCTURA = 'archivo_oficial_sin_hojas_o_encabezados_validos';

    public const MOTIVO_INFO = 'archivo_oficial_sin_hoja_info_valida';

    public const MOTIVO_IDENTIDAD = 'archivo_oficial_de_otra_plantilla';

    public const MOTIVO_CURADA = 'definicion_curada_distinta_del_archivo_oficial';

    private const INSTRUCCION_INFO = 'Información de Control';

    private const ETIQUETA_NOMBRE = 'Nombre de la Plantilla';

    private const ETIQUETA_CODIGO = 'Código de la Plantilla';

    public static function rolDeHoja(string $nombreHoja): string
    {
        return $nombreHoja === self::HOJA_INFO ? self::ROL_INFORMACION : self::ROL_DATOS;
    }

    /**
     * Identidad declarada en INFO (salida de `ExcelReader::read()`).
     *
     * @param array<string, array{headers?: list<mixed>, rows?: list<list<mixed>>}> $hojasCrudas
     * @return array{control: bool, nombre: ?string, codigo: ?string}|null null si no hay hoja INFO
     */
    public static function identidad(array $hojasCrudas): ?array
    {
        $info = $hojasCrudas[self::HOJA_INFO] ?? null;

        if ($info === null) {
            return null;
        }

        $identidad = [
            'control' => str_starts_with(self::texto($info['headers'][0] ?? null), self::INSTRUCCION_INFO),
            'nombre' => null,
            'codigo' => null,
        ];

        foreach ($info['rows'] ?? [] as $fila) {
            $valor = self::texto($fila[1] ?? null);

            match (self::texto($fila[0] ?? null)) {
                self::ETIQUETA_NOMBRE => $identidad['nombre'] = $valor === '' ? null : $valor,
                self::ETIQUETA_CODIGO => $identidad['codigo'] = $valor === '' ? null : $valor,
                default => null,
            };
        }

        return $identidad;
    }

    /** @param array{nombre?: ?string, codigo?: ?string}|null $identidad */
    public static function identidadCompleta(?array $identidad): bool
    {
        return ($identidad['nombre'] ?? null) !== null && ($identidad['codigo'] ?? null) !== null;
    }

    /**
     * Comparación exacta del código; el nombre se compara con `mismoNombre()`.
     *
     * @param array{nombre?: ?string, codigo?: ?string} $esperada
     * @param array{nombre?: ?string, codigo?: ?string} $encontrada
     */
    public static function mismaIdentidad(array $esperada, array $encontrada): bool
    {
        return ($esperada['codigo'] ?? null) === ($encontrada['codigo'] ?? null)
            && self::mismoNombre($esperada['nombre'] ?? null, $encontrada['nombre'] ?? null);
    }

    /**
     * INC-007-C: mismo nombre de plantilla salvo mayúsculas/minúsculas y
     * espacios exteriores o repetidos («…hacia Colombia» = «…hacia colombia»).
     * Plegado de mayúsculas Unicode: conserva tildes, eñes y todo carácter
     * significativo; no es una comparación aproximada (ninguna palabra,
     * letra ni signo se ignora). Solo para comparar: nunca cambia la hoja INFO.
     */
    public static function mismoNombre(?string $a, ?string $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return mb_convert_case(self::texto($a), MB_CASE_FOLD, 'UTF-8') === mb_convert_case(self::texto($b), MB_CASE_FOLD, 'UTF-8');
    }

    /**
     * ¿El archivo oficial puede representar a esta plantilla del catálogo?
     * Criterio único para publicar una versión y para prevalidar.
     *
     * El nombre de INFO debe ser exactamente el del catálogo. Las plantillas
     * sin slug (complementarias) no se bloquean por nombre: en cinco de las
     * siete el nombre del catálogo no coincide con el oficial y no hay otra
     * correspondencia aprobada (INC-001, pendiente de decisión).
     *
     * @param array<string, array{headers?: list<mixed>, rows?: list<list<mixed>>}> $hojasCrudas
     * @return string|null motivo de invalidez, o null si es válido
     */
    public static function motivoOficialInvalido(array $hojasCrudas, string $nombrePlantilla, ?string $slug): ?string
    {
        $hojasDeDatos = 0;

        foreach ($hojasCrudas as $nombreHoja => $hoja) {
            if (self::rolDeHoja((string) $nombreHoja) === self::ROL_INFORMACION) {
                continue;
            }

            if (self::encabezados($hoja['headers'] ?? []) === []) {
                return self::MOTIVO_ESTRUCTURA;
            }

            $hojasDeDatos++;
        }

        if ($hojasDeDatos === 0) {
            return self::MOTIVO_ESTRUCTURA;
        }

        $identidad = self::identidad($hojasCrudas);

        if ($identidad === null || !$identidad['control'] || !self::identidadCompleta($identidad)) {
            return self::MOTIVO_INFO;
        }

        if ($slug !== null && $slug !== '' && !self::mismoNombre($identidad['nombre'], $nombrePlantilla)) {
            return self::MOTIVO_IDENTIDAD;
        }

        return null;
    }

    /**
     * ¿La definición declara exactamente las hojas de datos y los
     * encabezados del archivo oficial? (definiciones curadas)
     *
     * @param array<string, array{headers?: list<mixed>}> $hojasCrudas
     */
    public static function coincideConOficial(array $definicion, array $hojasCrudas): bool
    {
        $oficial = [];
        $declarado = [];

        foreach ($hojasCrudas as $nombreHoja => $hoja) {
            if (self::rolDeHoja((string) $nombreHoja) === self::ROL_DATOS) {
                $oficial[(string) $nombreHoja] = self::encabezados($hoja['headers'] ?? []);
            }
        }

        foreach ($definicion['sheets'] ?? [] as $hoja) {
            if (self::rolDeHoja((string) ($hoja['name'] ?? '')) === self::ROL_DATOS) {
                $declarado[(string) $hoja['name']] = array_column($hoja['columns'] ?? [], 'name');
            }
        }

        return self::ordenado($oficial) === self::ordenado($declarado);
    }

    /**
     * Marca la estructura exigible de una definición oficial ya resuelta.
     *
     * @param array{nombre?: ?string, codigo?: ?string}|null $identidad identidad del archivo oficial, si se conoce
     */
    public static function marcar(array $definicion, ?array $identidad = null): array
    {
        $tieneInfo = false;

        foreach ($definicion['sheets'] ?? [] as $i => $hoja) {
            $rol = self::rolDeHoja((string) ($hoja['name'] ?? ''));
            $hoja['role'] = $rol;
            $hoja['must_exist'] = true;

            if ($rol === self::ROL_INFORMACION) {
                $tieneInfo = true;
                $hoja['columns'] = [];
            } else {
                foreach ($hoja['columns'] ?? [] as $j => $columna) {
                    $hoja['columns'][$j]['must_exist'] = true;
                }
            }

            $definicion['sheets'][$i] = $hoja;
        }

        if (!$tieneInfo) {
            $definicion['sheets'][] = [
                'name' => self::HOJA_INFO,
                'required' => false,
                'columns' => [],
                'role' => self::ROL_INFORMACION,
                'must_exist' => true,
            ];
        }

        if (self::identidadCompleta($identidad)) {
            $definicion['identidad'] = ['nombre' => $identidad['nombre'], 'codigo' => $identidad['codigo']];
        }

        return $definicion;
    }

    /**
     * Encabezados de texto, sin vacíos ni repetidos, en su orden original.
     *
     * @param list<mixed> $encabezadosCrudos
     * @return list<string>
     */
    public static function encabezados(array $encabezadosCrudos): array
    {
        $resultado = [];

        foreach ($encabezadosCrudos as $encabezado) {
            $nombre = is_string($encabezado) ? trim($encabezado) : '';

            if ($nombre !== '' && !in_array($nombre, $resultado, true)) {
                $resultado[] = $nombre;
            }
        }

        return $resultado;
    }

    /**
     * @param array<string, list<string>> $hojas
     * @return array<string, list<string>>
     */
    private static function ordenado(array $hojas): array
    {
        ksort($hojas);

        return array_map(static function (array $nombres): array {
            sort($nombres);

            return $nombres;
        }, $hojas);
    }

    private static function texto(mixed $valor): string
    {
        return is_scalar($valor) ? trim((string) preg_replace('/\s+/u', ' ', (string) $valor)) : '';
    }
}
