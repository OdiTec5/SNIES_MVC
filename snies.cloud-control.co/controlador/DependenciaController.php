<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use PDOException;
use Servicio\ActivityLogger;
use Servicio\AuthService;

class DependenciaController extends Controller
{
    public function index(): void
    {
        require_permission('dependencias.ver');

        $dependencias = Database::getConnection()->query(
            "SELECT d.id, d.nombre, d.sigla, d.descripcion, d.activo,
                    i.id AS institucion_id, i.nombre AS institucion_nombre
             FROM dependencias d
             INNER JOIN instituciones i ON i.id = d.institucion_id
             ORDER BY i.nombre ASC, d.nombre ASC"
        )->fetchAll();

        $this->view('dependencias.index', ['dependencias' => $dependencias]);
    }

    public function create(): void
    {
        require_permission('dependencias.gestionar');

        $this->view('dependencias.form', [
            'dependencia' => null,
            'instituciones' => $this->instituciones(),
            'errores' => [],
        ]);
    }

    public function store(): void
    {
        require_permission('dependencias.gestionar');
        $this->verifyCsrfOrFail();

        [$valores, $errores] = $this->validar($_POST);

        if ($errores !== []) {
            $this->view('dependencias.form', [
                'dependencia' => $_POST,
                'instituciones' => $this->instituciones(),
                'errores' => $errores,
            ]);

            return;
        }

        $pdo = Database::getConnection();

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO dependencias (institucion_id, nombre, sigla, descripcion, activo)
                 VALUES (:institucion_id, :nombre, :sigla, :descripcion, :activo)'
            );
            $stmt->execute($valores);
        } catch (PDOException $e) {
            if (Database::isDuplicateEntry($e)) {
                $this->view('dependencias.form', [
                    'dependencia' => $_POST,
                    'instituciones' => $this->instituciones(),
                    'errores' => ['nombre' => 'Ya existe una dependencia con ese nombre en esta institución.'],
                ]);

                return;
            }

            throw $e;
        }

        $dependenciaId = (int) $pdo->lastInsertId();
        $this->registrar('dependency_created', $dependenciaId, 'Dependencia "' . $valores['nombre'] . '" creada.');

        redirect('/admin/dependencias');
    }

    public function edit(string $id): void
    {
        require_permission('dependencias.gestionar');

        $dependencia = $this->buscar((int) $id);

        if ($dependencia === null) {
            $this->notFound();

            return;
        }

        $this->view('dependencias.form', [
            'dependencia' => $dependencia,
            'instituciones' => $this->instituciones(),
            'errores' => [],
        ]);
    }

    public function update(string $id): void
    {
        require_permission('dependencias.gestionar');
        $this->verifyCsrfOrFail();

        $dependenciaId = (int) $id;

        if ($this->buscar($dependenciaId) === null) {
            $this->notFound();

            return;
        }

        [$valores, $errores] = $this->validar($_POST);

        if ($errores !== []) {
            $this->view('dependencias.form', [
                'dependencia' => $_POST + ['id' => $dependenciaId],
                'instituciones' => $this->instituciones(),
                'errores' => $errores,
            ]);

            return;
        }

        try {
            Database::getConnection()
                ->prepare(
                    'UPDATE dependencias
                     SET institucion_id = :institucion_id, nombre = :nombre, sigla = :sigla,
                         descripcion = :descripcion, activo = :activo
                     WHERE id = :id'
                )
                ->execute($valores + ['id' => $dependenciaId]);
        } catch (PDOException $e) {
            if (Database::isDuplicateEntry($e)) {
                $this->view('dependencias.form', [
                    'dependencia' => $_POST + ['id' => $dependenciaId],
                    'instituciones' => $this->instituciones(),
                    'errores' => ['nombre' => 'Ya existe una dependencia con ese nombre en esta institución.'],
                ]);

                return;
            }

            throw $e;
        }

        $this->registrar('dependency_updated', $dependenciaId, 'Dependencia "' . $valores['nombre'] . '" actualizada.');

        redirect('/admin/dependencias');
    }

    public function toggleActivo(string $id): void
    {
        require_permission('dependencias.gestionar');
        $this->verifyCsrfOrFail();

        $dependenciaId = (int) $id;

        if ($this->buscar($dependenciaId) === null) {
            $this->notFound();

            return;
        }

        Database::getConnection()
            ->prepare('UPDATE dependencias SET activo = NOT activo WHERE id = :id')
            ->execute(['id' => $dependenciaId]);

        $this->registrar('dependency_updated', $dependenciaId, 'Estado activo/inactivo cambiado.');

        redirect('/admin/dependencias');
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    private function validar(array $input): array
    {
        $errores = [];

        $institucionId = (int) ($input['institucion_id'] ?? 0);
        $nombre = trim((string) ($input['nombre'] ?? ''));
        $sigla = trim((string) ($input['sigla'] ?? ''));
        $descripcion = trim((string) ($input['descripcion'] ?? ''));
        $activo = isset($input['activo']) ? 1 : 0;

        if ($institucionId <= 0 || $this->buscarInstitucion($institucionId) === null) {
            $errores['institucion_id'] = 'Seleccione una institución válida.';
        }

        if ($nombre === '' || mb_strlen($nombre) > 150) {
            $errores['nombre'] = 'El nombre es obligatorio (máx. 150 caracteres).';
        }

        return [
            [
                'institucion_id' => $institucionId,
                'nombre' => $nombre,
                'sigla' => $sigla === '' ? null : $sigla,
                'descripcion' => $descripcion === '' ? null : $descripcion,
                'activo' => $activo,
            ],
            $errores,
        ];
    }

    private function buscar(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM dependencias WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $dependencia = $stmt->fetch();

        return $dependencia === false ? null : $dependencia;
    }

    private function buscarInstitucion(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT id FROM instituciones WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $fila = $stmt->fetch();

        return $fila === false ? null : $fila;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function instituciones(): array
    {
        return Database::getConnection()
            ->query('SELECT id, nombre FROM instituciones ORDER BY nombre ASC')
            ->fetchAll();
    }

    private function registrar(string $accion, int $dependenciaId, ?string $descripcion): void
    {
        $user = (new AuthService())->user();
        ActivityLogger::log($user['id'] ?? null, $accion, 'dependencias', $dependenciaId, $descripcion);
    }

    private function notFound(): void
    {
        http_response_code(404);
        echo 'Dependencia no encontrada.';
    }
}
