<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use PDOException;
use Servicio\ActivityLogger;
use Servicio\AuthService;

class ModuloController extends Controller
{
    public function index(): void
    {
        require_permission('modulos.ver');

        $modulos = Database::getConnection()->query(
            'SELECT m.id, m.nombre, m.slug, m.descripcion, m.icono, m.orden, m.activo,
                    COUNT(p.id) AS total_plantillas
             FROM modulos m
             LEFT JOIN plantillas p ON p.modulo_id = m.id
             GROUP BY m.id, m.nombre, m.slug, m.descripcion, m.icono, m.orden, m.activo
             ORDER BY m.orden ASC, m.nombre ASC'
        )->fetchAll();

        $this->view('modulos.index', ['modulos' => $modulos]);
    }

    public function create(): void
    {
        require_permission('modulos.gestionar');

        $this->view('modulos.form', ['modulo' => null, 'errores' => []]);
    }

    public function store(): void
    {
        require_permission('modulos.gestionar');
        $this->verifyCsrfOrFail();

        [$valores, $errores] = $this->validar($_POST);

        if ($errores !== []) {
            $this->view('modulos.form', ['modulo' => $_POST, 'errores' => $errores]);

            return;
        }

        $pdo = Database::getConnection();

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO modulos (nombre, slug, descripcion, icono, orden, activo)
                 VALUES (:nombre, :slug, :descripcion, :icono, :orden, :activo)'
            );
            $stmt->execute($valores);
        } catch (PDOException $e) {
            if (Database::isDuplicateEntry($e)) {
                $this->view('modulos.form', [
                    'modulo' => $_POST,
                    'errores' => ['nombre' => 'Ya existe un módulo con ese nombre o slug.'],
                ]);

                return;
            }

            throw $e;
        }

        $moduloId = (int) $pdo->lastInsertId();
        $this->registrar('modulo_creado', $moduloId);

        redirect('/modulos');
    }

    public function edit(string $id): void
    {
        require_permission('modulos.gestionar');

        $modulo = $this->buscar((int) $id);

        if ($modulo === null) {
            $this->notFound();

            return;
        }

        $this->view('modulos.form', ['modulo' => $modulo, 'errores' => []]);
    }

    public function update(string $id): void
    {
        require_permission('modulos.gestionar');
        $this->verifyCsrfOrFail();

        $moduloId = (int) $id;

        if ($this->buscar($moduloId) === null) {
            $this->notFound();

            return;
        }

        [$valores, $errores] = $this->validar($_POST);

        if ($errores !== []) {
            $this->view('modulos.form', ['modulo' => $_POST + ['id' => $moduloId], 'errores' => $errores]);

            return;
        }

        $pdo = Database::getConnection();

        try {
            $stmt = $pdo->prepare(
                'UPDATE modulos
                 SET nombre = :nombre, slug = :slug, descripcion = :descripcion,
                     icono = :icono, orden = :orden, activo = :activo
                 WHERE id = :id'
            );
            $stmt->execute($valores + ['id' => $moduloId]);
        } catch (PDOException $e) {
            if (Database::isDuplicateEntry($e)) {
                $this->view('modulos.form', [
                    'modulo' => $_POST + ['id' => $moduloId],
                    'errores' => ['nombre' => 'Ya existe un módulo con ese nombre o slug.'],
                ]);

                return;
            }

            throw $e;
        }

        $this->registrar('modulo_actualizado', $moduloId);

        redirect('/modulos');
    }

    public function toggleActivo(string $id): void
    {
        require_permission('modulos.gestionar');
        $this->verifyCsrfOrFail();

        $moduloId = (int) $id;

        if ($this->buscar($moduloId) === null) {
            $this->notFound();

            return;
        }

        Database::getConnection()
            ->prepare('UPDATE modulos SET activo = NOT activo WHERE id = :id')
            ->execute(['id' => $moduloId]);

        $this->registrar('modulo_actualizado', $moduloId);

        redirect('/modulos');
    }

    private function buscar(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM modulos WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $modulo = $stmt->fetch();

        return $modulo === false ? null : $modulo;
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    private function validar(array $input): array
    {
        $errores = [];

        $nombre = trim((string) ($input['nombre'] ?? ''));
        $slug = trim((string) ($input['slug'] ?? ''));
        $descripcion = trim((string) ($input['descripcion'] ?? ''));
        $icono = trim((string) ($input['icono'] ?? ''));
        $orden = (int) ($input['orden'] ?? 0);
        $activo = isset($input['activo']) ? 1 : 0;

        if ($nombre === '' || mb_strlen($nombre) > 100) {
            $errores['nombre'] = 'El nombre es obligatorio (máx. 100 caracteres).';
        }

        if ($slug === '' || mb_strlen($slug) > 100 || preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug) !== 1) {
            $errores['slug'] = 'El slug es obligatorio: minúsculas, números y guiones únicamente.';
        }

        return [
            [
                'nombre' => $nombre,
                'slug' => $slug,
                'descripcion' => $descripcion === '' ? null : $descripcion,
                'icono' => $icono === '' ? null : $icono,
                'orden' => $orden,
                'activo' => $activo,
            ],
            $errores,
        ];
    }

    private function registrar(string $accion, int $moduloId): void
    {
        $user = (new AuthService())->user();
        ActivityLogger::log($user['id'] ?? null, $accion, 'modulos', $moduloId);
    }

    private function notFound(): void
    {
        http_response_code(404);
        echo 'Módulo no encontrado.';
    }
}
