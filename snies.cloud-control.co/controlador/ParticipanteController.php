<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use PDO;
use Servicio\ActivityLogger;
use Servicio\AuthService;
use Servicio\AuthorizationService;
use Servicio\Participantes\BloqueoMaestroParticipantes;
use Servicio\Participantes\MaestroParticipantesOcupado;
use Servicio\PruebaLoggerService;

/**
 * Consulta, creación y actualización directa de registros del maestro de
 * Participantes (sprint "Simplificación de plantillas, documentación y
 * acceso universal a participantes", sección C).
 *
 * LIB-C (SEG-002): la consulta y la edición siguen sin aislamiento por
 * institución (maestro nacional), pero la EXPORTACIÓN MASIVA queda acotada
 * a globales + la institución del usuario (`institucionDeExportacion()`).
 * Requerimiento del propietario (2026-11-30): la pueden usar los usuarios
 * autorizados de cualquier dependencia (administradores y operadores), no
 * solo el rol admin, para contrastar sus datos antes de cargar plantillas.
 *
 * Alcance deliberado — SIN aislamiento por institución: la tabla
 * `participantes` admite institucion_id NULL (maestro nacional) o un valor
 * concreto, pero TODA la arquitectura real existente que ya opera sobre
 * esta tabla (ParticipantesValidator, ParticipanteDatosValidator,
 * ParticipanteIncorporacionService, ParticipanteImportService) consulta e
 * inserta SIEMPRE con institucion_id = NULL, sin filtrar nunca por
 * institución — confirmado también en los datos reales (147 437 filas, el
 * 100% con institucion_id NULL). No existe hoy ningún aislamiento
 * institucional activo que preservar sobre este maestro; esta pantalla
 * sigue exactamente ese mismo alcance (nacional, sin filtro), en vez de
 * inventar una restricción que no está implementada en ningún otro punto
 * del sistema. Si en el futuro se decide partir el maestro por
 * institución, deberá revisarse ESTA clase junto con los 4 servicios
 * anteriores a la vez, no solo esta pantalla.
 *
 * Permisos NUEVOS y propios ('participantes.ver'/'participantes.gestionar',
 * sin relación con 'usuarios.*'/'roles.*'/'instituciones.*') — asignados a
 * TODOS los roles existentes en este sprint para cumplir "todos los
 * usuarios autenticados deben poder acceder"; un administrador puede
 * revocarlos desde Roles y permisos igual que cualquier otro permiso, sin
 * que eso tenga ningún efecto sobre la administración de usuarios, roles
 * o instituciones.
 */
class ParticipanteController extends Controller
{
    /**
     * Límite duro de filas por búsqueda — el maestro tiene ~147 000 filas
     * reales; sin este límite, una búsqueda amplia (o sin término)
     * renderizaría una tabla HTML inviable. Por eso, además, index() exige
     * un término de búsqueda no vacío: nunca se lista el maestro completo.
     */
    private const LIMITE_RESULTADOS = 50;

    /**
     * Módulo funcional cuyo acceso autorizado exige la exportación masiva
     * (mismo slug real que AuthorizationService::MODULOS_UNIVERSALES).
     */
    private const MODULO_PARTICIPANTES = 'participante';

    public function index(): void
    {
        require_permission('participantes.ver');

        $q = trim((string) ($_GET['q'] ?? ''));
        $participantes = [];
        $totalCoincidencias = 0;

        if ($q !== '') {
            $pdo = Database::getConnection();
            $parametro = '%' . $q . '%';

            $stmtTotal = $pdo->prepare(
                'SELECT COUNT(*) FROM participantes
                 WHERE institucion_id IS NULL
                   AND (id_participante LIKE :q1 OR num_documento LIKE :q2
                        OR primer_nombre LIKE :q3 OR primer_apellido LIKE :q4)'
            );
            $stmtTotal->execute(['q1' => $parametro, 'q2' => $parametro, 'q3' => $parametro, 'q4' => $parametro]);
            $totalCoincidencias = (int) $stmtTotal->fetchColumn();

            $stmt = $pdo->prepare(
                'SELECT id, id_participante, num_documento, primer_nombre, segundo_nombre,
                        primer_apellido, segundo_apellido
                 FROM participantes
                 WHERE institucion_id IS NULL
                   AND (id_participante LIKE :q1 OR num_documento LIKE :q2
                        OR primer_nombre LIKE :q3 OR primer_apellido LIKE :q4)
                 ORDER BY primer_apellido ASC, primer_nombre ASC
                 LIMIT ' . self::LIMITE_RESULTADOS
            );
            $stmt->execute(['q1' => $parametro, 'q2' => $parametro, 'q3' => $parametro, 'q4' => $parametro]);
            $participantes = $stmt->fetchAll();
        }

        $this->view('participantes.index', [
            'q' => $q,
            'participantes' => $participantes,
            'totalCoincidencias' => $totalCoincidencias,
            'limite' => self::LIMITE_RESULTADOS,
            // LIB-C (SEG-002): la vista solo ofrece la exportación a quien puede usarla.
            'puedeExportarMaestro' => $this->institucionDeExportacion((int) ((new AuthService())->user()['id'] ?? 0)) !== null,
        ]);
    }

    /**
     * LIB-C (SEG-002): institución a la que se acota la exportación masiva,
     * o null para denegarla (por defecto). Exige, sin depender del rol ni de
     * la dependencia: el permiso 'participantes.ver', el acceso autorizado al
     * módulo Participantes (`estaAutorizadoParaModulo()`), una cuenta activa
     * y una institución válida y activa según `users.institucion_id` (nunca
     * un dato enviado por el cliente). El alcance es «participantes globales
     * (institucion_id NULL, los mismos que ya ofrece la búsqueda a todo
     * usuario con participantes.ver) + los de la propia institución»; nunca
     * los de otra institución.
     */
    private function institucionDeExportacion(int $userId): ?int
    {
        if ($userId <= 0) {
            return null;
        }

        $autorizacion = new AuthorizationService();

        if (!$autorizacion->hasPermission($userId, 'participantes.ver')) {
            return null;
        }

        $pdo = Database::getConnection();

        $stmtModulo = $pdo->prepare('SELECT id FROM modulos WHERE slug = :slug');
        $stmtModulo->execute(['slug' => self::MODULO_PARTICIPANTES]);
        $moduloId = $stmtModulo->fetchColumn();

        if ($moduloId === false || !$autorizacion->estaAutorizadoParaModulo($userId, (int) $moduloId)) {
            return null;
        }

        $stmt = $pdo->prepare(
            'SELECT u.institucion_id
             FROM users u
             INNER JOIN instituciones i ON i.id = u.institucion_id AND i.activo = 1
             WHERE u.id = :id AND u.activo = 1'
        );
        $stmt->execute(['id' => $userId]);
        $institucion = $stmt->fetchColumn();

        return $institucion === false || $institucion === null ? null : (int) $institucion;
    }

    /**
     * LIB-C (SEG-006): neutraliza un texto que una hoja de cálculo podría
     * interpretar como fórmula al abrir el CSV (empieza, tras espacios o
     * caracteres de control, por = + - @, o por tabulador/retorno). Se
     * antepone un apóstrofo solo en la exportación; la base no cambia.
     */
    private function neutralizarFormula(?string $valor): string
    {
        $valor = (string) $valor;

        return preg_match('/^[\s\p{Z}\x00-\x1F\x7F]*[=+\-@]|^[\t\r]/u', $valor) === 1 ? "'" . $valor : $valor;
    }

    /**
     * Sprint "Preparación de rama PRUEBA..." (fase 5): descarga de
     * SOLO LECTURA de la información maestra completa de `participantes`
     * — el objeto funcional "participante_maestro" (auditado en el
     * informe del sprint: no existe ninguna tabla, vista ni base de
     * datos con ese nombre; es el nombre funcional que el proyecto usa
     * para referirse a ESTA tabla, confirmado en los docblocks de
     * `ParticipanteIncorporacionService`/`DefinicionesPorPlantilla`).
     *
     * Mismo permiso exacto que `index()` ('participantes.ver', ya
     * asignado a todos los roles reales — administrador y operadores
     * autorizados al módulo "Participante", que además es universal):
     * no se inventa una restricción nueva, se reutiliza la existente.
     *
     * Formato CSV (no .xlsx): medido empíricamente contra los 147 437
     * registros reales (ver informe del sprint) — generar el .xlsx
     * completo en memoria con PhpSpreadsheet tardó 388 s y consumió
     * 960 MB, inviable dentro de una petición HTTP real
     * (max_execution_time=120s en este servidor). CSV se transmite fila
     * por fila con un cursor hacia adelante (`PDO::fetch()`, nunca
     * `fetchAll()`), sin acumular nada en memoria, así que el volumen no
     * bloquea la aplicación. `id_participante`/`num_documento` se
     * protegen con el envoltorio `="..."` (fórmula de texto explícito,
     * escapando cualquier comilla interna) para que Excel conserve los
     * ceros iniciales al abrir el archivo — un CSV plano no tiene forma
     * de declarar el tipo de una columna, así que un valor como
     * "0012345" se interpretaría como número y perdería los ceros si no
     * se protege así.
     *
     * Fotografía fiel de la fuente: SELECT simple sin filtros, sin
     * normalizar valores, sin eliminar duplicados, sin insertar ni
     * actualizar nada — exactamente lo que ya exige `index()` para la
     * misma tabla, aquí sin el filtro de búsqueda (aquí se exporta todo
     * lo autorizado, no una búsqueda acotada).
     */
    public function descargarMaestro(): void
    {
        // LIB-C (ERR-001): ningún aviso técnico puede mezclarse con el CSV.
        ini_set('display_errors', '0');

        require_permission('participantes.ver');

        $user = (new AuthService())->user();
        $institucionId = $this->institucionDeExportacion((int) $user['id']);

        if ($institucionId === null) {
            PruebaLoggerService::info('participantes', 'maestro.descarga.denegada', ['usuario_id' => (int) $user['id']]);
            http_response_code(403);
            echo 'No tiene autorización para exportar el maestro de participantes (requiere acceso al módulo Participantes y una institución válida).';

            return;
        }

        $pdo = Database::getConnection();
        $alcance = 'WHERE institucion_id IS NULL OR institucion_id = :institucion_id';

        $stmtTotal = $pdo->prepare('SELECT COUNT(*) FROM participantes ' . $alcance);
        $stmtTotal->execute(['institucion_id' => $institucionId]);
        $totalFuente = (int) $stmtTotal->fetchColumn();

        if (ob_get_level() > 0) {
            ob_end_clean();
        }

        $nombreDescarga = 'maestro_participantes_' . date('Ymd_His') . '.csv';

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $nombreDescarga . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        $salida = fopen('php://output', 'w');

        if ($salida === false) {
            PruebaLoggerService::error('participantes', 'maestro.descarga.fallo_stream', ['usuario_id' => (int) $user['id']]);
            http_response_code(500);
            echo 'No fue posible generar la descarga.';

            return;
        }

        // BOM UTF-8: para que Excel reconozca la codificación y no
        // desfigure nombres/apellidos con tildes o eñes al abrir el CSV.
        fwrite($salida, "\xEF\xBB\xBF");

        // RFC 4180: comillas duplicadas y sin carácter de escape adicional (LIB-C, ERR-001).
        fputcsv($salida, [
            'id', 'institucion_id', 'id_participante', 'num_documento',
            'primer_nombre', 'segundo_nombre', 'primer_apellido', 'segundo_apellido',
            'created_at', 'updated_at',
        ], ',', '"', '');

        $stmt = $pdo->prepare(
            'SELECT id, institucion_id, id_participante, num_documento,
                    primer_nombre, segundo_nombre, primer_apellido, segundo_apellido,
                    created_at, updated_at
             FROM participantes ' . $alcance . '
             ORDER BY id ASC'
        );
        $stmt->execute(['institucion_id' => $institucionId]);

        $exportados = 0;

        while ($fila = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($salida, [
                $fila['id'],
                $fila['institucion_id'] ?? '',
                $this->comoTextoProtegido((string) $fila['id_participante']),
                $this->comoTextoProtegido((string) $fila['num_documento']),
                $this->neutralizarFormula($fila['primer_nombre']),
                $this->neutralizarFormula($fila['segundo_nombre'] ?? ''),
                $this->neutralizarFormula($fila['primer_apellido']),
                $this->neutralizarFormula($fila['segundo_apellido'] ?? ''),
                $fila['created_at'],
                $fila['updated_at'] ?? '',
            ], ',', '"', '');

            $exportados++;

            if ($exportados % 2000 === 0 && ob_get_level() > 0) {
                ob_flush();
                flush();
            }
        }

        fclose($salida);

        ActivityLogger::log(
            (int) $user['id'],
            'maestro_participantes_descargado',
            'participantes',
            null,
            "Exportados {$exportados} de {$totalFuente} registros (CSV)."
        );
        PruebaLoggerService::info('participantes', 'maestro.descargado', [
            'usuario_id' => (int) $user['id'],
            'total_exportado' => $exportados,
            'total_fuente' => $totalFuente,
        ]);

        exit;
    }

    /**
     * Envuelve un valor como fórmula de texto explícito (`="valor"`)
     * para que Excel lo conserve literal (incluidos ceros iniciales) al
     * abrir un CSV — nunca se evalúa como fórmula real porque el
     * contenido entre comillas es siempre texto fijo, y cualquier
     * comilla doble interna se escapa duplicándola para que no cierre la
     * cadena antes de tiempo.
     */
    private function comoTextoProtegido(string $valor): string
    {
        return '="' . str_replace('"', '""', $valor) . '"';
    }

    public function create(): void
    {
        require_permission('participantes.gestionar');

        $this->view('participantes.form', ['participante' => null, 'errores' => []]);
    }

    public function store(): void
    {
        require_permission('participantes.gestionar');
        $this->verifyCsrfOrFail();

        [$valores, $errores] = $this->validar($_POST);
        $participanteId = null;

        // INC-PROD-002: comprobación y escritura bajo el mismo bloqueo que la incorporación y la importación.
        if ($errores === []) {
            try {
                $participanteId = BloqueoMaestroParticipantes::ejecutar(Database::getConnection(), function (\PDO $pdo) use ($valores): ?int {
                    if ($this->existeEnMaestro($valores['id_participante'], $valores['num_documento'])) {
                        return null;
                    }

                    $pdo->prepare(
                        'INSERT INTO participantes
                            (institucion_id, id_participante, num_documento, primer_nombre, segundo_nombre, primer_apellido, segundo_apellido)
                         VALUES (NULL, :id_participante, :num_documento, :primer_nombre, :segundo_nombre, :primer_apellido, :segundo_apellido)'
                    )->execute($valores);
                    $id = (int) $pdo->lastInsertId();
                    // INC-PROD-002: en la misma transacción; marca el registro como local
                    // para la protección de la importación nacional.
                    $this->registrar('participante_creado', $id);

                    return $id;
                });
            } catch (MaestroParticipantesOcupado $e) {
                $errores['id_participante'] = $e->getMessage();
            }

            if ($errores === [] && $participanteId === null) {
                $errores['id_participante'] = 'Ya existe un participante con ese id_participante y num_documento.';
            }
        }

        if ($errores !== []) {
            $this->view('participantes.form', ['participante' => $_POST, 'errores' => $errores]);

            return;
        }


        redirect('/participantes?q=' . urlencode($valores['num_documento']));
    }

    public function edit(string $id): void
    {
        require_permission('participantes.gestionar');

        $participante = $this->buscar((int) $id);

        if ($participante === null) {
            $this->notFound();

            return;
        }

        $this->view('participantes.form', ['participante' => $participante, 'errores' => []]);
    }

    public function update(string $id): void
    {
        require_permission('participantes.gestionar');
        $this->verifyCsrfOrFail();

        $participanteId = (int) $id;

        if ($this->buscar($participanteId) === null) {
            $this->notFound();

            return;
        }

        [$valores, $errores] = $this->validar($_POST);

        // INC-PROD-002: comprobación y escritura bajo el bloqueo del maestro.
        if ($errores === []) {
            try {
                $actualizado = BloqueoMaestroParticipantes::ejecutar(Database::getConnection(), function (\PDO $pdo) use ($valores, $participanteId): bool {
                    if ($this->existeEnMaestro($valores['id_participante'], $valores['num_documento'], $participanteId)) {
                        return false;
                    }

                    $pdo->prepare(
                        'UPDATE participantes
                         SET id_participante = :id_participante, num_documento = :num_documento,
                             primer_nombre = :primer_nombre, segundo_nombre = :segundo_nombre,
                             primer_apellido = :primer_apellido, segundo_apellido = :segundo_apellido
                         WHERE id = :id'
                    )->execute($valores + ['id' => $participanteId]);
                    $this->registrar('participante_actualizado', $participanteId);

                    return true;
                });

                if (!$actualizado) {
                    $errores['id_participante'] = 'Ya existe otro participante con ese id_participante y num_documento.';
                }
            } catch (MaestroParticipantesOcupado $e) {
                $errores['id_participante'] = $e->getMessage();
            }
        }

        if ($errores !== []) {
            $this->view('participantes.form', [
                'participante' => $_POST + ['id' => $participanteId],
                'errores' => $errores,
            ]);

            return;
        }

        redirect('/participantes?q=' . urlencode($valores['num_documento']));
    }

    /**
     * Comprueba existencia mediante un SELECT explícito, NUNCA confiando
     * en la UNIQUE KEY (institucion_id, id_participante, num_documento) de
     * `participantes` para detectar el duplicado: en MySQL/InnoDB, NULL no
     * es igual a NULL dentro de una UNIQUE KEY, así que esa restricción NO
     * protege ninguna fila con institucion_id NULL — exactamente la
     * situación real de esta pantalla (ver docblock de la clase) y el
     * mismo hallazgo ya documentado en
     * ParticipanteIncorporacionService::existeEnMaestro(), cuyo criterio
     * se reutiliza aquí sin cambios.
     */
    private function existeEnMaestro(string $idParticipante, string $numDocumento, ?int $excluirId = null): bool
    {
        $sql = 'SELECT 1 FROM participantes
                WHERE institucion_id IS NULL AND id_participante = :id_participante AND num_documento = :num_documento';
        $parametros = ['id_participante' => $idParticipante, 'num_documento' => $numDocumento];

        if ($excluirId !== null) {
            $sql .= ' AND id != :excluir_id';
            $parametros['excluir_id'] = $excluirId;
        }

        $stmt = Database::getConnection()->prepare($sql . ' LIMIT 1');
        $stmt->execute($parametros);

        return $stmt->fetchColumn() !== false;
    }

    private function buscar(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT * FROM participantes WHERE id = :id AND institucion_id IS NULL'
        );
        $stmt->execute(['id' => $id]);
        $participante = $stmt->fetch();

        return $participante === false ? null : $participante;
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    private function validar(array $input): array
    {
        $errores = [];

        $idParticipante = trim((string) ($input['id_participante'] ?? ''));
        $numDocumento = trim((string) ($input['num_documento'] ?? ''));
        $primerNombre = trim((string) ($input['primer_nombre'] ?? ''));
        $segundoNombre = trim((string) ($input['segundo_nombre'] ?? ''));
        $primerApellido = trim((string) ($input['primer_apellido'] ?? ''));
        $segundoApellido = trim((string) ($input['segundo_apellido'] ?? ''));

        if ($idParticipante === '' || mb_strlen($idParticipante) > 50) {
            $errores['id_participante'] = 'El id_participante es obligatorio (máx. 50 caracteres).';
        }

        if ($numDocumento === '' || mb_strlen($numDocumento) > 30) {
            $errores['num_documento'] = 'El número de documento es obligatorio (máx. 30 caracteres).';
        }

        if ($primerNombre === '' || mb_strlen($primerNombre) > 100) {
            $errores['primer_nombre'] = 'El primer nombre es obligatorio (máx. 100 caracteres).';
        }

        if ($primerApellido === '' || mb_strlen($primerApellido) > 100) {
            $errores['primer_apellido'] = 'El primer apellido es obligatorio (máx. 100 caracteres).';
        }

        if (mb_strlen($segundoNombre) > 100 || mb_strlen($segundoApellido) > 100) {
            $errores['segundo_nombre'] = 'El segundo nombre/apellido no puede superar 100 caracteres.';
        }

        return [
            [
                'id_participante' => $idParticipante,
                'num_documento' => $numDocumento,
                'primer_nombre' => $primerNombre,
                'segundo_nombre' => $segundoNombre === '' ? null : $segundoNombre,
                'primer_apellido' => $primerApellido,
                'segundo_apellido' => $segundoApellido === '' ? null : $segundoApellido,
            ],
            $errores,
        ];
    }

    private function registrar(string $accion, int $participanteId): void
    {
        $user = (new AuthService())->user();
        ActivityLogger::log($user['id'] ?? null, $accion, 'participantes', $participanteId);
    }

    private function notFound(): void
    {
        http_response_code(404);
        echo 'Participante no encontrado.';
    }
}
