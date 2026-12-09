<?php

declare(strict_types=1);

namespace Servicio\Prevalidacion\Validators;

use Servicio\Prevalidacion\AdvertenciasDocumentales;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\ValidationError;

/**
 * Sprint 6.1: emite las advertencias declaradas por
 * `AdvertenciasDocumentales` en cada hoja. Una advertencia por hoja y
 * regla (nunca una por fila), sin celda ni fila: la limitación afecta a la
 * hoja completa y no hay una coordenada real que señalar.
 *
 * Solo se emite si la hoja tiene al menos un registro con dato en alguna
 * de las columnas de la regla; sin registros no hay nada pendiente de
 * verificar. Usa `addWarning()`: no cuenta como error, no cambia
 * `isValid()` y no impide que los demás validadores se ejecuten.
 *
 * Sprint 6.5: una regla con `contar => vacias` cuenta, en cambio, los
 * registros con ALGUNA de sus columnas sin diligenciar (cada registro una
 * sola vez; mismo criterio de vacío; 0 es un valor). Sin registros así no
 * se emite. El contador de advertencias suma advertencias, no registros.
 */
class AdvertenciaDocumentalValidator implements ValidatorInterface
{
    public function validate(array $data, array $definition, PrevalidationResult $result): void
    {
        foreach ($definition['sheets'] ?? [] as $hoja) {
            $nombre = $hoja['name'] ?? null;
            $advertencias = $hoja[AdvertenciasDocumentales::CLAVE_HOJA] ?? [];

            if ($nombre === null || $advertencias === [] || !is_array($data[$nombre] ?? null)) {
                continue;
            }

            foreach ($advertencias as $advertencia) {
                $vacias = ($advertencia['contar'] ?? null) === AdvertenciasDocumentales::CONTAR_VACIAS;
                $registros = $vacias
                    ? $this->registrosConVacias($data[$nombre], $advertencia['columnas'])
                    : $this->registrosConDato($data[$nombre], $advertencia['columnas']);

                if ($registros === 0) {
                    continue;
                }

                $etiqueta = $vacias
                    ? 'Registros con alguna de estas columnas sin diligenciar'
                    : 'Registros de la hoja que dependen de esta comprobación';

                $result->addWarning(new ValidationError(
                    code: $advertencia['id'],
                    category: $advertencia['categoria'],
                    severity: 'advertencia',
                    sheet: $nombre,
                    column: implode(', ', $advertencia['columnas']),
                    message: "{$advertencia['mensaje']} {$etiqueta}: {$registros}. "
                        . "Fuente: {$advertencia['fuente']}.",
                ));
            }
        }
    }

    /**
     * Sprint 6.5: registros (filas ya adaptadas; las filas totalmente vacías
     * no llegan) con al menos una columna de la regla presente y vacía.
     *
     * @param list<array<string, mixed>> $filas
     */
    private function registrosConVacias(array $filas, array $columnas): int
    {
        $n = 0;

        foreach ($filas as $fila) {
            foreach ($columnas as $columna) {
                if (array_key_exists($columna, $fila) && CondicionPorFila::estaVacio($fila[$columna])) {
                    $n++;
                    break;
                }
            }
        }

        return $n;
    }

    /** @param list<array<string, mixed>> $filas */
    private function registrosConDato(array $filas, array $columnas): int
    {
        $n = 0;

        foreach ($filas as $fila) {
            foreach ($columnas as $columna) {
                if (array_key_exists($columna, $fila) && !CondicionPorFila::estaVacio($fila[$columna])) {
                    $n++;
                    break;
                }
            }
        }

        return $n;
    }
}
