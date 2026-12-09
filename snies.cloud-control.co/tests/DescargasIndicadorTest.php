<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;

/**
 * Sprint 5: integración estática del indicador global de descargas.
 * El comportamiento en navegador se verifica aparte (Chrome, servidor aislado).
 */
class DescargasIndicadorTest extends TestCase
{
    private const METODOS_DESCARGA = [
        'download', 'descargar', 'descargarAnotado', 'descargarMaestro', 'descargarPrevalidador',
        'descargarValidacion', 'descargarConceptos', 'descargarResolucion1', 'descargarResolucion2', 'descargarResolucion3',
    ];

    private const VISTAS = [
        'vista/cargas/index.php' => 1,
        'vista/dashboard/index.php' => 5,
        'vista/manuales_admin/index.php' => 1,
        'vista/mi_modulo/cargas.php' => 1,
        'vista/mi_modulo/plantillas.php' => 1,
        'vista/participantes/index.php' => 1,
        'vista/plantilla_versiones/index.php' => 1,
        'vista/plantillas_catalogo/admin.php' => 1,
        'vista/plantillas_catalogo/publico.php' => 1,
        'vista/prevalidacion/resultado.php' => 1,
        'vista/tablas_referencia_admin/index.php' => 1,
    ];

    private static function raiz(): string
    {
        return dirname(__DIR__);
    }

    /** @return array<string, list<array{href: string, marcador: ?string}>> enlaces de descarga por vista */
    private static function enlacesDeDescarga(): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::raiz() . '/vista', \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $archivo) {
            if ($archivo->getExtension() !== 'php') {
                continue;
            }

            $codigo = (string) file_get_contents($archivo->getPathname());
            preg_match_all('/href="<\?= e\(url\((.*?)\)\) \?>"/s', $codigo, $m, PREG_OFFSET_CAPTURE);

            foreach ($m[1] as [$expresion, $pos]) {
                if (!preg_match('/descargar|manuales\/prevalidador|ruta_descarga|manualesRutasDescarga/', $expresion)) {
                    continue;
                }

                $etiqueta = substr($codigo, (int) strrpos(substr($codigo, 0, $pos), '<a'), $pos - (int) strrpos(substr($codigo, 0, $pos), '<a'));
                preg_match('/\sdata-descarga(?:="([^"]*)")?/', $etiqueta, $d);
                $relativa = str_replace(self::raiz() . '/', '', $archivo->getPathname());
                $out[$relativa][] = ['href' => $expresion, 'marcador' => $d === [] ? null : ($d[1] ?? '')];
            }
        }

        ksort($out);

        return $out;
    }

    public function test_cada_enlace_de_descarga_de_las_vistas_lleva_el_marcador(): void
    {
        $enlaces = self::enlacesDeDescarga();

        self::assertSame(self::VISTAS, array_map('count', $enlaces), 'Vistas y número de enlaces de descarga.');

        foreach ($enlaces as $vista => $lista) {
            foreach ($lista as $e) {
                $esperado = str_contains($e['href'], 'participantes/maestro') ? 'nativa' : '';
                self::assertSame($esperado, $e['marcador'], "{$vista}: {$e['href']}");
            }
        }
    }

    /**
     * LIB-C (SEG-004): la página de una ejecución descarga SU anotado por la
     * ruta histórica (identificador de la prevalidación mostrada); ninguna
     * otra vista enlaza esa ruta.
     */
    public function test_la_vista_de_resultado_descarga_el_anotado_de_su_ejecucion(): void
    {
        foreach (self::enlacesDeDescarga() as $vista => $lista) {
            foreach ($lista as $e) {
                if ($vista === 'vista/prevalidacion/resultado.php') {
                    self::assertStringContainsString("'/prevalidaciones/' . (int) \$prevalidacion['id'] . '/descargar'", $e['href'], $vista);
                } else {
                    self::assertStringNotContainsString('prevalidaciones/', $e['href'], $vista);
                }
            }
        }
    }

    public function test_las_vistas_con_descargas_cargan_el_componente_una_sola_vez(): void
    {
        $nav = (string) file_get_contents(self::raiz() . '/vista/partials/nav.php');
        self::assertSame(1, preg_match_all('/<script src="[^"]*assets\/js\/descargas\.js[^"]*" defer><\/script>/', $nav));
        self::assertMatchesRegularExpression('/if \(\$navUsuario !== null\).*assets\/js\/descargas\.js.*<\?php endif; \?>\s*$/s', $nav, 'Solo con sesión.');

        foreach (array_keys(self::VISTAS) as $vista) {
            $codigo = (string) file_get_contents(self::raiz() . '/' . $vista);
            self::assertStringContainsString("vista/partials/nav.php", $codigo, $vista);
            self::assertStringNotContainsString('descargas.js', $codigo, "{$vista}: sin copias del script.");
        }
    }

    public function test_limite_unico_y_sin_mecanismos_prohibidos(): void
    {
        $js = (string) file_get_contents(self::raiz() . '/public/assets/js/descargas.js');

        self::assertSame(1, preg_match_all('/var LIMITE_BYTES = 50 \* 1024 \* 1024;/', $js));
        self::assertSame(1, substr_count($js, '1024 * 1024'), 'El límite solo se define en la constante.');
        self::assertStringNotContainsString('52428800', $js);
        self::assertGreaterThanOrEqual(3, substr_count($js, 'LIMITE_BYTES'), 'Se usa la constante (Content-Length, bytes acumulados, mensaje).');

        foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', '.blob()', 'eval(', 'document.write', 'http://', 'https://', 'localStorage', 'document.cookie'] as $prohibido) {
            self::assertStringNotContainsString($prohibido, $js, $prohibido);
        }
    }

    public function test_las_rutas_del_componente_son_exactamente_las_de_descarga(): void
    {
        $js = (string) file_get_contents(self::raiz() . '/public/assets/js/descargas.js');
        preg_match('/var RUTAS = \[(.*?)\];/s', $js, $bloque);
        preg_match_all('/^\s+(\/\^.*\$\/),?$/m', $bloque[1], $m);
        $patrones = $m[1];
        self::assertCount(9, $patrones);

        $rutas = (string) file_get_contents(self::raiz() . '/config/routes.php');
        preg_match_all("/router->get\\('([^']+)', \\[(\\w+)::class, '(\\w+)'\\]\\)/", $rutas, $r, PREG_SET_ORDER);
        $descargas = [];
        $otras = [];

        foreach ($r as [, $ruta, , $metodo]) {
            $concreta = preg_replace('/\{\w+\}/', '123', $ruta);
            in_array($metodo, self::METODOS_DESCARGA, true) ? $descargas[] = $concreta : $otras[] = $concreta;
        }

        self::assertCount(12, $descargas, 'Las 12 rutas GET de descarga.');
        $coincide = static fn (string $ruta): bool => array_filter($patrones, static fn (string $p) => preg_match($p, $ruta) === 1) !== [];

        foreach ($descargas as $ruta) {
            self::assertTrue($coincide($ruta), "No se administra: {$ruta}");
        }

        foreach ($otras as $ruta) {
            self::assertFalse($coincide($ruta), "Se administraría una ruta que no es descarga: {$ruta}");
        }
    }
}
