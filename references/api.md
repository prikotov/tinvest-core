# T-Invest API: контракт read-only методов

Схема — OpenAPI v1.43 (`russianinvestments.github.io/investAPI`). Живая проверка
**выполнена 2026-12-04** рабочим токеном (тот же, что в проекте `stocks`):
все 16 методов отвечают, фикстуры `tests/fixtures/` — настоящие ответы
(`tests/record_fixtures.php`).

С 0.3.0 запросы идёт не из кода навыка, а из библиотеки `prikotov/t-invest-core`
(`vendor/`, ставится `composer install`): тот же клиент, что в приложениях.
Навык вызывает только методы чтения (`InstrumentsService`, `MarketDataService`,
`OperationsService/Get*`, `UsersService/GetAccounts`).

## Шлюз

- `POST https://invest-public-api.tbank.ru/rest/tinkoff.public.invest.api.contract.v1.{Service}/{Method}`
- Заголовки: `Authorization: Bearer <токен>`, `Content-Type: application/json`.
- Тело — JSON; даты RFC3339 UTC (`2026-12-03T00:00:00Z`).
- Деньги и цены: `{units: "285", nano: 340000000}` = 285,34 — `units` строка, `nano` — миллиардные доли.
- Ошибки: `{code, message, description}`; 401/`code 16` — токен; 429 — лимит
  100 запросов/мин на токен (`x-ratelimit-limit: 100, 100;w=60`).
- Хост `invest-public-api.tinkoff.ru` тоже отвечает; в доноре настроен `tbank.ru`.

## Состояние шлюза

| Факт | Проверено | Следствие |
|------|-----------|-----------|
| Любой POST → пустой `404` от `server: envoy` без grpc-trailers; GET на тот же путь → `405`; без токена и через прокси — то же | 2026-12-04 01:25–01:40 UTC (04:25–04:40 МСК), ~15 минут | Инцидент шлюза, не токен: клиент даёт подсказку «повторить позже», токен не перевыпускать |
| Guzzle с `base_uri` без хвостового слэша теряет `/rest/` и попадает на корневой gRPC → `415 Content-Type 'application/json' is not supported` | 2026-12-04 | База всегда с хвостовым слэшем; клиент навыка строит путь сам |
| `401` с телом `{"code":16,…,"description":"40003"}` — **вне инцидента** | 2026-12-03 | Токен недействителен |
| `401` в первые минуты инцидента шлюза (сразу после — пустые 404 всем) | 2026-12-04 01:20 UTC | Не доказывает, что токен плохой: перепроверить после стабилизации шлюза |
| Shell-извлечение токена `tr -d '"'"'"' \r'` удаляет каждую букву `r` из значения | 2026-12-04 | Токен читать только через `TinvestClient::config()`; в `tr -d` не допускать букв |
| `GetDividends` с полем `figi` или датой «Y-m-d» → `400 {code: 3}`; работает `instrumentId` (FIGI или UID) с датами RFC3339 | 2026-12-06 | Исправлено в библиотеке (0.3.0 навыка): раньше её метод дивидендов против реального API не работал |
| `GetLastPrices` отдаёт записи без `price` у инструментов без сделок | 2026-12-04 (фикстура), 2026-12-06 (разбор) | Это «нет цены» (`price: null`), не ошибка; библиотека раньше роняла весь ответ |
| Без `Content-Type: application/json` шлюз отвечает `400 {code: 13}` | 2026-12-06 | Заголовок обязателен (в библиотеке есть) |
| Контейнер библиотеки: алиасы интерфейсов компонентов закрыты (`ServiceNotFoundException`), службы берут по классу; в контейнер не должны попадать классы исключений | 2026-12-06 | `TinvestClient::instruments()/market()/operations()`; DI библиотеки починен |
| `TradingSchedules` с `from` в прошлом → `400 [30003]` «`from` can't be less than the current date» — на любой диапазон, заканчивающийся сегодня, и на годовые куски истории | 2026-12-05 | Исторический торговый календарь API не отдаёт; прошлые дни брать из ISS или фильтром свечей. Календарь отмечает субботу с выходной сессией как неторговую (`is_trading_day=false`), хотя сделки в ISS есть |

## Методы навыка

| Скрипт | Метод | Тело | Блок ответа |
|--------|-------|------|-------------|
| check, accounts | `UsersService/GetAccounts` | `{}` | `accounts[]` |
| portfolio | `OperationsService/GetPortfolio` | `{accountId}` | `positions[]`, `totalAmount*`, `expectedYield` |
| portfolio --positions | `OperationsService/GetPositions` | `{accountId}` | `money[]`, `securities[]` |
| prices | `MarketDataService/GetLastPrices` | `{instrumentId: [uid…]}` | `lastPrices[]` |
| candles | `MarketDataService/GetCandles` | `{instrumentId, from, to, interval}` | `candles[]` |
| orderbook | `MarketDataService/GetOrderBook` | `{instrumentId, depth}` | `bids[]`, `asks[]`, `lastPrice`… |
| search | `InstrumentsService/FindInstrument` | `{query, instrumentKind, apiTradeAvailableFlag}` | `instruments[]` |
| search (резолв) | `InstrumentsService/GetInstrumentBy` | `{idType, id, classCode?}` | `instrument` |
| events | `InstrumentsService/GetDividends` / `GetBondCoupons` / `GetBondEvents` / `GetAssetReports` | `{instrumentId, from, to}`; для отчётности `instrumentId` = **UID инструмента**, не assetUid | `dividends[]` / `events[]` |
| consensus | `InstrumentsService/GetConsensusForecasts` | `{}` — отдаёт весь список (~2350), фильтр по `assetUid` на клиенте | `items[]` |
| fundamentals | `InstrumentsService/GetAssetFundamentals` | `{assets: [assetUid]}` | `fundamentals[]` |
| schedule | `InstrumentsService/TradingSchedules` | `{exchange, from, to}` | `exchanges[].days[]` |
| operations | `OperationsService/GetOperations` | `{accountId, from, to, state?, figi?}` | `operations[]` |

`instrumentId` в рыночных методах — UID или FIGI; тикер не принимается, поэтому
скрипты резолвят тикер через `GetInstrumentBy` (с `--class`) или `FindInstrument`
с точным совпадением (без `--class`). `FindInstrument` отдаёт несколько инструментов
с одним тикером (SBER — 7 UID: TQBR, TQBM…, у части лот 10) — резолв предпочитает
основную площадку (`PREFERRED_CLASSES`). `GetAssetFundamentals` принимает `assetUid`;
`GetAssetReports` — вопреки названию поля — UID или FIGI инструмента (с `assetUid`
отвечает `404 Instrument not found [50002]`, проверено 2026-12-04).

В `operations[]` по бумаге: `DIVIDEND.payment` — начисленная сумма **до налога**,
`DIVIDEND_TAX.payment` — удержанный налог (отрицательное значение), `BROKER_FEE` — отдельные
строки, не входящие в `BUY.payment` (SGZH: 14.01.2022 420 / −55; 08.06.2022 2 816 / −366;
93 покупки на 344 753,42 ₽ и 130,20 ₽ комиссий — средняя 3,6559 совпала с `portfolio`;
проверено 2026-12-05). В `portfolio.positions[]` `quantity`, `expected_yield`,
`expected_yield_pct`, `value` — числа, `average_price` и `current_price` — объекты Money.

## Enum (сокращённые имена в выводе)

- `idType`: `INSTRUMENT_ID_TYPE_FIGI | TICKER | UID | POSITION_UID`.
- `interval`: `CANDLE_INTERVAL_1_MIN | 5_MIN | 15_MIN | HOUR | DAY | WEEK | MONTH`.
- `eventType` облигаций: `EVENT_TYPE_CPN | CALL | MTY | CONV` (купон, оферта, погашение, конвертация).
- `periodType` отчётности: `PERIOD_TYPE_QUARTER | SEMIANNUAL | ANNUAL`.
- `lastPriceType` API (`LAST_PRICE_EXCHANGE | DEALER`) в вывод не попадает: библиотека его не разбирает.
- `state` операций в выводе сокращённо: `EXECUTED | CANCELED | PROGRESS` (с 0.3.0; раньше — полное имя `OPERATION_STATE_*`).
- `consensus`: `RECOMMENDATION_BUY | HOLD | SELL`; поля `totalBuyRecommend`, `totalHoldRecommend`, `totalSellRecommend`, `bestTargetPrice/Low/High`, `prognosisDate`.
- `state` операций: `OPERATION_STATE_EXECUTED | CANCELED | PROGRESS`.

## Методы вне навыка

`OrdersService/PostOrder|PostOrderAsync|ReplaceOrder|CancelOrder`, `StopOrdersService/*`,
`UsersService/CurrencyTransfer`, `SandboxService/*`. В 0.1–0.2 клиент навыка имел
allow-list и отказывал до запроса; с 0.3.0 навык просто не вызывает службы заказа
библиотеки: в `shared/` есть доступ только к `InstrumentsService`, `MarketDataService`,
`OperationsService` (чтение) и `UsersService`. Новые методы добавлять в библиотеку,
в навык — только обёртку.

## Как перезаписать фикстуры

Из каталога с токеном (окружение, `.tinvest-core.config.json` или `.env.local`):

```bash
composer install && php tests/record_fixtures.php
```

Пишет живые ответы рыночных и справочных методов. Стакан пуст ночью — перепиши
в торговое время. Счётные фикстуры (`accounts`, `portfolio`, `positions`,
`operations`) живой записью **не** обновляются: они синтетические
(`python3 tests/anonymize_fixtures.py`), данные счёта в репозиторий не попадают.
