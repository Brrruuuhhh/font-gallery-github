<?php
declare(strict_types=1);

const CATALOG_PAGE_SIZE = 10;

function pageBreadcrumbs(string $label): array
{
    return [['label' => 'Главная', 'url' => '/'], ['label' => $label]];
}

function renderHome(): string
{
    $statistics = catalogStatistics();
    return renderPage('home', SITE_NAME, [
        '{TOTAL_FONTS}' => $statistics['fonts'], '{TOTAL_FAMILIES}' => $statistics['families'],
    ], seo: ['home' => true, 'canonicalPath' => '/']);
}

function renderCatalog(): string
{
    $criteria = catalogCriteria();
    $total = countFonts($criteria);
    $totalPages = max(1, (int) ceil($total / CATALOG_PAGE_SIZE));
    $page = requestPositiveInt('page_num');
    if (isset($_GET['font_id'])) {
        $page = fontPageForId(requestPositiveInt('font_id'), $criteria, CATALOG_PAGE_SIZE);
    }
    $page = min($page, $totalPages);
    $fonts = findFonts($criteria, CATALOG_PAGE_SIZE, ($page - 1) * CATALOG_PAGE_SIZE);
    $placeholders = [
        '{SIDEBAR_FILTERS}' => renderSidebar($criteria, findAllTags()),
        '{FONTS_CARDS}' => generateFontCards($fonts), '{FONTS_COUNT}' => $total,
        '{EMPTY_CLASS}' => $total ? 'hidden' : '',
        '{PAGINATION}' => $total ? renderPagination($criteria, $page, $totalPages) : '',
    ];
    foreach (array_keys(FONT_SORTS) as $sort) {
        $placeholders['{SORT_' . strtoupper(str_replace('-', '_', $sort)) . '}'] = $criteria['sort'] === $sort ? ' selected' : '';
    }
    $ordinaryPage = $criteria['q'] === '' && !$criteria['family'] && !$criteria['license'] && !$criteria['tags']
        && $criteria['sort'] === 'dateAdded-desc' && !isset($_GET['font_id']);
    $seo = ['type' => 'CollectionPage', 'noindex' => !$ordinaryPage,
        'mainEntity' => fontItemList($fonts, ($page - 1) * CATALOG_PAGE_SIZE)];
    if ($ordinaryPage) {
        $seo['canonicalPath'] = catalogPageUrl([], $page);
    }
    return renderPage('catalog', 'Каталог шрифтов - ' . SITE_NAME, $placeholders, pageBreadcrumbs('Каталог'),
        array_column($fonts, 'id'), ['/static/catalog.js', '/static/font-card.js', '/static/comparison.js'], $seo);
}

function renderFontPage(array $font): string
{
    $name = $font['name'];
    $path = fontPagePath($font);
    $formats = array_values(array_unique(array_map('strtoupper', array_column($font['files'], 'format'))));
    $description = $name . ': ' . $font['author'] . '. Лицензия ' . $font['license'] . '. '
        . ($font['supportsCyrillic'] ? 'Есть поддержка кириллицы. ' : 'Без поддержки кириллицы. ')
        . ($formats ? 'Файлы ' . implode(', ', $formats) . '.' : 'Сведения о шрифте.');
    $description = mb_strimwidth($description, 0, 180, '…');
    $source = $font['sourceUrl'];
    $sourceParts = filter_var($source, FILTER_VALIDATE_URL) ? parse_url($source) : false;
    $safeSource = $sourceParts && isset($sourceParts['host']) && in_array($sourceParts['scheme'] ?? '', ['https', 'http'], true)
        && !isset($sourceParts['user']) && !isset($sourceParts['pass']);
    $sourceLink = $safeSource
        ? '<a href="' . escapeHtml($source) . '" rel="noopener noreferrer">Оригинальный источник</a>'
        : 'Не указан';
    $styles = ['normal' => 'обычное', 'italic' => 'курсив', 'oblique' => 'наклонное'];
    $files = '';
    foreach ($font['files'] as $file) {
        $files .= '<li>' . escapeHtml(strtoupper($file['format']) . ' · ' . $file['weight'] . ' · ' . $styles[$file['style']]) . '</li>';
    }
    $breadcrumbs = [['label' => 'Главная', 'url' => '/'], ['label' => 'Каталог', 'url' => '/catalog'], ['label' => $name]];
    return renderPage('font', $name . ' — шрифт | ' . SITE_NAME, [
        '{FONT_HEADING}' => escapeHtml('Шрифт ' . $name), '{AUTHOR}' => escapeHtml($font['author']), '{SOURCE}' => $sourceLink,
        '{FAMILY}' => escapeHtml(getFamilyDisplay($font['family'])), '{LICENSE}' => escapeHtml($font['license']),
        '{LICENSE_HREF}' => '/font-licenses/' . $font['id'],
        '{CYRILLIC}' => $font['supportsCyrillic'] ? 'Поддерживается' : 'Не поддерживается',
        '{FILES_LIST}' => $files === '' ? '<p>Файлы не опубликованы.</p>' : '<ul>' . $files . '</ul>',
        '{PREVIEW}' => $files === '' ? '' : '<section aria-labelledby="font-preview-heading"><h2 id="font-preview-heading">Предпросмотр и скачивание</h2>'
            . generateFontCards([$font], true) . '</section>',
    ], $breadcrumbs, $files === '' ? [] : [$font['id']], ['/static/font-card.js', '/static/comparison.js'], [
        'canonicalPath' => $path, 'description' => $description,
        'mainEntity' => ['@type' => 'CreativeWork', 'name' => $name, 'url' => siteOrigin() . $path,
            'creditText' => $font['author'], 'license' => siteOrigin() . '/font-licenses/' . $font['id']],
    ]);
}

function renderAbout(): string
{
    return renderPage('about', 'О сайте - ' . SITE_NAME, [], pageBreadcrumbs('О сайте'), seo: ['type' => 'AboutPage']);
}

function renderSitemap(): string
{
    $fonts = listPublicFontPages();
    return renderPage('sitemap', 'Карта сайта - ' . SITE_NAME, [
        '{FONT_LINKS}' => generateSitemapLinks($fonts),
    ], pageBreadcrumbs('Карта сайта'), seo: ['type' => 'CollectionPage', 'mainEntity' => fontItemList($fonts)]);
}

function renderError(int $status, string $message = ''): string
{
    http_response_code($status);
    $titles = [400 => 'Ошибка запроса', 403 => 'Доступ запрещен', 404 => 'Страница не найдена',
        405 => 'Ошибка запроса', 503 => 'Сервис временно недоступен'];
    $title = $titles[$status] ?? 'Сервис временно недоступен';
    $messages = [403 => 'У вас нет прав для просмотра этой страницы.',
        404 => 'К сожалению, запрашиваемая страница не существует'];
    return renderPage('error', $title . ' - ' . SITE_NAME, [
        '{ERROR_CODE}' => $status, '{ERROR_TITLE}' => escapeHtml($title),
        '{ERROR_MESSAGE}' => escapeHtml($messages[$status] ?? ($message ?: 'Попробуйте открыть страницу позднее.')),
    ], pageBreadcrumbs($title));
}

function renderSitemapXml(): string
{
    $pageCount = max(1, (int) ceil(countFonts() / CATALOG_PAGE_SIZE));
    $paths = ['/', '/catalog', '/comparison', '/about', '/sitemap'];
    for ($page = 2; $page <= $pageCount; $page++) {
        $paths[] = catalogPageUrl([], $page);
    }
    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
    foreach ($paths as $path) {
        $xml .= '<url><loc>' . escapeHtml(siteOrigin() . $path) . "</loc></url>\n";
    }
    foreach (listPublicFontPages() as $font) {
        $xml .= '<url><loc>' . escapeHtml(siteOrigin() . fontPagePath($font)) . '</loc>'
            . '<lastmod>' . escapeHtml($font['modified']) . "</lastmod></url>\n";
    }
    return $xml . '</urlset>';
}

function renderRobotsTxt(): string
{
    return "User-agent: *\nAllow: /\nDisallow: /admin\nSitemap: " . siteOrigin() . "/sitemap.xml\n";
}

function dispatchRequest(): void
{
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        throw new HttpException(405, 'Этот маршрут принимает только GET и HEAD.');
    }
    $path = getRequestPath();
    if ($path === '/fonts') {
        header('Location: /catalog', true, 301);
        return;
    }
    if (preg_match('~^/fonts/([a-z0-9][a-z0-9-]{0,99})$~D', $path, $match)) {
        $font = findPublicFontBySlug($match[1]);
        if ($font === null) {
            throw new HttpException(404, 'Шрифт не найден.');
        }
        sendResponse(renderFontPage($font), allowModifiedSince: false);
        return;
    }
    if ($path === '/comparison/fonts') {
        serveComparisonFonts();
        return;
    }
    if (preg_match('~^/font-downloads/([1-9][0-9]{0,8})$~D', $path, $match)) {
        serveFontArchive((int) $match[1]);
        return;
    }
    if (preg_match('~^/font-files/([1-9][0-9]{0,8})(/download)?$~D', $path, $match)) {
        serveFontFile((int) $match[1], isset($match[2]));
        return;
    }
    if (preg_match('~^/font-licenses/([1-9][0-9]{0,8})$~D', $path, $match)) {
        $license = findFontLicense((int) $match[1]);
        if ($license === null) {
            throw new HttpException(404, 'Лицензия не найдена.');
        }
        header('Content-Disposition: attachment; filename="' . $license['slug'] . '-LICENSE.txt"');
        sendResponse($license['license_text'], 'text/plain; charset=UTF-8');
        return;
    }
    if ($path === '/fonts.css') {
        $fonts = findFonts([], null, 0, requestFontIds());
        $css = implode("\n\n", array_map(static fn ($font) => getFontCssCode($font, false), $fonts));
        sendResponse($css, 'text/css; charset=UTF-8');
        return;
    }
    if ($path === '/sitemap.xml') {
        sendResponse(renderSitemapXml(), 'application/xml; charset=UTF-8');
        return;
    }
    if ($path === '/robots.txt') {
        sendResponse(renderRobotsTxt(), 'text/plain; charset=UTF-8');
        return;
    }
    $routes = ['/' => 'renderHome', '/index.php' => 'renderHome', '/catalog' => 'renderCatalog',
        '/comparison' => 'renderComparison', '/about' => 'renderAbout', '/sitemap' => 'renderSitemap'];
    if (isset($_GET['page'])) {
        $legacy = requestString('page', '', 30);
        $target = $legacy === 'home' ? '/' : '/' . $legacy;
        if (!isset($routes[$target])) {
            throw new HttpException(404, 'Страница не найдена.');
        }
        $query = $_GET;
        unset($query['page']);
        header('Location: ' . $target . ($query ? '?' . http_build_query($query) : ''), true, 301);
        return;
    }
    if (in_array($path, ['/403', '/forbidden'], true)) {
        throw new HttpException(403, 'Доступ запрещен.');
    }
    if (!isset($routes[$path])) {
        throw new HttpException(404, 'Страница не найдена.');
    }
    // Счётчик и сортировка по скачиваниям меняют HTML, но не дату правки контента.
    sendResponse($routes[$path](), allowModifiedSince: $path !== '/catalog');
}
