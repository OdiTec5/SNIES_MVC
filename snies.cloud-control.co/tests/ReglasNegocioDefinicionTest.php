<?php

declare(strict_types=1);

namespace Tests;

use Nucleo\Database;
use Nucleo\Env;
use PHPUnit\Framework\TestCase;
use Servicio\Prevalidacion\Definiciones\InscritosTemplate;
use Servicio\Prevalidacion\Definiciones\RelacionInscritosTemplate;
use Servicio\Prevalidacion\DefinicionesPorPlantilla;
use Servicio\Prevalidacion\EstructuraOficialDefinicion;
use Servicio\Prevalidacion\ReglasNegocioDefinicion;
use Servicio\Prevalidacion\TransversalParticipantesSaneador;

/**
 * Sprint 3B — enriquecedor declarativo de las tres reglas. Todas las
 * pruebas son puras (definiciones sintéticas), salvo
 * `test_las_exclusiones_historicas_corresponden_a_slugs_reales_del_catalogo`,
 * que solo LEE el catálogo de la base aislada.
 */
class ReglasNegocioDefinicionTest extends TestCase
{
    private const FUENTES = ['1', '2', '3', '4', '5', '6', '7', '8'];

    /** @param list<string|array> $columnas */
    private function hoja(string $nombre, array $columnas): array
    {
        return [
            'name' => $nombre,
            'required' => false,
            'columns' => array_map(
                static fn ($c) => is_array($c) ? $c : ['name' => $c, 'required' => true, 'read_as' => 'text'],
                $columnas
            ),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function columnas(array $definicion, int $hoja = 0): array
    {
        $resultado = [];

        foreach ($definicion['sheets'][$hoja]['columns'] as $columna) {
            $resultado[$columna['name']] = $columna;
        }

        return $resultado;
    }

    // ===================== Regla 01: periodo =====================

    public function test_anio_y_semestre_exactos_reciben_periodo_ref_sin_cambiar_su_obligatoriedad(): void
    {
        $definicion = ['sheets' => [$this->hoja('H', [
            ['name' => 'AÑO', 'required' => false, 'read_as' => 'text'],
            ['name' => 'SEMESTRE', 'required' => true, 'read_as' => 'text'],
            'OTRA',
        ])]];

        $columnas = $this->columnas(ReglasNegocioDefinicion::aplicar($definicion, 'estudiantil', 'admitidos'));

        self::assertSame('anio', $columnas['AÑO']['periodo_ref']);
        self::assertSame('semestre', $columnas['SEMESTRE']['periodo_ref']);
        self::assertFalse($columnas['AÑO']['required']);
        self::assertTrue($columnas['SEMESTRE']['required']);
        self::assertArrayNotHasKey('periodo_ref', $columnas['OTRA']);
    }

    public function test_encabezados_semejantes_nunca_activan_la_regla_de_periodo(): void
    {
        $semejantes = [
            'PERIODO', 'AÑO_PRIMER_CURSO', 'SEMESTRE_PRIMER_CURSO', 'AÑO_PRODUCTO', 'HORAS_DEDICACION_SEMESTRE',
            'SALDO_AÑO_ANTERIOR', 'VALOR_PERIODO_ACTUAL', 'VALOR_PERIODO_ANTERIOR', 'año', 'ANO', 'ANIO', 'AÑO ', 'Semestre',
        ];

        $columnas = $this->columnas(ReglasNegocioDefinicion::aplicar(['sheets' => [$this->hoja('H', $semejantes)]], 'financiero', 'x'));

        foreach ($columnas as $nombre => $columna) {
            self::assertArrayNotHasKey('periodo_ref', $columna, "'{$nombre}' no es el periodo de reporte.");
        }
    }

    public function test_hoja_solo_con_anio_o_solo_con_semestre_marca_solo_ese_campo(): void
    {
        $definicion = ['sheets' => [$this->hoja('ANUAL', ['AÑO', 'VALOR']), $this->hoja('SOLO_SEM', ['SEMESTRE', 'X'])]];
        $resultado = ReglasNegocioDefinicion::aplicar($definicion, 'financiero', null);

        self::assertSame('anio', $this->columnas($resultado, 0)['AÑO']['periodo_ref']);
        self::assertArrayNotHasKey('periodo_ref', $this->columnas($resultado, 0)['VALOR']);
        self::assertSame('semestre', $this->columnas($resultado, 1)['SEMESTRE']['periodo_ref']);
    }

    public function test_plantilla_complementaria_sin_slug_y_sin_modulo_tambien_recibe_la_regla_de_periodo(): void
    {
        $columnas = $this->columnas(ReglasNegocioDefinicion::aplicar(['sheets' => [$this->hoja('H', ['AÑO', 'SEMESTRE'])]]));

        self::assertSame('anio', $columnas['AÑO']['periodo_ref']);
        self::assertSame('semestre', $columnas['SEMESTRE']['periodo_ref']);
    }

    public function test_periodo_ref_ya_declarado_se_conserva(): void
    {
        $definicion = ['sheets' => [$this->hoja('H', [['name' => 'AÑO', 'periodo_ref' => 'anio', 'type' => 'integer']])]];

        self::assertSame($definicion, ReglasNegocioDefinicion::aplicar($definicion, 'estudiantil', 'relacion'));
    }

    public function test_exclusiones_historicas_solo_desactivan_la_regla_de_periodo(): void
    {
        foreach (ReglasNegocioDefinicion::PLANTILLAS_EXCLUIDAS_PERIODO as $slug) {
            $definicion = ['sheets' => [$this->hoja('H', ['AÑO', 'SEMESTRE', 'MOVILIDAD_POR_CONVENIO', 'CODIGO_CONVENIO'])]];
            $columnas = $this->columnas(ReglasNegocioDefinicion::aplicar($definicion, 'extension', $slug));

            self::assertArrayNotHasKey('periodo_ref', $columnas['AÑO'], $slug);
            self::assertArrayNotHasKey('periodo_ref', $columnas['SEMESTRE'], $slug);
            self::assertArrayHasKey('required_when', $columnas['CODIGO_CONVENIO'], 'Las demás reglas siguen activas.');
        }
    }

    public function test_las_exclusiones_historicas_corresponden_a_slugs_reales_del_catalogo(): void
    {
        if (!in_array('mysql', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requiere pdo_mysql.');
        }

        Env::load(dirname(__DIR__) . '/.env');

        try {
            $pdo = Database::getConnection();
        } catch (\Throwable $e) {
            self::markTestSkipped('Requiere MariaDB en ejecución: ' . $e->getMessage());
        }

        $esperados = [
            2634 => 'derechos pecuniarios hasta 2017',
            2635 => 'valor matrícula por programa hasta 2017',
            2194 => 'histórico',
        ];
        $stmt = $pdo->prepare('SELECT slug FROM plantillas WHERE id = :id');

        foreach ($esperados as $id => $slug) {
            $stmt->execute(['id' => $id]);
            self::assertSame($slug, $stmt->fetchColumn(), "Plantilla {$id}");
        }

        self::assertSame(array_values($esperados), ReglasNegocioDefinicion::PLANTILLAS_EXCLUIDAS_PERIODO);
    }

    // ===================== Regla 02: convenio =====================

    public function test_convenio_se_declara_en_los_cuatro_modulos_autorizados(): void
    {
        foreach (ReglasNegocioDefinicion::MODULOS_REGLAS_CONDICIONALES as $modulo) {
            $definicion = ['sheets' => [$this->hoja('MOV', ['MOVILIDAD_POR_CONVENIO', 'OTRA', 'CODIGO_CONVENIO'])]];
            $columnas = $this->columnas(ReglasNegocioDefinicion::aplicar($definicion, $modulo, 'x'));

            self::assertSame(['S', 'N'], $columnas['MOVILIDAD_POR_CONVENIO']['allowed_values'], $modulo);
            self::assertTrue($columnas['MOVILIDAD_POR_CONVENIO']['required'], 'Obligatoriedad original de la movilidad.');
            self::assertTrue($columnas['CODIGO_CONVENIO']['required'], '`required` no se desactiva globalmente.');
            self::assertSame(['column' => 'MOVILIDAD_POR_CONVENIO', 'in' => ['S']], $columnas['CODIGO_CONVENIO']['required_when']);
            self::assertSame(['column' => 'MOVILIDAD_POR_CONVENIO', 'in' => ['N']], $columnas['CODIGO_CONVENIO']['empty_when']);
        }
    }

    public function test_convenio_no_depende_del_orden_de_las_columnas(): void
    {
        $definicion = ['sheets' => [$this->hoja('MOV', ['CODIGO_CONVENIO', 'A', 'B', 'MOVILIDAD_POR_CONVENIO'])]];
        $columnas = $this->columnas(ReglasNegocioDefinicion::aplicar($definicion, 'internacionalizacion', 'x'));

        self::assertArrayHasKey('required_when', $columnas['CODIGO_CONVENIO']);
        self::assertArrayHasKey('allowed_values', $columnas['MOVILIDAD_POR_CONVENIO']);
    }

    public function test_convenio_fuera_de_alcance_no_cambia_nada(): void
    {
        $definicion = ['sheets' => [$this->hoja('MOV', ['MOVILIDAD_POR_CONVENIO', 'CODIGO_CONVENIO'])]];

        foreach (['estudiantil', 'participante', 'financiero', null] as $modulo) {
            self::assertSame($definicion, ReglasNegocioDefinicion::aplicar($definicion, $modulo, 'x'), var_export($modulo, true));
        }

        // Convenios internacionales (2617): CODIGO_CONVENIO sin MOVILIDAD_POR_CONVENIO.
        $convenios = ['sheets' => [$this->hoja('CONVENIOS_INTERNACIONALES', ['CODIGO_CONVENIO', 'ID_TIPO_CONVENIO'])]];
        self::assertSame($convenios, ReglasNegocioDefinicion::aplicar($convenios, 'internacionalizacion', 'convenios int'));

        // Los encabezados en hojas distintas no se combinan.
        $separadas = ['sheets' => [$this->hoja('A', ['MOVILIDAD_POR_CONVENIO']), $this->hoja('B', ['CODIGO_CONVENIO'])]];
        self::assertSame($separadas, ReglasNegocioDefinicion::aplicar($separadas, 'internacionalizacion', 'x'));
    }

    // ===================== Regla 03: financiación internacional =====================

    private function hojaFinanciacion(string $nombre, string $columnaValor, bool $fuenteObligatoria = false): array
    {
        return $this->hoja($nombre, [
            'ID_FUENTE_NACIONAL_INVESTIG', 'VALOR_FINANCIACION_NACIONAL',
            ['name' => 'ID_FUENTE_INTERNACIONAL', 'required' => $fuenteObligatoria, 'read_as' => 'text', 'max_length' => 2],
            'ID_PAIS_FINANCIADOR',
            $columnaValor,
        ]);
    }

    public function test_financiacion_internacional_declara_fuente_y_dependientes(): void
    {
        foreach (ReglasNegocioDefinicion::MODULOS_REGLAS_CONDICIONALES as $modulo) {
            $definicion = ['sheets' => [$this->hojaFinanciacion('MOV', 'VALOR_FINANCIACION_INTERNAC')]];
            $columnas = $this->columnas(ReglasNegocioDefinicion::aplicar($definicion, $modulo, 'x'));
            $condicion = ['column' => 'ID_FUENTE_INTERNACIONAL', 'in' => self::FUENTES];

            self::assertSame(self::FUENTES, $columnas['ID_FUENTE_INTERNACIONAL']['allowed_values'], $modulo);
            self::assertFalse($columnas['ID_FUENTE_INTERNACIONAL']['required'], 'La fuente sigue siendo opcional.');
            self::assertSame(2, $columnas['ID_FUENTE_INTERNACIONAL']['max_length'], 'Se conservan las reglas originales.');
            self::assertSame($condicion, $columnas['ID_PAIS_FINANCIADOR']['required_when']);
            self::assertSame($condicion, $columnas['VALOR_FINANCIACION_INTERNAC']['required_when']);
            self::assertArrayNotHasKey('empty_when', $columnas['ID_PAIS_FINANCIADOR'], 'No se prohíbe informarlos sin fuente.');
            self::assertArrayNotHasKey('empty_when', $columnas['VALOR_FINANCIACION_INTERNAC']);
            self::assertSame(['name' => 'ID_FUENTE_NACIONAL_INVESTIG', 'required' => true, 'read_as' => 'text'], $columnas['ID_FUENTE_NACIONAL_INVESTIG']);
            self::assertSame(['name' => 'VALOR_FINANCIACION_NACIONAL', 'required' => true, 'read_as' => 'text'], $columnas['VALOR_FINANCIACION_NACIONAL']);
        }
    }

    public function test_financiacion_con_encabezados_incompletos_o_fuera_de_alcance_no_cambia(): void
    {
        $incompleta = ['sheets' => [$this->hoja('PROY_INVEST_FTE_INTERNACIONAL', [
            ['name' => 'ID_FUENTE_INTERNACIONAL', 'required' => false], 'ID_PAIS_FINANCIADOR', 'VALOR_FINANCIACION',
        ])]];
        self::assertSame($incompleta, ReglasNegocioDefinicion::aplicar($incompleta, 'investigacion', 'x'));

        $completa = ['sheets' => [$this->hojaFinanciacion('MOV', 'VALOR_FINANCIACION_INTERNAC')]];
        self::assertSame($completa, ReglasNegocioDefinicion::aplicar($completa, 'estudiantil', 'x'));
        self::assertSame($completa, ReglasNegocioDefinicion::aplicar($completa, null, 'x'));
    }

    public function test_financiacion_no_aplica_si_la_fuente_es_obligatoria_en_la_definicion(): void
    {
        $definicion = ['sheets' => [$this->hojaFinanciacion('MOV', 'VALOR_FINANCIACION_INTERNAC', true)]];

        self::assertSame($definicion, ReglasNegocioDefinicion::aplicar($definicion, 'internacionalizacion', 'x'));
    }

    public function test_equivalencia_vlr_solo_en_las_tres_hojas_verificadas_de_extension(): void
    {
        foreach (['ACTIVIDAD_CULTURAL', 'CONSULTORIA', 'EVENTO_CULTURAL'] as $hoja) {
            $definicion = ['sheets' => [$this->hojaFinanciacion($hoja, 'VLR_FINANCIACION_INTERNACIONAL')]];
            $columnas = $this->columnas(ReglasNegocioDefinicion::aplicar($definicion, 'extension', 'x'));

            self::assertArrayHasKey('required_when', $columnas['VLR_FINANCIACION_INTERNACIONAL'], $hoja);
            self::assertArrayHasKey('required_when', $columnas['ID_PAIS_FINANCIADOR'], $hoja);
        }

        // Bienestar ACTIVIDAD_BIENESTAR: no cumple los criterios documentales -> sin cambios.
        $bienestar = ['sheets' => [$this->hojaFinanciacion('ACTIVIDAD_BIENESTAR', 'VLR_FINANCIACION_INTERNACIONAL')]];
        self::assertSame($bienestar, ReglasNegocioDefinicion::aplicar($bienestar, 'bienestar', 'actividad de bienestar'));

        // Misma hoja en otro módulo, u otra hoja de extensión: sin equivalencia.
        $otroModulo = ['sheets' => [$this->hojaFinanciacion('CONSULTORIA', 'VLR_FINANCIACION_INTERNACIONAL')]];
        self::assertSame($otroModulo, ReglasNegocioDefinicion::aplicar($otroModulo, 'investigacion', 'x'));

        $otraHoja = ['sheets' => [$this->hojaFinanciacion('PROYECTOS_EXTENSION', 'VLR_FINANCIACION_INTERNACIONAL')]];
        self::assertSame($otraHoja, ReglasNegocioDefinicion::aplicar($otraHoja, 'extension', 'x'));
    }

    // ===================== Propiedades generales =====================

    public function test_es_idempotente_y_conserva_las_demas_claves(): void
    {
        $definicion = [
            'name' => 'X',
            'version' => 'auto',
            'auto_generado' => true,
            'sheets' => [
                $this->hoja('MOV', ['AÑO', 'SEMESTRE', 'MOVILIDAD_POR_CONVENIO', 'CODIGO_CONVENIO']),
                $this->hojaFinanciacion('MOV2', 'VALOR_FINANCIACION_INTERNAC'),
                ['name' => 'INFO', 'required' => false, 'columns' => [['name' => 'TEXTO', 'required' => false]]],
            ],
        ];

        $una = ReglasNegocioDefinicion::aplicar($definicion, 'internacionalizacion', 'x');

        self::assertSame($una, ReglasNegocioDefinicion::aplicar($una, 'internacionalizacion', 'x'));
        self::assertSame(['X', 'auto', true], [$una['name'], $una['version'], $una['auto_generado']]);
        self::assertSame($definicion['sheets'][2], $una['sheets'][2]);
        self::assertSame(array_column($definicion['sheets'][0]['columns'], 'name'), array_column($una['sheets'][0]['columns'], 'name'));
    }

    public function test_definicion_vacia_o_sin_hojas_no_falla(): void
    {
        self::assertSame([], ReglasNegocioDefinicion::aplicar([], 'extension', 'x'));
        self::assertSame(['sheets' => []], ReglasNegocioDefinicion::aplicar(['sheets' => []], 'extension', 'x'));
    }

    // ===================== Integración con resolverParaPrevalidar() (curadas) =====================

    public function test_inscritos_curada_recibe_la_regla_de_periodo_conservando_su_tipo(): void
    {
        $resuelta = DefinicionesPorPlantilla::resolverParaPrevalidar('inscritos', 'Actualizar documento inscritos', null, 'estudiantil');
        $columnas = $this->columnas($resuelta['definicion']);

        self::assertSame('curada', $resuelta['origen']);
        self::assertSame('anio', $columnas['AÑO']['periodo_ref']);
        self::assertSame('semestre', $columnas['SEMESTRE']['periodo_ref']);
        self::assertSame('integer', $columnas['AÑO']['type']);
        self::assertFalse($columnas['AÑO']['required']);

        // Fuera de AÑO/SEMESTRE, la definición es la curada original (ya saneada).
        $original = TransversalParticipantesSaneador::sanear(InscritosTemplate::get(), 'inscritos');
        foreach ($original['sheets'][0]['columns'] as $j => $columna) {
            $resultante = $resuelta['definicion']['sheets'][0]['columns'][$j];
            // INC-001: toda columna oficial lleva además la marca estructural.
            self::assertTrue($resultante['must_exist']);
            unset($resultante['periodo_ref'], $resultante['must_exist']);
            self::assertSame($columna, $resultante);
        }
    }

    public function test_relacion_conserva_su_mecanismo_existente_sin_cambios(): void
    {
        $resuelta = DefinicionesPorPlantilla::resolverParaPrevalidar('relacion', 'Inscritos - relación de inscritos', null, 'estudiantil');

        // INC-001: lo único que se añade es la marca estructural (hojas, columnas e INFO).
        // Sprint 6.1: y la advertencia documental de periodo abierto (manual 3.1), que no toca columnas ni relaciones.
        $sinAdvertencias = $resuelta['definicion'];
        self::assertSame(['ADV_PERIODO_ABIERTO_HECAA'], array_column($sinAdvertencias['sheets'][0]['advertencias'] ?? [], 'id'));
        unset($sinAdvertencias['sheets'][0]['advertencias']);
        self::assertSame(
            EstructuraOficialDefinicion::marcar(TransversalParticipantesSaneador::sanear(RelacionInscritosTemplate::get(), 'relacion')),
            $sinAdvertencias
        );
        self::assertSame(['INSCRITO', 'INFO'], array_column($resuelta['definicion']['sheets'], 'name'));

        foreach (TransversalParticipantesSaneador::sanear(RelacionInscritosTemplate::get(), 'relacion')['sheets'][0]['columns'] as $j => $columna) {
            self::assertSame($columna + ['must_exist' => true], $resuelta['definicion']['sheets'][0]['columns'][$j]);
        }
    }

    public function test_llamada_anterior_sin_modulo_sigue_funcionando(): void
    {
        $resuelta = DefinicionesPorPlantilla::resolverParaPrevalidar('inscritos', 'Inscritos', null);

        self::assertSame('curada', $resuelta['origen']);
        self::assertSame('anio', $this->columnas($resuelta['definicion'])['AÑO']['periodo_ref']);
    }
}
