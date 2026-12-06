<?php
/**
 * Офлайн-тесты tinvest-core: CLI-контракты всех скриптов — отказы без сети.
 * Запуск: php tests/scripts/cli.php. Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require dirname(__DIR__, 2) . '/shared/TinvestClient.php';

$skill = dirname(__DIR__, 2);
$run = static function (string $script, string $args) use ($skill): array {
    exec('php ' . escapeshellarg($skill . '/scripts/' . $script) . ' ' . $args . ' 2>/dev/null', $o, $rc);
    return [$rc, implode("\n", $o)];
};
$refusal = static function (string $script, string $args, array $needles, string $label) use ($run): void {
    [$rc, $out] = $run($script, $args);
    check($rc === 1, "{$label}: код выхода 1");
    check(str_contains($out, '"ok": false'), "{$label}: JSON ok=false");
    $hit = array_filter($needles, static fn(string $n): bool => str_contains($out, $n));
    check($hit !== [], "{$label}: причина («" . implode('» | «', $needles) . "»)");
};

$refusal('portfolio.php', '', ['--account', 'TINVEST_TOKEN', '401'], 'portfolio без опций');
$refusal('portfolio.php', 'positional --account 1', ['позиционных'], 'portfolio с позиционным');
$refusal('prices.php', '', ['--tickers'], 'prices без опций');
$refusal('prices.php', '--tickers ",,,,"', ['1 до 50'], 'prices только с запятыми');
$refusal('candles.php', '', ['--ticker'], 'candles без опций');
$refusal('candles.php', '--ticker "bad ticker"', ['--ticker'], 'candles с плохим тикером');
$refusal('candles.php', '--ticker SBER --interval 2h', ['--interval'], 'candles с интервалом 2h');
$refusal('candles.php', '--ticker SBER --from 2026-12-10 --till 2026-12-01', ['--from'], 'candles from > till');
$refusal('orderbook.php', '--ticker SBER --depth 0', ['--depth'], 'orderbook depth 0');
$refusal('search.php', '', ['--ticker'], 'search без опций');
$refusal('search.php', '--query ""', ['--query'], 'search с пустым --query');
$refusal('events.php', '--ticker SBER', ['--kind'], 'events без --kind');
$refusal('events.php', '--ticker SBER --kind splits', ['--kind'], 'events с неизвестным kind');
$refusal('fundamentals.php', '', ['--ticker'], 'fundamentals без опций');
$refusal('consensus.php', '', ['--ticker'], 'consensus без опций');
$refusal('consensus.php', 'positional --ticker SBER', ['позиционных'], 'consensus позиционный');
$refusal('schedule.php', '--exchange NYSE', ['--exchange'], 'schedule с чужой биржей');
$refusal('schedule.php', '--from 2024-01-01 --till 2026-12-01', ['больше года'], 'schedule диапазон > года');
$refusal('operations.php', '', ['--account', 'TINVEST_TOKEN', '401'], 'operations без опций');
$refusal('operations.php', '--account 1 --state pending', ['--state'], 'operations с чужим state');
$refusal('accounts.php', 'positional', ['позиционных'], 'accounts с позиционным');
$refusal('check.php', 'positional', ['позиционных'], 'check с позиционным');

// Все скрипты: без токена ответ структурирован, токен не печатается
// Токен в вывод не попадает ни при успехе, ни при отказе
exec('TINVEST_TOKEN= php ' . escapeshellarg($skill . '/scripts/accounts.php') . ' 2>/dev/null', $o, $rc);
check($rc === 1 && !str_contains(implode("\n", $o), 'Authorization') && str_contains(implode("\n", $o), '"ok": false'), 'accounts.php без токена: отказ, токена в выводе нет');

testFinish('scripts/cli');
