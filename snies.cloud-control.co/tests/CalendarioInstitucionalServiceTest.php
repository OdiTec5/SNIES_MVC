<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\Dashboard\CalendarioInstitucionalService;

/**
 * Prueba PURA (sin base de datos) del calendario institucional —
 * Sprint "Dashboard institucional: calendario, semáforo, progreso y
 * estadísticas".
 */
class CalendarioInstitucionalServiceTest extends TestCase
{
    public function test_junio_tiene_el_evento_del_primer_corte_el_dia_30(): void
    {
        $eventos = (new CalendarioInstitucionalService())->eventosDelMes(2026, 6);

        self::assertCount(1, $eventos);
        self::assertSame(30, $eventos[0]['dia']);
        self::assertSame(CalendarioInstitucionalService::CLASIFICACION_REPORTE_INTERNO, $eventos[0]['clasificacion']);
        self::assertStringContainsString('Primer corte', $eventos[0]['titulo']);
    }

    public function test_diciembre_tiene_el_evento_del_segundo_corte_el_dia_15(): void
    {
        $eventos = (new CalendarioInstitucionalService())->eventosDelMes(2026, 12);

        self::assertCount(1, $eventos);
        self::assertSame(15, $eventos[0]['dia']);
        self::assertStringContainsString('Segundo corte', $eventos[0]['titulo']);
    }

    public function test_septiembre_tiene_el_evento_financiero_el_dia_30(): void
    {
        $eventos = (new CalendarioInstitucionalService())->eventosDelMes(2026, 9);

        self::assertCount(1, $eventos);
        self::assertSame(30, $eventos[0]['dia']);
        self::assertStringContainsString('Información Financiera', $eventos[0]['titulo']);
    }

    public function test_noviembre_tiene_el_evento_de_derechos_pecuniarios_el_dia_15(): void
    {
        $eventos = (new CalendarioInstitucionalService())->eventosDelMes(2026, 11);

        self::assertCount(1, $eventos);
        self::assertSame(15, $eventos[0]['dia']);
        self::assertStringContainsString('Derechos Pecuniarios', $eventos[0]['titulo']);
    }

    public function test_un_mes_sin_fecha_institucional_no_devuelve_eventos(): void
    {
        self::assertSame([], (new CalendarioInstitucionalService())->eventosDelMes(2026, 3));
    }

    /**
     * Las notas fijas deben conservar literalmente el contenido exigido
     * por el encargo: la referencia normativa y los 7 módulos, sin
     * resumir ni alterar fechas.
     */
    public function test_la_nota_del_corte_semestral_conserva_el_texto_normativo_y_los_modulos(): void
    {
        $mensajes = (new CalendarioInstitucionalService())->mensajesInstitucionales();

        $semestral = array_values(array_filter(
            $mensajes,
            static fn (array $m): bool => str_contains($m['titulo'], 'Semestre')
        ))[0];

        self::assertStringContainsString('30 de junio', $semestral['nota']);
        self::assertStringContainsString('Resol. 9573 del 2021: 31 Jul - 31 Ene.', $semestral['nota']);
        self::assertStringContainsString('Población Estudiantil', $semestral['nota']);
        self::assertStringContainsString('Recurso Humano', $semestral['nota']);
        self::assertStringContainsString('Información Institucional', $semestral['nota']);
        self::assertStringContainsString('Extensión', $semestral['nota']);
        self::assertStringContainsString('Bienestar', $semestral['nota']);
        self::assertStringContainsString('Internacionalización', $semestral['nota']);
        self::assertStringContainsString('Investigación', $semestral['nota']);
    }

    public function test_mensajesInstitucionales_devuelve_exactamente_tres(): void
    {
        self::assertCount(3, (new CalendarioInstitucionalService())->mensajesInstitucionales());
    }

    /**
     * El mensaje semestral es UNO solo (no dos), y menciona ambas fechas
     * juntas — tal como lo exige la sección 2 del encargo, a diferencia
     * del calendario (sección 3), que sí marca cada fecha por separado.
     */
    public function test_el_mensaje_semestral_menciona_ambas_fechas_en_un_solo_mensaje(): void
    {
        $mensajes = (new CalendarioInstitucionalService())->mensajesInstitucionales();
        $titulos = array_column($mensajes, 'titulo');

        self::assertContains('Primer / Segundo Semestre · Corte de Plantillas de Población Estudiantil', $titulos);

        $semestral = $mensajes[array_search('Primer / Segundo Semestre · Corte de Plantillas de Población Estudiantil', $titulos, true)];
        self::assertStringContainsString('30 de junio', $semestral['nota']);
        self::assertStringContainsString('15 de diciembre', $semestral['nota']);
    }

    /**
     * Un módulo gobernado por el corte semestral (p. ej. 'estudiantil'),
     * consultado el 1 de enero de 2026, debe resolver al 30 de junio de
     * 2026 (la próxima ocurrencia), nunca al 31 de enero (fecha oficial
     * de referencia, que el encargo prohíbe confundir con el plazo
     * interno).
     */
    public function test_corteParaModulo_resuelve_la_proxima_ocurrencia_del_corte_semestral(): void
    {
        $servicio = new CalendarioInstitucionalService();
        $corte = $servicio->corteParaModulo('estudiantil', new \DateTimeImmutable('2026-01-01'));

        self::assertNotNull($corte);
        self::assertSame('2026-06-30', $corte['fecha']->format('Y-m-d'));
    }

    /**
     * Regresión del bug real encontrado en el sprint correctivo "Ajustes
     * funcionales..." (ajuste 2): 'estudiantil' está gobernado por DOS
     * fechas (30 jun Y 15 dic) — justo después de que pase la primera,
     * debe resolver a la SEGUNDA (15 dic del mismo año), NUNCA saltar
     * directo al 30 de junio del año siguiente saltándose el corte
     * intermedio. Antes de esta corrección, esta prueba fallaba
     * devolviendo '2027-06-30'.
     */
    public function test_corteParaModulo_estudiantil_resuelve_al_15_de_diciembre_tras_pasar_el_30_de_junio(): void
    {
        $servicio = new CalendarioInstitucionalService();
        $corte = $servicio->corteParaModulo('estudiantil', new \DateTimeImmutable('2026-07-01'));

        self::assertNotNull($corte);
        self::assertSame('2026-12-15', $corte['fecha']->format('Y-m-d'));
        self::assertStringContainsString('Segundo corte', $corte['titulo']);
    }

    /**
     * Mismo caso en la fecha exacta mencionada en el encargo (3 de
     * noviembre de 2026): 'estudiantil' debe resolver al 15 de diciembre
     * de ESE año (42 días restantes), no al 30 de junio de 2027.
     */
    public function test_corteParaModulo_estudiantil_el_3_de_noviembre_resuelve_al_15_de_diciembre_del_mismo_anio(): void
    {
        $servicio = new CalendarioInstitucionalService();
        $corte = $servicio->corteParaModulo('estudiantil', new \DateTimeImmutable('2026-11-03'));

        self::assertNotNull($corte);
        self::assertSame('2026-12-15', $corte['fecha']->format('Y-m-d'));
    }

    /**
     * Pasado también el 15 de diciembre, ahora sí debe saltar al 30 de
     * junio del año siguiente (ya no queda ningún corte semestral
     * pendiente en el año en curso).
     */
    public function test_corteParaModulo_estudiantil_tras_pasar_ambos_cortes_salta_al_30_de_junio_del_anio_siguiente(): void
    {
        $servicio = new CalendarioInstitucionalService();
        $corte = $servicio->corteParaModulo('estudiantil', new \DateTimeImmutable('2026-12-16'));

        self::assertNotNull($corte);
        self::assertSame('2027-06-30', $corte['fecha']->format('Y-m-d'));
        self::assertStringContainsString('Primer corte', $corte['titulo']);
    }

    /**
     * Si la fecha de este año ya pasó, se usa la del año siguiente —
     * nunca una fecha en el pasado.
     */
    public function test_corteParaModulo_salta_al_anio_siguiente_si_ya_paso(): void
    {
        $servicio = new CalendarioInstitucionalService();
        $corte = $servicio->corteParaModulo('financiero', new \DateTimeImmutable('2026-10-15'));

        self::assertNotNull($corte);
        self::assertSame('2027-09-30', $corte['fecha']->format('Y-m-d'));
    }

    public function test_corteParaModulo_devuelve_null_para_un_modulo_sin_corte_institucional(): void
    {
        $servicio = new CalendarioInstitucionalService();

        self::assertNull($servicio->corteParaModulo('participante', new \DateTimeImmutable('2026-01-01')));
    }

    public function test_corteParaModulo_identifica_derechos_pecuniarios(): void
    {
        $servicio = new CalendarioInstitucionalService();
        $corte = $servicio->corteParaModulo('derechos-pecuniarios', new \DateTimeImmutable('2026-01-01'));

        self::assertNotNull($corte);
        self::assertSame('2026-11-15', $corte['fecha']->format('Y-m-d'));
        self::assertStringContainsString('Derechos Pecuniarios', $corte['titulo']);
    }

    /**
     * Petición del usuario ("agrega 31 Jul / 31 Ene como fechas de
     * reporte oficial"): julio debe mostrar la fecha oficial del 31,
     * clasificada aparte de los plazos internos.
     */
    public function test_julio_tiene_el_evento_oficial_el_dia_31(): void
    {
        $eventos = (new CalendarioInstitucionalService())->eventosDelMes(2026, 7);

        self::assertCount(1, $eventos);
        self::assertSame(31, $eventos[0]['dia']);
        self::assertSame(CalendarioInstitucionalService::CLASIFICACION_FECHA_OFICIAL, $eventos[0]['clasificacion']);
        self::assertStringContainsString('Resolución 9573', $eventos[0]['titulo']);
    }

    public function test_enero_tiene_el_evento_oficial_el_dia_31(): void
    {
        $eventos = (new CalendarioInstitucionalService())->eventosDelMes(2026, 1);

        self::assertCount(1, $eventos);
        self::assertSame(31, $eventos[0]['dia']);
        self::assertSame(CalendarioInstitucionalService::CLASIFICACION_FECHA_OFICIAL, $eventos[0]['clasificacion']);
        self::assertStringContainsString('Resolución 9573', $eventos[0]['titulo']);
    }

    /**
     * Las fechas oficiales nunca deben alterar el resultado de
     * `corteParaModulo()` — siguen gobernando el semáforo únicamente los
     * 4 plazos internos, tal como exige el encargo original (no declarar
     * extemporáneo con la fecha oficial).
     */
    public function test_las_fechas_oficiales_no_afectan_corteParaModulo(): void
    {
        $servicio = new CalendarioInstitucionalService();
        $corte = $servicio->corteParaModulo('estudiantil', new \DateTimeImmutable('2026-01-01'));

        self::assertNotNull($corte);
        self::assertSame('2026-06-30', $corte['fecha']->format('Y-m-d'));
        self::assertStringNotContainsString('Resolución', $corte['titulo']);
    }

    public function test_textoResolucionOficial_menciona_el_periodo_y_la_advertencia_de_no_confundir(): void
    {
        $texto = (new CalendarioInstitucionalService())->textoResolucionOficial();

        self::assertStringContainsString('Resolución 9573 del 2021', $texto);
        self::assertStringContainsString('31 de julio', $texto);
        self::assertStringContainsString('31 de enero', $texto);
        self::assertStringContainsString('30 de junio', $texto);
        self::assertStringContainsString('15 de diciembre', $texto);
    }

    /**
     * Petición del usuario: cuando ningún módulo está cerca de vencer, la
     * tarjeta de cumplimiento debe mostrar el siguiente reporte interno
     * en general — este método resuelve esa fecha (la más próxima de las
     * 4), nunca una de las 2 fechas oficiales.
     */
    public function test_proximoReporteInterno_devuelve_el_mas_cercano_de_los_4_plazos(): void
    {
        $servicio = new CalendarioInstitucionalService();
        $proximo = $servicio->proximoReporteInterno(new \DateTimeImmutable('2026-11-03'));

        self::assertSame('2026-11-15', $proximo['fecha']->format('Y-m-d'));
        self::assertStringContainsString('Derechos Pecuniarios', $proximo['titulo']);
    }

    public function test_proximoReporteInterno_salta_al_anio_siguiente_cuando_todos_los_plazos_de_este_anio_ya_pasaron(): void
    {
        $servicio = new CalendarioInstitucionalService();
        $proximo = $servicio->proximoReporteInterno(new \DateTimeImmutable('2026-12-20'));

        self::assertSame('2027-06-30', $proximo['fecha']->format('Y-m-d'));
    }
}
