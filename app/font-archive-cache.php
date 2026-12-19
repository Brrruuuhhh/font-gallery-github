<?php
declare(strict_types=1);

const FONT_ARCHIVE_CACHE_SLOTS = 8;
const FONT_ARCHIVE_CACHE_LIMIT = 64 * 1024 * 1024;

const FONT_ARCHIVE_DEFAULT_SOURCE_LIMIT = 3 * 1024 * 1024 * 1024;

function fontArchiveLimit(string $setting, int $default, int $maximum): int
{
    $configured = getenv($setting);
    if ($configured === false || $configured === '') {
        return $default;
    }
    if (!ctype_digit($configured) || (int) $configured < 1 || (int) $configured > $maximum) {
        throw new RuntimeException('Invalid ' . $setting . '.');
    }
    return (int) $configured;
}

/** One host-local permit per cold build, held until its response stream is closed. */
function reserveFontArchiveBuild(&$permit): string
{
    $slots = fontArchiveLimit('FONT_GALLERY_ZIP_BUILD_SLOTS', 2, 8);
    $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . '/gallery-zip-build-'
        . substr(hash('sha256', defined('BASE_DIR') ? BASE_DIR : dirname(__DIR__)), 0, 24);
    if (!is_dir($directory)) {
        @mkdir($directory, 0700);
    }
    clearstatcache(true, $directory);
    if (!is_dir($directory) || is_link($directory) || (fileperms($directory) & 0777) !== 0700) {
        throw new RuntimeException('Cannot initialize private font archive staging.');
    }
    for ($i = 0; $i < $slots; $i++) {
        $lock = @fopen($directory . '/' . $i . '.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open font archive build slot.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            continue;
        }
        try {
            $staging = $directory . '/' . $i;
            if (!is_dir($staging) && !mkdir($staging, 0700)) {
                throw new RuntimeException('Cannot create font archive staging slot.');
            }
            // Recover abandoned temporary files from terminated workers before reusing a slot.
            foreach (new FilesystemIterator($staging) as $entry) {
                if ($entry->isDir() || !unlink($entry->getPathname())) {
                    throw new RuntimeException('Cannot reset font archive staging slot.');
                }
            }
            $permit = $lock;
            return $staging;
        } catch (Throwable $error) {
            fclose($lock);
            throw $error;
        }
    }
    header('Retry-After: 2');
    throw new HttpException(503, 'Сервис занят подготовкой архивов. Повторите скачивание чуть позже.');
}

function openUncachedFontArchive(callable $build, int $bytes, &$permit)
{
    if ($bytes > fontArchiveLimit('FONT_GALLERY_ZIP_MAX_SOURCE_BYTES', FONT_ARCHIVE_DEFAULT_SOURCE_LIMIT, FONT_ARCHIVE_DEFAULT_SOURCE_LIMIT)) {
        throw new HttpException(503, 'Архив слишком большой. Скачайте отдельные файлы шрифта.');
    }
    $staging = reserveFontArchiveBuild($permit);
    $path = $build($staging);
    try {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Cannot open the font archive.');
        }
        return $stream;
    } finally {
        unlink($path);
    }
}

/** Cache entries are only opened after the font, its files and its license have been found in the current snapshot. */
function openFontArchive(array $font, string $license, callable $build, &$permit = null)
{
    $bytes = strlen($license);
    $files = [];
    foreach ($font['files'] as $file) {
        $bytes += $file['size_bytes'];
        $files[] = array_intersect_key($file, array_flip(['id', 'weight', 'style', 'format', 'file_name', 'size_bytes', 'sha256']));
    }
    $directory = defined('BASE_DIR') ? BASE_DIR . '/.private/zip-cache' : '';
    if (getenv('FONT_GALLERY_ZIP_CACHE') !== '1' || $bytes >= FONT_ARCHIVE_CACHE_LIMIT || $directory === ''
        || !is_dir($directory) || is_link($directory) || (fileperms($directory) & 0777) !== 0700) {
        return openUncachedFontArchive($build, $bytes, $permit);
    }
    // Bump zip-v1 when the archive layout or CSS generator changes. Ignore downloads and timestamps.
    $key = hash('sha256', serialize(['zip-v1', $font['id'], $font['slug'], $font['family'], $files, $license]));
    $slot = $directory . '/' . (hexdec(substr($key, 0, 2)) % FONT_ARCHIVE_CACHE_SLOTS);
    $target = $slot . '-' . $key . '.zip';
    $stream = @fopen($target, 'rb');
    if ($stream !== false) {
        return $stream;
    }
    $lock = @fopen($slot . '.lock', 'c');
    if ($lock === false) {
        return openUncachedFontArchive($build, $bytes, $permit);
    }
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            $stream = @fopen($target, 'rb');
            if ($stream !== false) {
                return $stream;
            }
            header('Retry-After: 2');
            throw new HttpException(503, 'Архив ещё готовится. Повторите скачивание чуть позже.');
        }
        $stream = @fopen($target, 'rb');
        if ($stream !== false) {
            return $stream;
        }
        $archive = openUncachedFontArchive($build, $bytes, $permit);
        $size = fstat($archive)['size'] ?? 0;
        if ($size > 0 && $size <= FONT_ARCHIVE_CACHE_LIMIT) {
            $staging = $slot . '.tmp';
            try {
                $output = @fopen($staging, 'wb');
                if ($output !== false) {
                    $complete = false;
                    try {
                        $complete = @stream_copy_to_stream($archive, $output, $size) === $size;
                    } finally {
                        $complete = @fclose($output) && $complete;
                        rewind($archive);
                    }
                    if ($complete) {
                        // Only the writer holds the lock. A reader with an open descriptor can finish after eviction.
                        foreach (glob($slot . '-*.zip') ?: [] as $old) {
                            if (!@unlink($old)) {
                                return $archive;
                            }
                        }
                        @rename($staging, $target);
                    }
                }
            } finally {
                if (is_file($staging)) {
                    @unlink($staging);
                }
            }
        }
        return $archive;
    } finally {
        fclose($lock);
    }
}
