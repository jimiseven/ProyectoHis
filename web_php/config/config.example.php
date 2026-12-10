<?php
/**
 * Configuracion de conexion para cPanel.
 * Renombra o edita config.php con tus credenciales de MySQL en cPanel.
 */
return [
    'driver' => 'mysql', // 'mysql' para cPanel | 'sqlite' para pruebas locales sin MySQL
    'host' => 'localhost',
    'port' => '3306',
    'dbname' => 'tu_usuario_uci_stats',
    'username' => 'tu_usuario_db',
    'password' => 'tu_password_db',
    'charset' => 'utf8mb4',
    'sqlite_path' => __DIR__ . '/../data/uci_local.sqlite',
    'app_name' => 'Estadísticas y Reingresos UCI',
];
