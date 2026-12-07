<?php

require __DIR__.'/../vendor/autoload.php';

/*
 * Las pruebas SIEMPRE deben correr sobre SQLite en memoria.
 *
 * Dos cosas pueden hacer que la suite termine usando la base real de PostgreSQL:
 *  1. bootstrap/cache/config.php (php artisan config:cache) congela la conexión.
 *  2. Las variables de entorno del contenedor (DB_CONNECTION=pgsql) y el .env
 *     del backend tienen prioridad sobre las de phpunit.xml.
 *
 * Por eso aquí se elimina la caché de config y se fijan las variables de forma
 * explícita antes de que Laravel arranque, sin depender de phpunit.xml.
 */
$cachedConfig = __DIR__.'/../bootstrap/cache/config.php';

if (is_file($cachedConfig)) {
    unlink($cachedConfig);
}

$testingEnvironment = [
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:',
    'CACHE_STORE' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'SESSION_DRIVER' => 'array',
    'MAIL_MAILER' => 'array',
    'BCRYPT_ROUNDS' => '4',
];

foreach ($testingEnvironment as $key => $value) {
    putenv("{$key}={$value}");
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}
