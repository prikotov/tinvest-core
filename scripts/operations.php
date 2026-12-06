<?php
/**
 * tinvest-core / operations — история операций счёта: покупки, продажи, выплаты,
 * комиссии, налоги. По умолчанию последние 30 дней; GetOperations отдаёт до
 * 1000 операций за запрос — длинный период режь диапазоном.
 *
 * php scripts/operations.php --account 1234567890 [--from YYYY-MM-DD] [--till YYYY-MM-DD] [--ticker SBER] [--state executed]
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . "/shared/bootstrap.php";

$usage = 'php scripts/operations.php --account 1234567890 [--from YYYY-MM-DD] [--till YYYY-MM-DD] [--ticker SBER] [--state executed|canceled|progress]';
[$pos, $opt] = TinvestClient::argv($argv);
if ($pos !== []) {
    TinvestClient::fail('operations.php не принимает позиционных аргументов', ['usage' => $usage]);
}
$account = TinvestClient::accountId($opt, $usage);
[$from, $till] = TinvestClient::range($opt, gmdate('Y-m-d', strtotime('-30 days')), gmdate('Y-m-d'));
$state = TinvestClient::optString($opt, 'state');
if ($state !== null && !in_array($state, ['executed', 'canceled', 'progress'], true)) {
    TinvestClient::fail('--state: допустимы executed, canceled, progress');
}
$ticker = TinvestClient::optString($opt, 'ticker');
$figi = $ticker === null ? null : TinvestClient::resolve(['ticker' => $ticker], $usage)['instrument']['figi'];
TinvestClient::emit(TinvestClient::envelope('OperationsService/GetOperations', 'operations')
    + ['account_id' => $account, 'from' => $from, 'till' => $till] + TinvestClient::getOperations($from, $till, $state, $figi));
