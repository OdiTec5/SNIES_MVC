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

    private const TIPOS_VALIDOS = [
        self::TIPO_VALIDACION, self::TIPO_CONCEPTOS,
        self::TIPO_RESOLUCION_1, self::TIPO_RESOLUCION_2, self::TIPO_RESOLUCION_3,
    ];

    private const ETIQUETAS = [
        self::TIPO_VALIDACION => 'Manual de validación SNIES',
        self::TIPO_CONCEPTOS => 'Manual de conceptos SNIES',
        self::TIPO_RESOLUCION_1 => 'Resolución 1',
        self::TIPO_RESOLUCION_2 => 'Resolución 2',
        self::TIPO_RESOLUCION_3 => 'Resolución 3',
    ];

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
