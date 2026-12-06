<?php
/**
 * tinvest-core / portfolio — портфель счёта: позиции, средняя и текущая цена,
 * ожидаемая доходность, итоги по классам активов. --positions — остатки денег и
 * бумаг (GetPositions) вместо портфеля.
 *
 * php scripts/portfolio.php --account 1234567890 [--ticker SBER] [--positions]
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . "/shared/bootstrap.php";

$usage = 'php scripts/portfolio.php --account 1234567890 [--ticker SBER] [--positions]';
[$pos, $opt] = TinvestClient::argv($argv, ['positions']);
if ($pos !== []) {
    TinvestClient::fail('portfolio.php не принимает позиционных аргументов', ['usage' => $usage]);
}
$account = TinvestClient::accountId($opt, $usage);
$filter = TinvestClient::optString($opt, 'ticker');
if (TinvestClient::optFlag($opt, 'positions')) {
    $r = TinvestClient::call('OperationsService/GetPositions', static fn(): \TInvest\Core\Component\TInvest\OperationsService\Dto\GetPositionsResponseDto => TinvestClient::operations()->getPositions());
    $money = array_map(static fn($m): array => TinvestClient::money($m), $r->money);
    $secs = [];
    foreach ($r->securities as $s) {
        if ($filter !== null && strcasecmp((string)$s->ticker, $filter) !== 0) {
            continue;
        }
        $secs[] = [
            'ticker' => $s->ticker, 'class_code' => $s->classCode, 'figi' => $s->figi, 'balance' => $s->balance, 'blocked' => $s->blocked,
            'instrument_type' => $s->instrumentType, 'instrument_uid' => $s->instrumentUid,
        ];
    }
    TinvestClient::emit(TinvestClient::envelope('OperationsService/GetPositions', 'positions') + ['account_id' => $account, 'money' => $money, 'securities' => $secs]);
}
$r = TinvestClient::call('OperationsService/GetPortfolio', static fn(): \TInvest\Core\Component\TInvest\OperationsService\Dto\PortfolioDto => TinvestClient::operations()->getPortfolio());
$totals = [];
foreach (['shares' => $r->totalAmountShares, 'bonds' => $r->totalAmountBonds, 'etf' => $r->totalAmountEtf, 'currencies' => $r->totalAmountCurrencies, 'futures' => $r->totalAmountFutures, 'portfolio' => $r->totalAmountPortfolio] as $name => $m) {
    $totals[$name] = TinvestClient::money($m);
}
TinvestClient::emit(TinvestClient::envelope('OperationsService/GetPortfolio', 'portfolio') + ['account_id' => $account, 'filter_ticker' => $filter]
    + TinvestClient::mapPortfolio($r->positions, $totals, $r->expectedYield->value, $r->dailyYield, $r->dailyYieldRelative, $filter));
