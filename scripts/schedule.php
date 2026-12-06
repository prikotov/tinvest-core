<?php
/**
 * tinvest-core / schedule — торговый календарь биржи: основные, вечерние,
 * клиринговые сессии, аукционы. Биржи: MOEX, RTSEX, OTC. По умолчанию MOEX на
 * 7 дней вперёд.
 *
 * php scripts/schedule.php [--exchange MOEX] [--date YYYY-MM-DD | --from YYYY-MM-DD --till YYYY-MM-DD]
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . "/shared/bootstrap.php";

$usage = 'php scripts/schedule.php [--exchange MOEX] [--date YYYY-MM-DD | --from YYYY-MM-DD --till YYYY-MM-DD]';
[$pos, $opt] = TinvestClient::argv($argv);
if ($pos !== []) {
    TinvestClient::fail('schedule.php не принимает позиционных аргументов', ['usage' => $usage]);
}
$exchange = strtoupper(TinvestClient::optString($opt, 'exchange') ?? 'MOEX');
if (!in_array($exchange, ['MOEX', 'RTSEX', 'OTC'], true)) {
    TinvestClient::fail("--exchange: допустимы MOEX, RTSEX, OTC, получено «{$exchange}»");
}
$date = TinvestClient::optDate($opt, 'date');
[$from, $till] = TinvestClient::range($opt, $date ?? gmdate('Y-m-d'), $date ?? gmdate('Y-m-d', strtotime('+7 days')));
if ((strtotime($till) - strtotime($from)) > 370 * 86400) {
    TinvestClient::fail('диапазон больше года — сократи --from/--till');
}
TinvestClient::emit(TinvestClient::envelope('InstrumentsService/TradingSchedules', 'schedule') + ['exchange' => $exchange]
    + TinvestClient::getSchedule($exchange, $from, $till));
