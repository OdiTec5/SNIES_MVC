<?php

declare(strict_types=1);

namespace Servicio;

use Nucleo\Database;

/**
 * Sprint "Gestión administrativa de los dos manuales SNIES" (ampliado en
 * el sprint correctivo "Ajustes funcionales...", ajuste 5, con los 3
 * documentos de la tarjeta "Normatividad > Resolución"): administra los
 * documentos oficiales descargables desde el dashboard — distinto del
 * manual del prevalidador (storage/manuals/manual_prevalidador.html,
 * estático, generado por la aplicación, sin pasar por aquí).
 *
 * Reutiliza la tabla `documentos_ayuda` ya existente en el esquema
 * (database/schema.sql), creada en una fase anterior — evita así
 * cualquier cambio de esquema. Un `tipo` identifica cada documento
 * administrable; solo se permite UNA fila por tipo (se actualiza en el
 * sitio en vez de insertar duplicados, ver guardar()). Añadir un nuevo
 * documento administrable (como las 3 Resoluciones) es, por diseño,
 * solo agregar su constante TIPO_* aquí — ManualAdminController ya
 * itera `tiposValidos()` de forma genérica, sin necesitar ningún cambio.
 *
 * El archivo físico se guarda bajo storage/manuals/documentos/ (fuera de
 * public/, mismo patrón que FileStorageService para plantillas) con un
 * nombre generado aleatoriamente — nunca el nombre ni la extensión
 * declarados por el navegador.
 */
class DocumentoAyudaService
{
    public const TIPO_VALIDACION = 'manual_validacion_snies';
    public const TIPO_CONCEPTOS = 'manual_conceptos_snies';

    /**
     * Sprint correctivo "Ajustes funcionales..." (ajuste 5): tarjeta
     * "Normatividad" > "Resolución" del dashboard, con 3 espacios
     * independientes. Reutilizan exactamente el mismo mecanismo que los
     * 2 manuales (una fila por `tipo` en `documentos_ayuda`, sin ningún
     * cambio de esquema) — ver auditoría en el informe del sprint.
     */
    public const TIPO_RESOLUCION_1 = 'normatividad_resolucion_1';
    public const TIPO_RESOLUCION_2 = 'normatividad_resolucion_2';
    public const TIPO_RESOLUCION_3 = 'normatividad_resolucion_3';

    /**
     * Sprint "Tablas de referencia, administración de documentos y
     * reinicio visual del progreso": a diferencia de los tipos anteriores
     * (una sola fila por tipo, reemplazada en el sitio), ESTE tipo admite
     * VARIAS filas simultáneas — la tabla `documentos_ayuda` ya permite
     * varias filas con el mismo `tipo` (no hay UNIQUE sobre esa columna
     * en el esquema), así que no hace falta ningún cambio de esquema: la
     * restricción "una fila por tipo" de los demás tipos es una
     * convención que hace cumplir `guardar()`, no el motor. Los métodos
     * `*TablaReferencia()` de abajo son los únicos que tratan este tipo
     * como una LISTA — nunca se mezclan con `obtener()`/`guardar()`
     * (pensados para "exactamente una fila"), para no confundir ambos
     * comportamientos dentro de la misma clase.
     */
    public const TIPO_TABLA_REFERENCIA = 'tabla_referencia';

    private const TIPOS_VALIDOS = [
        self::TIPO_VALIDACION, self::TIPO_CONCEPTOS,
        self::TIPO_RESOLUCION_1, self::TIPO_RESOLUCION_2, self::TIPO_RESOLUCION_3,
    ];

    /**
     * Tipos cuyo nombre visible (`titulo`) el administrador puede editar
     * desde `ManualAdminController` — Fase 3 del sprint: explícitamente
     * las 3 Resoluciones, nunca los 2 manuales (fuera del alcance pedido).
     * Las tablas de referencia son editables por su propia naturaleza (el
     * administrador define su nombre al crearlas) y no pasan por aquí.
     */
    private const TIPOS_CON_NOMBRE_EDITABLE = [
        self::TIPO_RESOLUCION_1, self::TIPO_RESOLUCION_2, self::TIPO_RESOLUCION_3,
    ];

    private const ETIQUETAS = [
        self::TIPO_VALIDACION => 'Manual de validación SNIES',
        self::TIPO_CONCEPTOS => 'Manual de conceptos SNIES',
        self::TIPO_RESOLUCION_1 => 'Resolución 1',
        self::TIPO_RESOLUCION_2 => 'Resolución 2',
        self::TIPO_RESOLUCION_3 => 'Resolución 3',
    ];

    // Perfil de validación reutilizado tal cual de FileStorageService
    // (plantillas Excel): mismas extensiones/MIME/firma binaria, mismo
    // límite de 10 MB — las tablas de referencia son archivos Excel, no
    // documentos PDF/DOCX/ODT, así que NO reutilizan
    // validarYAlmacenar()/ALLOWED_EXTENSIONS de esta clase.
    private const DIRECTORIO_TABLAS_REFERENCIA = 'tablas_referencia';

    private const ALLOWED_EXTENSIONS = ['pdf', 'docx', 'odt'];

    // Documentos con imágenes/anexos pueden pesar más que un Excel de
    // datos (límite de FileStorageService, 10 MB): se usa un límite mayor
    // pero igualmente acotado y coherente con la infraestructura actual.
    private const MAX_BYTES = 25 * 1024 * 1024; // 25 MB

    private const ALLOWED_MIME_TYPES = [
        'application/pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document', // .docx
        'application/vnd.oasis.opendocument.text', // .odt
        'application/zip', // .docx/.odt son contenedores ZIP; algunos sistemas los reportan así
    ];

    private const ZIP_SIGNATURES = ["PK\x03\x04", "PK\x05\x06", "PK\x07\x08"]; // .docx / .odt
    private const PDF_SIGNATURE = '%PDF-';

    public static function tiposValidos(): array
    {
        return self::TIPOS_VALIDOS;
    }

    public static function esTipoValido(string $tipo): bool
    {
        return in_array($tipo, self::TIPOS_VALIDOS, true);
    }

    public static function etiqueta(string $tipo): string
    {
        return self::ETIQUETAS[$tipo] ?? $tipo;
    }

    public static function esNombreEditable(string $tipo): bool
    {
        return in_array($tipo, self::TIPOS_CON_NOMBRE_EDITABLE, true);
    }

    /**
     * Nombre visible EFECTIVO: el `titulo` guardado en BD si ya existe un
     * registro para este tipo (lo que el administrador haya editado),
     * o la etiqueta por defecto mientras no se ha cargado ningún
     * documento todavía (nunca se deja un nombre vacío en el dashboard).
     */
    public function nombreVisible(string $tipo): string
    {
        $registro = $this->obtener($tipo);

        return $registro !== null && trim((string) $registro['titulo']) !== ''
            ? (string) $registro['titulo']
            : self::etiqueta($tipo);
    }

    /**
     * Fase 3 del sprint "Tablas de referencia...": edita el nombre
     * visible de un documento YA EXISTENTE (Resolución 1/2/3) sin tocar
     * su archivo, su `archivo_path` ni ningún otro metadato — nunca
     * cambia el contenido del archivo por editar su nombre.
     *
     * @throws \InvalidArgumentException si el tipo no es editable o no existe todavía un documento para ese tipo.
     * @throws \RuntimeException si el nombre está vacío.
     */
    public function actualizarTitulo(string $tipo, string $nuevoTitulo, ?int $userId): void
    {
        if (!self::esNombreEditable($tipo)) {
            throw new \InvalidArgumentException('Este documento no admite nombre personalizado.');
        }

        $nuevoTitulo = trim($nuevoTitulo);

        if ($nuevoTitulo === '') {
            throw new \RuntimeException('El nombre no puede estar vacío.');
        }

        // VARCHAR(200) en el esquema (ver database/schema.sql): se
        // recorta en vez de rechazar, igual de defensivo que dejar pasar
        // un valor que rompería el INSERT/UPDATE por longitud.
        $nuevoTitulo = mb_substr($nuevoTitulo, 0, 200);

        $existente = $this->obtener($tipo);

        if ($existente === null) {
            throw new \InvalidArgumentException('Debe cargar el documento antes de poder editar su nombre.');
        }

        Database::getConnection()
            ->prepare('UPDATE documentos_ayuda SET titulo = :titulo WHERE id = :id')
            ->execute(['titulo' => $nuevoTitulo, 'id' => $existente['id']]);

        ActivityLogger::log($userId, 'manual_document_renamed', 'documentos_ayuda', $existente['id'],
            self::etiqueta($tipo) . ': nombre visible actualizado a "' . $nuevoTitulo . '".');
    }

    // ===================== Tablas de referencia (Fase 2) =====================

    /**
     * @return list<array<string,mixed>>
     */
    public function listarTablasReferencia(): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT * FROM documentos_ayuda WHERE tipo = :tipo AND activo = 1 ORDER BY titulo ASC, id ASC'
        );
        $stmt->execute(['tipo' => self::TIPO_TABLA_REFERENCIA]);

        return $stmt->fetchAll();
    }

    /**
     * @return array<string,mixed>|null
     */
    public function obtenerTablaReferencia(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT * FROM documentos_ayuda WHERE id = :id AND tipo = :tipo AND activo = 1'
        );
        $stmt->execute(['id' => $id, 'tipo' => self::TIPO_TABLA_REFERENCIA]);
        $fila = $stmt->fetch();

        return $fila === false ? null : $fila;
    }

    /**
     * @param array{tmp_name?:string,name?:string,size?:int,error?:int} $uploadedFile
     * @throws \RuntimeException si el nombre está vacío o el archivo no pasa las validaciones de FileStorageService.
     */
    public function crearTablaReferencia(string $nombreVisible, array $uploadedFile, ?int $userId): int
    {
        $nombreVisible = trim($nombreVisible);

        if ($nombreVisible === '') {
            throw new \RuntimeException('Debe indicar un nombre visible para la tabla de referencia.');
        }

        $nombreVisible = mb_substr($nombreVisible, 0, 200);
        $meta = $this->almacenarExcel($uploadedFile);

        $pdo = Database::getConnection();
        $pdo->prepare(
            'INSERT INTO documentos_ayuda
                (titulo, tipo, nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash, fecha_publicacion, activo)
             VALUES
                (:titulo, :tipo, :nombre_archivo_original, :archivo_path, :mime_type, :tamano_bytes, :hash, :fecha_publicacion, 1)'
        )->execute([
            'titulo' => $nombreVisible,
            'tipo' => self::TIPO_TABLA_REFERENCIA,
            'nombre_archivo_original' => $meta['nombre_archivo_original'],
            'archivo_path' => $meta['archivo_path'],
            'mime_type' => $meta['mime_type'],
            'tamano_bytes' => $meta['tamano_bytes'],
            'hash' => $meta['hash'],
            'fecha_publicacion' => date('Y-m-d'),
        ]);

        $id = (int) $pdo->lastInsertId();

        ActivityLogger::log($userId, 'tabla_referencia_creada', 'documentos_ayuda', $id,
            $nombreVisible . ': ' . $meta['nombre_archivo_original']);

        return $id;
    }

    /**
     * @throws \InvalidArgumentException si el id no corresponde a una tabla de referencia activa.
     * @throws \RuntimeException si el nombre está vacío.
     */
    public function renombrarTablaReferencia(int $id, string $nuevoNombre, ?int $userId): void
    {
        $existente = $this->obtenerTablaReferencia($id);

        if ($existente === null) {
            throw new \InvalidArgumentException('La tabla de referencia indicada no existe.');
        }

        $nuevoNombre = trim($nuevoNombre);

        if ($nuevoNombre === '') {
            throw new \RuntimeException('El nombre no puede estar vacío.');
        }

        $nuevoNombre = mb_substr($nuevoNombre, 0, 200);

        Database::getConnection()
            ->prepare('UPDATE documentos_ayuda SET titulo = :titulo WHERE id = :id')
            ->execute(['titulo' => $nuevoNombre, 'id' => $id]);

        ActivityLogger::log($userId, 'tabla_referencia_renombrada', 'documentos_ayuda', $id,
            'Nombre actualizado a "' . $nuevoNombre . '".');
    }

    /**
     * Reemplaza el archivo de una tabla de referencia existente, SIN
     * tocar su nombre visible. El archivo físico anterior solo se borra
     * después de que el nuevo quede persistido (mismo principio de
     * seguridad que `guardar()`).
     *
     * @param array{tmp_name?:string,name?:string,size?:int,error?:int} $uploadedFile
     * @throws \InvalidArgumentException si el id no corresponde a una tabla de referencia activa.
     * @throws \RuntimeException si el archivo no pasa las validaciones.
     */
    public function reemplazarArchivoTablaReferencia(int $id, array $uploadedFile, ?int $userId): void
    {
        $existente = $this->obtenerTablaReferencia($id);

        if ($existente === null) {
            throw new \InvalidArgumentException('La tabla de referencia indicada no existe.');
        }

        $meta = $this->almacenarExcel($uploadedFile);

        Database::getConnection()->prepare(
            'UPDATE documentos_ayuda
             SET nombre_archivo_original = :nombre_archivo_original, archivo_path = :archivo_path,
                 mime_type = :mime_type, tamano_bytes = :tamano_bytes, hash = :hash, fecha_publicacion = :fecha_publicacion
             WHERE id = :id'
        )->execute([
            'nombre_archivo_original' => $meta['nombre_archivo_original'],
            'archivo_path' => $meta['archivo_path'],
            'mime_type' => $meta['mime_type'],
            'tamano_bytes' => $meta['tamano_bytes'],
            'hash' => $meta['hash'],
            'fecha_publicacion' => date('Y-m-d'),
            'id' => $id,
        ]);

        if ($existente['archivo_path'] !== null && $existente['archivo_path'] !== $meta['archivo_path']) {
            $anterior = base_path((string) $existente['archivo_path']);

            if (is_file($anterior)) {
                unlink($anterior);
            }
        }

        ActivityLogger::log($userId, 'tabla_referencia_reemplazada', 'documentos_ayuda', $id,
            (string) $existente['titulo'] . ': ' . $meta['nombre_archivo_original']);
    }

    /**
     * Elimina una tabla de referencia: se desactiva la fila (`activo = 0`,
     * conserva el registro para trazabilidad — mismo criterio que ya usa
     * el resto del esquema con esa columna) y se retira el archivo físico
     * del almacenamiento, ya que nadie más debe poder descargarlo.
     *
     * @throws \InvalidArgumentException si el id no corresponde a una tabla de referencia activa.
     */
    public function eliminarTablaReferencia(int $id, ?int $userId): void
    {
        $existente = $this->obtenerTablaReferencia($id);

        if ($existente === null) {
            throw new \InvalidArgumentException('La tabla de referencia indicada no existe.');
        }

        Database::getConnection()
            ->prepare('UPDATE documentos_ayuda SET activo = 0 WHERE id = :id')
            ->execute(['id' => $id]);

        if ($existente['archivo_path'] !== null) {
            $ruta = base_path((string) $existente['archivo_path']);

            if (is_file($ruta)) {
                unlink($ruta);
            }
        }

        ActivityLogger::log($userId, 'tabla_referencia_eliminada', 'documentos_ayuda', $id,
            (string) $existente['titulo']);
    }

    /**
     * Valida y almacena un archivo Excel reutilizando EXACTAMENTE el
     * mismo perfil de validación que `FileStorageService` ya aplica a las
     * plantillas oficiales (.xlsx/.xls, MIME + firma binaria, 10 MB) —
     * nunca se reinventa una segunda política de validación de Excel.
     * Se guarda en un directorio propio (`storage/tablas_referencia/`),
     * separado de `storage/templates/` (plantillas) y de
     * `storage/manuals/documentos/` (manuales/Normatividad): cada
     * categoría de documento administrado conserva su propio espacio,
     * sin mezclarse.
     *
     * @param array{tmp_name?:string,name?:string,size?:int,error?:int} $uploadedFile
     * @return array{archivo_path:string,nombre_archivo_original:string,mime_type:string,tamano_bytes:int,hash:string}
     */
    private function almacenarExcel(array $uploadedFile): array
    {
        return (new FileStorageService(storage_path(self::DIRECTORIO_TABLAS_REFERENCIA)))->store($uploadedFile);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function obtener(string $tipo): ?array
    {
        if (!self::esTipoValido($tipo)) {
            return null;
        }

        $stmt = Database::getConnection()->prepare(
            'SELECT * FROM documentos_ayuda WHERE tipo = :tipo ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute(['tipo' => $tipo]);
        $fila = $stmt->fetch();

        return $fila === false ? null : $fila;
    }

    public function disponible(string $tipo): bool
    {
        $documento = $this->obtener($tipo);

        return $documento !== null
            && $documento['archivo_path'] !== null
            && is_file(base_path((string) $documento['archivo_path']));
    }

    /**
     * Valida y guarda el archivo subido como el documento vigente de
     * $tipo: si ya existía uno, lo reemplaza (fila actualizada en el
     * sitio, nunca una fila nueva por tipo) — pero el archivo físico
     * anterior solo se borra DESPUÉS de que el nuevo quede validado y
     * persistido en la base de datos, para no perder el documento vigente
     * si algo falla a mitad de camino.
     *
     * @param array{tmp_name?:string,name?:string,size?:int,error?:int} $uploadedFile
     * @throws \RuntimeException si el archivo no pasa las validaciones.
     * @throws \InvalidArgumentException si $tipo no es uno de los documentos administrables.
     */
    public function guardar(string $tipo, array $uploadedFile, ?int $userId): void
    {
        if (!self::esTipoValido($tipo)) {
            throw new \InvalidArgumentException('Tipo de documento no reconocido.');
        }

        $meta = $this->validarYAlmacenar($uploadedFile);
        $existente = $this->obtener($tipo);

        $pdo = Database::getConnection();

        if ($existente === null) {
            $stmt = $pdo->prepare(
                'INSERT INTO documentos_ayuda
                    (titulo, tipo, nombre_archivo_original, archivo_path, mime_type, tamano_bytes, hash, fecha_publicacion, activo)
                 VALUES
                    (:titulo, :tipo, :nombre_archivo_original, :archivo_path, :mime_type, :tamano_bytes, :hash, :fecha_publicacion, 1)'
            );
            $stmt->execute([
                'titulo' => self::etiqueta($tipo),
                'tipo' => $tipo,
                'nombre_archivo_original' => $meta['nombre_archivo_original'],
                'archivo_path' => $meta['archivo_path'],
                'mime_type' => $meta['mime_type'],
                'tamano_bytes' => $meta['tamano_bytes'],
                'hash' => $meta['hash'],
                'fecha_publicacion' => date('Y-m-d'),
            ]);
        } else {
            $stmt = $pdo->prepare(
                'UPDATE documentos_ayuda
                 SET nombre_archivo_original = :nombre_archivo_original, archivo_path = :archivo_path,
                     mime_type = :mime_type, tamano_bytes = :tamano_bytes, hash = :hash,
                     fecha_publicacion = :fecha_publicacion, activo = 1
                 WHERE id = :id'
            );
            $stmt->execute([
                'nombre_archivo_original' => $meta['nombre_archivo_original'],
                'archivo_path' => $meta['archivo_path'],
                'mime_type' => $meta['mime_type'],
                'tamano_bytes' => $meta['tamano_bytes'],
                'hash' => $meta['hash'],
                'fecha_publicacion' => date('Y-m-d'),
                'id' => $existente['id'],
            ]);
        }

        // Reemplazo confirmado: ahora sí se puede retirar el archivo físico anterior.
        if ($existente !== null && $existente['archivo_path'] !== null
            && $existente['archivo_path'] !== $meta['archivo_path']) {
            $anterior = base_path((string) $existente['archivo_path']);

            if (is_file($anterior)) {
                unlink($anterior);
            }
        }

        ActivityLogger::log(
            $userId,
            $existente === null ? 'manual_document_uploaded' : 'manual_document_replaced',
            'documentos_ayuda',
            $existente['id'] ?? (int) $pdo->lastInsertId(),
            self::etiqueta($tipo) . ': ' . $meta['nombre_archivo_original']
        );
    }

    public function absolutePath(string $archivoPath): string
    {
        return base_path($archivoPath);
    }

    /**
     * @param array{tmp_name?:string,name?:string,size?:int,error?:int} $uploadedFile
     * @return array{archivo_path:string,nombre_archivo_original:string,mime_type:string,tamano_bytes:int,hash:string}
     *
     * @throws \RuntimeException si el archivo no pasa las validaciones básicas.
     */
    private function validarYAlmacenar(array $uploadedFile): array
    {
        if (($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \RuntimeException('Debe seleccionar un archivo PDF, DOCX u ODT.');
        }

        $tmpPath = (string) $uploadedFile['tmp_name'];

        if (!is_uploaded_file($tmpPath)) {
            throw new \RuntimeException('El archivo recibido no es válido.');
        }

        $size = (int) ($uploadedFile['size'] ?? 0);

        if ($size <= 0 || $size > self::MAX_BYTES) {
            throw new \RuntimeException('El archivo debe pesar entre 1 byte y 25 MB.');
        }

        // El nombre original nunca se usa para construir rutas: solo se
        // conserva como dato informativo (nombre_archivo_original).
        $originalName = basename(str_replace('\\', '/', (string) ($uploadedFile['name'] ?? '')));
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if (!in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            throw new \RuntimeException('Extensión no permitida. Use .pdf, .docx u .odt.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo->file($tmpPath);
        $detectedMime = $detectedMime !== false ? $detectedMime : 'application/octet-stream';

        if (!in_array($detectedMime, self::ALLOWED_MIME_TYPES, true) && !$this->firmaCoincideConExtension($tmpPath, $extension)) {
            throw new \RuntimeException('El contenido del archivo no corresponde a un documento válido.');
        }

        $hash = hash_file('sha256', $tmpPath);

        if ($hash === false) {
            throw new \RuntimeException('No fue posible calcular el hash del archivo.');
        }

        $baseDir = storage_path('manuals/documentos');

        if (!is_dir($baseDir) && !mkdir($baseDir, 0755, true) && !is_dir($baseDir)) {
            throw new \RuntimeException('No fue posible preparar el almacenamiento de documentos.');
        }

        $physicalName = bin2hex(random_bytes(16)) . '.' . $extension;
        $destination = $baseDir . '/' . $physicalName;

        if (!move_uploaded_file($tmpPath, $destination)) {
            throw new \RuntimeException('No fue posible almacenar el archivo.');
        }

        return [
            'archivo_path' => 'storage/manuals/documentos/' . $physicalName,
            'nombre_archivo_original' => $originalName,
            'mime_type' => $detectedMime,
            'tamano_bytes' => $size,
            'hash' => $hash,
        ];
    }

    private function firmaCoincideConExtension(string $path, string $extension): bool
    {
        $inicio = file_get_contents($path, false, null, 0, 8);

        if ($inicio === false) {
            return false;
        }

        if ($extension === 'pdf') {
            return str_starts_with($inicio, self::PDF_SIGNATURE);
        }

        if ($extension === 'docx' || $extension === 'odt') {
            foreach (self::ZIP_SIGNATURES as $firma) {
                if (str_starts_with($inicio, $firma)) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }
}
