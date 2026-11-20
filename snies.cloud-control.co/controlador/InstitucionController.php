<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use PDOException;
use Servicio\ActivityLogger;
use Servicio\AuthService;

class InstitucionController extends Controller
{
    public function index(): void
    {
        require_permission('instituciones.ver');

        $instituciones = Database::getConnection()->query(
            "SELECT i.id, i.codigo_snies, i.nombre, i.sigla, i.nit, i.tipo, i.activo,
                    (SELECT COUNT(*) FROM dependencias d WHERE d.institucion_id = i.id) AS total_dependencias,
                    (SELECT COUNT(*) FROM users u WHERE u.institucion_id = i.id) AS total_usuarios
             FROM instituciones i
             ORDER BY i.nombre ASC"
        )->fetchAll();

        $this->view('instituciones.index', ['instituciones' => $instituciones]);
    }

    public function create(): void
    {
        require_permission('instituciones.gestionar');

        $this->view('instituciones.form', ['institucion' => null, 'errores' => []]);
    }

    public function store(): void
    {
        require_permission('instituciones.gestionar');
        $this->verifyCsrfOrFail();

        [$valores, $errores] = $this->validar($_POST);

        if ($errores !== []) {
            $this->view('instituciones.form', ['institucion' => $_POST, 'errores' => $errores]);

            return;
        }

        $pdo = Database::getConnection();

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO instituciones (codigo_snies, nombre, sigla, nit, tipo, activo)
                 VALUES (:codigo_snies, :nombre, :sigla, :nit, :tipo, :activo)'
            );
            $stmt->execute($valores);
        } catch (PDOException $e) {
            if (Database::isDuplicateEntry($e)) {
                $this->view('instituciones.form', [
                    'institucion' => $_POST,
                    'errores' => ['codigo_snies' => 'Ya existe una institución con ese código SNIES.'],
                ]);

                return;
            }

            throw $e;
        }

        $institucionId = (int) $pdo->lastInsertId();
        $this->registrar('institution_created', $institucionId, 'Institución "' . $valores['nombre'] . '" creada.');

        redirect('/admin/instituciones');
    }

    public function edit(string $id): void
    {
        require_permission('instituciones.gestionar');

        $institucion = $this->buscar((int) $id);

        if ($institucion === null) {
            $this->notFound();

            return;
        }

        $this->view('instituciones.form', ['institucion' => $institucion, 'errores' => []]);
    }

    public function update(string $id): void
    {
        require_permission('instituciones.gestionar');
        $this->verifyCsrfOrFail();

        $institucionId = (int) $id;

        if ($this->buscar($institucionId) === null) {
            $this->notFound();

            return;
        }

        [$valores, $errores] = $this->validar($_POST);

        if ($errores !== []) {
            $this->view('instituciones.form', ['institucion' => $_POST + ['id' => $institucionId], 'errores' => $errores]);

            return;
        }

        try {
            Database::getConnection()
                ->prepare(
                    'UPDATE instituciones
                     SET codigo_snies = :codigo_snies, nombre = :nombre, sigla = :sigla,
                         nit = :nit, tipo = :tipo, activo = :activo
                     WHERE id = :id'
                )
                ->execute($valores + ['id' => $institucionId]);
        } catch (PDOException $e) {
            if (Database::isDuplicateEntry($e)) {
                $this->view('instituciones.form', [
                    'institucion' => $_POST + ['id' => $institucionId],
                    'errores' => ['codigo_snies' => 'Ya existe una institución con ese código SNIES.'],
                ]);

                return;
            }

            throw $e;
        }

        $this->registrar('institution_updated', $institucionId, 'Institución "' . $valores['nombre'] . '" actualizada.');

        redirect('/admin/instituciones');
    }

    public function toggleActivo(string $id): void
    {
        require_permission('instituciones.gestionar');
        $this->verifyCsrfOrFail();

        $institucionId = (int) $id;
        $institucion = $this->buscar($institucionId);

        if ($institucion === null) {
            $this->notFound();

            return;
        }

        Database::getConnection()
            ->prepare('UPDATE instituciones SET activo = NOT activo WHERE id = :id')
            ->execute(['id' => $institucionId]);

        $this->registrar('institution_updated', $institucionId, 'Estado activo/inactivo cambiado.');

        redirect('/admin/instituciones');
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    private function validar(array $input): array
    {
        $errores = [];

        $codigo = trim((string) ($input['codigo_snies'] ?? ''));
        $nombre = trim((string) ($input['nombre'] ?? ''));
        $sigla = trim((string) ($input['sigla'] ?? ''));
        $nit = trim((string) ($input['nit'] ?? ''));
        $tipo = trim((string) ($input['tipo'] ?? ''));
        $activo = isset($input['activo']) ? 1 : 0;

        if ($codigo === '' || mb_strlen($codigo) > 20) {
            $errores['codigo_snies'] = 'El código SNIES es obligatorio (máx. 20 caracteres).';
        }

        if ($nombre === '' || mb_strlen($nombre) > 200) {
            $errores['nombre'] = 'El nombre es obligatorio (máx. 200 caracteres).';
        }

        return [
            [
                'codigo_snies' => $codigo,
                'nombre' => $nombre,
                'sigla' => $sigla === '' ? null : $sigla,
                'nit' => $nit === '' ? null : $nit,
                'tipo' => $tipo === '' ? null : $tipo,
                'activo' => $activo,
            ],
            $errores,
        ];
    }

    private function buscar(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM instituciones WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $institucion = $stmt->fetch();

        return $institucion === false ? null : $institucion;
    }

    private function registrar(string $accion, int $institucionId, ?string $descripcion): void
    {
        $user = (new AuthService())->user();
        ActivityLogger::log($user['id'] ?? null, $accion, 'instituciones', $institucionId, $descripcion);
    }

    private function notFound(): void
    {
        http_response_code(404);
        echo 'Institución no encontrada.';
    }
}
