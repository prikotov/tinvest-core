# AGENTS.md — для ИИ-агентов, разрабатывающих этот репозиторий

## Что это за проект

**tinvest-core** — навык для ИИ-агентов: чтение данных T-Invest API (счета,
портфель, цены, свечи, стакан, события, фундаментальные показатели, календарь,
операции) через REST-шлюз, только read-only.

Назначение файлов:

- `SKILL.md` — агенту-пользователю: когда применять, как действовать, что получится.
- `README.md` — человеку: зачем навык нужен, как установить и настроить.
- `AGENTS.md` — агенту-разработчику: архитектура, контракты вывода, правила разработки.
- `CHANGELOG.md` — история улучшений: проблема → решение.
- `references/api.md` — контракт методов и enum; статус живой проверки.
- `shared/bootstrap.php` — автозагрузка библиотеки и рабочий каталог.
- `shared/TinvestClient.php` — доступ к службам библиотеки (только чтение), DTO → JSON, отказы, CLI.
- `tests/anonymize_fixtures.py` — синтетические счётные фикстуры.

Навык опубликован: `package` в SKILL.md ведёт на `github.com/prikotov/tinvest-core`
(репозиторий пересоздан 06.12.2026 с чистой историей).

`hash` считает `scripts/hash.php` из skill-creator (нужна версия 0.1.5 и новее):
`vendor/`, `node_modules/` и `var/` в корне навыка в подсчёт не входят, остальное —
входит. Поэтому в каталоге навыка не должно появляться посторонних файлов, а рабочий
каталог библиотеки (кэш, лог) — временный каталог ОС.
Устанавливается симлинком в `.agents/skills/` проекта-потребителя; зависимости —
`composer install` в каталоге навыка.

## Архитектура

```
scripts/                 — check, accounts, portfolio, prices, candles, orderbook, search,
                           events, fundamentals, consensus, schedule, operations
shared/bootstrap.php     — токен/настройки из проекта; chdir во временный каталог; autoload
tests/run.php           — раннер + страж чистоты: файлы навыка до и после прогона совпадают
shared/TinvestClient.php — контейнер библиотеки, вызовы методов чтения, DTO → массивы, CLI
vendor/prikotov/t-invest-core — HTTP к шлюзу, разбор ответов, InstrumentRanker (площадка тикера)
                           (в hash навыка не входит — skill-creator ≥ 0.1.5)
references/api.md        — контракт методов и enum; ловушки API с датами проверки
tests/                   — scripts/cli.php (отказы), scripts/fixtures.php (сквозные через заглушку),
                           server.php (заглушка шлюза), record_fixtures.php, docs/skill-md.php
tests/fixtures/          — живые ответы рыночных методов; счётные — синтетические
```

Один клиент API на агента и приложения (`stocks2`): HTTP, разбор ответов и выбор
площадки у одноимённых тикеров живут в библиотеке `prikotov/t-invest-core`. Навык —
тонкая обёртка: разбор аргументов → служба библиотеки → DTO → массив навыка → `emit`.
Своего HTTP-клиента нет.

Контракт маппинга: на вход — DTO библиотеки, на выходе массивы с числами float и
датами `YYYY-MM-DD` / RFC3339 без долей секунды. Мапперы — чистые функции.

Контракт доступа: навык берёт из контейнера только `InstrumentsServiceComponent`,
`MarketDataServiceComponent`, `OperationsServiceComponent` (GetPortfolio, GetPositions,
GetOperations) и `UsersServiceComponent`. Службы заказа (`OrdersServiceComponent`,
`StopOrdersService`) в `shared/` не запрашиваются; новым кодом их не добавлять.

Контракт ошибок: `401` — токен (подсказка перевыпустить), `429` — лимит (ждать),
пустой `404` от envoy — инцидент шлюза (ждать, токен не трогать), `4xx` с телом —
аргумент (для `30003` — подсказка про прошедшие даты). Всё в `TinvestClient::call()`:
обёртка обязана выполнять запрос **внутри** `call()` — итерация генератора вне её
теряет разбор ошибок.

## Правила разработки

- Секреты — вне навыка. Токен читается из окружения, `.tinvest-core.config.json`
  или `.env.local` проекта; в фикстурах, тестах и документах — только заглушки.
- Новое наблюдение о поведении API (лимит, форма ошибки, nullable-поле, какой
  идентификатор ждёт метод) — проверь живьём, зафиксируй в `references/api.md` с
  датой и закрой тестом. Схема OpenAPI не истина: `GetAssetReports` ждёт UID, а не
  assetUid — видно только живьём.
- Счётные фикстуры (`accounts`, `portfolio`, `positions`, `operations`) — только
  синтетические (`tests/anonymize_fixtures.py`); живые данные счёта в репозиторий не записывать.
- PHP 8.4+, зависимости — composer. Новые методы API и правила разбора — в библиотеку
  (`~/MyProjects/TInvestSkills/t-invest-core`, база `main`), в навык — обёртка после слияния.
- Новый скрипт — отказы в `tests/scripts/cli.php` и сквозной прогон в
  `tests/scripts/fixtures.php` (заглушка `tests/server.php`, фикстура в `tests/fixtures/`).
- Офлайн-тесты (`php tests/run.php`) и `php -l` должны проходить до коммита.
- После правки SKILL.md пересчитай `hash` (`php <skill-dir>/scripts/hash.php --write`
  в skill-creator) и обнови `version`, `updated` и верхнюю запись CHANGELOG.
