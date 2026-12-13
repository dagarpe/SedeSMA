<?php
/**
 * Archivo de configuración de ejemplo.
 * Puedes generar config.php automáticamente desde install.php
 * o copiar este archivo como config.php.
 *
 * Modos soportados:
 * - 'sqlite': base de datos integrada en archivo (sin configurar servidor MySQL; ideal para Render y OVH)
 * - 'mysql' : base de datos MySQL/MariaDB externa (panel OVH)
 */

return [
    'db_driver'   => 'sqlite',
    'sqlite_path' => __DIR__ . '/data/elecciones.sqlite',

    // Solo necesarios si cambias db_driver a 'mysql':
    'db_host'     => 'localhost',
    'db_port'     => '3306',
    'db_name'     => 'nombre_base_datos',
    'db_user'     => 'usuario_bd',
    'db_pass'     => 'contrasena_bd',
    'db_charset'  => 'utf8mb4',

    'timezone'    => 'Europe/Madrid',
    'app_debug'   => false,
];
