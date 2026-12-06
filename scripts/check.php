<?php
/**
 * tinvest-core / check — проверка токена и доступа: счета, рыночные данные, лимит.
 *
 * php scripts/check.php
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . "/shared/bootstrap.php";

$usage = 'php scripts/check.php';
[$pos] = TinvestClient::argv($argv);
if ($pos !== []) {
    TinvestClient::fail('check.php не принимает позиционных аргументов', ['usage' => $usage]);
}
$token = TinvestClient::token();
$accounts = TinvestClient::accounts();
$ins = TinvestClient::call('InstrumentsService/GetInstrumentBy', static fn(): array => TinvestClient::instrument(
    TinvestClient::instruments()->getInstrumentBy('SBER', 'INSTRUMENT_ID_TYPE_TICKER', 'TQBR'),
));
$candles = TinvestClient::getCandles($ins['uid'], 'day', gmdate('Y-m-d', strtotime('-7 days')), gmdate('Y-m-d'));
TinvestClient::emit(TinvestClient::envelope('UsersService/GetAccounts', 'check') + [
    'token_valid' => true,
    'token_hint' => substr($token, 0, 4) . '…' . substr($token, -2),
    'accounts_count' => count($accounts),
    'accounts' => $accounts,
    'market_access' => ['instrument' => $ins['ticker'], 'candles_7d' => count($candles)],
    'rate_limit_per_min' => TinvestClient::RATE_LIMIT_PER_MIN,
]);
