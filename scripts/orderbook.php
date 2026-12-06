<?php
/**
 * tinvest-core / orderbook — стакан заявок: bids/asks, лучшая цена, спред, лимиты.
 *
 * php scripts/orderbook.php --ticker SBER [--depth 20]
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . "/shared/bootstrap.php";

$usage = 'php scripts/orderbook.php --ticker SBER [--depth 20]';
[$pos, $opt] = TinvestClient::argv($argv);
if ($pos !== []) {
    TinvestClient::fail('orderbook.php не принимает позиционных аргументов', ['usage' => $usage]);
}
$depth = TinvestClient::optInt($opt, 'depth', 1, 20, 100);
$res = TinvestClient::resolve($opt, $usage);
TinvestClient::emit(TinvestClient::envelope('MarketDataService/GetOrderBook', 'orderbook') + ['instrument' => $res['instrument']]
    + TinvestClient::getOrderBook($res['instrument_id'], $depth));
