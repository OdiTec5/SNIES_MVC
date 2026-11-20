<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use Servicio\AuthorizationService;

class ActividadController extends Controller
{
    private const POR_PAGINA = 50;

    public function index(): void
    {
        require_permission('actividad.ver');

        $filtroUsuario = trim((string) ($_GET['usuario'] ?? ''));
        $filtroAccion = trim((string) ($_GET['accion'] ?? ''));
        $filtroDesde = trim((string) ($_GET['desde'] ?? ''));
        $filtroHasta = trim((string) ($_GET['hasta'] ?? ''));
        $pagina = max(1, (int) ($_GET['pagina'] ?? 1));

        $condiciones = [];
        $parametros = [];

        if ($filtroUsuario !== '') {
            $condiciones[] = 'u.nombre LIKE :usuario';
            $parametros['usuario'] = '%' . $filtroUsuario . '%';
        }

        if ($filtroAccion !== '') {
            $condiciones[] = 'l.accion = :accion';
            $parametros['accion'] = $filtroAccion;
        }

        if ($filtroDesde !== '' && $this->esFechaValida($filtroDesde)) {
            $condiciones[] = 'l.created_at >= :desde';
            $parametros['desde'] = $filtroDesde . ' 00:00:00';
        }

        if ($filtroHasta !== '' && $this->esFechaValida($filtroHasta)) {
            $condiciones[] = 'l.created_at <= :hasta';
            $parametros['hasta'] = $filtroHasta . ' 23:59:59';
        }

        $where = $condiciones === [] ? '' : ('WHERE ' . implode(' AND ', $condiciones));

        $pdo = Database::getConnection();

        $total = (int) $this->prepararYEjecutar(
            $pdo,
            "SELECT COUNT(*) FROM actividad_log l LEFT JOIN users u ON u.id = l.user_id {$where}",
            $parametros
        )->fetchColumn();

        $offset = ($pagina - 1) * self::POR_PAGINA;

        $stmt = $pdo->prepare(
            "SELECT l.id, l.accion, l.subject_type, l.subject_id, l.ip, l.descripcion, l.created_at,
                    l.user_id, u.nombre AS usuario_nombre
             FROM actividad_log l
             LEFT JOIN users u ON u.id = l.user_id
             {$where}
             ORDER BY l.created_at DESC, l.id DESC
             LIMIT " . self::POR_PAGINA . " OFFSET {$offset}"
        );
        foreach ($parametros as $clave => $valor) {
            $stmt->bindValue(':' . $clave, $valor);
        }
        $stmt->execute();
        $registros = $stmt->fetchAll();

        $idsAdmin = array_flip((new AuthorizationService())->idsConRol('admin'));

        $acciones = $pdo->query('SELECT DISTINCT accion FROM actividad_log ORDER BY accion ASC')->fetchAll(\PDO::FETCH_COLUMN);

        $this->view('actividad.index', [
            'registros' => $registros,
            'idsAdmin' => $idsAdmin,
            'accionesDisponibles' => $acciones,
            'filtros' => [
                'usuario' => $filtroUsuario,
                'accion' => $filtroAccion,
                'desde' => $filtroDesde,
                'hasta' => $filtroHasta,
            ],
            'pagina' => $pagina,
            'totalPaginas' => (int) max(1, ceil($total / self::POR_PAGINA)),
            'total' => $total,
        ]);
    }

    /**
     * @param array<string,string> $parametros
     */
    private function prepararYEjecutar(\PDO $pdo, string $sql, array $parametros): \PDOStatement
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($parametros);

        return $stmt;
    }

    private function esFechaValida(string $fecha): bool
    {
        $partes = \DateTime::createFromFormat('Y-m-d', $fecha);

        return $partes !== false && $partes->format('Y-m-d') === $fecha;
    }
}
