<?php
/**
 * Раннер тестов tinvest-core: запускает тестовые файлы, сводит код выхода.
 * Один тестовый файл — на один тестируемый: shared/ и docs/ отдельно; CLI-контракты
 * всех скриптов — tests/scripts/cli.php. Новый скрипт — новые проверки в cli.php.
 * Запуск: php tests/run.php. Код выхода 0/1.
 *
 * Страж чистоты: список файлов навыка (без .git, vendor, var) сверяется до и после
 * прогона. Скрипты и тесты должны писать только во временный каталог
 * (TINVEST_CORE_WORKDIR): посторонний файл в каталоге навыка меняет hash SKILL.md.
 */
declare(strict_types=1);

/** Файлы навыка, входящие в подсчёт hash (корневые .git, vendor, var исключены). */
function skillFiles(string $dir): array
{
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    $files = [];
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen($dir) + 1);
        if (preg_match('~^(\.git|vendor|var)/~', $rel) === 1 || !$f->isFile()) {
            continue;
        }
        $files[] = $rel;
    }
    sort($files);
    return $files;
}

$root = dirname(__DIR__);
$before = skillFiles($root);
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
$leftover = array_values(array_diff(skillFiles($root), $before));
if ($leftover !== []) {
    $fail[] = 'leftover';
    echo "FAIL  после прогона в каталоге навыка появились файлы:\n  " . implode("\n  ", $leftover) . "\n";
}
if ($fail !== []) {
    fwrite(STDERR, 'FAIL: ' . implode(', ', $fail) . "\n");
    exit(1);
}
echo "OK   страж чистоты: в каталоге навыка новых файлов нет (" . count($before) . " файлов)\n";
