<?php
/**
 * Configuracion de conexion para cPanel.
 * Copia este archivo a config.php con tus credenciales de MySQL en cPanel
 * (o define UCI_DB_NAME / UCI_DB_USER / UCI_DB_PASS en variables de entorno).
 * config.php esta excluido de Git (.gitignore) para no exponer contraseñas en GitHub.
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
