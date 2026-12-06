#!/usr/bin/env python3
"""Заменяет в фикстрах счёта данные живого портфеля синтетическими.

Фикстры accounts/portfolio/positions/operations записывались рабочим токеном и содержали
реальные счета, позиции и операции. Для публичного репозитория они пересобраны детерминированно:
шесть вымышленных инструментов (TEST1…TEST6), правдоподобные, но не реальные суммы.
Запуск: python3 tests/anonymize_fixtures.py
"""
import json
import uuid
from pathlib import Path

FX = Path(__file__).parent / 'fixtures'


def money(currency, units, nano=0):
    return {'currency': currency, 'units': str(units), 'nano': nano}


def quot(units, nano=0):
    return {'units': str(units), 'nano': nano}


def uid(seed):
    return str(uuid.uuid5(uuid.NAMESPACE_URL, 'tinvest-core/' + seed))


# тикер, тип, количество, средняя цена, текущая цена (руб.), лот
HOLDINGS = [
    ('TEST1', 'share', 600, 210.5, 245.0, 10),
    ('TEST2', 'share', 75, 6100.0, 5850.0, 1),
    ('TEST3', 'share', 1200, 78.4, 81.1, 10),
    ('TEST4', 'bond', 40, 980.0, 1005.3, 1),
    ('TEST5', 'share', 300, 145.0, 129.9, 10),
    ('TEST6', 'etf', 250, 18.6, 19.4, 100),
]
ACCOUNTS = [
    ('1000000001', 'Брокерский счёт', '2020-02-04T00:00:00Z'),
    ('1000000002', 'ИИС', '2021-09-13T00:00:00Z'),
]


def write(name, data):
    (FX / f'{name}.json').write_text(json.dumps(data, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')


def accounts():
    return {'accounts': [
        {'id': i, 'type': 'ACCOUNT_TYPE_TINKOFF', 'name': n, 'status': 'ACCOUNT_STATUS_OPEN',
         'openedDate': d, 'closedDate': '1970-01-01T00:00:00Z', 'accessLevel': 'ACCOUNT_ACCESS_LEVEL_READ_ONLY'}
        for i, n, d in ACCOUNTS
    ]}


def portfolio():
    positions = []
    for n, (t, kind, qty, avg, cur, lot) in enumerate(HOLDINGS, 1):
        value = cur * qty
        positions.append({
            'figi': f'BBG00000000{n}', 'instrumentType': kind, 'quantity': quot(qty),
            'averagePositionPrice': money('rub', int(avg), int(round((avg % 1) * 1e9))),
            'expectedYield': quot(int(value - avg * qty)),
            'currentNkd': money('rub', 0), 'currentPrice': money('rub', int(cur), int(round((cur % 1) * 1e9))),
            'averagePositionPricePt': money('rub', int(avg)), 'averagePositionPriceFifo': money('rub', int(avg)),
            'quantityLots': quot(qty // lot), 'blocked': False, 'blockedLots': quot(0),
            'positionUid': uid(f'pos-{t}'), 'instrumentUid': uid(f'ins-{t}'), 'varMargin': money('rub', 0),
            'varMarginSettled': money('rub', 0), 'expectedYieldFifo': quot(int(value - avg * qty)),
            'ticker': t, 'classCode': 'TQBR' if kind == 'share' else 'TQCB', 'dailyYield': money('rub', n * 37, 500000000),
        })
    by_kind = {k: sum(p['currentPrice']['units'] and int(p['currentPrice']['units']) * int(p['quantity']['units'])
                      for p in positions if p['instrumentType'] == k) for k in ('share', 'bond', 'etf')}
    total = sum(by_kind.values())
    return {
        'totalAmountShares': money('rub', by_kind['share']), 'totalAmountBonds': money('rub', by_kind['bond']),
        'totalAmountEtf': money('rub', by_kind['etf']), 'totalAmountCurrencies': money('rub', 250000),
        'totalAmountFutures': money('rub', 0), 'totalAmountOptions': money('rub', 0), 'totalAmountSp': money('rub', 0),
        'expectedYield': quot(sum(int(p['expectedYield']['units']) for p in positions)),
        'totalAmountPortfolio': money('rub', total + 250000), 'accountId': ACCOUNTS[0][0],
        'dailyYield': money('rub', 1110), 'dailyYieldRelative': quot(0, 80000000), 'virtualPositions': [],
        'positions': positions,
    }


def positions():
    return {
        'accountId': ACCOUNTS[0][0],
        'money': [money('rub', 250000, 0)],
        'blocked': [money('rub', 1500, 0)],
        'limitsLoadingInProgress': False, 'futures': [], 'options': [],
        'securities': [
            {'figi': f'BBG00000000{n}', 'blocked': 0, 'balance': str(qty), 'positionUid': uid(f'pos-{t}'),
             'instrumentUid': uid(f'ins-{t}'), 'ticker': t, 'classCode': 'TQBR' if kind == 'share' else 'TQCB',
             'exchangeBlocked': False, 'instrumentType': kind}
            for n, (t, kind, qty, avg, cur, lot) in enumerate(HOLDINGS, 1)
        ],
    }


def operations():
    ops = []

    def op(n, kind, day, payment, price, qty, ticker, extra=None):
        index = [h[0] for h in HOLDINGS].index(ticker) + 1
        with_instrument = price is not None
        row = {
            'id': uid(f'op-{n}'), 'parentOperationId': None, 'currency': 'rub', 'payment': money('rub', payment),
            'price': money('rub', int(price)) if price is not None else None, 'state': 'OPERATION_STATE_EXECUTED',
            'quantity': str(qty), 'quantityRest': '0', 'figi': f'BBG00000000{index}',
            'instrumentType': HOLDINGS[index - 1][1] if with_instrument else '',
            'date': f'2026-11-{day:02d}T10:{n:02d}:00.123456Z',
            'type': {'BUY': 'Покупка', 'SELL': 'Продажа', 'BROKER_FEE': 'Комиссия', 'DIVIDEND': 'Дивиденд', 'DIVIDEND_TAX': 'Налог'}[kind],
            'operationType': 'OPERATION_TYPE_' + kind, 'instrumentUid': uid(f'ins-{ticker}') if with_instrument else '',
            'assetUid': uid(f'asset-{ticker}'), 'positionUid': uid(f'pos-{ticker}') if with_instrument else '',
            'trades': [] if not with_instrument else [
                {'tradeId': uid(f'trade-{n}'), 'dateTime': f'2026-11-{day:02d}T10:{n:02d}:00.000000Z',
                 'quantity': str(qty), 'price': money('rub', int(price))}],
            'childOperations': [],
        }
        if extra:
            row.update(extra)
        ops.append(row)

    dividend = {'instrumentType': 'share', 'instrumentUid': uid('ins-TEST1'), 'positionUid': uid('pos-TEST1')}
    op(1, 'BUY', 3, -24500, 245.0, 100, 'TEST1')
    op(2, 'BROKER_FEE', 3, -196, None, 0, 'TEST1')
    op(3, 'SELL', 5, 58500, 5850.0, 10, 'TEST2')
    op(4, 'BROKER_FEE', 5, -468, None, 0, 'TEST2')
    op(5, 'DIVIDEND', 12, 7380, None, 0, 'TEST1', dividend)
    op(6, 'DIVIDEND_TAX', 12, -959, None, 0, 'TEST1', dividend)
    op(7, 'BUY', 18, -40550, 81.1, 500, 'TEST3', {'state': 'OPERATION_STATE_PROGRESS'})
    op(8, 'BUY', 25, -97000, 970.0, 100, 'TEST4')
    return {'operations': ops}


if __name__ == '__main__':
    write('accounts', accounts())
    write('portfolio', portfolio())
    write('positions', positions())
    write('operations', operations())
    print('fixed: accounts, portfolio, positions, operations — синтетические данные')
