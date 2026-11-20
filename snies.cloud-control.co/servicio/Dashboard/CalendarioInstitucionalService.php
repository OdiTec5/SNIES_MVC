<?php

declare(strict_types=1);

namespace Servicio\Dashboard;

/**
 * Fechas institucionales de reporte (Sprint "Dashboard institucional:
 * calendario, semáforo, progreso y estadísticas"). Pura y sin E/S: no
 * existe ninguna tabla de "fechas institucionales" en el esquema (ver
 * auditoría previa del sprint) y el encargo exige conservar literalmente
 * estos textos y fechas — por eso están fijos aquí, no en base de datos.
 *
 * Dos conjuntos de datos deliberadamente separados, porque el encargo
 * los trata distinto:
 * - `mensajesInstitucionales()`: EXACTAMENTE 3 mensajes (secciones 2 y 4
 *   del encargo), cada uno con su texto literal completo — el corte
 *   semestral es UN solo mensaje que menciona ambas fechas juntas
 *   ("30 de junio / 15 de diciembre").
 * - `eventosDelMes()`: 4 marcas individuales en el calendario (sección
 *   3), una por cada fecha puntual — el corte semestral aporta DOS
 *   marcas (30 jun y 15 dic), una por mensaje.
 *
 * Distinción deliberada que el propio encargo exige no confundir: estas
 * son fechas de PLAZO INTERNO (30 jun / 15 dic / 30 sep / 15 nov) — la
 * referencia normativa oficial (Resol. 9573 del 2021: 31 Jul - 31 Ene)
 * es solo una NOTA informativa asociada al corte semestral, nunca una
 * fecha equivalente ni usada para calcular el semáforo.
 */
final class CalendarioInstitucionalService
{
    public const CLASIFICACION_REPORTE_INTERNO = 'reporte_interno';

    /** Petición del usuario: "agrega las fechas 31 Jul / 31 Ene como fechas de reporte oficial... que aparezca la resolución al darle clic". */
    public const CLASIFICACION_FECHA_OFICIAL = 'fecha_oficial';

    private const NOTA_OFICIAL_SEMESTRAL = 'Resol. 9573 del 2021: 31 Jul - 31 Ene.';

    private const TITULO_RESOLUCION = 'Resolución 9573 del 2021';

    /**
     * Módulos (por slug real, confirmado en la auditoría contra la tabla
     * `modulos`) que cierran con el corte semestral de Población
     * Estudiantil — usado por el semáforo para saber qué corte le
     * corresponde a cada módulo.
     *
     * @var list<string>
     */
    private const MODULOS_CORTE_SEMESTRAL = [
        'estudiantil', 'recurso-humano', 'institucional', 'extension',
        'bienestar', 'internacionalizacion', 'investigacion',
    ];

    private const MODULOS_CORTE_FINANCIERO = ['financiero'];

    private const MODULOS_CORTE_DERECHOS_PECUNIARIOS = ['derechos-pecuniarios'];

    /**
     * Los 3 mensajes institucionales OBLIGATORIOS (sección 2 del
     * encargo), con su texto literal — deben aparecer siempre, sin
     * resumir módulos ni alterar fechas.
     *
     * @return list<array{titulo:string,nota:string}>
     */
    public function mensajesInstitucionales(): array
    {
        return [
            [
                'titulo' => 'Primer / Segundo Semestre · Corte de Plantillas de Población Estudiantil',
                'nota' => '30 de junio / 15 de diciembre (' . self::NOTA_OFICIAL_SEMESTRAL . ') '
                    . 'Módulos que cierran: Población Estudiantil, Recurso Humano, Información '
                    . 'Institucional, Extensión, Bienestar, Internacionalización, Investigación.',
            ],
            [
                'titulo' => 'Información Financiera · Tercer Trimestre',
                'nota' => '30 de septiembre.',
            ],
            [
                'titulo' => 'Derechos Pecuniarios · Vigencia Año Siguiente',
                'nota' => '15 de noviembre.',
            ],
        ];
    }

    /**
     * Las 4 fechas puntuales de PLAZO INTERNO (sección 3 del encargo
     * original): `dia`/`mes` son recurrentes cada año; `modulos` son los
     * slugs reales que ese corte gobierna (usado por `corteParaModulo()`
     * para el semáforo). Las 2 fechas OFICIALES (31 jul / 31 ene, pedidas
     * aparte por el usuario) viven en `eventosOficiales()`, NUNCA aquí:
     * `modulos` quedaría vacío y rompería silenciosamente la intención de
     * "sin corte aplicable" si se mezclaran en esta misma lista.
     *
     * @return list<array{dia:int,mes:int,titulo:string,modulos:list<string>}>
     */
    private static function eventos(): array
    {
        return [
            [
                'dia' => 30,
                'mes' => 6,
                'titulo' => 'Primer corte · Población Estudiantil',
                'modulos' => self::MODULOS_CORTE_SEMESTRAL,
            ],
            [
                'dia' => 15,
                'mes' => 12,
                'titulo' => 'Segundo corte · Población Estudiantil',
                'modulos' => self::MODULOS_CORTE_SEMESTRAL,
            ],
            [
                'dia' => 30,
                'mes' => 9,
                'titulo' => 'Información Financiera · Tercer Trimestre',
                'modulos' => self::MODULOS_CORTE_FINANCIERO,
            ],
            [
                'dia' => 15,
                'mes' => 11,
                'titulo' => 'Derechos Pecuniarios · Vigencia Año Siguiente',
                'modulos' => self::MODULOS_CORTE_DERECHOS_PECUNIARIOS,
            ],
        ];
    }

    /**
     * Las 2 fechas OFICIALES de reporte según la Resol. 9573 del 2021
     * (31 de julio y 31 de enero) — puramente informativas: a propósito
     * NUNCA se usan en `corteParaModulo()` (no gobiernan semáforo ni
     * módulo alguno), para no contradecir la advertencia explícita del
     * encargo original de no declarar extemporáneo un reporte usando la
     * fecha oficial cuando el plazo interno es distinto.
     *
     * @return list<array{dia:int,mes:int,titulo:string}>
     */
    private static function eventosOficiales(): array
    {
        return [
            ['dia' => 31, 'mes' => 7, 'titulo' => self::TITULO_RESOLUCION],
            ['dia' => 31, 'mes' => 1, 'titulo' => self::TITULO_RESOLUCION],
        ];
    }

    /**
     * Texto informativo que debe mostrarse al hacer clic sobre una fecha
     * oficial del calendario — mismo texto ya aprobado/usado en
     * `mensajesInstitucionales()`, nunca contenido legal inventado.
     */
    public function textoResolucionOficial(): string
    {
        return self::TITULO_RESOLUCION . ': periodo de reporte oficial del 31 de julio al 31 de enero. '
            . 'Esta es la fecha OFICIAL de referencia normativa — no sustituye los plazos internos '
            . 'institucionales (30 de junio / 15 de diciembre, 30 de septiembre, 15 de noviembre), que son '
            . 'los que determinan el semáforo de cumplimiento de este panel.';
    }

    /**
     * Eventos institucionales que caen en un mes/año concreto (para
     * pintar el calendario): combina los de plazo interno
     * (`clasificacion` = CLASIFICACION_REPORTE_INTERNO) con los
     * oficiales (`clasificacion` = CLASIFICACION_FECHA_OFICIAL).
     *
     * @return list<array{dia:int,mes:int,anio:int,titulo:string,clasificacion:string}>
     */
    public function eventosDelMes(int $anio, int $mes): array
    {
        $eventos = [];

        foreach (self::eventos() as $evento) {
            if ($evento['mes'] !== $mes) {
                continue;
            }

            $eventos[] = [
                'dia' => $evento['dia'],
                'mes' => $mes,
                'anio' => $anio,
                'titulo' => $evento['titulo'],
                'clasificacion' => self::CLASIFICACION_REPORTE_INTERNO,
            ];
        }

        foreach (self::eventosOficiales() as $evento) {
            if ($evento['mes'] !== $mes) {
                continue;
            }

            $eventos[] = [
                'dia' => $evento['dia'],
                'mes' => $mes,
                'anio' => $anio,
                'titulo' => $evento['titulo'],
                'clasificacion' => self::CLASIFICACION_FECHA_OFICIAL,
            ];
        }

        usort($eventos, static fn (array $a, array $b): int => $a['dia'] <=> $b['dia']);

        return $eventos;
    }

    /**
     * Petición del usuario ("si no hay una cercana a vencer que muestre
     * la fecha del siguiente reporte interno"): la PRÓXIMA fecha de
     * plazo interno en general, sin acotar a ningún módulo — el mínimo
     * de las 4 próximas ocurrencias que ya calcula `proximaOcurrencia()`.
     * Usada por el controlador solo cuando ningún módulo está en rojo ni
     * en amarillo (si lo hubiera, se prefiere mostrar ESE módulo, no el
     * próximo corte en abstracto).
     *
     * @return array{titulo:string,fecha:\DateTimeImmutable}
     */
    public function proximoReporteInterno(\DateTimeImmutable $hoy): array
    {
        $candidatos = array_map(
            fn (array $evento): array => [
                'titulo' => $evento['titulo'],
                'fecha' => $this->proximaOcurrencia($evento['dia'], $evento['mes'], $hoy),
            ],
            self::eventos()
        );

        usort($candidatos, static fn (array $a, array $b): int => $a['fecha'] <=> $b['fecha']);

        return $candidatos[0];
    }

    /**
     * El corte de plazo interno aplicable HOY a un módulo (por slug
     * real), eligiendo siempre la fecha futura más próxima de ese tipo:
     * si ya pasó la de este año, se usa la misma fecha del año siguiente.
     * `null` si el módulo no tiene ningún corte institucional definido
     * (p. ej. el módulo "Participante") — el semáforo debe mostrar "Sin
     * información" en ese caso, nunca inventar un corte.
     *
     * CORRECCIÓN (sprint correctivo "Ajustes funcionales...", ajuste 2):
     * un módulo del corte semestral (p. ej. 'estudiantil') aparece en DOS
     * entradas de `eventos()` (30 jun Y 15 dic) — la versión anterior
     * retornaba en el PRIMER `in_array()` que coincidía, así que para
     * esos módulos SIEMPRE resolvía contra el 30 de junio (saltando al
     * año siguiente en cuanto esa fecha pasaba) y nunca consideraba el 15
     * de diciembre intermedio, aunque fuera la fecha realmente más
     * próxima. Ahora se recopilan TODAS las entradas que gobiernan el
     * módulo y se devuelve la de fecha más próxima — el mismo criterio
     * que ya usaban `proximoReporteInterno()` y la tarjeta del
     * encargo anterior, solo que acotado a un módulo.
     *
     * @return array{fecha:\DateTimeImmutable,titulo:string}|null
     */
    public function corteParaModulo(string $moduloSlug, \DateTimeImmutable $hoy): ?array
    {
        $candidatos = [];

        foreach (self::eventos() as $evento) {
            if (!in_array($moduloSlug, $evento['modulos'], true)) {
                continue;
            }

            $candidatos[] = [
                'fecha' => $this->proximaOcurrencia($evento['dia'], $evento['mes'], $hoy),
                'titulo' => $evento['titulo'],
            ];
        }

        if ($candidatos === []) {
            return null;
        }

        usort($candidatos, static fn (array $a, array $b): int => $a['fecha'] <=> $b['fecha']);

        return $candidatos[0];
    }

    private function proximaOcurrencia(int $dia, int $mes, \DateTimeImmutable $hoy): \DateTimeImmutable
    {
        $hoySinHora = $hoy->setTime(0, 0);
        $esteAnio = $hoySinHora->setDate((int) $hoy->format('Y'), $mes, $dia);

        return $esteAnio >= $hoySinHora
            ? $esteAnio
            : $esteAnio->setDate((int) $hoy->format('Y') + 1, $mes, $dia);
    }
}
