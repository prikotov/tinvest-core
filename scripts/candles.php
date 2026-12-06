<?php
/**
 * tinvest-core / candles — исторические свечи OHLCV. Интервалы: 1min, 5min, 15min,
 * 1h, day, week, month. По умолчанию дневные за 30 дней. Одна страница за запрос;
 * длинные ряды режь диапазоном.
 *
 * php scripts/candles.php --ticker SBER [--class TQBR] [--from YYYY-MM-DD] [--till YYYY-MM-DD] [--interval day]
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . "/shared/bootstrap.php";

$usage = 'php scripts/candles.php --ticker SBER [--class TQBR] [--from YYYY-MM-DD] [--till YYYY-MM-DD] [--interval day]';
[$pos, $opt] = TinvestClient::argv($argv);
if ($pos !== []) {
    TinvestClient::fail('candles.php не принимает позиционных аргументов', ['usage' => $usage]);
}
$interval = TinvestClient::optString($opt, 'interval') ?? 'day';
if (!isset(TinvestClient::INTERVALS[$interval])) {
    TinvestClient::fail('--interval: допустимы ' . implode(', ', array_keys(TinvestClient::INTERVALS)) . ", получено «{$interval}»");
}
[$from, $till] = TinvestClient::range($opt, gmdate('Y-m-d', strtotime('-30 days')), gmdate('Y-m-d'));
$res = TinvestClient::resolve($opt, $usage);
$candles = TinvestClient::getCandles($res['instrument_id'], $interval, $from, $till);
TinvestClient::emit(TinvestClient::envelope('MarketDataService/GetCandles', 'candles') + [
    'instrument' => $res['instrument'], 'interval' => $interval, 'from' => $from, 'till' => $till,
    'count' => count($candles), 'first' => $candles[0]['time'] ?? null, 'last' => $candles !== [] ? $candles[count($candles) - 1]['time'] : null, 'candles' => $candles,
]);
