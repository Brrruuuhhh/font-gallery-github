{HEADER}
{BREADCRUMBS}
<main class="page-content">
    <div class="container page-padding">
        <h1>{FONT_HEADING}</h1>
        <section class="about-intro card" aria-labelledby="font-facts-heading">
            <h2 id="font-facts-heading">О шрифте</h2>
            <dl>
                <dt>Авторство</dt>
                <dd>{AUTHOR}</dd>
                <dt>Источник</dt>
                <dd>{SOURCE}</dd>
                <dt>Семейство</dt>
                <dd>{FAMILY}</dd>
                <dt>Лицензия</dt>
                <dd><a href="{LICENSE_HREF}">{LICENSE} — текст лицензии</a></dd>
                <dt>Кириллица</dt>
                <dd>{CYRILLIC}</dd>
            </dl>
        </section>
        <section class="about-intro card" aria-labelledby="font-files-heading">
            <h2 id="font-files-heading">Форматы и начертания</h2>
            {FILES_LIST}
        </section>
        {PREVIEW}
    </div>
</main>
{FOOTER}
