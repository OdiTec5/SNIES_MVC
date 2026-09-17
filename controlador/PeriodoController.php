<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use PDOException;
use Servicio\ActivityLogger;
use Servicio\AuthService;

class PeriodoController extends Controller
{
    public function index(): void
    {
        require_permission('periodos.ver');

        $periodos = Database::getConnection()
            ->query('SELECT id, nombre, anio, semestre, activo, fecha_inicio, fecha_fin FROM periodos ORDER BY anio DESC, semestre DESC')
            ->fetchAll();

        $this->view('periodos.index', ['periodos' => $periodos]);
    }

    public function create(): void
    {
        require_permission('periodos.gestionar');

        $this->view('periodos.form', ['periodo' => null, 'errores' => []]);
    }

    public function store(): void
    {
        require_permission('periodos.gestionar');
        $this->verifyCsrfOrFail();

        [$valores, $errores] = $this->validar($_POST);

        if ($errores !== []) {
            $this->view('periodos.form', ['periodo' => $_POST, 'errores' => $errores]);

            return;
        }

        $pdo = Database::getConnection();

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO periodos (nombre, anio, semestre, activo, fecha_inicio, fecha_fin)
                 VALUES (:nombre, :anio, :semestre, :activo, :fecha_inicio, :fecha_fin)'
            );
            $stmt->execute($valores);
        } catch (PDOException $e) {
            if (Database::isDuplicateEntry($e)) {
                $this->view('periodos.form', [
                    'periodo' => $_POST,
                    'errores' => ['nombre' => 'Ya existe un período con ese nombre.'],
                ]);

                return;
            }

            throw $e;
        }

        $periodoId = (int) $pdo->lastInsertId();
        $this->registrar('period_created', $periodoId, 'Período "' . $valores['nombre'] . '" creado.');

        redirect('/admin/periodos');
    }

    public function edit(string $id): void
    {
        require_permission('periodos.gestionar');

        $periodo = $this->buscar((int) $id);

        if ($periodo === null) {
            $this->notFound();

            return;
        }

        $this->view('periodos.form', ['periodo' => $periodo, 'errores' => []]);
    }

    public function update(string $id): void
    {
        require_permission('periodos.gestionar');
        $this->verifyCsrfOrFail();

        $periodoId = (int) $id;

        if ($this->buscar($periodoId) === null) {
            $this->notFound();

            return;
        }

        [$valores, $errores] = $this->validar($_POST);

        if ($errores !== []) {
            $this->view('periodos.form', ['periodo' => $_POST + ['id' => $periodoId], 'errores' => $errores]);

            return;
        }

        try {
            Database::getConnection()
                ->prepare(
                    'UPDATE periodos
                     SET nombre = :nombre, anio = :anio, semestre = :semestre,
                         activo = :activo, fecha_inicio = :fecha_inicio, fecha_fin = :fecha_fin
                     WHERE id = :id'
                )
                ->execute($valores + ['id' => $periodoId]);
        } catch (PDOException $e) {
            if (Database::isDuplicateEntry($e)) {
                $this->view('periodos.form', [
                    'periodo' => $_POST + ['id' => $periodoId],
                    'errores' => ['nombre' => 'Ya existe un período con ese nombre.'],
                ]);

                return;
            }

            throw $e;
        }

        $this->registrar('period_updated', $periodoId, 'Período "' . $valores['nombre'] . '" actualizado.');

        redirect('/admin/periodos');
    }

    public function toggleActivo(string $id): void
    {
        require_permission('periodos.gestionar');
        $this->verifyCsrfOrFail();

        $periodoId = (int) $id;

        if ($this->buscar($periodoId) === null) {
            $this->notFound();

            return;
        }

        Database::getConnection()
            ->prepare('UPDATE periodos SET activo = NOT activo WHERE id = :id')
            ->execute(['id' => $periodoId]);

        $this->registrar('period_updated', $periodoId, 'Estado activo/inactivo cambiado.');

        redirect('/admin/periodos');
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    private function validar(array $input): array
    {
        $errores = [];

        $nombre = trim((string) ($input['nombre'] ?? ''));
        $anio = (int) ($input['anio'] ?? 0);
        $semestre = (int) ($input['semestre'] ?? 0);
        $activo = isset($input['activo']) ? 1 : 0;
        $fechaInicio = trim((string) ($input['fecha_inicio'] ?? ''));
        $fechaFin = trim((string) ($input['fecha_fin'] ?? ''));

        if ($nombre === '' || mb_strlen($nombre) > 20) {
            $errores['nombre'] = 'El nombre es obligatorio (máx. 20 caracteres).';
        }

        if ($anio < 2000 || $anio > 2100) {
            $errores['anio'] = 'Ingrese un año válido (2000-2100).';
        }

        if (!in_array($semestre, [1, 2], true)) {
            $errores['semestre'] = 'El semestre debe ser 1 o 2.';
        }

        if ($fechaInicio !== '' && !$this->esFechaValida($fechaInicio)) {
            $errores['fecha_inicio'] = 'La fecha de inicio no es válida.';
        }

        if ($fechaFin !== '' && !$this->esFechaValida($fechaFin)) {
            $errores['fecha_fin'] = 'La fecha de fin no es válida.';
        }

        if ($errores === [] && $fechaInicio !== '' && $fechaFin !== '' && $fechaInicio > $fechaFin) {
            $errores['fecha_fin'] = 'La fecha de fin debe ser igual o posterior a la fecha de inicio.';
        }

        return [
            [
                'nombre' => $nombre,
                'anio' => $anio,
                'semestre' => $semestre,
                'activo' => $activo,
                'fecha_inicio' => $fechaInicio === '' ? null : $fechaInicio,
                'fecha_fin' => $fechaFin === '' ? null : $fechaFin,
            ],
            $errores,
        ];
    }

    private function esFechaValida(string $fecha): bool
    {
        $partes = \DateTime::createFromFormat('Y-m-d', $fecha);

        return $partes !== false && $partes->format('Y-m-d') === $fecha;
    }

    private function buscar(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM periodos WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $periodo = $stmt->fetch();

        return $periodo === false ? null : $periodo;
    }

    private function registrar(string $accion, int $periodoId, ?string $descripcion): void
    {
        $user = (new AuthService())->user();
        ActivityLogger::log($user['id'] ?? null, $accion, 'periodos', $periodoId, $descripcion);
    }

    private function notFound(): void
    {
        http_response_code(404);
        echo 'Período no encontrado.';
    }
}
