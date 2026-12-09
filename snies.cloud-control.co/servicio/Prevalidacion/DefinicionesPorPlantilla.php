<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion;

use Servicio\Prevalidacion\Definiciones\InscritosTemplate;
use Servicio\Prevalidacion\Definiciones\ParticipanteCasosParcialesRefDemoTemplate;
use Servicio\Prevalidacion\Definiciones\ParticipanteDatosRefDemoTemplate;
use Servicio\Prevalidacion\Definiciones\ParticipanteIncorporacionDemoTemplate;
use Servicio\Prevalidacion\Definiciones\ParticipanteMaestroSinIdDemoTemplate;
use Servicio\Prevalidacion\Definiciones\ParticipantesRefDemoTemplate;
use Servicio\Prevalidacion\Definiciones\RelacionInscritosTemplate;
use Servicio\Prevalidacion\Excel\ExcelReadException;
use Servicio\Prevalidacion\Excel\ExcelReader;

/**
 * SOLUCIÓN TEMPORAL: mapa en PHP de slug de plantilla -> definición de
 * prevalidación, mientras no exista un mecanismo definitivo para asociar
 * plantillas reales con su definición (p. ej. una tabla o columna en BD).
 *
 * No modifica el esquema de base de datos. Se reemplazará cuando se
 * construyan las definiciones reales de las 52 plantillas SNIES/HECAA.
 *
 * Sprint 4H (corrección crítica original): 'inscritos' apuntaba a
 * `DemoTemplate` (una plantilla TÉCNICA de prueba con hojas ficticias
 * REGISTROS/DETALLE), lo que rechazaba cualquier archivo oficial real.
 * `DemoTemplate` ya NO se usa para ninguna plantilla real — solo la usan
 * directamente las pruebas del motor genérico (`PrevalidationEngineTest`),
 * que no pasan por este mapa.
 *
 * Sprint "Corrección de configuración transversal y definiciones de
 * plantillas" (corrección de una segunda asociación errónea, encontrada en
 * auditoría): la definición que Sprint 4H había creado para 'inscritos'
 * (`InscritosTemplate` original) en realidad correspondía, por evidencia
 * estructural, a la plantilla "Inscritos - relación de inscritos" —
 * ver docblock de `RelacionInscritosTemplate` (la misma clase, renombrada
 * y remapeada a `relacion`). `inscritos` ahora usa una clase `InscritosTemplate`
 * nueva, construida desde cero sobre el archivo oficial real de
 * "Actualizar documento inscritos" (6 columnas, ver su docblock).
 */
class DefinicionesPorPlantilla
{
    /** @var array<string, callable(): array> */
    private const MAPA = [
        'inscritos' => [InscritosTemplate::class, 'get'],
        'relacion' => [RelacionInscritosTemplate::class, 'get'],
        // Sprint 4F: entrada aditiva, solo para demostrar la validación
        // transversal de Participantes con datos reales — no toca 'inscritos'.
        'participantes-ref-demo' => [ParticipantesRefDemoTemplate::class, 'get'],
        // Sprint "Incorporación acumulativa de participantes": entrada
        // aditiva, solo para demostrar ParticipanteIncorporacionService
        // sobre el flujo HTTP real — ver docblock de la clase. NO es la
        // plantilla oficial «Participante» (esa todavía no tiene archivo
        // real cargado).
        'participante-incorporacion-demo' => [ParticipanteIncorporacionDemoTemplate::class, 'get'],
        // Sprint "Activación y cobertura real de la validación transversal
        // de participantes": entrada aditiva, solo para demostrar la regla
        // CONJUNTA completa (los 3 campos, vía TransversalParticipantesSaneador)
        // con datos reales sobre el flujo HTTP real — no toca ninguna
        // plantilla oficial real. Ver docblock de la clase: ninguna de las
        // 51 plantillas reales tiene hoy evidencia suficiente para activar
        // esta regla de forma genuina.
        'participante-datos-ref-demo' => [ParticipanteDatosRefDemoTemplate::class, 'get'],
        // Sprint "Ajuste funcional — validación transversal según los
        // campos disponibles en cada plantilla": dos entradas aditivas más
        // para demostrar, con el flujo HTTP real, los casos que antes no
        // existían (A/B con campos parciales) y la generación interna de
        // ID_PARTICIPANTE cuando la plantilla maestra no lo provee. Ver
        // docblock de cada clase.
        'participante-casos-parciales-ref-demo' => [ParticipanteCasosParcialesRefDemoTemplate::class, 'get'],
        'participante-maestro-sin-id-ref-demo' => [ParticipanteMaestroSinIdDemoTemplate::class, 'get'],
    ];

    /**
     * Entradas técnicas de demostración: no son plantillas oficiales del
     * catálogo, así que no se les exige la estructura oficial (INC-001).
     */
    private const DEMOS = [
        'participantes-ref-demo',
        'participante-incorporacion-demo',
        'participante-datos-ref-demo',
        'participante-casos-parciales-ref-demo',
        'participante-maestro-sin-id-ref-demo',
    ];

    public static function paraSlug(?string $slug): ?array
    {
        if ($slug === null || !isset(self::MAPA[$slug])) {
            return null;
        }

        return (self::MAPA[$slug])();
    }

    /**
     * Sprint "Corrección de estado visual de validación transversal":
     * única fuente de verdad, para TODAS las pantallas de listado
     * (`PlantillaController`, `MiModuloController`), de si una plantilla
     * tiene realmente activa la validación transversal de participantes
     * — a diferencia de `paraSlug() !== null` (lo que se usaba antes, y
     * que solo confirma "tiene definición curada", NO que esa definición
     * declare y conserve los tres campos tras el saneador).
     *
     * Deliberadamente pura y sin E/S, igual que `paraSlug()`: hoy solo
     * una definición CURADA puede llegar a declarar
     * `participante_ref`/`comparar_con_participante` (`AutoDefinicionService`
     * nunca los deriva — ver su docblock), así que una plantilla sin
     * entrada en `MAPA` nunca puede tener la validación transversal
     * activa, y no hace falta abrir su archivo Excel real para saberlo.
     * INC-003-A: `AutoDefinicionService` ya declara estas claves para las
     * hojas de `TransversalParticipantesDocumental`; sin abrir el archivo,
     * una plantilla sin definición curada está activa si figura en esa
     * declaración (por slug o, si no tiene slug, por nombre) y no está
     * excluida por el saneador.
     */
    public static function tieneValidacionTransversalActiva(?string $slug, ?string $nombre = null): bool
    {
        $curada = self::paraSlug($slug);

        if ($curada === null) {
            $clave = $slug !== null && $slug !== '' ? $slug : $nombre;

            return !TransversalParticipantesSaneador::estaExcluida($slug)
                && TransversalParticipantesDocumental::tienePlantilla($clave);
        }

        return TransversalParticipantesSaneador::tieneValidacionActiva(
            TransversalParticipantesSaneador::sanear($curada, $slug)
        );
    }

    /**
     * Tarea "Completar la preparación de las 52 plantillas": resuelve la
     * definición EFECTIVA a usar para ejecutar una prevalidación real.
     * Prioriza siempre la definición curada a mano (`paraSlug()`, idéntica
     * a como funcionaba antes de esta tarea); cuando no existe, intenta
     * derivar una definición GENÉRICA real a partir del archivo oficial
     * de la plantilla (`AutoDefinicionService`) en vez de bloquear la
     * prevalidación por completo.
     *
     * A diferencia de `paraSlug()` (pura, sin E/S — también la usan los
     * listados de plantillas en cada carga de página para la insignia
     * "Lista"/"Sin archivo"), este método SÍ abre y lee el archivo Excel
     * oficial cuando no hay definición curada. Por eso debe llamarse
     * únicamente en el momento real de ejecutar una prevalidación
     * (`PrevalidacionController::ejecutar()`), nunca desde un listado.
     *
     * Sprint 3B: tras el saneador, la definición (curada o automática) pasa
     * por `ReglasNegocioDefinicion::aplicar()`, que declara las reglas de
     * periodo, convenio y financiación internacional. `$moduloSlug` es
     * opcional para conservar las llamadas existentes: sin él solo se
     * aplica la regla de periodo (que no depende del módulo); las reglas
     * de convenio y financiación exigen conocer el módulo de la plantilla.
     *
     * INC-001: por último, `EstructuraOficialDefinicion::marcar()` declara qué
     * hojas y encabezados deben existir. Si hay archivo oficial, se lee una
     * sola vez y debe ser una referencia válida de ESTA plantilla (hojas con
     * encabezados, INFO e identidad); si no lo es, no hay definición
     * (`origen` 'invalida' y su `motivo`): nunca se prevalida contra una
     * estructura incompleta o ajena. 'ninguna' queda para la plantilla sin
     * archivo oficial asociado.
     *
     * @return array{definicion: ?array, origen: 'curada'|'auto'|'ninguna'|'invalida', motivo: ?string}
     */
    public static function resolverParaPrevalidar(
        ?string $slug,
        string $nombrePlantilla,
        ?string $archivoOficialPathRelativo,
        ?string $moduloSlug = null
    ): array {
        $curada = self::paraSlug($slug);

        if ($curada !== null && in_array($slug, self::DEMOS, true)) {
            return self::resuelta(self::conReglas($curada, $slug, $moduloSlug), 'curada');
        }

        if ($archivoOficialPathRelativo === null) {
            return $curada === null
                ? ['definicion' => null, 'origen' => 'ninguna', 'motivo' => null]
                : self::resuelta(EstructuraOficialDefinicion::marcar(self::conReglas($curada, $slug, $moduloSlug)), 'curada');
        }

        $archivo = base_path($archivoOficialPathRelativo);

        try {
            $hojasCrudas = (new ExcelReader())->read($archivo);
        } catch (ExcelReadException) {
            return self::invalida(EstructuraOficialDefinicion::MOTIVO_ARCHIVO);
        }

        $motivo = EstructuraOficialDefinicion::motivoOficialInvalido($hojasCrudas, $nombrePlantilla, $slug);

        if ($motivo !== null) {
            return self::invalida($motivo);
        }

        if ($curada !== null && !EstructuraOficialDefinicion::coincideConOficial($curada, $hojasCrudas)) {
            return self::invalida(EstructuraOficialDefinicion::MOTIVO_CURADA);
        }

        $base = $curada ?? (new AutoDefinicionService())->generar($archivo, $nombrePlantilla, $slug, $hojasCrudas);

        if ($base === null) {
            return self::invalida(EstructuraOficialDefinicion::MOTIVO_ESTRUCTURA);
        }

        return self::resuelta(
            EstructuraOficialDefinicion::marcar(
                self::conReglas($base, $slug, $moduloSlug),
                EstructuraOficialDefinicion::identidad($hojasCrudas)
            ),
            $curada !== null ? 'curada' : 'auto'
        );
    }

    private static function conReglas(array $definicion, ?string $slug, ?string $moduloSlug): array
    {
        // INC-004-A: columnas que se validan contra una tabla de referencia
        // registrada (solo la marca; los códigos se cargan al ejecutar).
        foreach ($definicion['sheets'] ?? [] as $i => $hoja) {
            foreach ($hoja['columns'] ?? [] as $j => $columna) {
                $definicion['sheets'][$i]['columns'][$j] = DominiosReferencia::declarar($columna);
            }
        }

        // Sprint 6.1: las advertencias documentales van después de las
        // reglas, porque solo aplican donde la regla local está activa.
        return AdvertenciasDocumentales::aplicar(
            ReglasNegocioDefinicion::aplicar(
                TransversalParticipantesSaneador::sanear($definicion, $slug),
                $moduloSlug,
                $slug
            ),
            $moduloSlug,
            $slug
        );
    }

    /** @return array{definicion: array, origen: string, motivo: null} */
    private static function resuelta(array $definicion, string $origen): array
    {
        return ['definicion' => $definicion, 'origen' => $origen, 'motivo' => null];
    }

    /** @return array{definicion: null, origen: 'invalida', motivo: string} */
    private static function invalida(string $motivo): array
    {
        return ['definicion' => null, 'origen' => 'invalida', 'motivo' => $motivo];
    }
}
