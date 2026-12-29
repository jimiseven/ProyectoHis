<?php
/**
 * Configuracion de conexion para cPanel / produccion y respaldo local.
 * - En XAMPP local (Windows / localhost / 127.0.0.1) usa SQLite (uci_local.sqlite).
 * - En cPanel / servidor en la nube usa MySQL (infonamc_28dic).
 */
$reqHost = strtolower(explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0]);
$isLocalEnv = (PHP_OS_FAMILY === 'Windows') || in_array($reqHost, ['localhost', '127.0.0.1', '::1'], true);
$forceMysql = !empty($_SERVER['UCI_FORCE_MYSQL']) || !empty(getenv('UCI_FORCE_MYSQL'));

return [
    'driver' => ($isLocalEnv && !$forceMysql) ? 'sqlite' : 'mysql',
    'host' => '185.237.138.19',
    'port' => '3306',
    'dbname' => 'infonamc_28dic',
    'username' => 'infonamc_marshall1',
    'password' => 'cO@SDT)+ESlz^HR2',
    'charset' => 'utf8mb4',
    'sqlite_path' => __DIR__ . '/../data/uci_local.sqlite',
    'app_name' => 'Estadísticas y Reingresos UCI',
];
