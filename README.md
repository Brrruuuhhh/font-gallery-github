# Галерея шрифтов

Каталог с поиском, фильтрами, предпросмотром, сравнением до пяти шрифтов, скачиванием ZIP и готовым CSS. Сервер — PHP и PostgreSQL, административная панель — Vue с авторизацией JWT.

## Что установить

- PHP 8.4–8.5 с расширениями `pdo_pgsql`, `mbstring`, `fileinfo`, `iconv`, `zip`; для проверок HTTP также `curl`.
- Composer 2, Node.js 24.12+ и npm. Версия для nvm указана в `admin-ui/.nvmrc`.
- PostgreSQL (проект проверен с версией 18). Служба БД должна быть запущена; для первоначальной настройки нужна учётная запись с правами создания баз и ролей.

Команды выполняются из корня скачанного проекта. Для установки на Windows используйте WSL: ввод скрытого пароля в команде создания администратора требует утилиту `stty`, доступную в Linux и macOS.

## Установка и первый запуск

Установите зависимости:

```sh
composer install
npm --prefix admin-ui ci
```

Укажите данные **своего** администратора PostgreSQL в том же терминале. Например, для локального сервера с пользователем `postgres`:

```sh
export PGHOST=127.0.0.1
export PGPORT=5432
export PGUSER=postgres
export PGPASSWORD
read -rs PGPASSWORD
```

После `read -rs PGPASSWORD` введите пароль PostgreSQL и нажмите Enter; символы не отображаются. Если пароль не требуется, нажмите Enter. На macOS с PostgreSQL из Homebrew имя пользователя БД обычно совпадает с именем пользователя системы: вместо `postgres` укажите его. При необходимости сначала запустите службу PostgreSQL.

Подготовьте БД, импортируйте шрифты и создайте администратора сайта:

```sh
php scripts/setup.php
php scripts/import-fonts.php
php scripts/setup-admin.php
unset PGPASSWORD
php scripts/start.php
```

При создании администратора задайте собственные логин и пароль. Логин — 3–64 латинские буквы, цифры, точки, дефисы или подчёркивания; пароль — 12–72 байта, для простого ввода используйте латинские символы. Пароль нужно ввести дважды.

Сайт: <http://127.0.0.1:8000/>. Админка: <http://127.0.0.1:8000/admin/>. Войдите с созданной учётной записью. В первоначальном каталоге 15 шрифтов; файлы и обязательные лицензии включены в `database/fixtures/`.

Команда запуска собирает админку и запускает общий сервер. Остановка — `Ctrl+C`. В дальнейшем достаточно запустить PostgreSQL и выполнить `php scripts/start.php`. Проверка готовности: `php scripts/start.php --check`.

Данные подключений и секрет JWT создаются автоматически в `.private/`; публиковать эту папку не нужно. Используйте отдельный локальный PostgreSQL без ранее созданных ролей `font_gallery_app` и `font_gallery_admin`. Настройка создаёт базу `font_gallery`; повторный импорт сохраняет существующие записи. Установленные зависимости и сборка исключены из Git.

## Быстрая проверка

Без запущенного веб-сервера:

```sh
composer test
php tests/font-download.php
node --test tests/public-preview.mjs
npm --prefix admin-ui test
```

При работающем сайте в другом терминале:

```sh
php tests/web-entry.php
php tests/integration.php --read-only
```

Последняя проверка рассчитана на первоначальный набор шрифтов и не изменяет данные. В интерфейсе можно проверить поиск, предпросмотр и сравнение, затем создать, изменить и удалить собственную запись в админке.

Для работы над Vue с автоматическим обновлением страниц дополнительно выполните `npm --prefix admin-ui run dev` и откройте <http://127.0.0.1:5173/admin/>; общий сервер и БД должны продолжать работать. Для обычного запуска отдельный Vite-сервер не нужен.

## Индексация

- У каждого шрифта есть индексируемая страница `/fonts/{slug}` с серверной разметкой и собственным canonical URL.
- Обычные страницы каталога указывают canonical на себя: `page_num=1` опускается на первой странице, явная сортировка по умолчанию опускается. Фильтры, поиск, другая сортировка и старый параметр перехода к шрифту `font_id` помечаются `noindex`. Ссылки на сравнение с уже выбранными шрифтами тоже `noindex`.
- `/sitemap.xml` включает страницы шрифтов и основную пагинацию каталога. Только записи отдельных шрифтов получают `lastmod`; значение меняют редакционные правки, а не скачивания.

## Подготовка к production

### Публичный webroot (пример Nginx + PHP-FPM)

Не публикуйте сервер `php -S` или Vite. В production держите приложение и всё его окружение в `/srv/font-gallery/release` (включая сборку `admin-ui/dist`, которую обслуживает PHP), а в новый пустой каталог `/srv/font-gallery/public` скопируйте только публичный значок и статические файлы. Выполните в каталоге собранного релиза:

```sh
install -d -m 0755 /srv/font-gallery/public/static
install -m 0644 favicon.svg /srv/font-gallery/public/favicon.svg
rsync -r --exclude='.*' static/ /srv/font-gallery/public/static/
```

Не копируйте в webroot PHP, конфигурацию, исходники, дампы, резервные копии или ссылки на приватный релиз. Файлы релиза и webroot не должны быть доступны на запись пулу PHP-FPM; выделите ему закрытые каталоги только для загрузок и кэша. Сокет PHP-FPM доступен веб-серверу, но не извне.

Замените домен, пути, сертификат и сокет в примере. Для PHP задайте `FONT_GALLERY_SITE_URL=https://gallery.example.com`, `FONT_GALLERY_ADMIN_PUBLIC_ORIGIN=https://gallery.example.com` и пустое значение `FONT_GALLERY_ADMIN_ORIGINS` при работе на одном домене. URL сайта должен точно задавать HTTPS-origin, без пути, учётных данных, запроса и фрагмента; для нестандартного порта включите его в URL и скорректируйте правила Host и listen ниже. При заданном URL приложение возвращает 421 для другого Host. Передавайте эти значения через конфигурацию пула PHP-FPM; не используйте заголовки клиента как признак HTTPS или источник IP. Если перед Nginx стоит доверенный прокси, отдельно ограничьте доступ к backend и настройте обработку клиентского IP только для явно доверенных адресов прокси.

```nginx
# Включить в контексте http {}; для TLS нужен Nginx с ssl_reject_handshake.
server {
    listen 80 default_server;
    server_name _;
    return 421;
}
server {
    listen 443 ssl default_server;
    server_name _;
    ssl_reject_handshake on;
    return 421;
}
server {
    listen 80;
    server_name gallery.example.com;
    if ($http_host !~* "^gallery[.]example[.]com(:80)?$") { return 421; }
    return 308 https://gallery.example.com$request_uri;
}
server {
    listen 443 ssl;
    server_name gallery.example.com;
    ssl_certificate /etc/ssl/gallery/fullchain.pem;
    ssl_certificate_key /etc/ssl/gallery/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    if ($http_host !~* "^gallery[.]example[.]com(:443)?$") { return 421; }

    root /srv/font-gallery/public;
    include mime.types;
    default_type application/octet-stream;
    autoindex off;
    client_max_body_size 128m;
    client_body_timeout 20s;
    fastcgi_read_timeout 60s;
    add_header X-Content-Type-Options nosniff always;
    add_header Strict-Transport-Security "max-age=31536000" always;
    add_header Content-Security-Policy "default-src 'none'; script-src 'self'; style-src 'self'; style-src-attr 'unsafe-inline'; font-src 'self' blob:; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'" always;

    location ~ (^|/)[.] { return 404; }
    location ~ ^/(?:static/[a-zA-Z0-9_./-]+[.](?:css|js|svg)|favicon[.]svg)$ { try_files $uri =404; }
    location /static/ { return 404; }
    location / {
        fastcgi_param QUERY_STRING $query_string;
        fastcgi_param REQUEST_METHOD $request_method;
        fastcgi_param CONTENT_TYPE $content_type;
        fastcgi_param CONTENT_LENGTH $content_length;
        fastcgi_param REQUEST_URI $request_uri;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param SERVER_PROTOCOL $server_protocol;
        fastcgi_param SERVER_NAME $server_name;
        fastcgi_param SERVER_PORT $server_port;
        fastcgi_param REMOTE_ADDR $remote_addr;
        fastcgi_param REDIRECT_STATUS 200;
        fastcgi_param HTTP_HOST $http_host;
        # Не используйте $document_root$fastcgi_script_name: выполняется только этот файл.
        fastcgi_param SCRIPT_FILENAME /srv/font-gallery/release/index.php;
        fastcgi_param HTTPS on;
        fastcgi_param HTTP_AUTHORIZATION $http_authorization;
        fastcgi_pass unix:/run/php/font-gallery.sock;
    }
}
```

Если используете IPv6, добавьте соответствующие `listen [::]` для всех четырёх серверов, сохранив default-блоки. Перед публикацией проверьте `nginx -t`, HTTPS и переадресацию, отказ для неизвестного Host (в том числе с правильным SNI), отсутствие доступа к `/.private/`, `/.git/`, `/database/`, `/vendor/` и `/admin-ui/`. Проверьте CSP на staging в режиме `Content-Security-Policy-Report-Only`: каталог, сравнение, вход, предпросмотр нового файла и скачивание. Только затем включите принудительную CSP и HSTS. Если используется Apache, сохраняйте тот же принцип отдельного webroot: публичные статические файлы и явная маршрутизация всех динамических запросов в единственную точку входа, а не публикация корня репозитория.

### Ресурсы, база и зависимости

- В рабочем PHP-FPM задайте `upload_max_filesize=20M`, `post_max_size=128M`, `max_file_uploads=108`, `enable_post_data_reading=Off`, `display_errors=Off`, `log_errors=On`. Так приложение разбирает multipart POST и PUT только после авторизации. Предел для JSON входа — 8 КиБ, для JSON с метаданными и поля multipart `data` — 4 МиБ; файлы по-прежнему до 20 МиБ каждый и 128 МиБ на тело multipart. PHP может буферизовать большое текстовое поле multipart до проверки его размера. Согласуйте лимит тела с прокси, настройте тайм-ауты чтения тела и выполнения, ограничьте число воркеров по RAM и бюджету подключений PostgreSQL. `memory_limit=256M` можно взять как стартовую точку и проверить многокомпонентные загрузки под нагрузкой. Держите временные загрузки и архивы на диске с квотой: 128 МиБ на один запрос загрузки не ограничивает размер ZIP из уже сохранённых начертаний. Ограничивайте конкурентные скачивания на фронтенде и оставьте запас на файлы и ZIP, пока идёт сборка.
- Вход ограничен общей для всех PHP-воркеров таблицей PostgreSQL: до пяти запросов в минуту с одного IPv4 или IPv6-префикса /64 и до 30 всего. После исчерпания бюджета действует пауза до 60 секунд (ответ `429` с `Retry-After`); отклонённые запросы её не продлевают. Запросы из общей сети могут расходовать один лимит, поэтому при размещении закрывайте и `/admin`, и `/api/admin` через VPN или прокси с SSO и MFA, а не только скрывайте ссылку на панель.
- Токен административной панели хранится только в памяти вкладки; после перезагрузки пользователь входит снова. Сеансы проверяются в общей таблице PostgreSQL, а выход отзывает текущий сеанс на сервере. Новая версия не принимает старые токены: после обновления нужно войти заново. Не записывайте заголовок `Authorization` в access-логи.
- API изменения и удаления шрифта принимает точную текущую версию в заголовке `If-Match`. Сначала получите карточку через административный API и используйте её ETag. Ответ `428` означает, что версия не передана, `412` — что карточку уже изменили; перечитайте её перед повтором. Если прокси фильтрует заголовки, сохраняйте `If-Match`, `ETag` и `Authorization`.
- Сборка ZIP ограничена на одном сервере: `FONT_GALLERY_ZIP_BUILD_SLOTS` задаёт от 1 до 8 мест одновременной сборки (по умолчанию 2), `FONT_GALLERY_ZIP_MAX_SOURCE_BYTES` — бюджет исходных файлов и лицензии на один архив (по умолчанию и максимум 3 ГиБ). Пул должен использовать общий приватный временный каталог на локальном диске; задайте `sys_temp_dir`, доступный на запись только пулу. Планируйте объём с запасом на исходные файлы и ZIP и учитывайте общий объём на всех экземплярах. Если места заняты, сервер возвращает 503 с `Retry-After` без ожидания.
- Опциональный кэш ZIP: установите `FONT_GALLERY_ZIP_CACHE=1` и создайте `.private/zip-cache` с правами `0700` для пользователя PHP. Используйте локальный POSIX-совместимый диск, не публикуйте каталог. До 8 архивов по 64 МиБ хранятся одновременно; более крупные сборки идут без кэша. Готовый ZIP позволяет ответить на HEAD без чтения файлов из базы. При промахе HEAD собирает ZIP, чтобы сообщить тот же Content-Length, что и GET, но не меняет счётчик. При конкурирующей сборке одного слота возможен временный ответ 503; повторите скачивание позже.
- Перед выпуском сохраните резервную копию БД. Для существующей установки повторно запустите `php scripts/setup.php` и `php scripts/setup-admin.php` от владельца схемы с существующими закрытыми настройками. Они повторно применяют SQL без импорта и без смены пароля; `--reset-password` для обновления не нужен. Сделайте это перед обновлением PHP-кода. Публичная роль БД может обновлять только счётчик скачиваний в таблице `fonts`.
- Устанавливайте зависимости из lock-файлов; проверяйте `composer audit --locked` и `npm --prefix admin-ui audit`. Workflow GitHub Actions запускает тесты со временным PostgreSQL, собирает админку и проверяет зависимости; он не развёртывает сайт и не требует доступа к рабочей БД.
