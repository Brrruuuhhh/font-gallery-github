<?php
declare(strict_types=1);

function siteAuthority(string $authority, string $scheme): ?array
{
    if (!preg_match('/^(\\[[a-fA-F0-9:.]+\\]|[a-zA-Z0-9.-]+)(?::([0-9]{1,5}))?$/D', $authority, $matches)) {
        return null;
    }
    $host = strtolower($matches[1]);
    if ($host[0] === '[') {
        if (!filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return null;
        }
    } elseif (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
        return null;
    }
    $port = isset($matches[2]) ? (int) $matches[2] : ($scheme === 'https' ? 443 : 80);
    return $port >= 1 && $port <= 65535 ? [$host, $port] : null;
}

function configuredSiteOrigin(): ?string
{
    $configured = getenv('FONT_GALLERY_SITE_URL');
    if ($configured === false) {
        return null;
    }
    if (!preg_match('~^(https?)://([^/]+)/?$~Di', $configured, $matches)
        || ($authority = siteAuthority($matches[2], strtolower($matches[1]))) === null) {
        throw new RuntimeException('Invalid site origin configuration.');
    }
    [$host, $port] = $authority;
    $scheme = strtolower($matches[1]);
    return $scheme . '://' . $host . ($port === ($scheme === 'https' ? 443 : 80) ? '' : ':' . $port);
}

/** Без явного адреса сохраняется локальный режим; при развёртывании Host не выбирает происхождение сайта. */
function siteRequestAllowed(): bool
{
    try {
        $origin = configuredSiteOrigin();
    } catch (RuntimeException) {
        error_log('Font Gallery: invalid FONT_GALLERY_SITE_URL.');
        siteOriginError(503);
        return false;
    }
    if ($origin !== null) {
        [$scheme, $authority] = explode('://', $origin, 2);
        if (siteAuthority($_SERVER['HTTP_HOST'] ?? '', $scheme) !== siteAuthority($authority, $scheme)) {
            siteOriginError(421);
            return false;
        }
    }
    return true;
}

function siteOriginError(int $status): void
{
    http_response_code($status);
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    header('Content-Type: text/plain; charset=UTF-8');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo $status === 421 ? 'Запрос отправлен на другой адрес.' : 'Сервис временно недоступен.';
    }
}
