# Frontend SQL: локальный этап 7А

По умолчанию `npm start` и `npm run build` сохраняют Firebase-режим. Только
`npm run start:sql-local` / `npm run build:sql-local` выбирают `sql-local` при
сборке CRA. SQL-клиент принимает исключительно HTTPS origin localhost/loopback;
автоматического fallback нет. Этот режим нельзя публиковать как production.
Схема 13, серверные API и migrations 001–013 не изменены.

## Состав

`src/api/client.ts` — общий транспорт `/api/v1`: same-origin HttpOnly cookie,
CSRF в памяти, JSON и binary, abort/timeout, idempotency key и `If-Match`.
`ApiError` сохраняет HTTP status, code и Retry-After; повторы делает только
вызывающий код по явному действию пользователя. Конфликты 409 не скрываются.
Auth contract: `docs/server-auth.md`, `php/tests/fixtures/auth-contract.json`.
Для будущих доменов сохраняются существующие OpenAPI-файлы.

`src/api/session.ts` различает checking/authenticated/anonymous/error. Ошибка
bootstrap не означает logout. Generation, AbortController и `registerCache`
защищают от ответов предыдущего аккаунта. Будущие SQL-кеши обязаны регистрировать
очистку в этом клиенте; обработчик должен синхронно очищать свой кеш.
Старые Firebase-провайдеры/кеши в SQL-дереве не монтируются.

`AuthContext` выбирает ровно один provider. `AuthGuard` ожидает bootstrap и
показывает повторную проверку при ошибке. BroadcastChannel передаёт только
`changed`/`logout`, без идентификаторов и токенов. При фокусе выполняется проверка;
постоянного polling нет. Без BroadcastChannel другая вкладка обновится при фокусе.

`SqlApp` использует общий Router, Header, AuthGuard и стили AuthScreen.
Подключены вход/выход, приглашение, verify email, activation start/finish,
forgot/reset password, email-change confirmation и reauth. Заблокированный
аккаунт и неверный пароль получают одинаковую ошибку входа. Публичной формы
свободной регистрации нет; политика приглашений остаётся на сервере.
Остальные маршруты требуют входа и показывают временную недоступность разделов.

Inline bootstrap в начале HTML удаляет action fragment до загрузки ресурсов.
SQL entry извлекает proof однократно; форма держит его в ref до завершения,
смены формы, unmount или 15 минут. SID недоступен JS; CSRF не сохраняется.
SQL-дерево не импортирует Firebase и YandexMetrika. Google Fonts подключены
отдельно только в существующем Firebase App; локальный SQL использует fallback
шрифт. StrictMode в SQL entry не включён, поскольку fragment имеет единственного
потребителя; Firebase entry сохраняет прежний StrictMode.

## Локальный запуск

Требуются существующие Node/npm, PHP с pdo_mysql и sodium, Composer vendor,
loopback disposable MySQL. Выполнять из worktree. Ниже нет готовых паролей:
приватный пароль тестовой MySQL передаётся через окружение из прежнего приватного
источника, без вывода и изменения этого источника. Никакой production config.

1. Запустить существующий disposable MySQL на `127.0.0.1:33316`.
2. Установить окружение `FICUS_SQL_TESTS=isolated`, `FICUS_TEST_HOST=127.0.0.1`,
   `FICUS_TEST_PORT=33316`, `FICUS_TEST_USER` и `FICUS_TEST_PASSWORD`.
3. Создать новый приватный каталог внутри игнорируемого `.tools/`, например
   `.tools/sql-local-RUN`, и задать его абсолютный путь в
   `FICUS_LOCAL_PRIVATE_DIR`. Затем:

   ```text
   php -d extension=pdo_mysql php/dev/sql-local.php init
   ```

   Команда создаёт новую БД `ficus_frontend_<random>` и schema13, вызывает
   существующий `php/bin/auth.php first-admin` с случайным паролем через stdin,
   создаёт синтетический pending account и через CLI выдаёт activation grant.
   Приватные файлы runtime.json, account.txt, activation.txt и пустой photos/
   остаются только в этом каталоге. SQL/photo production не используются.
   Каталог не публиковать, не коммитить и не переносить в public.
4. Предоставить сертификат и ключ для localhost через `FICUS_LOCAL_TLS_CERT` и
   `FICUS_LOCAL_TLS_KEY`. Хранить их в игнорируемом приватном каталоге. Для
   HTTP smoke достаточно self-signed сертификата с SAN localhost: тест явно
   доверяет только указанному сертификату и проверяет TLS. Например:

   ```text
   openssl req -x509 -newkey rsa:2048 -nodes -days 7 -subj /CN=localhost -addext subjectAltName=DNS:localhost,IP:127.0.0.1 -keyout <PRIVATE_KEY_PATH> -out <LOCAL_CERT_PATH>
   ```

   Для браузера нужен доверенный владельцем локальный сертификат. Скрипты не
   меняют системное доверие, не обходят TLS-предупреждения и не отключают проверку.
5. В отдельных терминалах с указанным окружением:

   ```text
   php -d extension=pdo_mysql php/dev/sql-local.php serve
   npm run start:sql-local
   ```

   PHP слушает только `127.0.0.1:8086`, CRA — `127.0.0.1:3001`.
6. Для gateway задать `FICUS_LOCAL_CRA=http://127.0.0.1:3001` и запустить:

   ```text
   npm run serve:sql-local
   ```

   Открывать только `https://localhost:3443`. Gateway проксирует `/api/v1` к PHP,
   остальное к явно помеченному SQL CRA, `/ws` — для HMR. Origin браузера
   сохраняется. Cookie остаётся Secure, HttpOnly, SameSite=Lax, `__Host-`.
   Для проверки собранного SQL UI выполнить `npm run build:sql-local` и убрать
   `FICUS_LOCAL_CRA`: gateway читает только `.tools/sql-build`, не Firebase build/.

Windows: при необходимости указать абсолютный путь к PHP и `extension_dir`.
Его CLI-подпроцессы также должны видеть тот же extension_dir (php.ini/PHPRC).
Внешняя отправка SMTP в fixture всегда выключена. Permanent delete выключен.
Фотографии на этом этапе недоступны; photos/ — только пустое локальное хранилище.

## Outbox и повторяемые проверки

`php ... php/dev/sql-local.php outbox` доставляет очередь только в приватные
`mail-*.json` данного fixture; разрешены исключительно `@example.invalid`.
Открывать письма локально без публикации их содержимого. Повторный запуск
`init` в том же каталоге запрещён; каждый smoke использует новый fixture.
`invite` открывает регистрацию только этой одноразовой БД с лимитом 10 и
выдаёт приглашение для `invited@example.invalid` через существующий CLI.
Регистрация по умолчанию закрыта.

```text
php -d extension=pdo_mysql php/dev/sql-local.php invite
php -d extension=pdo_mysql php/dev/sql-local.php outbox
```

Перед запуском smoke остановить PHP и gateway на их тестовых портах. Создать
новый fixture, задать `FICUS_LOCAL_PHP_BINARY` (абсолютный PHP), TLS-пути и:

```text
node scripts/sql-smoke.cjs
```

Скрипт сам запускает/останавливает PHP и gateway; для CRA-варианта нужен уже
запущенный `start:sql-local` и `FICUS_LOCAL_CRA`. Проверяются HTML/JS SQL React
и реальный frontend API client → HTTPS → PHP → MySQL, 18 assertions. Cookie jar
существует только в Node test transport, не в приложении. Скрипт не исполняет
браузерный UI и не заменяет визуальную проверку. Пароль local account после
reset обновляется только в приватном account.txt. Тестовые БД сохраняются для
локального разбора; не применять команды удаления к другим БД.

Целевые SQL regressions: `php ... php/tests/sql-auth.php` с тем же isolated
MySQL environment. Они создают и удаляют собственную случайную `ficus_test_*` БД.

## Ручная проверка владельцем

1. С доверенным локальным TLS открыть `/`: дождаться bootstrap, получить login.
   В Network должны быть только localhost requests, без Firebase/аналитики.
2. Войти как `local@example.invalid`, пароль открыть из приватного account.txt.
   Обновить страницу: идентичность сохраняется. Разделы растений/ухода/фото
   показывают недоступность. Проверить reauth и сообщение о неверном пароле.
3. Открыть вторую вкладку. Выйти в первой: обе теряют защищённый экран.
   Без BroadcastChannel проверить обновление второй вкладки при фокусе.
4. Остановить PHP и обновить страницу: должно быть сообщение об ошибке, не
   anonymous redirect. Вернуть PHP и нажать повторную проверку.
5. Запросить восстановление, выполнить outbox, открыть ссылку из локального
   письма. Fragment должен исчезнуть немедленно; proof есть только в POST body.
   Установить свой случайный тестовый пароль, проверить вход и повторное
   использование ссылки (понятная ошибка). Аналогично verify-email.
6. В новом fixture проверить activation: код из activation.txt,
   `activated@example.invalid`, outbox, ссылка activation_email, повторный код
   и новый случайный пароль. Затем проверить вход.
7. В новом fixture выполнить invite/outbox, открыть invitation link, заполнить
   `invited@example.invalid`, затем verify из outbox и войти. Закрытая
   регистрация не предлагает самостоятельного создания аккаунта.
8. Проверить мобильную ширину и отсутствие токенов в адресной строке, storage,
   console и сетевых запросах к третьим сторонам. Блокировки/отзыв/истечение,
   429 и 503 дополнительно покрыты автоматическими auth/HTTP regressions.

## Зависимости следующих этапов

| Область | Оставшиеся Firebase-зависимости |
| --- | --- |
| 7Б: коллекция и карточки | `hooks/usePlants.jsx`, PlantsProvider, PlantsPage, PlantActions; Firestore subscriptions/mutations |
| Заметки, wishlist, saving, продажи | `usePlants`, PlantNotes/Wishlist/PlantsSaving/PlantSales; ownership/account state |
| Уход и история | CarePage, `services/bulkCare.js`, `services/careHistory.js`; Firebase token based Node adapters |
| Фото | `usePlantPhoto`, `plantPhotos`, `plantPhotoCache`; Firebase identity, signed URL cache и существующий Node photo backend |
| Аккаунт | AccountPage, `useAuthForm`, FirebaseAuthProvider, `firebase.js`; Firebase sensitive operations |
| Аналитика и production shell | App/YandexMetrika остаются только в существующем режиме |

При каждом переносе домена требуются собственный SQL DTO, registerCache cleanup,
отмена запросов, отсутствие подписок предыдущего аккаунта и соответствующие
OpenAPI regressions. Здесь эти разделы не переносились. Node/Vercel/Firebase
dependencies сохранены; production activation, cleanup и migration не выполняются.
