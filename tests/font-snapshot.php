<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('BASE_DIR', dirname(__DIR__));
require BASE_DIR . '/app/database.php';
require BASE_DIR . '/app/font-repository.php';

// This schema is isolated and dropped on completion. Never point tests at the deployed database.
$dsn = getenv('FONT_GALLERY_TEST_PG_DSN');
if (!$dsn) {
    fwrite(STDERR, "Set FONT_GALLERY_TEST_PG_DSN to a disposable PostgreSQL database.\n");
    exit(1);
}
$config = ['dsn' => $dsn, 'user' => getenv('PGUSER'), 'password' => getenv('PGPASSWORD') ?: ''];
$reader = connectDatabase($config);
$writer = connectDatabase($config);
$schema = 'test_font_snapshot_' . bin2hex(random_bytes(6));
$writer->exec('CREATE SCHEMA ' . $schema);
function expectSnapshot(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    echo "PASS: $label\n";
}
try {
    foreach ([$writer, $reader] as $connection) {
        $connection->exec('SET search_path TO ' . $schema . ', public');
    }
    $writer->exec(file_get_contents(BASE_DIR . '/database/schema.sql'));
    // Reapplication also exercises the existing-installation path.
    $writer->exec(file_get_contents(BASE_DIR . '/database/schema.sql'));
    $writer->exec("INSERT INTO fonts (slug, name, family, author, license, license_text, source_url, preview_text, date_added)
        VALUES ('test', 'Test', 'serif', 'Test', 'OFL', 'Test', 'https://example.test', 'Test', '2025-01-01')");
    $writer->exec("INSERT INTO font_faces (font_id, weight, style) VALUES (1, 400, 'normal')");
    $old = str_repeat("old\0", 350000); // Force more than one database chunk.
    $new = 'replacement';
    $insert = $writer->prepare("INSERT INTO font_files (face_id, format, file_name, mime_type, size_bytes, sha256, source_url, content)
        VALUES (1, 'ttf', 'old.ttf', 'font/ttf', ?, ?, '', decode(?, 'base64'))");
    $insert->execute([strlen($old), hash('sha256', $old), base64_encode($old)]);

    $reader->beginTransaction();
    $reader->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
    $file = findFontFile(1, $reader);
    $replace = $writer->prepare("UPDATE font_files SET file_name = 'new.ttf', size_bytes = ?, sha256 = ?, content = decode(?, 'base64') WHERE id = 1");
    $replace->execute([strlen($new), hash('sha256', $new), base64_encode($new)]);
    $body = tmpfile();
    copyVerifiedFontFile($file, $body, $reader);
    rewind($body);
    expectSnapshot($file['file_name'] === 'old.ttf' && stream_get_contents($body) === $old, 'Committed replacement leaves both old metadata and bytes visible to the reader');
    fclose($body);
    $reader->commit();

    $reader->beginTransaction();
    $reader->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
    $file = findFontFile(1, $reader);
    $writer->exec('DELETE FROM font_files WHERE id = 1');
    $body = tmpfile();
    copyVerifiedFontFile($file, $body, $reader);
    rewind($body);
    expectSnapshot($file['file_name'] === 'new.ttf' && stream_get_contents($body) === $new, 'Committed deletion does not interrupt an existing read snapshot');
    fclose($body);
    $reader->commit();
    expectSnapshot(findFontFile(1, $reader) === null, 'New requests see the deletion');
    $timestamp = $writer->query('SELECT updated_at FROM fonts WHERE id = 1')->fetchColumn();
    $writer->exec('UPDATE fonts SET downloads = downloads + 1 WHERE id = 1');
    expectSnapshot($writer->query('SELECT updated_at FROM fonts WHERE id = 1')->fetchColumn() === $timestamp, 'Counter changes preserve the content timestamp');
    $writer->exec("UPDATE fonts SET name = 'Edited', downloads = downloads + 1 WHERE id = 1");
    expectSnapshot($writer->query('SELECT updated_at FROM fonts WHERE id = 1')->fetchColumn() !== $timestamp, 'Content edits still change the timestamp, even with a counter change');
} finally {
    if ($reader->inTransaction()) {
        $reader->rollBack();
    }
    $writer->exec('DROP SCHEMA ' . $schema . ' CASCADE');
}
