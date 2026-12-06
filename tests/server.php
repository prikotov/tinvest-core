<?php
/**
 * Заглушка REST-шлюза T-Invest для офлайн-тестов: php -S 127.0.0.1:<порт> tests/server.php
 *
 * Метод = конец пути после «…contract.v1.». Ответ — фикстура из tests/fixtures/.
 * FIXTURE_ERRORS=<код> — всем методам отдать ошибочный ответ (error_<код>.json),
 * FIXTURE_ERRORS=404 — пустое тело с кодом 404, как envoy на недоступный шлюз.
 */
declare(strict_types=1);

$map = [
    'UsersService/GetAccounts' => 'accounts',
    'InstrumentsService/FindInstrument' => 'find_instrument',
    'InstrumentsService/GetInstrumentBy' => 'instrument_by',
    'InstrumentsService/GetDividends' => 'dividends',
    'InstrumentsService/GetBondCoupons' => 'coupons',
    'InstrumentsService/GetBondEvents' => 'bond_events',
    'InstrumentsService/GetAssetReports' => 'asset_reports',
    'InstrumentsService/GetAssetFundamentals' => 'fundamentals',
    'InstrumentsService/GetConsensusForecasts' => 'consensus',
    'InstrumentsService/TradingSchedules' => 'schedules',
    'MarketDataService/GetCandles' => 'candles',
    'MarketDataService/GetLastPrices' => 'last_prices',
    'MarketDataService/GetOrderBook' => 'orderbook',
    'OperationsService/GetPortfolio' => 'portfolio',
    'OperationsService/GetPositions' => 'positions',
    'OperationsService/GetOperations' => 'operations',
];

$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = substr($path, (int)strrpos($path, 'v1.') + 3);
$fixtures = __DIR__ . '/fixtures/';
$mode = getenv('FIXTURE_ERRORS') ?: '';

header('Content-Type: application/json');
if ($mode === '404') {
    http_response_code(404);
    return;
}
if ($mode !== '' && is_file($fixtures . "error_{$mode}.json")) {
    http_response_code((int)$mode);
    readfile($fixtures . "error_{$mode}.json");
    return;
}
if (isset($map[$method]) && is_file($fixtures . $map[$method] . '.json')) {
    readfile($fixtures . $map[$method] . '.json');
    return;
}
// Метод вне карты (торговый, неизвестный) — шлюз отвечает 404 с пустым телом
http_response_code(404);
