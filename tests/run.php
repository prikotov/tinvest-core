<?php
/**
 * Раннер тестов tinvest-core: запускает тестовые файлы, сводит код выхода.
 * Один тестовый файл — на один тестируемый: shared/ и docs/ отдельно; CLI-контракты
 * всех скриптов — tests/scripts/cli.php. Новый скрипт — новые проверки в cli.php.
 * Запуск: php tests/run.php. Код выхода 0/1.
 */
declare(strict_types=1);

$tests = ['docs/skill-md.php', 'scripts/cli.php', 'scripts/fixtures.php'];
$fail = [];
foreach ($tests as $t) {
    $o = [];
    exec('php ' . escapeshellarg(__DIR__ . '/' . $t) . ' 2>&1', $o, $rc);
    echo ($rc === 0 ? 'OK  ' : 'FAIL ') . $t . "\n";
    if ($rc !== 0) {
        $fail[] = $t;
        echo implode("\n", $o), "\n";
    }
}
if ($fail !== []) {
    exit(1);
}
