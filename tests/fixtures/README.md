# Фикстуры tinvest-core

Ответы T-Invest API для офлайн-тестов (`tests/scripts/fixtures.php` гоняет скрипты через
локальную заглушку шлюза `tests/server.php`).

- Рыночные и справочные (`candles`, `last_prices`, `orderbook`, `find_instrument`,
  `instrument_by`, `dividends`, `coupons`, `bond_events`, `asset_reports`, `fundamentals`,
  `consensus`, `schedules`) — живые ответы, записаны `tests/record_fixtures.php`.
- Счётные (`accounts`, `portfolio`, `positions`, `operations`) — **синтетические**:
  шесть вымышленных инструментов TEST1…TEST6, правдоподобные суммы. Собирает
  `tests/anonymize_fixtures.py`; живые данные счёта в репозиторий не записываются.
- `error_*.json` — тела ошибок API (401, 400, 429) для тестов отказов.
