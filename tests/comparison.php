<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (getenv('FONT_GALLERY_TEST_COMPARISON') !== '1') {
    fwrite(STDERR, "Run this against a disposable configured database and local HTTP server with FONT_GALLERY_TEST_COMPARISON=1.\n");
    exit(1);
}
require dirname(__DIR__) . '/app/admin/bootstrap.php';

function compareGet(string $path): array
{
    $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
    $body = file_get_contents('http://127.0.0.1:8000' . $path, false, $context);
    return [$body, http_get_last_response_headers()[0] ?? ''];
}

function compareCheck(bool $valid, string $test): void
{
    if (!$valid) {
        throw new RuntimeException($test);
    }
    echo "PASS: $test\n";
}

$db = adminDatabase();
$prefix = 'comparison-test-' . bin2hex(random_bytes(6)) . '-';
try {
    $insert = $db->prepare("INSERT INTO fonts (slug, name, family, author, license, license_text, source_url, preview_text, date_added)
        SELECT ? || n, 'Comparison fixture ' || n, 'serif', 'Fixture', 'OFL', 'Fixture', 'https://example.test', 'Example', CURRENT_DATE
        FROM generate_series(1, 51) AS n RETURNING id");
    $insert->execute([$prefix]);
    $ids = $insert->fetchAll(PDO::FETCH_COLUMN);
    [$body, $status] = compareGet('/comparison');
    compareCheck(str_contains($status, ' 200 ') && !str_contains($body, '/fonts.css?ids=')
        && !str_contains($body, 'Comparison fixture'), 'Comparison starts without full-catalog data or CSS even above 50 fonts');

    $selected = implode(',', [$ids[50], $ids[0]]);
    [$body, $status] = compareGet('/comparison?ids=' . $selected);
    compareCheck(str_contains($status, ' 200 ') && str_contains($body, 'Comparison fixture 51')
        && !str_contains($body, 'Comparison fixture 25') && str_contains($body, '/fonts.css?ids='), 'Deep link serves selected fonts and limited stylesheet');
    [$body, $status] = compareGet('/fonts.css?ids=' . $selected);
    compareCheck(str_contains($status, ' 200 ') && str_contains($body, '.font-' . $ids[50] . ' ')
        && !str_contains($body, '.font-' . $ids[24] . ' '), 'Stylesheet is limited to the selected fonts');
    [$body, $status] = compareGet('/comparison/fonts?ids=' . $selected);
    $lookup = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    compareCheck(str_contains($status, ' 200 ') && count($lookup) === 2 && isset($lookup[$ids[50]], $lookup[$ids[0]]),
        'Browser lookup returns only requested IDs');
    [, $status] = compareGet('/comparison/fonts?ids=' . implode(',', array_slice($ids, 0, 6)));
    compareCheck(str_contains($status, ' 400 '), 'Comparison rejects more than five selected IDs');
    [$body, $status] = compareGet('/comparison/fonts');
    compareCheck(str_contains($status, ' 200 ') && $body === '{}', 'An empty lookup does not expose the catalog');
    [$body, $status] = compareGet('/catalog?q=Comparison+fixture');
    compareCheck(str_contains($status, ' 200 ') && substr_count($body, '<article class="font-card"') === 10,
        'Existing catalog search remains paginated when picking from more than 50 matches');
} finally {
    $cleanup = $db->prepare('DELETE FROM fonts WHERE slug LIKE ?');
    $cleanup->execute([$prefix . '%']);
}
