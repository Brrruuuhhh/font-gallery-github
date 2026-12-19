<?php
declare(strict_types=1);

const COMPARISON_MAX_FONTS = 5;

function comparisonIds(): array
{
    $value = requestString('ids', '', COMPARISON_MAX_FONTS * 10 - 1);
    if ($value === '') {
        return [];
    }
    $ids = explode(',', $value);
    if (count($ids) > COMPARISON_MAX_FONTS) {
        throw new HttpException(400, 'Для сравнения можно выбрать не больше пяти шрифтов.');
    }
    foreach ($ids as $id) {
        if (!preg_match('/^[1-9][0-9]{0,8}$/D', $id)) {
            throw new HttpException(400, 'Некорректный идентификатор шрифта.');
        }
    }
    return array_values(array_unique(array_map('intval', $ids)));
}

function comparisonFontData(array $ids): array
{
    $data = [];
    foreach (findFonts([], null, 0, $ids) as $font) {
        $data[(string) $font['id']] = fontClientData($font);
    }
    return $data;
}

function renderComparison(): string
{
    $ids = comparisonIds();
    $fonts = comparisonFontData($ids);
    return renderPage('comparison', 'Сравнение шрифтов - ' . SITE_NAME, [
        '{COMPARISON_DATA}' => json_encode(['ids' => array_map('strval', $ids), 'fonts' => (object) $fonts],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
            | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR),
    ], pageBreadcrumbs('Сравнение'), array_keys($fonts), ['/static/comparison.js'],
        seo: ['type' => 'WebPage', 'canonicalPath' => '/comparison', 'noindex' => isset($_GET['ids'])]);
}

function serveComparisonFonts(): void
{
    header('X-Robots-Tag: noindex');
    sendResponse(json_encode((object) comparisonFontData(comparisonIds()), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        'application/json; charset=UTF-8', cache: false);
}
