<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Definiciones;

/**
 * Plantilla técnica de referencia usada únicamente para comprobar que el
 * motor genérico de prevalidación funciona. NO representa una plantilla
 * SNIES/HECAA real; las definiciones reales se construirán más adelante.
 */
class DemoTemplate
{
    public static function get(): array
    {
        return [
            'name' => 'Plantilla Demo',
            'version' => '1.0',

            'sheets' => [

                [
                    'name' => 'REGISTROS',
                    'required' => true,

                    'columns' => [

                        [
                            'name' => 'AÑO',
                            'type' => 'integer',
                            'required' => true,
                        ],

                        [
                            'name' => 'CODIGO',
                            'type' => 'string',
                            'required' => true,
                            'max_length' => 20,
                        ],

                        [
                            'name' => 'NOMBRE',
                            'type' => 'string',
                            'required' => true,
                            'max_length' => 100,
                        ],
                    ],
                ],

                [
                    'name' => 'DETALLE',
                    'required' => true,

                    'columns' => [

                        [
                            'name' => 'CODIGO',
                            'type' => 'string',
                            'required' => true,
                            'max_length' => 20,
                        ],

                        [
                            'name' => 'VALOR',
                            'type' => 'decimal',
                            'required' => true,
                        ],
                    ],

                    'relations' => [
                        [
                            'local_columns' => ['CODIGO'],
                            'target_sheet' => 'REGISTROS',
                            'target_columns' => ['CODIGO'],
                        ],
                    ],
                ],
            ],
        ];
    }
}
