---
name: tinvest-core
description: "T-Invest API (invest-public-api.tbank.ru, read-only): счета, портфель и позиции, последние цены, свечи OHLCV, стакан, поиск и резолв инструмента (тикер, FIGI, ISIN, UID), дивиденды, купоны и события облигаций, календарь отчётности, фундаментальные показатели, торговый календарь, операции. Применяй, когда нужны данные счёта или рынка T-Банка; котировки Мосбиржи без токена — moex-iss-core."
package: https://github.com/prikotov/tinvest-core
license: MIT
version: 0.3.1
updated: 2026-12-06 07:15 UTC
hash: 011952b321e596e4f0030cb8a91d1f2b3efaea400a6968e900df9f06ba932721
---

# T-Invest Core

Этот навык для агента, которому нужны данные T-Банка: счета и портфель Дмитрия,
цены и историю бумаг, события по облигациям и акциям. Навык **read-only**: вызывает только методы чтения через библиотеку
`prikotov/t-invest-core` (тот же клиент API, что в приложениях) — заявки, переводы
и отмены через навык недоступны.

Перед первым вызовом — `composer install` в каталоге навыка (PHP 8.4+): запросы
к API делает библиотека, своего HTTP-клиента у навыка нет.

Токен — секрет. Лежит вне навыка: в окружении (`TINVEST_TOKEN`), в
`.tinvest-core.config.json` или в `.env.local` проекта. Номер счёта
(`TINVEST_ACCOUNT_ID`) секретом не является — решение Дмитрия 2026-10-21.

## Когда использовать

- Нужен портфель, позиции или остатки по счёту T-Банка.
- Нужны последние цены, свечи или стакан — с меньшей задержкой, чем ISS.
- Нужны дивиденды, купоны, оферты и погашения, календарь отчётности эмитента.
- Нужны фундаментальные показатели: P/E, P/B, ROE, капитализация, free float.
- Нужна история операций счёта: сделки, выплаты, комиссии, налоги.
- Пользователь назвал бумагу — нужен FIGI/UID для других вызовов.

Не этот навык: цены и историю без токена, индексы и календарь Мосбиржи —
`moex-iss-core`; новости и обсуждения — новостные навыки, `smartlab-core`,
`tinvest-pulse-core`; торговля — только руками Дмитрия.

## Как использовать

`<skill-dir>` — каталог этого SKILL.md, подставь его в команду.
Один запрос — один JSON в stdout; ошибки — в stderr, код выхода 0/1.
Выгрузки клади в файл, в контекст — только нужные поля:

```bash
# data/{источник}/{YYYY-MM-DD}/{операция}-{YYYY-MM-DD}_{HH-MM-SS}.json
mkdir -p data/tinvest/$(date +%F)
php <skill-dir>/scripts/portfolio.php --account 1234567890 > data/tinvest/$(date +%F)/portfolio-$(date +%F_%H-%M-%S).json
```

### 0. Проверка доступа

Первый вызов в новой сессии или после перерыва — `check.php`: подтверждает токен,
перечисляет счета и проверяет рыночные данные. 401 — токен недействителен:
выпустить новый read-only в кабинете Т-Инвестиций, обновить `.env.local`.

```bash
php <skill-dir>/scripts/check.php
```

Результат шага: `token_valid`, `accounts[]` с `id`, `type`, `status`,
`market_access` (свечи SBER за 7 дней). Дальше используй `id` счёта открыто.

### 1. Поиск и резолв инструмента

```bash
php <skill-dir>/scripts/search.php --query "Сбербанк" --type share --traded-only
php <skill-dir>/scripts/search.php --ticker SBER --class TQBR      # карточка инструмента
```

| Опция | Описание | Значения | По умолчанию |
|-------|----------|----------|--------------|
| `--query` | Строка поиска (тикер, имя, ISIN) | непустая строка | — |
| `--type` | Тип бумаги | `share`, `bond`, `etf`, `currency`, `futures` | все |
| `--traded-only` | Только доступные через API | флаг | выключен |
| `--limit` | Строк в `results` | целое 1…100 | 20 |
| `--ticker` | Резолв тикера; с `--class` — точный | `SBER`, `--class TQBR` | — |
| `--figi` / `--uid` / `--isin` | Резолв по идентификатору | строка | — |

Результат шага: `best` и `results[]` с `ticker`, `figi`, `uid`, `class_code`,
`isin`, `instrument_type`, `lot`; при резолве — `instrument` с `uid`, `asset_uid`,
`lot`, `currency`, `min_price_increment`, `buy_available`, `for_qual_investor`.
Сообщи найденный тикер и название пользователю до продолжения. Два выпуска
(SBER и SBERP) — уточни, какой нужен. Тикер не угадывать.

Резолв без `--class`: `FindInstrument` отдаёт несколько инструментов с одним тикером
(SBER — 7 UID под разными площадками, у части лот 10). Скрипт предпочитает основную
площадку (`TQBR` → `TQCB` → `TQTF`…), для не-акций задавай `--class`.

### 2. Портфель и позиции

```bash
php <skill-dir>/scripts/portfolio.php --account 1234567890
php <skill-dir>/scripts/portfolio.php --account 1234567890 --ticker SBER
php <skill-dir>/scripts/portfolio.php --account 1234567890 --positions
```

| Опция | Описание | Значения | По умолчанию |
|-------|----------|----------|--------------|
| `--account` | Счёт; без него — `TINVEST_ACCOUNT_ID`, иначе отказ с перечнем счетов | номер | — |
| `--ticker` | Фильтр по тикеру | тикер | все |
| `--positions` | Остатки денег и бумаг (GetPositions) вместо портфеля | флаг | выключен |

Результат шага: `positions[]` по убыванию стоимости с `quantity`, `average_price`,
`current_price`, `expected_yield`, `expected_yield_pct`, `value`; `totals` по
классам активов (`shares`, `bonds`, `etf`, `currencies`, `portfolio`);
`daily_yield`. С `--positions`: `money[]` по валютам и `securities[]` с
`balance`, `blocked`.

### 3. Последние цены

```bash
php <skill-dir>/scripts/prices.php --tickers SBER,GAZP,LKOH
```

| Опция | Описание | Значения | По умолчанию |
|-------|----------|----------|--------------|
| `--tickers` | Тикеры через запятую, 1…50 | `SBER,GAZP` | — |

Результат шага: `prices[]` с `ticker`, `class_code`, `price`, `currency`, `time`
(UTC), отсортированы по тикеру. `price: null` — у инструмента не было сделок
(«нет цены», не ошибка). Каждый тикер резолвится поиском — 1 + 1 запрос на список.

### 4. Свечи

```bash
php <skill-dir>/scripts/candles.php --ticker SBER --from 2026-11-01
php <skill-dir>/scripts/candles.php --ticker SBER --interval 1h --from 2026-12-01
```

| Опция | Описание | Значения | По умолчанию |
|-------|----------|----------|--------------|
| `--ticker` | Тикер; с `--class` точнее | `SBER`, `--class TQBR` | — |
| `--from` / `--till` | Диапазон, `YYYY-MM-DD` | дата | −30 дней / сегодня |
| `--interval` | Интервал | `1min`, `5min`, `15min`, `1h`, `day`, `week`, `month` | `day` |
| `--figi` / `--uid` / `--isin` | Вместо тикера | строка | — |

Результат шага: `candles[]` с `time` (UTC), `open`, `high`, `low`, `close`,
`volume`, `is_complete`; `first`, `last`. Одна страница за запрос — длинный
ряд режь диапазоном. Последняя свеча дня — незакрытая.

### 5. Стакан

```bash
php <skill-dir>/scripts/orderbook.php --ticker SBER --depth 20
```

| Опция | Описание | Значения | По умолчанию |
|-------|----------|----------|--------------|
| `--depth` | Глубина | целое 1…100 | 20 |

Результат шага: `bids[]`/`asks[]` (`price`, `quantity`), `best_bid`,
`best_ask`, `spread`, `spread_pct`, `last_price`, `close_price`, `limit_up`,
`limit_down`, `orderbook_ts`.

### 6. События инструмента

```bash
php <skill-dir>/scripts/events.php --ticker SBER --kind dividends
php <skill-dir>/scripts/events.php --isin RU000A10BK17 --kind coupons
php <skill-dir>/scripts/events.php --ticker SBER --kind reports --from 2025-01-01
```

| Опция | Описание | Значения | По умолчанию |
|-------|----------|----------|--------------|
| `--kind` | Вид событий; обязателен | `dividends`, `coupons`, `bond-events`, `reports` | — |
| `--from` / `--till` | Диапазон, `YYYY-MM-DD` | дата | −1 год / +1 год (reports: −2 года) |

Результат шага: `events[]`. Дивиденды: `declared_date`, `last_buy_date`,
`record_date`, `payment_date`, `dividend_net`, `yield_value`, `regularity`.
Купоны: `coupon_date`, `fix_date`, `pay_one_bond`, `coupon_type`, `coupon_period_days`.
События облигации: `event_date`, `event_type` (`CPN`, `CALL`, `MTY`, `CONV`),
`pay_one_bond`. Отчётность: `report_date`, `period_year`, `period_num`,
`period_type` (`QUARTER`, `SEMIANNUAL`, `ANNUAL`); метод ждёт UID инструмента,
скрипт подставляет его сам. Пример: SBER — дивиденд 37,64 ₽ к 04.08.2026 (13,49 %),
17 отчётных дат; ОФЗ 26238 — купоны 35,4 ₽.

### 7. Фундаментальные показатели

```bash
php <skill-dir>/scripts/fundamentals.php --ticker SBER
```

| Опция | Описание | Значения | По умолчанию |
|-------|----------|----------|--------------|
| `--ticker` | Тикер (или `--figi`/`--uid`/`--isin`) | `SBER` | — |

Результат шага: `fundamentals` — числовые поля актива: `marketCapitalization`,
`peRatioTtm`, `priceToBookTtm`, `roe`, `roa`, `ebitdaTtm`, `netIncomeTtm`,
`totalDebtMrq`, `freeFloat`, `forwardAnnualDividendYield`, `highPriceLast52Weeks`,
`lowPriceLast52Weeks`, `currency`. Нужен `asset_uid` — у производных его нет.

### 7b. Консенсус-прогноз

```bash
php <skill-dir>/scripts/consensus.php --ticker SBER
```

| Опция | Описание | Значения | По умолчанию |
|-------|----------|----------|--------------|
| `--ticker` | Тикер (или `--figi`/`--uid`/`--isin`) | `SBER` | — |

Результат шага: `consensus` — `buy`, `hold`, `sell` (число аналитиков), `consensus`
(`BUY`/`HOLD`/`SELL`), `best_target_price`, `best_target_low`, `best_target_high`,
`currency`, `prognosis_date`. Пример: SBER — 13/1/0, цель 383,8 ₽ (06.11.2026).
Метод отдаёт весь список (~2350 активов) — фильтр по `asset_uid` на клиенте; актива
нет в списке → `found: false`.

### 8. Торговый календарь

```bash
php <skill-dir>/scripts/schedule.php --date 2026-12-05
php <skill-dir>/scripts/schedule.php --from 2026-12-01 --till 2026-12-31
```

| Опция | Описание | Значения | По умолчанию |
|-------|----------|----------|--------------|
| `--exchange` | Биржа | `MOEX`, `RTSEX`, `OTC` | `MOEX` |
| `--date` | Один день | `YYYY-MM-DD` | — |
| `--from` / `--till` | Диапазон до года | `YYYY-MM-DD` | сегодня / +7 дней |

API не отдаёт прошедшие даты: `--from` раньше сегодня — `400 [30003]`. Для
истории торговых дней — `moex-iss-core` (календарь Мосбиржи).

Результат шага: `days[]` с `is_trading_day`, `start_time`, `end_time`,
`opening_auction_start`, `closing_auction_end`, `evening_start`, `evening_end`,
`clearing_start`, `clearing_end` (время UTC); `next_trading_day`. В отличие от
ISS, здесь основная и вечерняя сессии разделены.

### 9. Операции счёта

```bash
php <skill-dir>/scripts/operations.php --account 1234567890 --from 2026-01-01
php <skill-dir>/scripts/operations.php --account 1234567890 --ticker SBER --state executed
```

| Опция | Описание | Значения | По умолчанию |
|-------|----------|----------|--------------|
| `--account` | Счёт | номер | — |
| `--from` / `--till` | Диапазон | `YYYY-MM-DD` | −30 дней / сегодня |
| `--ticker` | Фильтр по бумаге | тикер | все |
| `--state` | Состояние | `executed`, `canceled`, `progress` | все |

Результат шага: `operations[]` с `date`, `type` (`BUY`, `SELL`, `DIVIDEND`,
`TAX`, `SERVICE_FEE`, `INPUT`, `OUTPUT`…), `payment`, `price`, `quantity`,
`state` (`EXECUTED`, `CANCELED`, `PROGRESS`); `by_type` — счётчик по типам. До 1000 операций за запрос.

## Результат

stdout — JSON; ошибки — в stderr. Код выхода 0/1.
Что и где получаем: данные одного запроса в `accounts`, `positions`, `prices`,
`candles`, `bids`/`asks`, `events`, `fundamentals`, `days`, `operations`; файл
выгрузки — в `data/tinvest/{date}/`.

| Поле | Что значит |
|------|------------|
| `ok` | `true` — результат, `false` — отказ (в `error` причина) |
| `method` | Метод API — источник для отчёта |
| `fetched_at` | Время выборки, UTC |
| `error` | Причина отказа: 401 — токен, 429 — лимит 100 запросов/мин, 400 — аргумент |

## Правила для агента

- Зависимости: `composer install` в каталоге навыка один раз (ставит
  `prikotov/t-invest-core`). Кэш и лог библиотеки лежат во временном каталоге ОС
  (`TINVEST_CORE_WORKDIR`), в проекте и в каталоге навыка ничего не создаётся.
  Своего HTTP-клиента и allow-list у навыка нет — новые методы API добавлять
  в библиотеку, в навык — только обёртку.
- Только чтение. Заявки, стопы, переводы и отмены — не через этот навык и не
  через агента: человек торгует сам после явного решения.
- Тикер не угадывать: резолв через шаг 1; найденный тикер и название показать
  пользователю до разбора.
- Любая цифра в отчёте — с `method` и `fetched_at`. Время API — UTC; для
  сопоставления с МСК прибавляй 3 часа.
- 401 — не приговор токену: если рядом (до или после) шлюз отдавал пустые `404`
  на любой POST, это инцидент шлюза — перепроверить `check.php` после стабилизации
  и только потом говорить о токене. 429 — подождать минуту, не запускать скрипты
  пачкой. Пустой `404` от envoy — инцидент шлюза (ночь 04.12.2026, ~15 минут), не токен.
- Токен читать только через `TinvestClient::config()`. В shell не извлекать его
  `tr -d` с неэкранированными буквами: набор `'"'"'"' \r'` содержит `r` и удаляет
  каждую букву «r» из значения — токен молча становится недействительным.
- Номера счетов использовать открыто; токен — никогда не выводить и не
  записывать в заметки и отчёты.
- Действия при выходе за границы навыка: цены без токена и индексы —
  `moex-iss-core`; настроение инвесторов — `smartlab-core`, `tinvest-pulse-core`;
  отчётность эмитента в документах — `moex-site-core`, `cbr-core`; торговля —
  только руками Дмитрия.
