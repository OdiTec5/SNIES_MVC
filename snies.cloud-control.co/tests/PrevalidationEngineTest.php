<?php

declare(strict_types=1);

namespace Tests;

use Servicio\Prevalidacion\Definiciones\DemoTemplate;
use Servicio\Prevalidacion\PrevalidationEngine;
use Servicio\Prevalidacion\Validators\CompletenessValidator;
use Servicio\Prevalidacion\Validators\ConsistencyValidator;
use Servicio\Prevalidacion\Validators\FormatValidator;
use Servicio\Prevalidacion\Validators\StructureValidator;
use PHPUnit\Framework\TestCase;

/**
 * Reproduce el caso de referencia ejecutado originalmente en el proyecto
 * Laravel (comando `prevalidacion:test`), que debe producir exactamente
 * 4 errores y 0 advertencias sobre DemoTemplate.
 */
class PrevalidationEngineTest extends TestCase
{
    private function buildEngine(): PrevalidationEngine
    {
        return (new PrevalidationEngine())
            ->addValidator(new StructureValidator())
            ->addValidator(new CompletenessValidator())
            ->addValidator(new FormatValidator())
            ->addValidator(new ConsistencyValidator());
    }

    public function test_demo_template_produces_three_known_errors(): void
    {
        $definition = DemoTemplate::get();

        $data = [
            'REGISTROS' => [
                [
                    'AÑO' => 'ABC',
                    'CODIGO' => ' ABC001 ',
                    'NOMBRE' => 'Curso A',
                ],
                [
                    'AÑO' => 2026,
                    'CODIGO' => '',
                    'NOMBRE' => 'Curso B',
                ],
            ],
            'DETALLE' => [
                [
                    'CODIGO' => 'ABC001',
                    'VALOR' => 100,
                ],
                [
                    'CODIGO' => 'ABC999',
                    'VALOR' => 200,
                ],
            ],
        ];

        $result = $this->buildEngine()->validate($data, $definition);

        // Sprint 4, regla 04: ' ABC001 ' ya no da error por espacios (antes eran 4).
        self::assertSame(3, $result->totalErrors());
        self::assertSame(0, $result->totalWarnings());
        self::assertFalse($result->isValid());

        $codes = array_map(
            static fn ($error) => $error->code,
            $result->errors()
        );

        self::assertContains('COMPLETENESS_REQUIRED_EMPTY', $codes);
        self::assertContains('FORMAT_INVALID_TYPE', $codes);
        self::assertNotContains('FORMAT_UNNECESSARY_SPACES', $codes);
        self::assertContains('CONSISTENCY_REFERENCE_NOT_FOUND', $codes);
    }

    public function test_valid_data_produces_no_errors(): void
    {
        $definition = DemoTemplate::get();

        $data = [
            'REGISTROS' => [
                [
                    'AÑO' => 2026,
                    'CODIGO' => 'ABC001',
                    'NOMBRE' => 'Curso A',
                ],
            ],
            'DETALLE' => [
                [
                    'CODIGO' => 'ABC001',
                    'VALOR' => 100,
                ],
            ],
        ];

        $result = $this->buildEngine()->validate($data, $definition);

        self::assertTrue($result->isValid());
        self::assertSame(0, $result->totalErrors());
    }
}
