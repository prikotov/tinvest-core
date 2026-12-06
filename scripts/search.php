<?php
/**
 * tinvest-core / search — поиск инструмента по строке и резолв по тикеру/FIGI/UID/ISIN.
 * С --query: FindInstrument + ранжирование на клиенте (точный тикер первым).
 * С --ticker/--figi/--uid/--isin: GetInstrumentBy — карточка инструмента.
 *
 * php scripts/search.php --query "Сбербанк" [--type share] [--traded-only] [--limit 20]
 * php scripts/search.php --ticker SBER [--class TQBR] | --figi BBG004730N88 | --uid … | --isin …
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . "/shared/bootstrap.php";

$usage = 'php scripts/search.php --query "Сбербанк" [--type share] [--traded-only] [--limit 20]  |  --ticker SBER [--class TQBR] | --figi … | --uid … | --isin …';
[$pos, $opt] = TinvestClient::argv($argv, ['traded-only']);
if ($pos !== []) {
    TinvestClient::fail('search.php не принимает позиционных аргументов', ['usage' => $usage]);
}
$query = TinvestClient::optString($opt, 'query');
if ($query === null) {
    $res = TinvestClient::resolve($opt, $usage);
    TinvestClient::emit(TinvestClient::envelope('InstrumentsService/GetInstrumentBy', 'instrument') + ['instrument' => $res['instrument'], 'instrument_id' => $res['instrument_id']]);
}
$query = trim($query);
if ($query === '') {
    TinvestClient::fail('--query: пустая строка', ['usage' => $usage]);
}
$type = TinvestClient::optString($opt, 'type');
$limit = TinvestClient::optInt($opt, 'limit', 1, 20, 100);
$ranked = TinvestClient::search($query, $type, TinvestClient::optFlag($opt, 'traded-only'));
TinvestClient::emit(TinvestClient::envelope('InstrumentsService/FindInstrument', 'search') + [
    'query' => $query, 'type' => $type, 'fetched' => $ranked['fetched'], 'matched' => count($ranked['results']),
    'best' => $ranked['results'][0] ?? null, 'results' => array_slice($ranked['results'], 0, $limit),
]);
