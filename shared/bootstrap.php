<?php
/**
 * Подключение навыка: общий слой + автозагрузка библиотеки prikotov/t-invest-core.
 *
 * Каталог проекта запоминается до смены каталога: настройки (токен) ищутся, идя вверх
 * от него. Библиотека пишет кэш резолвера и лог в var/ текущего каталога — навык
 * переключается в свой каталог, чтобы в проекте ничего не появлялось.
 */

declare(strict_types=1);

if (!defined('TINVEST_CORE_PROJECT_DIR')) {
    define('TINVEST_CORE_PROJECT_DIR', getenv('TINVEST_CORE_PROJECT_DIR') ?: (getcwd() ?: '.'));
}

require_once __DIR__ . '/TinvestClient.php';

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    TinvestClient::fail('нет зависимостей навыка: выполни composer install в каталоге навыка', ['missing' => 'vendor/autoload.php']);
}

$work = getenv('TINVEST_CORE_WORKDIR');
$work = is_string($work) && $work !== '' ? $work : dirname(__DIR__);
if (!is_dir($work)) {
    TinvestClient::fail('TINVEST_CORE_WORKDIR не существует', ['dir' => $work]);
}
chdir($work);

// Библиотека по умолчанию пишет тело каждого запроса и ответа в var/log (LOG_LEVEL=debug) — навыку это не нужно
if (getenv('LOG_LEVEL') === false) {
    putenv('LOG_LEVEL=warning');
}

require $autoload;
