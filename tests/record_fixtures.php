<?php
/**
 * Запись фикстур tinvest-core живыми ответами API. Нужен рабочий токен
 * (окружение, .tinvest-core.config.json или .env.local проекта).
 * Запуск из каталога с токеном: php tests/record_fixtures.php
 * Перезаписывает tests/fixtures/*.json, кроме счётных: accounts, portfolio, positions,
 * operations — они синтетические (tests/anonymize_fixtures.py), живые данные счёта
 * в репозиторий не записываются.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/shared/bootstrap.php';

TinvestClient::token();
$dir = __DIR__ . '/fixtures';
$client = new GuzzleHttp\Client(['base_uri' => TinvestClient::config('TINVEST_BASE_URL') ?? 'https://invest-public-api.tbank.ru/rest/', 'timeout' => 30]);

/** Сырой ответ метода API — как есть, без разбора. */
$rec = static function (string $name, string $method, array $body) use ($dir, $client): array {
    $res = $client->post('tinkoff.public.invest.api.contract.v1.' . $method, [
        'headers' => ['Authorization' => 'Bearer ' . TinvestClient::token(), 'Content-Type' => 'application/json', 'Accept' => 'application/json'],
        'body' => json_encode((object)$body, JSON_UNESCAPED_UNICODE),
        'http_errors' => false,
    ]);
    $j = json_decode((string)$res->getBody(), true);
    if ($res->getStatusCode() !== 200 || !is_array($j)) {
        fwrite(STDERR, "FAIL {$name}: HTTP " . $res->getStatusCode() . ' ' . substr((string)$res->getBody(), 0, 120) . "\n");
        return [];
    }
    if ($name === 'consensus') {
        // Весь список — 2350 активов и 1,8 МБ; в фикстуру — актив SBER + два соседних
        $items = is_array($j['items'] ?? null) ? $j['items'] : [];
        $sber = array_values(array_filter($items, static fn(array $i): bool => ($i['assetUid'] ?? '') === ($GLOBALS['sber_asset_uid'] ?? '')));
        $others = array_values(array_filter($items, static fn(array $i): bool => ($i['assetUid'] ?? '') !== ($GLOBALS['sber_asset_uid'] ?? '') && isset($i['totalBuyRecommend'])));
        $j['items'] = array_slice(array_merge($sber, $others), 0, 3);
        $j['page'] = ['page' => 1, 'pageSize' => count($j['items']), 'totalItems' => count($items)];
    }
    if ($name === 'orderbook' && (($j['bids'] ?? []) === [] || ($j['asks'] ?? []) === [])) {
        fwrite(STDERR, "warn orderbook: стакан пуст (рынок закрыт) — перепиши фикстуру в торговое время\n");
    }
    file_put_contents($dir . '/' . $name . '.json', json_encode($j, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo "ok   {$name}\n";
    return $j;
};
$card = static function (array $query) use ($client): ?array {
    $res = $client->post('tinkoff.public.invest.api.contract.v1.InstrumentsService/GetInstrumentBy', [
        'headers' => ['Authorization' => 'Bearer ' . TinvestClient::token(), 'Content-Type' => 'application/json'],
        'body' => json_encode((object)$query),
        'http_errors' => false,
    ]);
    $j = json_decode((string)$res->getBody(), true);
    return $res->getStatusCode() === 200 && is_array($j['instrument'] ?? null) ? $j : null;
};

$now = gmdate('Y-m-d');
$rec('find_instrument', 'InstrumentsService/FindInstrument', ['query' => 'SBER', 'instrumentKind' => 'INSTRUMENT_TYPE_UNSPECIFIED', 'apiTradeAvailableFlag' => false]);
$by = $card(['idType' => 'INSTRUMENT_ID_TYPE_TICKER', 'classCode' => 'TQBR', 'id' => 'SBER']);
if ($by === null) {
    TinvestClient::fail('GetInstrumentBy SBER не вернул инструмент');
}
$ins = $by['instrument'];
file_put_contents($dir . '/instrument_by.json', json_encode($by, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo "ok   instrument_by\n";
$rec('last_prices', 'MarketDataService/GetLastPrices', ['instrumentId' => [$ins['uid'], 'a13e8c1b-00b6-4e92-bb5e-8e0d94c0e0e7']]);
$rec('candles', 'MarketDataService/GetCandles', ['instrumentId' => $ins['uid'], 'from' => TinvestClient::utc(gmdate('Y-m-d', strtotime('-14 days'))), 'to' => TinvestClient::utc(gmdate('Y-m-d'), true), 'interval' => 'CANDLE_INTERVAL_DAY']);
$rec('orderbook', 'MarketDataService/GetOrderBook', ['instrumentId' => $ins['uid'], 'depth' => 10]);
$rec('dividends', 'InstrumentsService/GetDividends', ['instrumentId' => $ins['uid'], 'from' => TinvestClient::utc(gmdate('Y-m-d', strtotime('-1 year'))), 'to' => TinvestClient::utc(gmdate('Y-m-d', strtotime('+1 year')))]);
$rec('asset_reports', 'InstrumentsService/GetAssetReports', ['instrumentId' => $ins['uid'], 'from' => TinvestClient::utc(gmdate('Y-m-d', strtotime('-2 years'))), 'to' => TinvestClient::utc(gmdate('Y-m-d', strtotime('+1 year')))]);
$GLOBALS['sber_asset_uid'] = $ins['assetUid'];
$rec('fundamentals', 'InstrumentsService/GetAssetFundamentals', ['assets' => [$ins['assetUid']]]);
$rec('consensus', 'InstrumentsService/GetConsensusForecasts', []);
// TradingSchedules не отдаёт прошедшие даты — только сегодня и вперёд
$rec('schedules', 'InstrumentsService/TradingSchedules', ['exchange' => 'MOEX', 'from' => TinvestClient::utc($now), 'to' => TinvestClient::utc(gmdate('Y-m-d', strtotime('+7 days')))]);
// Облигация: ОФЗ 26238 (SU26238RMFS4 / PSAU)
$bondBy = $card(['idType' => 'INSTRUMENT_ID_TYPE_TICKER', 'classCode' => 'PSAU', 'id' => 'SU26238RMFS4']);
if ($bondBy !== null) {
    $bond = $bondBy['instrument'];
    $rec('coupons', 'InstrumentsService/GetBondCoupons', ['instrumentId' => $bond['uid'], 'from' => TinvestClient::utc(gmdate('Y-m-d', strtotime('-1 year'))), 'to' => TinvestClient::utc(gmdate('Y-m-d', strtotime('+1 year')))]);
    $rec('bond_events', 'InstrumentsService/GetBondEvents', ['instrumentId' => $bond['uid'], 'from' => TinvestClient::utc(gmdate('Y-m-d', strtotime('-1 year'))), 'to' => TinvestClient::utc(gmdate('Y-m-d', strtotime('+1 year')))]);
}
echo "done\n";
