<?php
/**
 * tinvest-core / prices — последние цены по списку инструментов. Тикеры
 * резолвятся в UID поиском с точным совпадением.
 *
 * php scripts/prices.php --tickers SBER,GAZP,LKOH
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . "/shared/bootstrap.php";

$usage = 'php scripts/prices.php --tickers SBER,GAZP,LKOH';
[$pos, $opt] = TinvestClient::argv($argv);
if ($pos !== []) {
    TinvestClient::fail('prices.php не принимает позиционных аргументов', ['usage' => $usage]);
}
$list = TinvestClient::requireOpt($opt, 'tickers', $usage);
$tickers = array_values(array_filter(array_map('trim', explode(',', strtoupper($list))), static fn(string $t): bool => $t !== ''));
if (count($tickers) > 50 || $tickers === []) {
    TinvestClient::fail('--tickers: от 1 до 50 тикеров через запятую');
}
$resolved = [];
$ids = [];
foreach ($tickers as $t) {
    $res = TinvestClient::resolve(['ticker' => TinvestClient::ident($t, 'tickers')], $usage);
    $resolved[$res['instrument_id']] = $res['instrument'];
    $ids[] = $res['instrument_id'];
}
$prices = TinvestClient::mapPrices(TinvestClient::getLastPrices($ids), $resolved);
TinvestClient::emit(TinvestClient::envelope('MarketDataService/GetLastPrices', 'prices') + ['requested' => $tickers, 'count' => count($prices), 'prices' => $prices]);
