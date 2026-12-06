<?php
/**
 * tinvest-core / общий слой: доступ к библиотеке prikotov/t-invest-core, контракт вывода, CLI-помощники.
 *
 * HTTP, разбор ответов и выбор площадки у одноимённых тикеров — в библиотеке
 * (vendor/prikotov/t-invest-core): один клиент API на агента и на приложения (stocks2).
 * Здесь только: токен и настройки, вызовы read-only методов, DTO → JSON навыка, отказы.
 */

declare(strict_types=1);

use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use Psr\Container\ContainerInterface;
use TInvest\Core\Component\TInvest\InstrumentsService\Dto\AssetReportEventDto;
use TInvest\Core\Component\TInvest\InstrumentsService\Dto\BondEventDto;
use TInvest\Core\Component\TInvest\InstrumentsService\Dto\CouponDto;
use TInvest\Core\Component\TInvest\InstrumentsService\Dto\DividendDto;
use TInvest\Core\Component\TInvest\InstrumentsService\Dto\FindInstrumentRequestDto;
use TInvest\Core\Component\TInvest\InstrumentsService\Dto\GetAssetFundamentalsRequestDto;
use TInvest\Core\Component\TInvest\InstrumentsService\Dto\GetAssetReportsRequestDto;
use TInvest\Core\Component\TInvest\InstrumentsService\Dto\GetBondCouponsRequestDto;
use TInvest\Core\Component\TInvest\InstrumentsService\Dto\GetBondEventsRequestDto;
use TInvest\Core\Component\TInvest\InstrumentsService\Dto\InstrumentDto;
use TInvest\Core\Component\TInvest\InstrumentsService\Dto\InstrumentShortDto;
use TInvest\Core\Component\TInvest\InstrumentsService\Dto\TradingScheduleRequestDto;
use TInvest\Core\Component\TInvest\InstrumentsService\InstrumentsServiceComponent;
use TInvest\Core\Component\TInvest\InstrumentsService\Request\GetDividendsRequestDto;
use TInvest\Core\Component\TInvest\MarketDataService\Dto\GetCandlesRequestDto;
use TInvest\Core\Component\TInvest\MarketDataService\Dto\GetLastPricesRequestDto;
use TInvest\Core\Component\TInvest\MarketDataService\Dto\GetOrderBookRequestDto;
use TInvest\Core\Component\TInvest\MarketDataService\Enum\CandleIntervalEnum;
use TInvest\Core\Component\TInvest\MarketDataService\Exception\TInvestBrokerException;
use TInvest\Core\Component\TInvest\MarketDataService\MarketDataServiceComponent;
use TInvest\Core\Component\TInvest\OperationsService\Dto\GetOperationsRequestDto;
use TInvest\Core\Component\TInvest\OperationsService\Dto\PortfolioPositionDto;
use TInvest\Core\Component\TInvest\OperationsService\Enum\OperationStateEnum;
use TInvest\Core\Component\TInvest\OperationsService\OperationsServiceComponent;
use TInvest\Core\Component\TInvest\Shared\Dto\MoneyDto;
use TInvest\Core\Component\TInvest\UsersService\UsersServiceComponent;
use TInvest\Core\Service\Instruments\InstrumentRanker;

final class TinvestClient
{
    public const CONFIG_FILE = '.tinvest-core.config.json';
    public const ENV_FILE = '.env.local';
    /** Имя метода API → имя интервала API (CANDLE_INTERVAL_*). */
    public const INTERVALS = [
        '1min' => CandleIntervalEnum::ONE_MIN, '5min' => CandleIntervalEnum::FIVE_MIN, '15min' => CandleIntervalEnum::FIFTEEN_MIN,
        '1h' => CandleIntervalEnum::HOUR, 'day' => CandleIntervalEnum::DAY, 'week' => CandleIntervalEnum::WEEK, 'month' => CandleIntervalEnum::MONTH,
    ];
    /** Лимит шлюза: 100 запросов в минуту на токен (заголовок x-ratelimit-limit). */
    public const RATE_LIMIT_PER_MIN = 100;

    private static ?ContainerInterface $container = null;
    private static ?InstrumentRanker $ranker = null;

    // ------------------------------------------------------------------
    // Конфигурация и секреты
    // ------------------------------------------------------------------

    /** Каталог проекта: задаёт bootstrap до смены каталога на каталог навыка. */
    public static function projectDir(): string
    {
        return defined('TINVEST_CORE_PROJECT_DIR') ? TINVEST_CORE_PROJECT_DIR : (getcwd() ?: '.');
    }

    /** Значение ключа: переменная окружения → .tinvest-core.config.json → .env.local проекта. */
    public static function config(string $key): ?string
    {
        $v = getenv($key);
        if (is_string($v) && $v !== '') {
            return $v;
        }
        $dir = self::projectDir();
        $cfg = $dir . '/' . self::CONFIG_FILE;
        if (is_file($cfg)) {
            $json = json_decode((string)file_get_contents($cfg), true);
            if (is_array($json) && isset($json[$key]) && is_scalar($json[$key]) && (string)$json[$key] !== '') {
                return (string)$json[$key];
            }
        }
        $env = $dir . '/' . self::ENV_FILE;
        if (is_file($env)) {
            foreach (file($env, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $val] = explode('=', $line, 2);
                if (trim($k) === $key) {
                    $val = trim($val);
                    return preg_match('~^(["\'])(.*)\1$~', $val, $m) ? $m[2] : $val;
                }
            }
        }
        return null;
    }

    /** Токен: без него отказ с инструкцией. */
    public static function token(): string
    {
        $t = self::config('TINVEST_TOKEN');
        if ($t === null || $t === '') {
            self::fail('нет токена T-Invest: задай TINVEST_TOKEN в окружении, в .tinvest-core.config.json или в .env.local проекта', [
                'hint' => 'токен read-only выпускается в кабинете Т-Инвестиций; номер счёта — TINVEST_ACCOUNT_ID (не секрет)',
            ]);
        }
        return $t;
    }

    /** Переменная для контейнера библиотеки: getenv + $_ENV (Dotenv не перезаписывает заданное). */
    private static function putEnv(string $key, ?string $value): void
    {
        if ($value === null || $value === '') {
            return;
        }
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    // ------------------------------------------------------------------
    // Библиотека
    // ------------------------------------------------------------------

    /** Контейнер библиотеки (один на запуск). Токен и базовый URL — из настроек навыка. */
    public static function container(): ContainerInterface
    {
        if (self::$container !== null) {
            return self::$container;
        }
        if (!defined('TINVEST_CORE_PROJECT_DIR')) {
            self::fail('bootstrap.php не подключён: require shared/bootstrap.php');
        }
        self::putEnv('TINVEST_TOKEN', self::token());
        self::putEnv('TINVEST_BASE_URL', self::config('TINVEST_BASE_URL'));
        self::$container = require dirname(__DIR__) . '/vendor/prikotov/t-invest-core/config/container.php';
        return self::$container;
    }

    public static function instruments(): InstrumentsServiceComponent
    {
        // по конкретному классу: алиасы интерфейсов контейнер делает закрытыми
        return self::container()->get(InstrumentsServiceComponent::class);
    }

    public static function market(): MarketDataServiceComponent
    {
        return self::container()->get(MarketDataServiceComponent::class);
    }

    public static function operations(): OperationsServiceComponent
    {
        return self::container()->get(OperationsServiceComponent::class);
    }

    /**
     * Вызов read-only метода с единым разбором ошибок: 401, 429, пустой 404 от шлюза, ответы брокера.
     *
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    public static function call(string $method, callable $fn): mixed
    {
        try {
            return $fn();
        } catch (TInvestBrokerException $e) {
            // Ответ брокера с кодом: {"code": …, "description": …, "message": …}
            $code = (string)$e->brokerCode;
            self::fail("T-Invest: код {$code} — {$e->description}" . ($e->brokerMessage !== '' ? " [{$e->brokerMessage}]" : '') . " — {$method}", [
                'method' => $method,
                'hint' => $code === '16' ? 'токен недействителен: выпустить read-only в кабинете Т-Инвестиций и обновить .env.local' : null,
            ]);
        } catch (BadResponseException $e) {
            $response = $e->getResponse();
            $status = $response->getStatusCode();
            $body = (string)$response->getBody();
            $json = json_decode($body, true);
            $msg = is_array($json) && is_string($json['message'] ?? null) ? $json['message'] : '';
            $desc = is_array($json) && is_string($json['description'] ?? null) ? $json['description'] : '';
            $code = is_array($json) ? ($json['code'] ?? null) : null;
            if ($status === 404 && trim($body) === '') {
                self::fail("T-Invest: HTTP 404 с пустым телом — REST-шлюз недоступен (не токен) — {$method}", [
                    'method' => $method,
                    'hint' => 'шлюз T-Invest недоступен (пустой 404 от envoy на любой POST) — это не токен; повторить через 10–30 минут',
                ]);
            }
            $extra = ['method' => $method, 'http_status' => $status];
            if ($status === 401 || $code === 16 || $code === '16') {
                $extra['hint'] = 'токен отсутствует или недействителен: выпустить read-only в кабинете Т-Инвестиций и обновить .env.local';
            } elseif ($status === 429) {
                $extra['hint'] = 'превышен лимит ' . self::RATE_LIMIT_PER_MIN . ' запросов/мин — подождать минуту';
            } elseif ($code === 30003 || $code === '30003') {
                $extra['hint'] = 'TradingSchedules не отдаёт прошедшие даты: --from не раньше сегодня';
            }
            self::fail("T-Invest: HTTP {$status}" . ($msg !== '' ? " — {$msg}" : '') . ($desc !== '' ? " [{$desc}]" : '') . " — {$method}", $extra);
        } catch (ConnectException $e) {
            self::fail("T-Invest: шлюз недоступен — {$method}: " . $e->getMessage(), ['method' => $method, 'hint' => 'проверить сеть и TINVEST_BASE_URL']);
        } catch (RuntimeException $e) {
            // Транспортные и разборные ошибки библиотеки (Guzzle, GetCandles и др.)
            self::fail("T-Invest: " . $e->getMessage() . " — {$method}", ['method' => $method]);
        }
    }

    // ------------------------------------------------------------------
    // Инструменты
    // ------------------------------------------------------------------

    private static function ranker(): InstrumentRanker
    {
        return self::$ranker ??= new InstrumentRanker();
    }

    /** Карточка инструмента для вывода навыка. */
    public static function instrument(InstrumentDto $ins): array
    {
        return [
            'figi' => $ins->figi !== '' ? $ins->figi : null,
            'ticker' => $ins->ticker !== '' ? $ins->ticker : null,
            'class_code' => $ins->classCode !== '' ? $ins->classCode : null,
            'isin' => $ins->isin,
            'uid' => $ins->uid !== '' ? $ins->uid : null,
            'asset_uid' => $ins->assetUid !== '' ? $ins->assetUid : null,
            'name' => $ins->name,
            'lot' => $ins->lot,
            'currency' => $ins->currency,
            'exchange' => self::enum($ins->realExchange),
            'instrument_type' => self::enum($ins->instrumentType),
            'min_price_increment' => $ins->minPriceIncrement?->value,
            'buy_available' => $ins->buyAvailableFlag,
            'sell_available' => $ins->sellAvailableFlag,
            'short_enabled' => $ins->shortEnabledFlag,
            'for_qual_investor' => $ins->forQualInvestorFlag,
            'trading_status' => self::enum($ins->tradingStatus),
        ];
    }

    /** Строка поиска FindInstrument после ранжирования библиотекой. */
    public static function candidate(InstrumentShortDto $c, int $rank, string $match): array
    {
        return [
            'rank' => $rank,
            'match' => $match,
            'ticker' => $c->ticker !== '' ? $c->ticker : null,
            'name' => $c->name,
            'isin' => $c->isin,
            'figi' => $c->figi,
            'uid' => $c->uid !== '' ? $c->uid : null,
            'class_code' => $c->classCode !== '' ? $c->classCode : null,
            'instrument_type' => self::enum($c->instrumentType),
            'lot' => $c->lot,
            'api_trade_available' => $c->apiTradeAvailableFlag,
            'for_qual_investor' => $c->forQualInvestorFlag,
        ];
    }

    /** FindInstrument + ранжирование: точный тикер/ISIN → начало тикера → вхождение в имя. */
    public static function search(string $query, ?string $type = null, bool $tradedOnly = false): array
    {
        $kind = $type === null ? 'INSTRUMENT_TYPE_UNSPECIFIED' : 'INSTRUMENT_TYPE_' . strtoupper($type);
        $rows = self::call('InstrumentsService/FindInstrument', static fn(): array => self::instruments()->findInstrument(
            new FindInstrumentRequestDto($query, $kind, false),
        )->instruments);
        $ranked = array_map(
            static fn(array $r): array => self::candidate($r['instrument'], $r['rank'], $r['match']),
            self::ranker()->rank($rows, $query),
        );
        if ($type !== null) {
            $ranked = array_values(array_filter($ranked, static fn(array $c): bool => strcasecmp((string)$c['instrument_type'], $type) === 0));
        }
        if ($tradedOnly) {
            $ranked = array_values(array_filter($ranked, static fn(array $c): bool => $c['api_trade_available']));
        }
        return ['fetched' => count($rows), 'results' => $ranked];
    }

    private static function byId(string $type, ?string $class, string $id): array
    {
        $ins = self::call('InstrumentsService/GetInstrumentBy', static fn(): InstrumentDto => self::instruments()->getInstrumentBy($id, $type, $class));
        $card = self::instrument($ins);
        return ['instrument' => $card, 'instrument_id' => $card['uid'] ?? $card['figi']];
    }

    private static function bySearch(InstrumentShortDto $best): array
    {
        return self::byId('INSTRUMENT_ID_TYPE_UID', null, $best->uid);
    }

    /** Инструмент по --ticker [--class], --figi, --uid или --isin: карточка + идентификатор для запросов. */
    public static function resolve(array $opt, string $usage): array
    {
        $figi = self::optString($opt, 'figi');
        if ($figi !== null) {
            return self::byId('INSTRUMENT_ID_TYPE_FIGI', null, self::ident($figi, 'figi'));
        }
        $uid = self::optString($opt, 'uid');
        if ($uid !== null) {
            return self::byId('INSTRUMENT_ID_TYPE_UID', null, self::ident($uid, 'uid'));
        }
        $isin = self::optString($opt, 'isin');
        if ($isin !== null) {
            $isin = self::ident($isin, 'isin');
            $rows = self::call('InstrumentsService/FindInstrument', static fn(): array => self::instruments()->findInstrument(
                new FindInstrumentRequestDto($isin, 'INSTRUMENT_TYPE_UNSPECIFIED', false),
            )->instruments);
            $best = self::ranker()->bestByIsin($rows, $isin);
            if ($best === null) {
                self::fail("T-Invest: точное совпадение не найдено: «{$isin}»", ['hint' => 'поиск: php <skill-dir>/scripts/search.php --query …']);
            }
            return self::bySearch($best);
        }
        $ticker = self::optString($opt, 'ticker');
        if ($ticker === null) {
            self::fail('нужен --ticker (с --class или без), --figi, --uid или --isin', ['usage' => $usage]);
        }
        $ticker = self::ident($ticker, 'ticker');
        $class = self::optString($opt, 'class');
        if ($class !== null) {
            return self::byId('INSTRUMENT_ID_TYPE_TICKER', self::ident($class, 'class'), $ticker);
        }
        // Без --class: среди одноимённых инструментов основная площадка (правило InstrumentRanker)
        $rows = self::call('InstrumentsService/FindInstrument', static fn(): array => self::instruments()->findInstrument(
            new FindInstrumentRequestDto($ticker, 'INSTRUMENT_TYPE_UNSPECIFIED', false),
        )->instruments);
        $best = self::ranker()->bestByTicker($rows, $ticker);
        if ($best === null) {
            self::fail("T-Invest: точное совпадение не найдено: «{$ticker}»", [
                'hint' => 'поиск: php <skill-dir>/scripts/search.php --query …',
                'candidates' => array_map(
                    static fn(array $r): array => self::candidate($r['instrument'], $r['rank'], $r['match']),
                    array_slice(self::ranker()->rank($rows, $ticker), 0, 5),
                ),
            ]);
        }
        return self::bySearch($best);
    }

    // ------------------------------------------------------------------
    // Счета
    // ------------------------------------------------------------------

    public static function accounts(): array
    {
        $out = [];
        foreach (self::call('UsersService/GetAccounts', static fn(): array => iterator_to_array(self::container()->get(UsersServiceComponent::class)->getAccounts())) as $a) {
            $out[] = [
                'id' => $a->id,
                'name' => $a->name,
                'type' => self::enum($a->type),
                'status' => self::enum($a->status),
                'access_level' => self::enum($a->accessLevel),
                'opened_date' => self::day($a->openedDate),
            ];
        }
        return $out;
    }

    /** Счёт из --account или TINVEST_ACCOUNT_ID; без них — единственный счёт токена. */
    public static function accountId(array $opt, string $usage): string
    {
        $a = self::optString($opt, 'account') ?? self::config('TINVEST_ACCOUNT_ID');
        if ($a !== null && $a !== '') {
            $a = self::ident($a, 'account');
            self::setAccount($a);
            return $a;
        }
        $accounts = self::accounts();
        if (count($accounts) === 1) {
            $a = (string)$accounts[0]['id'];
            self::setAccount($a);
            return $a;
        }
        self::fail('не задан счёт: укажи --account или TINVEST_ACCOUNT_ID', ['usage' => $usage, 'accounts' => $accounts]);
    }

    /** Счёт для OperationsService библиотеки: параметр контейнера читается при создании службы. */
    private static function setAccount(string $account): void
    {
        self::putEnv('TINVEST_ACCOUNT_ID', $account);
    }

    // ------------------------------------------------------------------
    // DTO → JSON навыка
    // ------------------------------------------------------------------

    public static function money(?MoneyDto $m): ?array
    {
        return $m === null ? null : ['value' => $m->value, 'currency' => $m->currency];
    }

    /** Дата API → 'YYYY-MM-DD' (UTC) или null. */
    public static function day(?DateTimeInterface $d): ?string
    {
        return $d === null ? null : $d->format('Y-m-d');
    }

    /** Время API → RFC3339 без долей секунды или null. */
    public static function ts(?DateTimeInterface $d): ?string
    {
        return $d === null ? null : $d->format('Y-m-d\TH:i:s\Z');
    }

    /** 'YYYY-MM-DD' → 'YYYY-MM-DDT00:00:00Z' / 'T23:59:59Z'. */
    public static function utc(string $date, bool $endOfDay = false): string
    {
        return $date . ($endOfDay ? 'T23:59:59Z' : 'T00:00:00Z');
    }

    public static function mapCandles(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $c) {
            $out[] = [
                'time' => self::ts($c->time), 'day' => self::day($c->time),
                'open' => $c->open->value, 'high' => $c->high->value, 'low' => $c->low->value, 'close' => $c->close->value,
                'volume' => $c->volume, 'is_complete' => $c->isComplete,
            ];
        }
        return $out;
    }

    /** @param array<string, array<string, mixed>> $resolved карточки по uid */
    public static function mapPrices(iterable $rows, array $resolved = []): array
    {
        $out = [];
        foreach ($rows as $lp) {
            $ins = $resolved[$lp->instrumentUid] ?? [];
            $out[] = [
                'ticker' => $ins['ticker'] ?? ($lp->ticker !== '' ? $lp->ticker : null),
                'class_code' => $ins['class_code'] ?? ($lp->classCode !== '' ? $lp->classCode : null),
                'figi' => $lp->figi !== '' ? $lp->figi : null,
                'price' => $lp->price?->value,
                'currency' => $ins['currency'] ?? null,
                'time' => self::ts($lp->time),
            ];
        }
        usort($out, static fn(array $a, array $b): int => strcmp((string)$a['ticker'], (string)$b['ticker']));
        return $out;
    }

    /** @param array<array-key, array{price: float, quantity: int}> $orders */
    private static function orders(array $orders): array
    {
        return array_map(static fn($o): array => ['price' => $o->price, 'quantity' => $o->quantity], $orders);
    }

    public static function spread(?float $bestBid, ?float $bestAsk): array
    {
        $both = $bestBid !== null && $bestAsk !== null;
        return [
            'best_bid' => $bestBid,
            'best_ask' => $bestAsk,
            'spread' => $both ? round($bestAsk - $bestBid, 4) : null,
            'spread_pct' => $both && $bestBid > 0 ? round(($bestAsk / $bestBid - 1) * 100, 4) : null,
        ];
    }

    /** @param iterable<PortfolioPositionDto> $positions
     * @param array<string, array{value: float, currency: string}|null> $totals */
    public static function mapPortfolio(iterable $positions, array $totals, ?float $expectedYield, ?MoneyDto $dailyYield, ?float $dailyYieldRelative, ?string $filter = null): array
    {
        $out = [];
        $total = 0.0;
        foreach ($positions as $p) {
            $ticker = $p->ticker !== '' ? $p->ticker : null;
            if ($filter !== null && strcasecmp((string)$ticker, $filter) !== 0) {
                continue;
            }
            $qty = $p->quantity->value;
            $avg = self::money($p->averagePositionPrice);
            $cur = self::money($p->currentPrice);
            $exp = $p->expectedYield->value;
            $value = $cur !== null ? $cur['value'] * $qty : null;
            if ($value !== null) {
                $total += $value;
            }
            $out[] = [
                'ticker' => $ticker, 'figi' => $p->figi, 'instrument_type' => $p->instrumentType, 'instrument_uid' => $p->instrumentUid,
                'quantity' => $qty, 'quantity_lots' => $p->quantityLots->value, 'blocked' => $p->blocked,
                'average_price' => $avg, 'current_price' => $cur, 'expected_yield' => $exp,
                'expected_yield_pct' => $avg !== null && $avg['value'] > 0 && $qty > 0 ? round($exp / ($avg['value'] * $qty) * 100, 4) : null,
                'value' => $value, 'currency' => $cur['currency'] ?? null,
            ];
        }
        usort($out, static fn(array $a, array $b): int => ($b['value'] ?? 0) <=> ($a['value'] ?? 0));
        return [
            'count' => count($out),
            'expected_yield' => $expectedYield,
            'daily_yield' => self::money($dailyYield),
            'daily_yield_relative' => $dailyYieldRelative,
            'totals' => $totals,
            'positions_value_sum' => round($total, 2),
            'positions' => $out,
        ];
    }

    /** Enum библиотеки (BackedEnum) или строка API → короткое имя без префикса. */
    public static function apiEnum(mixed $v): ?string
    {
        if ($v instanceof \BackedEnum) {
            $v = $v->value;
        }
        return self::enum($v);
    }

    /** Значение enum API без префикса и без _UNSPECIFIED: REAL_EXCHANGE_MOEX → MOEX. */
    public static function enum(mixed $v): ?string
    {
        if (!is_string($v) || $v === '' || str_ends_with($v, '_UNSPECIFIED')) {
            return null;
        }
        return preg_replace('~^(?:[A-Z_]*?_)?(TYPE|STATUS|STATE|INTERVAL|EXCHANGE|COUPON|RECOMMENDATION|PRICE)_~', '', $v);
    }

    // ------------------------------------------------------------------
    // CLI
    // ------------------------------------------------------------------

    public static function nowUtc(): string
    {
        return gmdate('Y-m-d H:i:s') . ' UTC';
    }

    /** @return array{0: list<string>, 1: array<string, string|true>} */
    public static function argv(array $argv, array $flags = []): array
    {
        $opt = [];
        $pos = [];
        $n = count($argv);
        for ($i = 1; $i < $n; $i++) {
            $a = $argv[$i];
            if (str_starts_with($a, '--')) {
                $k = substr($a, 2);
                if (in_array($k, $flags, true)) {
                    $opt[$k] = true;
                    continue;
                }
                if (str_contains($k, '=')) {
                    [$k, $v] = explode('=', $k, 2);
                    $opt[$k] = $v;
                    continue;
                }
                $next = $argv[$i + 1] ?? '';
                $opt[$k] = str_starts_with((string)$next, '--') ? '' : $next;
                if ($opt[$k] !== '') {
                    $i++;
                }
            } else {
                $pos[] = $a;
            }
        }
        return [$pos, $opt];
    }

    public static function optString(array $opt, string $key): ?string
    {
        $v = $opt[$key] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    public static function optFlag(array $opt, string $key): bool
    {
        return ($opt[$key] ?? false) === true;
    }

    public static function optInt(array $opt, string $key, int $min, ?int $default = null, ?int $max = null): ?int
    {
        $v = self::optString($opt, $key);
        if ($v === null) {
            return $default;
        }
        $range = $max === null ? "целое ≥ {$min}" : "целое {$min}…{$max}";
        if (preg_match('~^-?\d+$~', $v) !== 1 || (int)$v < $min || ($max !== null && (int)$v > $max)) {
            self::fail("--{$key}: ожидалось {$range}, получено «{$v}»");
        }
        return (int)$v;
    }

    public static function optDate(array $opt, string $key, ?string $default = null): ?string
    {
        $v = self::optString($opt, $key);
        if ($v === null) {
            return $default;
        }
        $d = DateTime::createFromFormat('!Y-m-d', $v);
        if ($d === false || $d->format('Y-m-d') !== $v) {
            self::fail("--{$key}: ожидалась дата YYYY-MM-DD, получено «{$v}»");
        }
        return $v;
    }

    public static function requireOpt(array $opt, string $key, string $usage): string
    {
        $v = self::optString($opt, $key);
        if ($v === null) {
            self::fail("нужна опция --{$key}", ['usage' => $usage]);
        }
        return $v;
    }

    public static function ident(string $v, string $key): string
    {
        if (preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$~', $v) !== 1) {
            self::fail("--{$key}: ожидался идентификатор вида SBER, BBG004730N88 или UID, получено «{$v}»");
        }
        return $v;
    }

    /** @return array{0: string, 1: string} */
    public static function range(array $opt, string $defaultFrom, string $defaultTill): array
    {
        $from = self::optDate($opt, 'from', $defaultFrom);
        $till = self::optDate($opt, 'till', $defaultTill);
        if ($from > $till) {
            self::fail("--from ({$from}) позже --till ({$till})");
        }
        return [$from, $till];
    }

    public static function emit(array $json, int $exit = 0): never
    {
        echo json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
        exit($exit);
    }

    public static function fail(string $error, array $extra = [], int $exit = 1): never
    {
        fwrite(STDERR, 'error: ' . $error . "\n");
        self::emit(['ok' => false, 'error' => $error] + $extra, $exit);
    }

    public static function envelope(string $method, string $operation): array
    {
        return [
            'ok' => true,
            'source' => 'tinvest',
            'operation' => $operation,
            'method' => $method,
            'fetched_at' => self::nowUtc(),
        ];
    }

    // ------------------------------------------------------------------
    // Запросы к библиотеке (строят DTO из опций навыка)
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $opt */
    public static function getCandles(string $instrumentId, string $interval, string $from, string $till): array
    {
        return self::mapCandles(self::call('MarketDataService/GetCandles', static fn(): array => self::market()->getCandles(
            new GetCandlesRequestDto($instrumentId, new DateTimeImmutable(self::utc($from)), new DateTimeImmutable(self::utc($till, true)), self::INTERVALS[$interval]),
        )->candles));
    }

    /** @param list<string> $ids */
    public static function getLastPrices(array $ids): array
    {
        return self::call('MarketDataService/GetLastPrices', static fn(): array => self::market()->getLastPrices(
            new GetLastPricesRequestDto($ids),
        )->lastPrices);
    }

    /** @return array{bids: array, asks: array, spread: array<string, mixed>, …} */
    public static function getOrderBook(string $instrumentId, int $depth): array
    {
        $r = self::call('MarketDataService/GetOrderBook', static fn(): \TInvest\Core\Component\TInvest\MarketDataService\Dto\GetOrderBookResponseDto => self::market()->getOrderBook(
            new GetOrderBookRequestDto($instrumentId, $depth),
        ));
        $bids = self::orders($r->bids);
        $asks = self::orders($r->asks);
        return [
            'depth' => $depth,
            'last_price' => $r->lastPrice,
            'close_price' => $r->closePrice,
            'limit_up' => $r->limitUp,
            'limit_down' => $r->limitDown,
        ] + self::spread($bids[0]['price'] ?? null, $asks[0]['price'] ?? null) + [
            'orderbook_ts' => self::ts($r->orderbookTs),
            'last_price_ts' => self::ts($r->lastPriceTs),
            'bids' => $bids,
            'asks' => $asks,
        ];
    }

    /** @return array<string, array<string, mixed>> события вида $kind, отсортированные по первой дате */
    public static function getEvents(string $kind, string $instrumentId, ?string $figi, string $from, string $till): array
    {
        $fromDate = new DateTimeImmutable(self::utc($from));
        $tillDate = new DateTimeImmutable(self::utc($till, true));
        $events = match ($kind) {
            'dividends' => array_map(static fn(DividendDto $e): array => [
                'declared_date' => self::day($e->declaredDate), 'last_buy_date' => self::day($e->lastBuyDate),
                'record_date' => self::day($e->recordDate), 'payment_date' => self::day($e->paymentDate),
                'dividend_net' => self::money($e->dividendNet), 'close_price' => self::money($e->closePrice),
                'yield_value' => $e->yieldValue?->value, 'regularity' => $e->regularity, 'dividend_type' => $e->dividendType,
            ], self::call('InstrumentsService/GetDividends', static fn(): array => iterator_to_array(self::instruments()->getDividends(
                // библиотека шлёт поле figi: GetDividends ждёт FIGI (с UID — 400, code 3)
                new GetDividendsRequestDto($figi ?? self::fail('GetDividends: у инструмента нет FIGI', ['instrument' => $instrumentId]), $fromDate, $tillDate),
            )))),
            'coupons' => array_map(static fn(CouponDto $e): array => [
                'coupon_date' => self::day($e->couponDate), 'fix_date' => self::day($e->fixDate),
                'pay_one_bond' => self::money($e->payOneBond), 'coupon_number' => $e->couponNumber,
                'coupon_type' => self::enum($e->couponType), 'coupon_period_days' => $e->couponPeriod,
            ], self::call('InstrumentsService/GetBondCoupons', static fn(): array => iterator_to_array(self::instruments()->getBondCoupons(
                new GetBondCouponsRequestDto($instrumentId, $fromDate, $tillDate),
            )))),
            'bond-events' => array_map(static fn(BondEventDto $e): array => [
                'event_date' => self::day($e->eventDate), 'event_type' => self::enum($e->eventType),
                'fix_date' => self::day($e->fixDate), 'pay_date' => self::day($e->payDate),
                'pay_one_bond' => self::money($e->payOneBond), 'event_number' => $e->eventNumber,
                'coupon_period_days' => $e->couponPeriod,
            ], self::call('InstrumentsService/GetBondEvents', static fn(): array => iterator_to_array(self::instruments()->getBondEvents(
                new GetBondEventsRequestDto($instrumentId, null, $fromDate, $tillDate),
            )))),
            'reports' => array_map(static fn(AssetReportEventDto $e): array => [
                'report_date' => self::day($e->reportDate), 'period_year' => $e->periodYear,
                'period_num' => $e->periodNum, 'period_type' => self::enum($e->periodType),
                'created_at' => self::ts($e->createdAt),
            ], self::call('InstrumentsService/GetAssetReports', static fn(): array => iterator_to_array(self::instruments()->getAssetReports(
                // GetAssetReports ждёт UID или FIGI инструмента, не assetUid (с assetUid — 404, проверено 2026-12-04)
                new GetAssetReportsRequestDto($instrumentId, $fromDate, $tillDate),
            )))),
            default => throw new InvalidArgumentException("getEvents: неизвестный kind «{$kind}»"),
        };
        usort($events, static fn(array $a, array $b): int => strcmp((string)(array_values($a)[0] ?? ''), (string)(array_values($b)[0] ?? '')));
        return $events;
    }

    /** Числовые показатели актива + assetUid и валюта. */
    public static function getFundamentals(string $assetUid): array
    {
        $rows = self::call('InstrumentsService/GetAssetFundamentals', static fn(): array => self::instruments()->getAssetFundamentals(
            new GetAssetFundamentalsRequestDto([$assetUid]),
        )->fundamentals);
        $f = $rows[0] ?? null;
        if ($f === null) {
            return [];
        }
        return array_filter(get_object_vars($f), static fn(mixed $v, string $k): bool => is_numeric($v) || in_array($k, ['assetUid', 'currency'], true), ARRAY_FILTER_USE_BOTH);
    }

    /** Консенсус аналитиков по assetUid или null — актива нет в списке (покрытие неполное). */
    public static function getConsensus(string $assetUid): ?array
    {
        foreach (self::call('InstrumentsService/GetConsensusForecasts', static fn(): array => self::instruments()->getConsensusForecasts()->items) as $it) {
            if ($it->assetUid !== $assetUid) {
                continue;
            }
            $buy = $it->totalBuyRecommend;
            $hold = $it->totalHoldRecommend;
            $sell = $it->totalSellRecommend;
            return [
                'asset_uid' => $assetUid,
                'currency' => $it->currency,
                'best_target_price' => $it->bestTargetPrice?->value,
                'best_target_low' => $it->bestTargetLow?->value,
                'best_target_high' => $it->bestTargetHigh?->value,
                'buy' => $buy, 'hold' => $hold, 'sell' => $sell, 'total' => $buy + $hold + $sell,
                'consensus' => self::enum($it->consensus),
                'prognosis_date' => self::day($it->prognosisDate),
                'created_at' => self::ts($it->createdAt),
            ];
        }
        return null;
    }

    /** Торговый календарь биржи за период. */
    public static function getSchedule(string $exchange, string $from, string $till): array
    {
        $r = self::call('InstrumentsService/TradingSchedules', static fn(): \TInvest\Core\Component\TInvest\InstrumentsService\Dto\TradingScheduleDto => self::instruments()->getTradingSchedule(
            new TradingScheduleRequestDto($exchange, self::utc($from), self::utc($till, true)),
        ));
        $days = [];
        foreach ($r->days as $d) {
            $days[] = [
                'date' => self::day($d->date), 'is_trading_day' => $d->isTradingDay,
                'start_time' => self::ts($d->startTime), 'end_time' => self::ts($d->endTime),
                'opening_auction_start' => self::ts($d->openingAuctionStartTime), 'closing_auction_end' => self::ts($d->closingAuctionEndTime),
                'evening_start' => self::ts($d->eveningSessionStart), 'evening_end' => self::ts($d->eveningSessionEnd),
                'clearing_start' => self::ts($d->clearingStart), 'clearing_end' => self::ts($d->clearingEnd),
                'premarket_start' => self::ts($d->premarketStartTime), 'premarket_end' => self::ts($d->premarketEndTime),
                'holiday_name' => $d->holidayName,
            ];
        }
        usort($days, static fn(array $a, array $b): int => strcmp((string)$a['date'], (string)$b['date']));
        $next = null;
        $today = gmdate('Y-m-d');
        foreach ($days as $d) {
            if ($d['is_trading_day'] && (string)$d['date'] >= $today) {
                $next = $d;
                break;
            }
        }
        return ['from' => $from, 'till' => $till, 'trading_days' => count(array_filter($days, static fn(array $d): bool => $d['is_trading_day'])), 'next_trading_day' => $next, 'days' => $days];
    }

    /** Операции счёта за период; state — executed|canceled|progress. */
    public static function getOperations(string $from, string $till, ?string $state, ?string $figi): array
    {
        $stateEnum = $state === null ? null : constant(OperationStateEnum::class . '::' . strtoupper($state));
        $rows = self::call('OperationsService/GetOperations', static fn(): array => self::operations()->getOperations(
            new GetOperationsRequestDto(new DateTimeImmutable(self::utc($from)), new DateTimeImmutable(self::utc($till, true)), $stateEnum, $figi),
        )->operations);
        $ops = [];
        $byType = [];
        foreach ($rows as $o) {
            $type = self::apiEnum($o->operationType) ?? $o->type;
            $byType[$type] = ($byType[$type] ?? 0) + 1;
            $ops[] = [
                'id' => $o->id, 'date' => self::ts($o->date), 'day' => self::day($o->date), 'type' => $type,
                'state' => self::apiEnum($o->state), 'payment' => self::money($o->payment), 'price' => self::money($o->price),
                'quantity' => $o->quantity, 'figi' => $o->figi, 'instrument_uid' => $o->instrumentUid, 'instrument_type' => $o->instrumentType,
            ];
        }
        return ['count' => count($ops), 'by_type' => $byType, 'operations' => $ops];
    }
}
