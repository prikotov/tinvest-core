<?php
/**
 * tinvest-core / consensus — консенсус-прогнозы по акции: целевые цены, число
 * аналитиков «покупать/держать/продавать», вердикт. Источник — GetConsensusForecasts
 * (отдаёт весь список; фильтр по assetUid на клиенте).
 *
 * php scripts/consensus.php --ticker SBER
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . "/shared/bootstrap.php";

$usage = 'php scripts/consensus.php (--ticker SBER | --figi … | --uid … | --isin …)';
[$pos, $opt] = TinvestClient::argv($argv);
if ($pos !== []) {
    TinvestClient::fail('consensus.php не принимает позиционных аргументов', ['usage' => $usage]);
}
$res = TinvestClient::resolve($opt, $usage);
$assetUid = $res['instrument']['asset_uid'] ?? null;
if ($assetUid === null) {
    TinvestClient::fail('у инструмента нет assetUid — консенсус недоступен', ['instrument' => $res['instrument']]);
}
$c = TinvestClient::getConsensus($assetUid);
TinvestClient::emit(TinvestClient::envelope('InstrumentsService/GetConsensusForecasts', 'consensus')
    + ['instrument' => $res['instrument'], 'found' => $c !== null, 'consensus' => $c,
        'hint' => $c === null ? 'актива нет в списке консенсуса (покрытие неполное); прогнозы по инструменту — GetForecastBy' : null]);
