<?php

declare(strict_types=1);

namespace Servicio;

/**
 * Almacenamiento de archivos Excel bajo storage/ (plantillas base en
 * storage/templates/, cargas de usuarios en storage/uploads/ — nunca
 * dentro de public/). Valida extensión/tamaño/MIME real, genera un
 * nombre físico seguro (nunca el nombre enviado por el navegador) y
 * calcula el hash SHA-256.
 *
 * No procesa el contenido del Excel (hojas/columnas): eso pertenece a
 * una fase posterior.
 */
class FileStorageService
{
    private const ALLOWED_EXTENSIONS = ['xlsx', 'xls'];

    private const MAX_BYTES = 10 * 1024 * 1024; // 10 MB

    private const ALLOWED_MIME_TYPES = [
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', // .xlsx
        'application/vnd.ms-excel', // .xls
        'application/zip', // algunos .xlsx son detectados como contenedor zip
    ];

    // Firmas binarias reales de cada formato, usadas como respaldo cuando
    // finfo no reconoce el archivo (ver firmaCoincideConExtension()).
    private const ZIP_SIGNATURES = ["PK\x03\x04", "PK\x05\x06", "PK\x07\x08"]; // .xlsx
    private const OLE2_SIGNATURE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"; // .xls clásico

    private readonly string $baseDir;

    /** Ruta de $baseDir relativa a la raíz del proyecto (p. ej. "storage/uploads"). */
    private readonly string $relativeBaseDir;

    public function __construct(?string $baseDir = null)
    {
        $this->baseDir = $baseDir ?? storage_path('templates');
        $this->relativeBaseDir = trim(str_replace('\\', '/', str_replace(base_path(), '', $this->baseDir)), '/');
    }

    /**
     * @param array{tmp_name?:string,name?:string,size?:int,error?:int} $uploadedFile Forma de un elemento de $_FILES.
     * @return array{archivo_path:string,nombre_archivo_original:string,mime_type:string,tamano_bytes:int,hash:string}
     *
     * @throws \RuntimeException si el archivo no pasa las validaciones básicas.
     */
    public function store(array $uploadedFile): array
    {
        if (($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \RuntimeException('Debe seleccionar un archivo .xlsx o .xls.');
        }

        $tmpPath = (string) $uploadedFile['tmp_name'];

        if (!is_uploaded_file($tmpPath)) {
            throw new \RuntimeException('El archivo recibido no es válido.');
        }

        $size = (int) ($uploadedFile['size'] ?? 0);

        if ($size <= 0 || $size > self::MAX_BYTES) {
            throw new \RuntimeException('El archivo debe pesar entre 1 byte y 10 MB.');
        }

        // El nombre original nunca se usa para construir rutas: solo se
        // conserva como dato informativo (nombre_archivo_original).
        $originalName = basename(str_replace('\\', '/', (string) ($uploadedFile['name'] ?? '')));
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if (!in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            throw new \RuntimeException('Extensión no permitida. Use .xlsx o .xls.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo->file($tmpPath);
        $detectedMime = $detectedMime !== false ? $detectedMime : 'application/octet-stream';

        // La base "magic" de finfo en Windows a veces no reconoce un .xlsx
        // real (p. ej. generado por exportación en streaming desde otro
        // sistema) y lo reporta como application/octet-stream. En ese caso
        // se valida directamente la firma binaria del contenedor: un .xlsx
        // es siempre un ZIP (firma "PK\x03\x04" o variantes) y un .xls
        // clásico es siempre OLE2/CFBF. Si finfo no reconoce el MIME pero
        // la firma corresponde exactamente a la extensión declarada, se
        // acepta; si ninguna de las dos coincide, se rechaza igual.
        if (!in_array($detectedMime, self::ALLOWED_MIME_TYPES, true) && !$this->firmaCoincideConExtension($tmpPath, $extension)) {
            throw new \RuntimeException('El contenido del archivo no corresponde a un Excel válido.');
        }

        $hash = hash_file('sha256', $tmpPath);

        if ($hash === false) {
            throw new \RuntimeException('No fue posible calcular el hash del archivo.');
        }

        if (!is_dir($this->baseDir) && !mkdir($this->baseDir, 0755, true) && !is_dir($this->baseDir)) {
            PruebaLoggerService::error('almacenamiento', 'crear_directorio.fallo', [
                'directorio' => $this->relativeBaseDir,
            ]);

            throw new \RuntimeException('No fue posible preparar el almacenamiento de plantillas.');
        }

        // Nombre físico generado, nunca derivado del nombre original.
        $physicalName = bin2hex(random_bytes(16)) . '.' . $extension;
        $destination = $this->baseDir . '/' . $physicalName;

        if (!move_uploaded_file($tmpPath, $destination)) {
            PruebaLoggerService::error('almacenamiento', 'mover_archivo.fallo', [
                'directorio' => $this->relativeBaseDir,
                'tamano_bytes' => $size,
            ]);

            throw new \RuntimeException('No fue posible almacenar el archivo.');
        }

        return [
            'archivo_path' => $this->relativeBaseDir . '/' . $physicalName,
            'nombre_archivo_original' => $originalName,
            'mime_type' => $detectedMime,
            'tamano_bytes' => $size,
            'hash' => $hash,
        ];
    }

    public function absolutePath(string $archivoPath): string
    {
        return base_path($archivoPath);
    }

    public function exists(string $archivoPath): bool
    {
        return is_file($this->absolutePath($archivoPath));
    }

    public function delete(string $archivoPath): void
    {
        $path = $this->absolutePath($archivoPath);

        if (is_file($path)) {
            unlink($path);
        }
    }

    /**
     * Respaldo de finfo: ¿los primeros bytes del archivo corresponden al
     * contenedor real del formato que dice su extensión? Un .xlsx es
     * siempre un ZIP; un .xls clásico es siempre OLE2/CFBF. No sustituye
     * a finfo (que sigue siendo la primera verificación) — solo evita
     * rechazar un Excel genuino cuando la base "magic" de finfo no lo
     * reconoce (observado en Windows con exportaciones generadas en
     * streaming por sistemas externos).
     */
    private function firmaCoincideConExtension(string $path, string $extension): bool
    {
        $inicio = file_get_contents($path, false, null, 0, 8);

        if ($inicio === false) {
            return false;
        }

        if ($extension === 'xlsx') {
            foreach (self::ZIP_SIGNATURES as $firma) {
                if (str_starts_with($inicio, $firma)) {
                    return true;
                }
            }

            return false;
        }

        if ($extension === 'xls') {
            return str_starts_with($inicio, self::OLE2_SIGNATURE);
        }

        return false;
    }
}
