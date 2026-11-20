<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use PDOException;
use Servicio\ActivityLogger;
use Servicio\AuthService;
use Servicio\HorarioService;

/**
 * Administra la tabla `configuraciones` genéricamente (clave/valor). El
 * horario de ingreso de información (tarjeta "Reloj") vive en las mismas
 * filas clave/valor pero se edita únicamente desde su propio formulario
 * (con validación inicio < cierre), así que se excluye del listado
 * genérico para no ofrecer dos rutas de edición inconsistentes entre sí.
 */
class ConfiguracionController extends Controller
{
    public function index(): void
    {
        require_permission('configuraciones.ver');

        $this->view('configuraciones.index', [
            'configuraciones' => $this->otrosParametros(),
            'horario' => (new HorarioService())->obtener(),
            'erroresHorario' => [],
            'errores' => [],
        ]);
    }

    public function horarioActualizar(): void
    {
        require_permission('configuraciones.gestionar');
        $this->verifyCsrfOrFail();

        $horarioService = new HorarioService();
        $inicio = trim((string) ($_POST['horario_inicio'] ?? ''));
        $cierre = trim((string) ($_POST['horario_cierre'] ?? ''));

        $erroresHorario = [];

        if (!$horarioService->formatoValido($inicio)) {
            $erroresHorario['horario_inicio'] = 'Ingrese una hora de inicio válida (HH:MM).';
        }

        if (!$horarioService->formatoValido($cierre)) {
            $erroresHorario['horario_cierre'] = 'Ingrese una hora de cierre válida (HH:MM).';
        }

        if ($erroresHorario === [] && $inicio >= $cierre) {
            $erroresHorario['horario_cierre'] = 'La hora de cierre debe ser posterior a la hora de inicio.';
        }

        if ($erroresHorario !== []) {
            $this->view('configuraciones.index', [
                'configuraciones' => $this->otrosParametros(),
                'horario' => ['inicio' => $inicio, 'cierre' => $cierre],
                'erroresHorario' => $erroresHorario,
                'errores' => [],
            ]);

            return;
        }

        $horarioService->guardar($inicio, $cierre);

        $user = (new AuthService())->user();
        ActivityLogger::log(
            $user['id'] ?? null,
            'configuration_updated',
            'configuraciones',
            null,
            "Horario de ingreso de información actualizado ({$inicio} - {$cierre})."
        );

        redirect('/admin/configuracion');
    }

    public function create(): void
    {
        require_permission('configuraciones.gestionar');

        $this->view('configuraciones.form', ['configuracion' => null, 'errores' => []]);
    }

    public function store(): void
    {
        require_permission('configuraciones.gestionar');
        $this->verifyCsrfOrFail();

        [$valores, $errores] = $this->validar($_POST);

        if ($errores !== []) {
            $this->view('configuraciones.form', ['configuracion' => $_POST, 'errores' => $errores]);

            return;
        }

        $pdo = Database::getConnection();

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO configuraciones (clave, valor, tipo, descripcion, editable)
                 VALUES (:clave, :valor, :tipo, :descripcion, :editable)'
            );
            $stmt->execute($valores);
        } catch (PDOException $e) {
            if (Database::isDuplicateEntry($e)) {
                $this->view('configuraciones.form', [
                    'configuracion' => $_POST,
                    'errores' => ['clave' => 'Ya existe una configuración con esa clave.'],
                ]);

                return;
            }

            throw $e;
        }

        $configuracionId = (int) $pdo->lastInsertId();
        $this->registrar($configuracionId, 'Configuración "' . $valores['clave'] . '" creada.');

        redirect('/admin/configuracion');
    }

    public function edit(string $id): void
    {
        require_permission('configuraciones.gestionar');

        $configuracion = $this->buscar((int) $id);

        if ($configuracion === null) {
            $this->notFound();

            return;
        }

        if ((int) $configuracion['editable'] !== 1) {
            http_response_code(403);
            echo 'Esta configuración no es editable.';

            return;
        }

        $this->view('configuraciones.form', ['configuracion' => $configuracion, 'errores' => []]);
    }

    public function update(string $id): void
    {
        require_permission('configuraciones.gestionar');
        $this->verifyCsrfOrFail();

        $configuracionId = (int) $id;
        $configuracion = $this->buscar($configuracionId);

        if ($configuracion === null) {
            $this->notFound();

            return;
        }

        if ((int) $configuracion['editable'] !== 1) {
            http_response_code(403);
            echo 'Esta configuración no es editable.';

            return;
        }

        $valor = trim((string) ($_POST['valor'] ?? ''));
        $descripcion = trim((string) ($_POST['descripcion'] ?? ''));

        Database::getConnection()
            ->prepare('UPDATE configuraciones SET valor = :valor, descripcion = :descripcion WHERE id = :id')
            ->execute([
                'valor' => $valor === '' ? null : $valor,
                'descripcion' => $descripcion === '' ? null : $descripcion,
                'id' => $configuracionId,
            ]);

        $this->registrar($configuracionId, 'Configuración "' . $configuracion['clave'] . '" actualizada.');

        redirect('/admin/configuracion');
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    private function validar(array $input): array
    {
        $errores = [];

        $clave = trim((string) ($input['clave'] ?? ''));
        $valor = trim((string) ($input['valor'] ?? ''));
        $tipo = trim((string) ($input['tipo'] ?? 'string'));
        $descripcion = trim((string) ($input['descripcion'] ?? ''));
        $editable = isset($input['editable']) ? 1 : 0;

        if ($clave === '' || mb_strlen($clave) > 100 || preg_match('/^[a-z0-9_.]+$/', $clave) !== 1) {
            $errores['clave'] = 'La clave es obligatoria: minúsculas, números, punto y guion bajo únicamente.';
        }

        if (!in_array($tipo, ['string', 'integer', 'boolean', 'json'], true)) {
            $errores['tipo'] = 'Seleccione un tipo válido.';
        }

        return [
            [
                'clave' => $clave,
                'valor' => $valor === '' ? null : $valor,
                'tipo' => $tipo,
                'descripcion' => $descripcion === '' ? null : $descripcion,
                'editable' => $editable,
            ],
            $errores,
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function otrosParametros(): array
    {
        return Database::getConnection()
            ->query(
                "SELECT id, clave, valor, tipo, descripcion, editable, updated_at FROM configuraciones
                 WHERE clave NOT IN ('sistema.horario_inicio', 'sistema.horario_cierre')
                 ORDER BY clave ASC"
            )
            ->fetchAll();
    }

    private function buscar(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT * FROM configuraciones WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $configuracion = $stmt->fetch();

        return $configuracion === false ? null : $configuracion;
    }

    private function registrar(int $configuracionId, ?string $descripcion): void
    {
        $user = (new AuthService())->user();
        ActivityLogger::log($user['id'] ?? null, 'configuration_updated', 'configuraciones', $configuracionId, $descripcion);
    }

    private function notFound(): void
    {
        http_response_code(404);
        echo 'Configuración no encontrada.';
    }
}
