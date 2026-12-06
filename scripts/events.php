<?php
/**
 * tinvest-core / events — события инструмента: дивиденды (--kind dividends),
 * купоны облигации (coupons), события облигации — оферта, погашение, конвертация
 * (bond-events), календарь отчётности (reports; метод принимает UID инструмента). Диапазон по умолчанию: год назад…
 * год вперёд; reports — два года назад…год вперёд.
 *
 * php scripts/events.php --ticker SBER --kind dividends [--from YYYY-MM-DD] [--till YYYY-MM-DD]
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . "/shared/bootstrap.php";

$usage = 'php scripts/events.php (--ticker SBER | --figi … | --uid … | --isin …) --kind dividends|coupons|bond-events|reports [--from YYYY-MM-DD] [--till YYYY-MM-DD]';
[$pos, $opt] = TinvestClient::argv($argv);
if ($pos !== []) {
    TinvestClient::fail('events.php не принимает позиционных аргументов', ['usage' => $usage]);
}
$kind = TinvestClient::requireOpt($opt, 'kind', $usage);
$defaults = [
    'dividends' => ['-1 year', '+1 year'],
    'coupons' => ['-1 year', '+1 year'],
    'bond-events' => ['-1 year', '+1 year'],
    'reports' => ['-2 years', '+1 year'],
];
if (!isset($defaults[$kind])) {
    TinvestClient::fail("--kind: допустимы " . implode(', ', array_keys($defaults)) . ", получено «{$kind}»");
}
[$from, $till] = TinvestClient::range($opt, gmdate('Y-m-d', strtotime($defaults[$kind][0])), gmdate('Y-m-d', strtotime($defaults[$kind][1])));
$res = TinvestClient::resolve($opt, $usage);
$events = TinvestClient::getEvents($kind, $res['instrument_id'], $res['instrument']['figi'] ?? null, $from, $till);
$method = ['dividends' => 'GetDividends', 'coupons' => 'GetBondCoupons', 'bond-events' => 'GetBondEvents', 'reports' => 'GetAssetReports'][$kind];
TinvestClient::emit(TinvestClient::envelope('InstrumentsService/' . $method, 'events')
    + ['kind' => $kind, 'instrument' => $res['instrument'], 'from' => $from, 'till' => $till, 'count' => count($events), 'events' => $events]);
