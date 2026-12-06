<?php
/**
 * tinvest-core / fundamentals — фундаментальные показатели актива: капитализация,
 * P/E, P/B, ROE, EBITDA, долг, free float, дивидендная доходность. Источник —
 * GetAssetFundamentals; нужен assetUid.
 *
 * php scripts/fundamentals.php --ticker SBER
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . "/shared/bootstrap.php";

$usage = 'php scripts/fundamentals.php (--ticker SBER | --figi … | --uid … | --isin …)';
[$pos, $opt] = TinvestClient::argv($argv);
if ($pos !== []) {
    TinvestClient::fail('fundamentals.php не принимает позиционных аргументов', ['usage' => $usage]);
}
$res = TinvestClient::resolve($opt, $usage);
$assetUid = $res['instrument']['asset_uid'] ?? null;
if ($assetUid === null) {
    TinvestClient::fail('у инструмента нет assetUid — фундаментальные показатели недоступны', ['instrument' => $res['instrument']]);
}
$fundamentals = TinvestClient::getFundamentals($assetUid);
TinvestClient::emit(TinvestClient::envelope('InstrumentsService/GetAssetFundamentals', 'fundamentals') + ['instrument' => $res['instrument'], 'count' => count($fundamentals), 'fundamentals' => $fundamentals]);
