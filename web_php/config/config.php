<?php
/**
 * Configuracion de conexion para cPanel y entorno local XAMPP.
 * Usa SQLite (data/uci_local.sqlite) por defecto en ambos entornos,
 * salvo que se defina UCI_FORCE_MYSQL=1 o variables de entorno UCI_DB_*.
 */
$forceMysql = !empty($_SERVER['UCI_FORCE_MYSQL']) || !empty(getenv('UCI_FORCE_MYSQL'));

return [
    'driver' => $forceMysql ? 'mysql' : 'sqlite',
    'host' => 'localhost',
    'port' => '3306',
    'dbname' => 'infonamc_28dic',
    'username' => 'infonamc_marshall1',
    'password' => '',
    'charset' => 'utf8mb4',
    'sqlite_path' => __DIR__ . '/../data/uci_local.sqlite',
    'app_name' => 'Estadísticas y Reingresos UCI',
];
