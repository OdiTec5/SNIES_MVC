<?php
// DIAGNÓSTICO TEMPORAL — BORRAR después de usarlo. No muestra secretos.
header('Content-Type: text/plain; charset=utf-8');
ini_set('display_errors', '1');
error_reporting(E_ALL);

$root = dirname(__DIR__);
$ok = fn($b) => $b ? 'OK ' : 'FALLA ';

echo 'PHP ' . PHP_VERSION . ' (' . php_sapi_name() . ")\n";
echo $ok(version_compare(PHP_VERSION, '8.1.0', '>=')) . "PHP >= 8.1\n\n";

foreach (['pdo_mysql', 'mbstring', 'zip', 'gd', 'xml', 'xmlwriter', 'simplexml', 'fileinfo', 'iconv', 'dom'] as $e) {
    echo $ok(extension_loaded($e)) . "ext $e\n";
}

echo "\nRaíz del proyecto: $root\n";
echo $ok(is_file("$root/vendor/autoload.php")) . "vendor/autoload.php\n";
echo $ok(is_file("$root/.env")) . ".env existe\n";
foreach (['storage', 'storage/logs', 'storage/uploads', 'storage/reports'] as $d) {
    echo $ok(is_dir("$root/$d") && is_writable("$root/$d")) . "escribible: $d\n";
}

echo "\nSCRIPT_NAME=" . ($_SERVER['SCRIPT_NAME'] ?? '') . "  REQUEST_URI=" . ($_SERVER['REQUEST_URI'] ?? '') . "\n";

if (is_file("$root/vendor/autoload.php") && is_file("$root/.env")) {
    try {
        require "$root/vendor/autoload.php";
        \Nucleo\Env::load("$root/.env");
        echo "\nEnv cargado. APP_ENV=" . config('app.env') . "\n";
        $pdo = \Nucleo\Database::getConnection();
        echo "OK conexión a la base de datos\n";
        $n = $pdo->query("SHOW TABLES")->rowCount();
        echo "Tablas en la base: $n\n";
    } catch (\Throwable $e) {
        echo "\nFALLA: " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}

$log = "$root/storage/logs/app.log";
if (is_file($log)) {
    echo "\n--- últimas líneas de app.log ---\n" . implode('', array_slice(file($log), -15));
}
