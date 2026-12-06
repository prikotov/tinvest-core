<?php
/**
 * Подключение навыка: общий слой + автозагрузка библиотеки prikotov/t-invest-core.
 *
 * Каталог проекта запоминается до смены каталога: настройки (токен) ищутся, идя вверх
 * от него. Библиотека пишет кэш резолвера и лог в var/ текущего каталога — навык
 * переключается во временный каталог (TINVEST_CORE_WORKDIR), чтобы ничего не появлялось
 * ни в проекте, ни в каталоге навыка: посторонние файлы меняют hash SKILL.md.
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
$work = is_string($work) && $work !== '' ? $work : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tinvest-core';
if (!is_dir($work) && !@mkdir($work, 0775, true) && !is_dir($work)) {
    TinvestClient::fail('рабочий каталог недоступен', ['dir' => $work, 'hint' => 'задай TINVEST_CORE_WORKDIR']);
}
chdir($work);

// Библиотека по умолчанию пишет тело каждого запроса и ответа в var/log (LOG_LEVEL=debug) — навыку это не нужно
if (getenv('LOG_LEVEL') === false) {
    putenv('LOG_LEVEL=warning');
}

require $autoload;
