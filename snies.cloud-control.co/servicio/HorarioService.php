<?php

declare(strict_types=1);

namespace Servicio;

use Nucleo\Database;

/**
 * Ventana horaria en la que los usuarios (no administradores) pueden
 * ingresar información (crear cargas). Se guarda como dos filas más en
 * la tabla genérica `configuraciones` (claves sistema.horario_inicio /
 * sistema.horario_cierre, formato HH:MM de 24 horas), sin tabla nueva.
 * Mientras no estén configuradas ambas horas, no se aplica restricción
 * (para no bloquear cargas por accidente antes de que el administrador
 * defina el horario).
 */
class HorarioService
{
    private const CLAVE_INICIO = 'sistema.horario_inicio';
    private const CLAVE_CIERRE = 'sistema.horario_cierre';

    /**
     * @return array{inicio: ?string, cierre: ?string}
     */
    public function obtener(): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT clave, valor FROM configuraciones WHERE clave IN (:inicio, :cierre)'
        );
        $stmt->execute(['inicio' => self::CLAVE_INICIO, 'cierre' => self::CLAVE_CIERRE]);

        $valores = [];
        foreach ($stmt->fetchAll() as $fila) {
            $valores[$fila['clave']] = $fila['valor'];
        }

        return [
            'inicio' => $valores[self::CLAVE_INICIO] ?? null,
            'cierre' => $valores[self::CLAVE_CIERRE] ?? null,
        ];
    }

    /**
     * Guarda ambas horas (formato "HH:MM") en una sola operación,
     * creando las filas de configuración si todavía no existen.
     */
    public function guardar(string $inicio, string $cierre): void
    {
        $this->upsert(self::CLAVE_INICIO, $inicio, 'Hora de inicio permitida para que los usuarios ingresen información.');
        $this->upsert(self::CLAVE_CIERRE, $cierre, 'Hora de cierre permitida para que los usuarios ingresen información.');
    }

    /**
     * true si no hay restricción activa (horario incompleto) o si la
     * hora actual del servidor cae dentro de [inicio, cierre].
     */
    public function dentroDeHorario(): bool
    {
        ['inicio' => $inicio, 'cierre' => $cierre] = $this->obtener();

        if ($inicio === null || $cierre === null) {
            return true;
        }

        $ahora = date('H:i');

        return $ahora >= $inicio && $ahora <= $cierre;
    }

    public function formatoValido(string $hora): bool
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hora) === 1;
    }

    private function upsert(string $clave, string $valor, string $descripcion): void
    {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare('SELECT id FROM configuraciones WHERE clave = :clave');
        $stmt->execute(['clave' => $clave]);
        $id = $stmt->fetchColumn();

        if ($id === false) {
            // editable=0: se edita únicamente desde la tarjeta "Reloj"
            // (con validación inicio < cierre), no desde el formulario
            // genérico de configuraciones.
            $pdo->prepare(
                'INSERT INTO configuraciones (clave, valor, tipo, descripcion, editable)
                 VALUES (:clave, :valor, \'string\', :descripcion, 0)'
            )->execute(['clave' => $clave, 'valor' => $valor, 'descripcion' => $descripcion]);

            return;
        }

        $pdo->prepare('UPDATE configuraciones SET valor = :valor WHERE id = :id')
            ->execute(['valor' => $valor, 'id' => $id]);
    }
}
