<?php
/**
 * Помощник офлайн-тестов tinvest-core: фикстуры — ответы API из openapi.yaml
 * (tests/make_fixtures.py), не живые.
 */
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

function fixture(string $name): array
{
    $path = dirname(__DIR__) . "/tests/fixtures/{$name}.json";
    $body = is_file($path) ? (string)file_get_contents($path) : '';
    check($body !== '', "fixture {$name} прочитана");
    if ($body === '') {
        return [];
    }
    $json = json_decode($body, true);
    check(is_array($json), "fixture {$name}: JSON");
    return is_array($json) ? $json : [];
}
