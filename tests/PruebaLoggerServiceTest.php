<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Servicio\PruebaLoggerService;

/**
 * Sprint "Preparación de rama PRUEBA..." (fase 4): prueba de
 * INTEGRACIÓN real contra el archivo físico `storage/logs/prueba.log`
 * (no hay forma de inyectar una ruta distinta: `storage_path()` es un
 * helper global, mismo patrón que el resto del proyecto usa para
 * `storage/uploads`, `storage/templates`, etc. — por eso esta prueba
 * escribe contra el destino REAL, igual que ya hacen otras pruebas de
 * la suite con `storage/uploads`).
 *
 * No borra el archivo entre pruebas (sería destruir un registro técnico
 * real que puede tener eventos previos útiles) — cada prueba busca una
 * marca ÚNICA (UUID aleatorio) dentro del archivo, nunca asume que el
 * archivo esté vacío ni que una línea concreta sea la última.
 */
class PruebaLoggerServiceTest extends TestCase
{
    public function test_info_escribe_una_linea_json_valida_con_los_campos_esperados(): void
    {
        $marca = 'marca-' . bin2hex(random_bytes(8));

        PruebaLoggerService::info('prueba_unitaria', 'operacion.demo', ['marca' => $marca, 'carga_id' => 123]);

        $evento = $this->buscarEventoPorMarca($marca);

        self::assertNotNull($evento, 'Debe existir una línea con la marca única en prueba.log.');
        self::assertSame('INFO', $evento['nivel']);
        self::assertSame('prueba_unitaria', $evento['modulo']);
        self::assertSame('operacion.demo', $evento['operacion']);
        self::assertSame(123, $evento['carga_id']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $evento['fecha']);
    }

    public function test_warning_y_error_escriben_el_nivel_correcto(): void
    {
        $marcaWarning = 'marca-' . bin2hex(random_bytes(8));
        $marcaError = 'marca-' . bin2hex(random_bytes(8));

        PruebaLoggerService::warning('prueba_unitaria', 'operacion.warning', ['marca' => $marcaWarning]);
        PruebaLoggerService::error('prueba_unitaria', 'operacion.error', ['marca' => $marcaError]);

        self::assertSame('WARNING', $this->buscarEventoPorMarca($marcaWarning)['nivel']);
        self::assertSame('ERROR', $this->buscarEventoPorMarca($marcaError)['nivel']);
    }

    /**
     * Seguridad (fase 4 del encargo): ninguna clave cuyo nombre sugiera
     * un dato sensible debe aparecer en el archivo, sea cual sea su
     * valor — se prueba con varias variantes de nombre.
     */
    public function test_nunca_registra_claves_que_parezcan_sensibles(): void
    {
        $marca = 'marca-' . bin2hex(random_bytes(8));

        PruebaLoggerService::info('prueba_unitaria', 'operacion.sensible', [
            'marca' => $marca,
            'password' => 'no-debe-aparecer-1',
            'new_password' => 'no-debe-aparecer-2',
            'csrf_token' => 'no-debe-aparecer-3',
            'token_sesion' => 'no-debe-aparecer-4',
            'db_secret' => 'no-debe-aparecer-5',
            'usuario_id' => 42,
        ]);

        $evento = $this->buscarEventoPorMarca($marca);

        self::assertNotNull($evento);
        self::assertArrayNotHasKey('password', $evento);
        self::assertArrayNotHasKey('new_password', $evento);
        self::assertArrayNotHasKey('csrf_token', $evento);
        self::assertArrayNotHasKey('token_sesion', $evento);
        self::assertArrayNotHasKey('db_secret', $evento);
        // El campo legítimo que SÍ corresponde registrar se conserva intacto.
        self::assertSame(42, $evento['usuario_id']);

        $lineaCruda = $this->lineaCrudaPorMarca($marca);
        self::assertStringNotContainsString('no-debe-aparecer', $lineaCruda);
    }

    public function test_un_fallo_al_escribir_nunca_lanza_excepcion(): void
    {
        // No hay forma de forzar un fallo real de E/S de forma portable
        // en PHPUnit sin tocar permisos del sistema de archivos; esta
        // prueba confirma al menos que una llamada normal jamás propaga
        // una excepción hacia quien la invoca (contrato del método).
        $this->expectNotToPerformAssertions();

        PruebaLoggerService::info('prueba_unitaria', 'operacion.sin_excepcion', []);
    }

    /**
     * @return array<string,mixed>|null
     */
    private function buscarEventoPorMarca(string $marca): ?array
    {
        foreach ($this->lineasDelArchivo() as $linea) {
            $evento = json_decode($linea, true);

            if (is_array($evento) && ($evento['marca'] ?? null) === $marca) {
                return $evento;
            }
        }

        return null;
    }

    private function lineaCrudaPorMarca(string $marca): string
    {
        foreach ($this->lineasDelArchivo() as $linea) {
            if (str_contains($linea, $marca)) {
                return $linea;
            }
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private function lineasDelArchivo(): array
    {
        $ruta = storage_path('logs/prueba.log');

        if (!is_file($ruta)) {
            self::fail('storage/logs/prueba.log no existe todavía.');
        }

        $contenido = file_get_contents($ruta);

        return $contenido === false ? [] : array_filter(explode(PHP_EOL, $contenido), static fn (string $l): bool => $l !== '');
    }
}
