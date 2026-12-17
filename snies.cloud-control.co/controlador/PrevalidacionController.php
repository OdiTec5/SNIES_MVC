<?php

declare(strict_types=1);

namespace Controlador;

use Nucleo\Controller;
use Nucleo\Database;
use Servicio\ActivityLogger;
use Servicio\AuthorizationService;
use Servicio\AuthService;
use Servicio\CargaService;
use Servicio\FileStorageService;
use Servicio\MensajeService;
use Servicio\Participantes\MaestroParticipantesConsulta;
use Servicio\Participantes\MaestroParticipantesNoDisponible;
use Servicio\Participantes\MaestroParticipantesOcupado;
use Servicio\Participantes\ParticipanteIncorporacionService;
use Servicio\Prevalidacion\DefinicionesPorPlantilla;
use Servicio\Prevalidacion\EstructuraOficialDefinicion;
use Servicio\Prevalidacion\Excel\DuplicateHeaderDetector;
use Servicio\Prevalidacion\Excel\ExcelAnnotator;
use Servicio\Prevalidacion\Excel\ExcelLimiteException;
use Servicio\Prevalidacion\Excel\ExcelReadException;
use Servicio\Prevalidacion\Excel\ExcelReader;
use Servicio\Prevalidacion\Excel\ExcelToDataAdapter;
use Servicio\Prevalidacion\Excel\MapaColumnas;
use Servicio\Prevalidacion\PrevalidationEngine;
use Servicio\Prevalidacion\PrevalidationResult;
use Servicio\Prevalidacion\PrevalidationResultService;
use Servicio\Prevalidacion\DominiosReferencia;
use Servicio\Prevalidacion\ReferenciaNoDisponible;
use Servicio\Prevalidacion\TransversalParticipantesDocumental;
use Servicio\Prevalidacion\TransversalParticipantesSaneador;
use Servicio\Prevalidacion\Validators\AdvertenciaDocumentalValidator;
use Servicio\Prevalidacion\Validators\CampoCondicionalValidator;
use Servicio\Prevalidacion\Validators\CompletenessValidator;
use Servicio\Prevalidacion\Validators\ConsistencyValidator;
use Servicio\Prevalidacion\Validators\FormatValidator;
use Servicio\Prevalidacion\Validators\ParticipanteDatosValidator;
use Servicio\Prevalidacion\Validators\ParticipantesValidator;
use Servicio\Prevalidacion\Validators\PeriodoValidator;
use Servicio\Prevalidacion\Validators\RepeatedHeaderRowValidator;
use Servicio\Prevalidacion\Validators\StrictStructureValidator;
use Servicio\Prevalidacion\Validators\StructureValidator;
use Servicio\Prevalidacion\Validators\UniqueCodeValidator;
use Servicio\PruebaLoggerService;

class PrevalidacionController extends Controller
{
    /** LIB-C (PER-002): mensajes al usuario, sin detalles técnicos internos. */
    private const MENSAJE_ERROR_INTERNO = 'Se produjo un error interno al procesar el archivo. El detalle técnico quedó registrado para el administrador.';
    // INC-003-A: la consulta al maestro falló; nunca se da la carga por validada.
    private const MENSAJE_MAESTRO_NO_DISPONIBLE = 'No fue posible consultar el maestro de Participantes, por lo que la validación transversal no se completó y la carga no se dio por validada. Intente de nuevo más tarde o comuníquese con el administrador.';
    private const MENSAJE_INTERRUPCION = 'La prevalidación se interrumpió porque el procesamiento superó los recursos disponibles. Intente con un archivo más pequeño o comuníquese con el administrador.';

    public function ejecutar(string $id): void
    {
        // LIB-C (PER-002): ni trazas ni rutas físicas en la respuesta, también con APP_DEBUG.
        ini_set('display_errors', '0');

        require_permission('prevalidacion.ejecutar');
        $this->verifyCsrfOrFail();

        $cargaId = (int) $id;
        $cargaService = new CargaService();
        $carga = $cargaService->encontrarConDetalle($cargaId);

        if ($carga === null) {
            http_response_code(404);
            echo 'Carga no encontrada.';

            return;
        }

        $user = (new AuthService())->user();

        if (!$this->puedeAcceder($carga, (int) $user['id'])) {
            http_response_code(403);
            echo 'No tiene permiso para prevalidar esta carga.';

            return;
        }

        // Tarea "Completar la preparación de las 52 plantillas": ya no se
        // bloquea la prevalidación solo porque falte una definición
        // CURADA — si la plantilla tiene un archivo oficial real
        // (`plantilla_archivo_path`, la misma versión que el usuario
        // descargó para llenar esta carga), se deriva una definición
        // GENÉRICA real a partir de su estructura (ver
        // AutoDefinicionService). Solo queda bloqueada la plantilla que
        // ni siquiera tiene un archivo oficial del que partir.
        $resolucion = DefinicionesPorPlantilla::resolverParaPrevalidar(
            $carga['plantilla_slug'],
            (string) $carga['plantilla_nombre'],
            $carga['plantilla_archivo_path'] ?? null,
            $carga['modulo_slug'] ?? null
        );
        $definicion = $resolucion['definicion'];

        // INC-001: hay archivo oficial, pero no es una referencia válida de
        // esta plantilla. Es un fallo de configuración, no del archivo del
        // usuario: no se prevalida ni se cambia el estado de la carga.
        if ($definicion === null && $resolucion['motivo'] !== null) {
            ActivityLogger::log((int) $user['id'], 'prevalidacion_definicion_invalida', 'cargas', $cargaId);
            PruebaLoggerService::error('prevalidacion', 'ejecutar.definicion_invalida', [
                'carga_id' => $cargaId,
                'usuario_id' => (int) $user['id'],
                'plantilla_version_id' => (int) $carga['plantilla_version_id'],
                'motivo' => $resolucion['motivo'],
            ]);

            http_response_code(422);
            echo 'No fue posible iniciar la prevalidación porque la configuración de la plantilla oficial '
                . 'presenta inconsistencias. Comuníquese con el administrador del sistema.';

            return;
        }

        if ($definicion === null) {
            http_response_code(422);
            echo 'Esta plantilla todavía no tiene una definición de prevalidación configurada '
                . 'y tampoco hay un archivo oficial de referencia disponible para derivar reglas '
                . 'generales (pendiente para una fase posterior).';

            return;
        }

        $estadoEnProceso = $cargaService->buscarEstadoPorNombre('En proceso');
        $cargaService->actualizarEstado($cargaId, $estadoEnProceso['id']);

        $resultService = new PrevalidationResultService();
        $prevalidacionId = $resultService->iniciar($cargaId, (int) $user['id']);

        ActivityLogger::log((int) $user['id'], 'prevalidacion_iniciada', 'cargas', $cargaId);
        PruebaLoggerService::info('prevalidacion', 'ejecutar.iniciada', [
            'carga_id' => $cargaId,
            'prevalidacion_id' => $prevalidacionId,
            'usuario_id' => (int) $user['id'],
            'plantilla_slug' => $carga['plantilla_slug'],
        ]);

        $storage = new FileStorageService(storage_path('uploads'));
        $rutaAbsoluta = $storage->absolutePath($carga['archivo_path']);
        $inicioMicrotime = microtime(true);

        // LIB-C (PER-002): si el proceso termina de forma fatal (memoria o
        // tiempo agotados) antes de cerrar la ejecución, se intenta dejarla en
        // ERROR_TECNICO y la carga en «Pendiente» para que no quede «En proceso».
        // Es una protección complementaria: los límites preventivos de
        // ExcelReader evitan llegar a ese punto.
        $cerrada = false;
        register_shutdown_function(function () use (&$cerrada, $cargaId, $prevalidacionId): void {
            $error = error_get_last();

            if ($cerrada || $error === null || !in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                return;
            }

            try {
                $this->cerrarConErrorTecnico(
                    $cargaId,
                    $prevalidacionId,
                    null,
                    self::MENSAJE_INTERRUPCION,
                    new \RuntimeException('Terminación fatal: ' . $error['message'])
                );
            } catch (\Throwable) {
                // Sin recursos para registrar: la carga queda como la dejó el proceso.
            }

            // El usuario vuelve al resultado (que ya muestra el error técnico) en vez de una página vacía.
            if (!headers_sent()) {
                http_response_code(302);
                header('Location: ' . url('cargas/' . $cargaId . '/prevalidacion'));
            }
        });

        try {
            $hojasCrudas = (new ExcelReader())->read($rutaAbsoluta);

            // Sprint de seguridad "Corrección de IDOR, fuerza bruta,
            // columnas duplicadas y encabezados repetidos", Hallazgo 3:
            // se detecta ANTES de adaptar — ver docblock de
            // DuplicateHeaderDetector para la causa raíz exacta (colisión
            // de clave de array en ExcelToDataAdapter). Si hay encabezados
            // duplicados, el archivo NUNCA se trata como válido: se omite
            // por completo el resto del motor (StructureValidator,
            // CompletenessValidator, etc. operarían sobre datos ya
            // corrompidos por la colisión, produciendo errores secundarios
            // engañosos) y el resultado contiene ÚNICAMENTE el error
            // estructural real, con su fila/celda — mismo tipo
            // ValidationError que ya entienden PrevalidationResultService
            // y ExcelAnnotator, sin mecanismo de error paralelo.
            $erroresEncabezadosDuplicados = (new DuplicateHeaderDetector())->detectar($hojasCrudas);

            if ($erroresEncabezadosDuplicados !== []) {
                $resultado = new PrevalidationResult();

                foreach ($erroresEncabezadosDuplicados as $error) {
                    $resultado->addError($error);
                }
            } else {
                // INC-004-A: dominios de las tablas de referencia registradas (una
                // lectura por tabla y ejecución, con la vigencia del periodo).
                $definicion = DominiosReferencia::aplicar(
                    $definicion,
                    isset($carga['periodo_anio']) ? (int) $carga['periodo_anio'] : null,
                    isset($carga['periodo_semestre']) ? (int) $carga['periodo_semestre'] : null
                );

                // $definicion ya fue resuelta arriba (paraSlug) y puede declarar
                // 'read_as' => 'text' por columna (Sprint 4D); el adaptador
                // ignora esta información si la definición no la usa.
                $datos = (new ExcelToDataAdapter())->adapt($hojasCrudas, $definicion);

                // Sprint 3D: posición física real de cada encabezado, una sola
                // vez por prevalidación, para las coordenadas de los errores.
                $mapa = MapaColumnas::desdeHojasCrudas($hojasCrudas);

                $resultado = $this->construirMotor($carga, $mapa, EstructuraOficialDefinicion::identidad($hojasCrudas))
                    ->validate($datos, $definicion);
            }

            $resultService->completar($prevalidacionId, $resultado, $inicioMicrotime);
        } catch (ExcelReadException $e) {
            // Incluye ExcelLimiteException (LIB-C): mensaje redactado para el usuario.
            $cerrada = true;
            $this->cerrarConErrorTecnico($cargaId, $prevalidacionId, $carga, $e->getMessage(), $e, (int) $user['id']);
            redirect('/cargas/' . $cargaId . '/prevalidacion');

            return;
        } catch (ReferenciaNoDisponible $e) {
            // INC-004-A: tabla de referencia ausente, vacía o sin consulta posible:
            // la comprobación no se ejecutó y la carga no se da por validada.
            $cerrada = true;
            $this->cerrarConErrorTecnico($cargaId, $prevalidacionId, $carga, $e->getMessage() . ' La carga no se dio por validada; comuníquese con el administrador.', $e, (int) $user['id']);
            redirect('/cargas/' . $cargaId . '/prevalidacion');

            return;
        } catch (MaestroParticipantesNoDisponible $e) {
            // INC-003-A: fallo de conexión o de consulta al maestro de Participantes.
            $cerrada = true;
            $this->cerrarConErrorTecnico($cargaId, $prevalidacionId, $carga, self::MENSAJE_MAESTRO_NO_DISPONIBLE, $e, (int) $user['id']);
            redirect('/cargas/' . $cargaId . '/prevalidacion');

            return;
        } catch (\Throwable $e) {
            // LIB-C (PER-002): cualquier otro fallo deja la ejecución cerrada; al
            // usuario solo se le muestra un mensaje genérico (sin rutas ni trazas).
            $cerrada = true;
            $this->cerrarConErrorTecnico($cargaId, $prevalidacionId, $carga, self::MENSAJE_ERROR_INTERNO, $e, (int) $user['id']);
            redirect('/cargas/' . $cargaId . '/prevalidacion');

            return;
        }

        $nombreEstadoFinal = $resultado->isValid() ? 'Prevalidada' : 'Con errores';
        $estadoFinal = $cargaService->buscarEstadoPorNombre($nombreEstadoFinal);
        $cargaService->actualizarEstado($cargaId, $estadoFinal['id']);
        $cerrada = true;

        ActivityLogger::log((int) $user['id'], 'prevalidacion_finalizada', 'cargas', $cargaId);
        PruebaLoggerService::info('prevalidacion', 'ejecutar.finalizada', [
            'carga_id' => $cargaId,
            'prevalidacion_id' => $prevalidacionId,
            'usuario_id' => (int) $user['id'],
            'estado_final' => $nombreEstadoFinal,
            'total_errores' => $resultado->totalErrors(),
            'duracion_ms' => (int) round((microtime(true) - $inicioMicrotime) * 1000),
        ]);

        if (!$resultado->isValid()) {
            (new MensajeService())->enviarDelSistema(
                (int) $carga['user_id'],
                'Errores encontrados en la prevalidación',
                'La prevalidación del archivo "' . $carga['nombre_archivo_original'] . '" encontró '
                . $resultado->totalErrors() . ' error(es). Ingrese a la carga para ver el detalle y corregirlos.'
            );
        } else {
            // Punto mínimo de integración (sprint "Incorporación acumulativa
            // de participantes"): SOLO se llega aquí cuando la carga real
            // del usuario (nunca una descarga de plantilla ni la creación
            // de una versión) ya pasó estructura + reglas + validación
            // transversal sin errores ($resultado->isValid()). $datos es
            // exactamente el archivo ya procesado, no una copia aparte. La
            // aplicabilidad es 100% declarativa (ver
            // ParticipanteIncorporacionService::incorporar()) — ninguna
            // plantilla real declara hoy 'incorporar_participantes', así
            // que esta llamada no tiene ningún efecto todavía sobre
            // Inscritos ni sobre ninguna otra plantilla existente.
            $this->incorporarParticipantesSiAplica($datos, $definicion, $carga, $cargaId, (int) $user['id'], $prevalidacionId);
        }

        redirect('/cargas/' . $cargaId . '/prevalidacion');
    }

    /**
     * @param array<string, mixed> $carga
     */
    private function incorporarParticipantesSiAplica(
        array $datos,
        array $definicion,
        array $carga,
        int $cargaId,
        int $userId,
        int $prevalidacionId
    ): void {
        $registrada = false;

        try {
            // INC-PROD-002: la bitácora se escribe dentro de la misma transacción que las
            // inserciones: o quedan ambas o ninguna.
            $resumen = (new ParticipanteIncorporacionService())->incorporar(
                $datos,
                $definicion,
                function (array $resumen) use ($userId, $prevalidacionId, $cargaId, &$registrada): void {
                    self::registrarIncorporacion($userId, $prevalidacionId, $cargaId, $resumen);
                    $registrada = true;
                }
            );
        } catch (\Throwable $e) {
            $this->registrarErrorTecnicoEnLog($cargaId, $e);
            PruebaLoggerService::warning('participantes', 'incorporacion.fallo', [
                'carga_id' => $cargaId,
                'usuario_id' => $userId,
                'mensaje' => $e->getMessage(),
            ]);
            // INC-PROD-002: trazabilidad del fallo, sin datos personales. Si tampoco se puede
            // registrar, queda en el log técnico (la incorporación ya se revirtió).
            try {
                ActivityLogger::log($userId, self::INCORPORACION_FALLIDA, 'prevalidaciones', $prevalidacionId, (string) json_encode([
                    'carga_id' => $cargaId,
                    'motivo' => $e instanceof MaestroParticipantesOcupado ? 'maestro_ocupado' : 'error_tecnico',
                ]));
            } catch (\Throwable $registro) {
                $this->registrarErrorTecnicoEnLog($cargaId, $registro);
            }

            (new MensajeService())->enviarDelSistema(
                (int) $carga['user_id'],
                'La prevalidación fue correcta, pero no fue posible actualizar el maestro de participantes',
                'El archivo "' . $carga['nombre_archivo_original'] . '" se prevalidó sin errores, pero '
                . ($e instanceof MaestroParticipantesOcupado
                    ? 'el maestro de participantes estaba siendo actualizado por otra operación.'
                    : 'ocurrió un problema técnico al incorporar los participantes al maestro.')
                . ' No se incorporó ningún participante. Vuelva a ejecutar la prevalidación para intentarlo de nuevo; '
                . 'comuníquese con el administrador si el problema persiste.'
            );

            return;
        }

        if (!$resumen['aplica']) {
            return;
        }

        // Rechazo por conflictos internos antes de tocar el maestro: no hubo transacción.
        if (!$registrada) {
            self::registrarIncorporacion($userId, $prevalidacionId, $cargaId, $resumen);
        }

        if ($resumen['estado'] === ParticipanteIncorporacionService::ESTADO_RECHAZADA) {
            (new MensajeService())->enviarDelSistema(
                (int) $carga['user_id'],
                'No se incorporaron participantes al maestro',
                'El archivo "' . $carga['nombre_archivo_original'] . '" se prevalidó sin errores, pero tiene '
                . count($resumen['conflictos']) . ' participante(s) con datos contradictorios (filas '
                . implode(', ', self::filasDeConflictos($resumen)) . '). Para no incorporar datos dudosos no se '
                . 'incorporó ningún participante. Corrija esas filas y vuelva a cargar el archivo.'
            );

            return;
        }

        $mensajePartes = [$resumen['nuevos'] . ' participante(s) nuevo(s) incorporado(s).'];

        if ($resumen['ya_existentes'] > 0) {
            $mensajePartes[] = $resumen['ya_existentes'] . ' ya existían en el maestro y se conservaron sin cambios.';
        }

        if ($resumen['discrepancias'] !== []) {
            $mensajePartes[] = count($resumen['discrepancias']) . ' de ellos tienen en el archivo un nombre o apellido '
                . 'distinto del registrado (filas ' . implode(', ', array_slice($resumen['discrepancias'], 0, self::MAX_FILAS_INFORMADAS))
                . (count($resumen['discrepancias']) > self::MAX_FILAS_INFORMADAS ? '…' : '') . '); se conservó el registro existente.';
        }

        if ($resumen['conflictos'] !== []) {
            $mensajePartes[] = count($resumen['conflictos']) . ' registro(s) con datos contradictorios dentro del '
                . 'mismo archivo NO se incorporaron (mismo documento y participante con nombres distintos).';
        }

        (new MensajeService())->enviarDelSistema(
            (int) $carga['user_id'],
            'Maestro de participantes actualizado',
            'El archivo "' . $carga['nombre_archivo_original'] . '" se incorporó al maestro de participantes. '
            . implode(' ', $mensajePartes)
        );
    }

    /** INC-PROD-002: acciones de bitácora de la incorporación (sujeto: la prevalidación). */
    public const INCORPORACION_COMPLETADA = 'participantes_incorporados';
    public const INCORPORACION_RECHAZADA = 'participantes_incorporacion_rechazada';
    public const INCORPORACION_FALLIDA = 'participantes_incorporacion_fallida';
    /** Continuación con más tramos de ids cuando no caben en un registro. */
    public const INCORPORACION_IDS = 'participantes_incorporados_ids';

    /** Filas que se citan como máximo en mensajes y bitácora. */
    private const MAX_FILAS_INFORMADAS = 50;

    /** @return array<string, mixed> */
    private static function resumenTrazable(array $resumen): array
    {
        return [
            'procesados' => $resumen['filas_leidas'],
            'nuevos' => $resumen['nuevos'],
            'existentes_omitidos' => $resumen['ya_existentes'],
            'incompletos_omitidos' => $resumen['omitidos_incompletos'],
            'discrepancias' => count($resumen['discrepancias']),
            'filas_discrepancia' => array_slice($resumen['discrepancias'], 0, self::MAX_FILAS_INFORMADAS),
            'conflictos' => count($resumen['conflictos']),
            'filas_conflicto' => array_slice(self::filasDeConflictos($resumen), 0, self::MAX_FILAS_INFORMADAS),
        ];
    }

    /**
     * INC-PROD-002: registra la incorporación con los tramos EXACTOS de ids insertados.
     * Si no caben en una descripción, el registro principal indica cuántas partes hay y
     * los tramos siguen en registros `INCORPORACION_IDS` de la misma prevalidación.
     */
    private static function registrarIncorporacion(int $userId, int $prevalidacionId, int $cargaId, array $resumen): void
    {
        $accion = $resumen['estado'] === ParticipanteIncorporacionService::ESTADO_RECHAZADA ? self::INCORPORACION_RECHAZADA : self::INCORPORACION_COMPLETADA;
        $base = ['carga_id' => $cargaId] + self::resumenTrazable($resumen);
        $partes = ParticipanteIncorporacionService::partesDeIds($resumen['ids_insertados']);

        if (count($partes) <= 1) {
            ActivityLogger::log($userId, $accion, 'prevalidaciones', $prevalidacionId, (string) json_encode($base + ['ids_insertados' => $partes[0] ?? []]));

            return;
        }

        ActivityLogger::log($userId, $accion, 'prevalidaciones', $prevalidacionId, (string) json_encode($base + ['ids_insertados' => null, 'partes_ids' => count($partes)]));

        foreach ($partes as $i => $tramos) {
            ActivityLogger::log($userId, self::INCORPORACION_IDS, 'prevalidaciones', $prevalidacionId, (string) json_encode(['parte' => $i + 1, 'de' => count($partes), 'ids_insertados' => $tramos]));
        }
    }

    /** @return list<int> */
    private static function filasDeConflictos(array $resumen): array
    {
        $filas = array_merge([], ...array_map(static fn (array $c) => $c['filas'] ?? [], $resumen['conflictos']));
        sort($filas);

        return $filas;
    }

    /**
     * INC-PROD-002: estado de la incorporación de esta prevalidación, para la
     * pantalla de resultado. null si la plantilla no incorpora participantes.
     *
     * @return array{estado: string, resumen: array<string, mixed>}|null
     */
    private function estadoIncorporacion(?array $definicion, array $prevalidacion): ?array
    {
        if (($definicion['incorporar_participantes'] ?? false) !== true || $prevalidacion['estado'] !== 'COMPLETADA') {
            return null;
        }

        if ((int) $prevalidacion['total_errores'] > 0) {
            return ['estado' => 'bloqueada', 'resumen' => []];
        }

        $stmt = Database::getConnection()->prepare(
            "SELECT accion, descripcion FROM actividad_log
             WHERE subject_type = 'prevalidaciones' AND subject_id = ? AND accion IN (?, ?, ?)
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([(int) $prevalidacion['id'], self::INCORPORACION_COMPLETADA, self::INCORPORACION_RECHAZADA, self::INCORPORACION_FALLIDA]);
        $fila = $stmt->fetch();

        if ($fila === false) {
            return ['estado' => 'sin_registro', 'resumen' => []];
        }

        $resumen = json_decode((string) $fila['descripcion'], true) ?: [];

        return [
            'estado' => match ($fila['accion']) {
                self::INCORPORACION_RECHAZADA => 'rechazada',
                self::INCORPORACION_FALLIDA => 'fallida',
                default => ((int) ($resumen['nuevos'] ?? 0)) > 0 ? 'completada' : 'sin_nuevos',
            },
            'resumen' => $resumen,
        ];
    }

    /**
     * GET /cargas/{id}/prevalidacion       -> resultado más reciente
     * GET /cargas/{id}/prevalidaciones/{prevalidacionId} -> uno específico del historial
     */
    public function verResultado(string $cargaId, ?string $prevalidacionId = null): void
    {
        require_permission('prevalidacion.ver');

        $cargaIdInt = (int) $cargaId;
        $cargaService = new CargaService();
        $carga = $cargaService->encontrarConDetalle($cargaIdInt);

        if ($carga === null) {
            http_response_code(404);
            echo 'Carga no encontrada.';

            return;
        }

        $user = (new AuthService())->user();

        if (!$this->puedeAcceder($carga, (int) $user['id'])) {
            http_response_code(403);
            echo 'No tiene permiso para consultar la prevalidación de esta carga.';

            return;
        }

        $resultService = new PrevalidationResultService();

        $prevalidacion = $prevalidacionId !== null
            ? $resultService->encontrar((int) $prevalidacionId)
            : $resultService->masRecientePorCarga($cargaIdInt);

        if ($prevalidacion === null || (int) $prevalidacion['carga_id'] !== $cargaIdInt) {
            http_response_code(404);
            echo 'No existe una prevalidación para esta carga.';

            return;
        }

        $detalles = $prevalidacion['estado'] === 'COMPLETADA'
            ? $resultService->detalles((int) $prevalidacion['id'])
            : [];

        ActivityLogger::log((int) $user['id'], 'prevalidacion_consultada', 'prevalidaciones', (int) $prevalidacion['id']);

        // Informativo únicamente (sección "D" de la tarea original: nunca
        // presentar una regla específica pendiente como si ya estuviera
        // aplicada): se resuelve de nuevo, igual que en ejecutar(), para
        // que la pantalla diga con honestidad si este resultado proviene
        // de reglas curadas completas o de la validación general derivada
        // del archivo oficial.
        //
        // Sprint "Corrección de estado visual de validación transversal":
        // el aviso de "sin reglas de Participantes" ya NO depende de si
        // el origen es 'auto' (antes, las 2 plantillas con definición
        // curada nunca lo veían, aunque ninguna tenga hoy la transversal
        // realmente activa tras el saneador) — se calcula directamente
        // sobre la definición YA SANEADA que devuelve
        // resolverParaPrevalidar(), con la misma fuente de verdad que usan
        // los listados (`TransversalParticipantesSaneador::tieneValidacionActiva()`).
        $resolucion = DefinicionesPorPlantilla::resolverParaPrevalidar(
            $carga['plantilla_slug'],
            (string) $carga['plantilla_nombre'],
            $carga['plantilla_archivo_path'] ?? null,
            $carga['modulo_slug'] ?? null
        );
        $origenDefinicion = $resolucion['origen'];
        $tieneValidacionTransversalActiva = $resolucion['definicion'] !== null
            && TransversalParticipantesSaneador::tieneValidacionActiva($resolucion['definicion']);

        // INC-003-A: el aviso describe lo que realmente se ejecutó. Un resultado
        // de un motor anterior a 1.1.0 no incluyó la validación transversal de
        // las plantillas oficiales aunque hoy aplique; uno con error técnico no
        // terminó ninguna comprobación.
        $comprobacionesTransversales = [];
        $transversalSinReejecutar = false;

        if ($tieneValidacionTransversalActiva) {
            $motorConTransversal = version_compare(
                (string) ($prevalidacion['version_motor'] ?? '0'),
                TransversalParticipantesDocumental::DESDE_VERSION_MOTOR,
                '>='
            );
            $transversalSinReejecutar = !$motorConTransversal && ($resolucion['origen'] ?? null) === 'auto';
            $comprobacionesTransversales = $prevalidacion['estado'] === 'COMPLETADA' && !$transversalSinReejecutar
                ? TransversalParticipantesDocumental::resumen($resolucion['definicion'])
                : [];
        }

        $this->view('prevalidacion.resultado', [
            'carga' => $carga,
            'prevalidacion' => $prevalidacion,
            'detalles' => $detalles,
            'origenDefinicion' => $origenDefinicion,
            'tieneValidacionTransversalActiva' => $tieneValidacionTransversalActiva,
            'comprobacionesTransversales' => $comprobacionesTransversales,
            'transversalSinReejecutar' => $transversalSinReejecutar,
            'incorporacion' => $this->estadoIncorporacion($resolucion['definicion'], $prevalidacion),
        ]);
    }

    public function historial(string $cargaId): void
    {
        require_permission('prevalidacion.ver');

        $cargaIdInt = (int) $cargaId;
        $carga = (new CargaService())->encontrarConDetalle($cargaIdInt);

        if ($carga === null) {
            http_response_code(404);
            echo 'Carga no encontrada.';

            return;
        }

        $user = (new AuthService())->user();

        if (!$this->puedeAcceder($carga, (int) $user['id'])) {
            http_response_code(403);
            echo 'No tiene permiso para consultar el historial de esta carga.';

            return;
        }

        $historial = (new PrevalidationResultService())->historialPorCarga($cargaIdInt);

        $this->view('prevalidacion.historial', [
            'carga' => $carga,
            'historial' => $historial,
        ]);
    }

    /**
     * GET /cargas/{id}/prevalidacion/descargar               -> resultado más reciente
     * GET /cargas/{id}/prevalidaciones/{prevalidacionId}/descargar -> uno específico del historial
     *
     * Descarga una copia del archivo original de la carga con los errores
     * y advertencias marcados (celda resaltada + comentario, y una hoja
     * "Errores" con el listado completo). El archivo original de la carga
     * NUNCA se modifica — esto genera un archivo nuevo aparte.
     */
    public function descargarAnotado(string $cargaId, ?string $prevalidacionId = null): void
    {
        // LIB-C (PER-002): ningún aviso técnico puede mezclarse con el archivo ni
        // dejar una respuesta 200 con un error; un fallo fatal responde 500.
        ini_set('display_errors', '0');

        require_permission('prevalidacion.ver');

        $cargaIdInt = (int) $cargaId;
        $cargaService = new CargaService();
        $carga = $cargaService->encontrarConDetalle($cargaIdInt);

        if ($carga === null) {
            http_response_code(404);
            echo 'Carga no encontrada.';

            return;
        }

        $user = (new AuthService())->user();

        if (!$this->puedeAcceder($carga, (int) $user['id'])) {
            http_response_code(403);
            echo 'No tiene permiso para descargar el resultado de esta carga.';

            return;
        }

        $resultService = new PrevalidationResultService();

        $prevalidacion = $prevalidacionId !== null
            ? $resultService->encontrar((int) $prevalidacionId)
            : $resultService->masRecientePorCarga($cargaIdInt);

        if ($prevalidacion === null || (int) $prevalidacion['carga_id'] !== $cargaIdInt) {
            http_response_code(404);
            echo 'No existe una prevalidación para esta carga.';

            return;
        }

        if ($prevalidacion['estado'] !== 'COMPLETADA') {
            http_response_code(422);
            echo 'Esta prevalidación no terminó correctamente; no hay un archivo para descargar.';

            return;
        }

        $storage = new FileStorageService(storage_path('uploads'));
        $rutaOriginal = $storage->absolutePath($carga['archivo_path']);

        if (!$storage->exists($carga['archivo_path'])) {
            http_response_code(404);
            echo 'El archivo original de esta carga no está disponible.';

            return;
        }

        $detalles = $resultService->detalles((int) $prevalidacion['id']);
        $rutaDestino = storage_path('reports') . '/prevalidacion_' . $prevalidacion['id'] . '.xlsx';

        try {
            (new ExcelAnnotator())->anotar($rutaOriginal, $detalles, $rutaDestino);
        } catch (ExcelLimiteException $e) {
            // LIB-C (PER-001): rechazo controlado, sin intentar cargar el libro.
            PruebaLoggerService::info('prevalidacion', 'descarga_anotado.limite', [
                'carga_id' => $cargaIdInt,
                'prevalidacion_id' => (int) $prevalidacion['id'],
            ]);

            http_response_code(422);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'No es posible generar el archivo con los errores marcados: ' . rtrim($e->getMessage(), '.')
                . '. El detalle de los hallazgos sigue disponible en la página del resultado.';

            return;
        } catch (\Throwable $e) {
            PruebaLoggerService::error('prevalidacion', 'descarga_anotado.fallo_generacion', [
                'carga_id' => $cargaIdInt,
                'prevalidacion_id' => (int) $prevalidacion['id'],
                'mensaje' => $e->getMessage(),
            ]);

            http_response_code(500);
            echo 'No fue posible generar el archivo con los errores marcados.';

            return;
        }

        ActivityLogger::log((int) $user['id'], 'prevalidacion_descargada', 'prevalidaciones', (int) $prevalidacion['id']);
        PruebaLoggerService::info('prevalidacion', 'descarga_anotado', [
            'carga_id' => $cargaIdInt,
            'prevalidacion_id' => (int) $prevalidacion['id'],
            'usuario_id' => (int) $user['id'],
        ]);

        if (ob_get_level() > 0) {
            ob_end_clean();
        }

        $nombreDescarga = $this->nombreDescargaAnotado(
            (string) $carga['nombre_archivo_original'],
            (int) ($prevalidacion['total_errores'] ?? 0),
            (int) ($prevalidacion['total_advertencias'] ?? 0)
        );

        $bytes = is_file($rutaDestino) ? filesize($rutaDestino) : false;

        if ($bytes === false || $bytes === 0) {
            http_response_code(500);
            echo 'No fue posible generar el archivo con los errores marcados.';

            return;
        }

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Length: ' . (string) $bytes);
        header('Content-Disposition: attachment; filename="' . $nombreDescarga . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        readfile($rutaDestino);
        exit;
    }

    /**
     * Sprint 6.1: el sufijo refleja los contadores persistidos. Solo
     * advertencias: `_con_advertencias`; con algún error, o sin hallazgos
     * (comportamiento anterior), `_con_errores`.
     */
    private function nombreDescargaAnotado(string $nombreOriginal, int $totalErrores = 0, int $totalAdvertencias = 0): string
    {
        $nombre = basename($nombreOriginal);
        $extension = pathinfo($nombre, PATHINFO_EXTENSION);
        $base = pathinfo($nombre, PATHINFO_FILENAME);

        $baseSeguro = preg_replace('/[^A-Za-z0-9._-]/', '_', $base);
        $baseSeguro = $baseSeguro !== null && $baseSeguro !== '' ? $baseSeguro : 'archivo';
        $sufijo = $totalErrores === 0 && $totalAdvertencias > 0 ? '_con_advertencias.' : '_con_errores.';

        return $baseSeguro . $sufijo . ($extension !== '' ? $extension : 'xlsx');
    }

    /**
     * @param array<string, mixed> $carga resultado de
     *        `CargaService::encontrarConDetalle()`, ya con `periodo_anio`/
     *        `periodo_semestre` resueltos (ver ese método).
     * @param MapaColumnas|null $mapa Sprint 3D: coordenadas físicas reales; opcional
     *        (sin él, los validadores conservan su comportamiento anterior).
     * @param array<string, mixed>|null $identidad INC-001: identidad declarada en la hoja INFO del archivo cargado.
     */
    private function construirMotor(array $carga, ?MapaColumnas $mapa = null, ?array $identidad = null): PrevalidationEngine
    {
        $periodoAnio = isset($carga['periodo_anio']) ? (int) $carga['periodo_anio'] : null;
        $periodoSemestre = isset($carga['periodo_semestre']) ? (int) $carga['periodo_semestre'] : null;
        // INC-003-A: una sola lectura del maestro, limitada a la institución de
        // la carga y a los registros globales, compartida por los dos validadores.
        $maestro = new MaestroParticipantesConsulta(isset($carga['institucion_id']) ? (int) $carga['institucion_id'] : null);

        return (new PrevalidationEngine())
            ->addValidator(new StructureValidator($mapa, $identidad))
            ->addValidator(new StrictStructureValidator($mapa))
            ->addValidator(new RepeatedHeaderRowValidator())
            ->addValidator(new CompletenessValidator($mapa, $periodoAnio, $periodoSemestre))
            ->addValidator(new FormatValidator($mapa))
            ->addValidator(new UniqueCodeValidator())
            ->addValidator(new ConsistencyValidator($mapa))
            ->addValidator(new CampoCondicionalValidator($mapa))
            ->addValidator(new ParticipantesValidator($maestro, $mapa))
            ->addValidator(new ParticipanteDatosValidator($maestro, $mapa))
            ->addValidator(new PeriodoValidator($periodoAnio, $periodoSemestre, $mapa))
            // Sprint 6.1: advertencias no bloqueantes (addWarning); al final,
            // sin efecto sobre los errores de los validadores anteriores.
            ->addValidator(new AdvertenciaDocumentalValidator());
    }

    /**
     * Regla de acceso (heredada de Fase 5, ampliada en Sprint 4P,
     * centralizada en el sprint correctivo "Ajustes funcionales...",
     * ajuste 4): delega en `AuthorizationService::estaAutorizadoParaCarga()`
     * — única fuente de verdad compartida con `CargaController`, que
     * además de dueño/admin/módulo autorizado respeta cualquier
     * restricción por dependencia de la plantilla concreta de esa carga
     * (p. ej. "Empresas de la IES" solo para Admisiones). Protege, con
     * una sola implementación, las 4 acciones de este controlador
     * (ejecutar, verResultado, historial, descargarAnotado).
     */
    private function puedeAcceder(array $carga, int $userId): bool
    {
        return (new AuthorizationService())->estaAutorizadoParaCarga($userId, $carga);
    }

    /**
     * LIB-C (PER-002): cierre único de una ejecución fallida, con los estados
     * existentes: carga «Pendiente» y prevalidación ERROR_TECNICO. Al usuario
     * llega `$mensajeUsuario`; el detalle técnico va solo al registro.
     *
     * @param array<string,mixed>|null $carga null desde la protección de cierre (sin mensajería)
     */
    private function cerrarConErrorTecnico(
        int $cargaId,
        int $prevalidacionId,
        ?array $carga,
        string $mensajeUsuario,
        \Throwable $e,
        ?int $usuarioId = null
    ): void {
        $cargaService = new CargaService();
        $estadoPendiente = $cargaService->buscarEstadoPorNombre('Pendiente');
        $cargaService->actualizarEstado($cargaId, $estadoPendiente['id']);

        (new PrevalidationResultService())->registrarErrorTecnico($prevalidacionId, $mensajeUsuario);
        $this->registrarErrorTecnicoEnLog($cargaId, $e);

        if ($usuarioId !== null) {
            ActivityLogger::log($usuarioId, 'prevalidacion_error_tecnico', 'cargas', $cargaId);
        }

        PruebaLoggerService::error('prevalidacion', 'ejecutar.error_tecnico', [
            'carga_id' => $cargaId,
            'prevalidacion_id' => $prevalidacionId,
            'usuario_id' => $usuarioId,
            'clase' => $e::class,
            'mensaje' => $mensajeUsuario,
        ]);

        if ($carga !== null) {
            (new MensajeService())->enviarDelSistema(
                (int) $carga['user_id'],
                'Error técnico en la prevalidación',
                'Se produjo un error técnico al prevalidar el archivo "'
                . $carga['nombre_archivo_original'] . '": ' . rtrim($mensajeUsuario, '.')
                . '. Puede intentar prevalidar de nuevo o comunicarse con el administrador.'
            );
        }
    }

    private function registrarErrorTecnicoEnLog(int $cargaId, \Throwable $e): void
    {
        $entry = sprintf(
            "[%s] %s (carga %d): %s\n",
            date('Y-m-d H:i:s'),
            $e::class,
            $cargaId,
            $e->getMessage()
        );
        error_log($entry, 3, storage_path('logs/app.log'));
    }
}
