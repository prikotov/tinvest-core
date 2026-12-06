<?php
/**
 * tinvest-core / accounts — счета T-Invest: id, тип, статус, уровень доступа.
 * Номер счёта не секрет (решение Дмитрия 2026-10-21); секрет — токен.
 *
 * php scripts/accounts.php
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . "/shared/bootstrap.php";

$usage = 'php scripts/accounts.php';
[$pos] = TinvestClient::argv($argv);
if ($pos !== []) {
    TinvestClient::fail('accounts.php не принимает позиционных аргументов', ['usage' => $usage]);
}
$accounts = TinvestClient::accounts();
TinvestClient::emit(TinvestClient::envelope('UsersService/GetAccounts', 'accounts') + [
    'count' => count($accounts), 'accounts' => $accounts, 'default_account' => TinvestClient::config('TINVEST_ACCOUNT_ID'),
]);
