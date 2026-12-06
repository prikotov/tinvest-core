<?php
/**
 * Офлайн-тесты tinvest-core: все скрипты от начала до конца — через контейнер и HTTP-клиент
 * библиотеки на локальную заглушку шлюза (tests/server.php) с фикстурами из ответов API.
 * Сеть не трогают. Запуск: php tests/scripts/fixtures.php. Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';

$skill = dirname(__DIR__, 2);

// Свободный порт и заглушка
$socket = stream_socket_server('tcp://127.0.0.1:0');
check($socket !== false, 'свободный порт для заглушки');
$name = stream_socket_get_name($socket, false);
fclose($socket);
$port = (int)substr((string)$name, (int)strrpos((string)$name, ':') + 1);
$url = "http://127.0.0.1:{$port}/rest/";

$work = sys_get_temp_dir() . '/tinvest-core-test-' . getmypid();
mkdir($work, 0775, true);
$server = null;

function startServer(string $mode): void
{
    global $server, $port, $skill;
    stopServer();
    $cmd = sprintf(
        'FIXTURE_ERRORS=%s exec php -S 127.0.0.1:%d %s >/dev/null 2>&1',
        escapeshellarg($mode),
        $port,
        escapeshellarg($skill . '/tests/server.php'),
    );
    $env = ['FIXTURE_ERRORS' => $mode];
    $server = proc_open(['php', '-S', "127.0.0.1:{$port}", $skill . '/tests/server.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
    check(is_resource($server), "заглушка запущена (режим «{$mode}»)");
    unset($cmd);
    // ждём готовности — до 3 секунд
    for ($i = 0; $i < 30; $i++) {
        $conn = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 0.2);
        if ($conn !== false) {
            fclose($conn);
            return;
        }
        usleep(100_000);
    }
    check(false, 'заглушка не поднялась за 3 с');
}

function stopServer(): void
{
    global $server;
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
        $server = null;
    }
}

/** @return array{0: int, 1: array<string, mixed>|null, 2: string} код выхода, JSON, сырой вывод */
function run(string $script, string $args): array
{
    global $skill, $url, $work;
    $env = 'TINVEST_TOKEN=test-token TINVEST_BASE_URL=' . escapeshellarg($url)
        . ' TINVEST_ACCOUNT_ID=1000000001 TINVEST_CORE_PROJECT_DIR=' . escapeshellarg($skill)
        . ' TINVEST_CORE_WORKDIR=' . escapeshellarg($work) . ' LOG_LEVEL=warning';
    exec($env . ' php ' . escapeshellarg($skill . '/scripts/' . $script) . ' ' . $args . ' 2>/dev/null', $o, $rc);
    $raw = implode("\n", $o);
    $json = json_decode($raw, true);
    return [$rc, is_array($json) ? $json : null, $raw];
}

function must(bool $cond, string $label): void
{
    check($cond, $label);
}

function fixtureCount(string $name, string $key): int
{
    $data = json_decode((string)file_get_contents(dirname(__DIR__) . "/fixtures/{$name}.json"), true);
    return is_array($data) && is_array($data[$key] ?? null) ? count($data[$key]) : -1;
}

register_shutdown_function(static function (): void {
    global $work;
    stopServer();
    exec('rm -rf ' . escapeshellarg($work));
});

startServer('');

// ---- счета и проверка токена
[$rc, $j] = run('accounts.php', '');
must($rc === 0 && ($j['ok'] ?? false) === true, 'accounts: ok');
must(($j['count'] ?? 0) === 2 && $j['accounts'][0]['id'] === '1000000001', 'accounts: два счёта из фикстуры');
must(($j['default_account'] ?? null) === '1000000001', 'accounts: счёт по умолчанию из TINVEST_ACCOUNT_ID');

[$rc, $j, $raw] = run('check.php', '');
must($rc === 0 && ($j['token_valid'] ?? false) === true && ($j['accounts_count'] ?? 0) === 2, 'check: токен и счета');
must(($j['market_access']['instrument'] ?? '') === 'SBER' && ($j['market_access']['candles_7d'] ?? 0) === fixtureCount('candles', 'candles'), 'check: карточка SBER и свечи за 7 дней');
must(!str_contains($raw, 'test-token') && str_starts_with((string)($j['token_hint'] ?? ''), 'test'), 'check: полный токен в вывод не попадает, подсказка — фрагмент');
must(($j['fetched_at'] ?? '') !== '' && str_ends_with($j['fetched_at'], 'UTC') && ($j['method'] ?? '') === 'UsersService/GetAccounts', 'check: метка времени и метод');

// ---- поиск и резолв
[$rc, $j] = run('search.php', '--query SBER');
must($rc === 0 && ($j['fetched'] ?? 0) === fixtureCount('find_instrument', 'instruments'), 'search --query: взято из фикстуры');
must(($j['best']['ticker'] ?? '') === 'SBER' && ($j['best']['class_code'] ?? '') === 'TQBR' && ($j['best']['match'] ?? '') === 'ticker', 'search: лучший — SBER на TQBR (основная площадка)');
must(($j['results'][0]['rank'] ?? 0) === 1 && ($j['matched'] ?? 0) >= 6, 'search: ранг 1 у точного совпадения, одноимённые отранжированы');

[$rc, $j] = run('search.php', '--query SBER --traded-only --limit 2');
must($rc === 0 && count($j['results'] ?? []) === 2 && ($j['results'][0]['api_trade_available'] ?? false) === true, 'search --traded-only --limit');

[$rc, $j] = run('search.php', '--ticker SBER');
must($rc === 0 && ($j['instrument']['ticker'] ?? '') === 'SBER' && ($j['instrument']['class_code'] ?? '') === 'TQBR', 'карточка по тикеру: SBER TQBR');
must(str_starts_with((string)($j['instrument_id'] ?? ''), 'e6123145') && ($j['instrument']['figi'] ?? '') === 'BBG004730N88', 'карточка по тикеру: UID и FIGI из GetInstrumentBy');
must(($j['instrument']['exchange'] ?? '') === 'MOEX' && is_int($j['instrument']['lot'] ?? null), 'карточка: биржа и лот');

[$rc, $j] = run('search.php', '--figi BBG004730N88');
must($rc === 0 && ($j['instrument']['figi'] ?? '') === 'BBG004730N88', 'карточка по FIGI');

[$rc, $j] = run('search.php', '--ticker NOPE');
must($rc === 1 && ($j['ok'] ?? true) === false && str_contains((string)($j['error'] ?? ''), 'точное совпадение'), 'неизвестный тикер: отказ, чужой инструмент не подставляется');

// ---- портфель и позиции
[$rc, $j] = run('portfolio.php', '--account 1000000001');
must($rc === 0 && ($j['count'] ?? 0) === 6 && ($j['account_id'] ?? '') === '1000000001', 'portfolio: шесть позиций фикстуры');
$sum = array_sum(array_map(static fn(array $p): float => (float)($p['value'] ?? 0), $j['positions'] ?? []));
must(abs(($j['positions_value_sum'] ?? 0) - round($sum, 2)) < 0.01, 'portfolio: сумма позиций сходится');
must((float)($j['totals']['portfolio']['value'] ?? 0) === 1016600.0 && ($j['totals']['currencies']['currency'] ?? '') === 'rub', 'portfolio: итоги по типам активов');
must(isset($j['positions'][0]['expected_yield_pct']) && ($j['positions'][0]['value'] ?? 0) >= ($j['positions'][5]['value'] ?? PHP_FLOAT_MAX), 'portfolio: позиции отсортированы по стоимости');
must((float)($j['daily_yield']['value'] ?? 0) === 1110.0 && ($j['daily_yield_relative'] ?? null) !== null, 'portfolio: доходность за день');

[$rc, $j] = run('portfolio.php', '--account 1000000001 --ticker TEST2');
must($rc === 0 && ($j['count'] ?? 0) === 1 && ($j['positions'][0]['ticker'] ?? '') === 'TEST2', 'portfolio --ticker: фильтр');

[$rc, $j] = run('portfolio.php', '--account 1000000001 --positions');
must($rc === 0 && count($j['securities'] ?? []) === 6 && ($j['securities'][0]['ticker'] ?? '') === 'TEST1' && (float)($j['money'][0]['value'] ?? 0) === 250000.0, 'portfolio --positions: деньги и бумаги');

// ---- рынок
[$rc, $j] = run('prices.php', '--tickers SBER');
must($rc === 0 && ($j['requested'] ?? []) === ['SBER'], 'prices: запрос');
$sber = null;
foreach ($j['prices'] ?? [] as $p) {
    if (($p['ticker'] ?? '') === 'SBER') {
        $sber = $p;
    }
}
must($sber !== null && ($sber['currency'] ?? '') === 'rub' && ($sber['class_code'] ?? '') === 'TQBR' && is_float($sber['price'] ?? null), 'prices: SBER с валютой и площадкой из карточки');
$noPrice = array_values(array_filter($j['prices'] ?? [], static fn(array $p): bool => is_null($p['ticker'] ?? null)));
must(count($j['prices'] ?? []) === fixtureCount('last_prices', 'lastPrices') && $noPrice !== [] && array_key_exists('price', $noPrice[0]) && $noPrice[0]['price'] === null, 'prices: инструмент без сделок — price null, а не отказ');

[$rc, $j] = run('candles.php', '--ticker SBER --from 2026-11-25 --till 2026-12-05');
must($rc === 0 && ($j['count'] ?? 0) === fixtureCount('candles', 'candles') && ($j['interval'] ?? '') === 'day', 'candles: ряд из фикстуры');
must(isset($j['candles'][0]['open'], $j['candles'][0]['close'], $j['candles'][0]['day']) && preg_match('~^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$~', (string)$j['candles'][0]['time']) === 1, 'candles: поля OHLC и время RFC3339');

[$rc, $j] = run('orderbook.php', '--ticker SBER --depth 10');
must($rc === 0 && ($j['depth'] ?? 0) === 10 && ($j['best_bid'] ?? 0) <= ($j['best_ask'] ?? PHP_FLOAT_MAX) && ($j['spread'] ?? null) > 0, 'orderbook: лучшие цены и спред');
must(($j['close_price'] ?? null) !== null && ($j['orderbook_ts'] ?? null) !== null && count($j['bids'] ?? []) > 0, 'orderbook: цена закрытия, метка стакана, заявки');

// ---- события
foreach (['dividends' => ['GetDividends', 'dividends', 'dividends'], 'coupons' => ['GetBondCoupons', 'coupons', 'events'], 'bond-events' => ['GetBondEvents', 'bond_events', 'events'], 'reports' => ['GetAssetReports', 'asset_reports', 'events']] as $kind => [$method, $fixture, $key]) {
    [$rc, $j] = run('events.php', "--ticker SBER --kind {$kind}");
    must($rc === 0 && ($j['method'] ?? '') === 'InstrumentsService/' . $method && ($j['count'] ?? -1) === fixtureCount($fixture, $key), "events --kind {$kind}: метод и число событий");
    must(($j['from'] ?? '') < ($j['till'] ?? '') && ($j['instrument']['ticker'] ?? '') === 'SBER', "events --kind {$kind}: диапазон и карточка");
}
[$rc, $j] = run('events.php', '--ticker SBER --kind dividends');
must(str_contains(json_encode($j['events'] ?? []), 'payment_date'), 'events dividends: даты выплаты');

// ---- фундаменталка и консенсус
[$rc, $j] = run('fundamentals.php', '--ticker SBER');
must($rc === 0 && ($j['count'] ?? 0) > 10 && is_numeric($j['fundamentals']['peRatioTtm'] ?? null) && ($j['fundamentals']['assetUid'] ?? '') !== '', 'fundamentals: числовые показатели актива SBER');

[$rc, $j] = run('consensus.php', '--ticker SBER');
must($rc === 0 && ($j['found'] ?? false) === true && ($j['consensus']['buy'] ?? -1) >= 0 && ($j['consensus']['consensus'] ?? '') === 'BUY', 'consensus: найден по assetUid');
must(($j['consensus']['total'] ?? 0) === ($j['consensus']['buy'] ?? 0) + ($j['consensus']['hold'] ?? 0) + ($j['consensus']['sell'] ?? 0), 'consensus: сумма рекомендаций');

// ---- календарь
[$rc, $j] = run('schedule.php', '--from 2026-12-04 --till 2026-12-11');
must($rc === 0 && count($j['days'] ?? []) > 0, 'schedule: дни из фикстуры');
must(($j['exchange'] ?? '') === 'MOEX' && count($j['days'] ?? []) > 0 && preg_match('~T06:~', (string)($j['days'][0]['start_time'] ?? '')) === 1, 'schedule: биржа и время сессии');
must(($j['trading_days'] ?? 0) === count(array_filter($j['days'] ?? [], static fn(array $d): bool => $d['is_trading_day'])), 'schedule: число торговых дней');

// ---- операции
[$rc, $j] = run('operations.php', '--account 1000000001 --from 2026-11-01 --till 2026-11-30');
must($rc === 0 && ($j['count'] ?? 0) === fixtureCount('operations', 'operations') && ($j['account_id'] ?? '') === '1000000001', 'operations: операции фикстуры');
must(($j['by_type']['BUY'] ?? 0) === 3 && ($j['operations'][0]['state'] ?? '') === 'EXECUTED' && ($j['operations'][0]['type'] ?? '') === 'BUY', 'operations: группировка по типу, короткие имена');

[$rc, $j] = run('operations.php', '--account 1000000001 --ticker SBER --state executed');
must($rc === 0 && ($j['count'] ?? 0) === fixtureCount('operations', 'operations'), 'operations --ticker --state: запрос проходит');

// ---- ошибки шлюза
startServer('401');
[$rc, $j] = run('accounts.php', '');
must($rc === 1 && ($j['ok'] ?? true) === false && str_contains((string)($j['error'] ?? ''), '401') && str_contains((string)($j['hint'] ?? ''), 'токен'), '401: отказ с подсказкой про токен');

[$rc, $j] = run('candles.php', '--ticker SBER');
must($rc === 1 && ($j['ok'] ?? true) === false && str_contains((string)($j['error'] ?? ''), '401'), '401 на GetCandles: отказ');
must(!str_contains($raw ?? '', 'test-token'), '401: токен в выводе нет');

startServer('429');
[$rc, $j] = run('prices.php', '--tickers SBER');
must($rc === 1 && str_contains((string)($j['error'] ?? ''), '429') && str_contains((string)($j['hint'] ?? ''), 'минуту'), '429: отказ с подсказкой про лимит');

startServer('404');
[$rc, $j] = run('candles.php', '--ticker SBER');
must($rc === 1 && str_contains((string)($j['error'] ?? ''), 'пустым телом') && str_contains((string)($j['hint'] ?? ''), 'не токен'), 'пустой 404: подсказка «шлюз, не токен»');

stopServer();
must(!is_dir($skill . '/../../var/log'), 'в каталоге проекта ничего не создано');

testFinish('scripts/fixtures');
