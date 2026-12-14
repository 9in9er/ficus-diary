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

## Этап 7Б: основная коллекция

После входа `/` перенаправляет на `/plants`. SQL composition переиспользует
PlantCard, PlantForm, WateringSettingsForm, PlantsToolbar, Header/navigation,
ModalDialog, grid layout, иконки и SCSS. Firebase PlantsPage/usePlants сохранены.
`useSqlPlants` предоставляет account-scoped PlantStore, единственный API client
берётся из SqlAuthProvider. Новых endpoints, migrations и dependencies нет.

`src/api/plants.ts` содержит Plant/Note/Settings/Quota DTO, PlantApi и PlantStore.
DECIMAL strings, calendar days, photo references/generation и operative care
сохраняются; SQL source envelopes исключены. PATCH включает только изменённые
пользовательские поля и захваченную при открытии revision. При 409 поля формы
сохраняются. Явная загрузка новой версии переносит только пользовательские
изменения поверх актуальной базы, сохраняя остальные изменения другой вкладки.
Owner/photo/archive/revision не включаются в generic PATCH.

Используются GET/POST `/plants`, GET/PATCH `/plants/{id}`, GET `/plants/quota`,
GET/POST `/plants/{id}/notes`, PATCH/DELETE одной заметки и GET/PATCH `/settings`
под `/api/v1`. Quota уже приходит в list, отдельный GET доступен domain client.
Клиент 7А уточнён для существующего settings contract: If-Match 0 допустим при
первом сохранении, отрицательные/дробные revisions остаются запрещены.

API использует offset/limit. Загружаются 50 карточек, остальные — кнопкой
«Показать ещё». Поиск (debounce 250 мс), date/name/watering/check, скрытые,
пересадка и due filter выполняются сервером до пагинации. Изменение query
отменяет старую страницу и сбрасывает offset. ID страниц дедуплицируются;
старый DTO/settings GET не заменяет более новую revision. Обновление выборки
начинается с первой страницы, без автоматической загрузки всей коллекции.

Список содержит последние три заметки и operative care, без N+1 HTTP/истории.
Полные заметки открываются явно, страницами по 100 в исходном ordinal порядке.
CRUD меняет одну запись с её revision. Legacy-текст не обрезается; network/409
сохраняют текст редактора. После mutation обновляются карточка и открытые notes.
Обычный PATCH требует mutation + GET одной карточки. Изменения membership/order
обновляют текущую первую страницу; settings/полная история заново не читаются.

Create без фотографии использует прежний idempotency key/payload до получения
определённого результата. После потерянного ответа/5xx повторяет именно тот же
запрос; изменение payload до разрешения неизвестного результата блокируется.
Первый подтверждённый 4xx позволяет исправить поля. При неизвестном результате
auth/rate rejection повтора не меняет прежний key; поля временно блокируются,
а повтор сохранения остаётся доступен. Неудачный последующий refresh
показывается отдельно и не превращает подтверждённый create в новую mutation.
Pin/hidden/replanted используют существующие boolean fields; скрытие не удаляет.
Smart/fixed/off сохраняются только кнопкой формы, fixed interval 1–365;
существующий расчёт полива переиспользован, care mutations не подключены.

SQL preferences: plantsSortMode, plantsGridColumns (2/3/4/5/8), plantsMobileCompact;
общий layer также поддерживает wishlistSortMode/wishlistGridColumns. UI применяет
их только после server success, сохраняет остальные keys и обрабатывает 409.
Коллекция и account preferences не пишутся в localStorage/IDB.

registerCache очищает entities/pagination/preferences/attempts при logout,
смене аккаунта и подтверждённом отзыве. Generation отменяет запросы/старые ответы.
На focus/online сначала подтверждается session. Подтверждение того же аккаунта
сохраняет черновики и неизвестный create; другая identity очищает всё. Ошибка
фоновой проверки скрывает защищённый SQL UI, сохраняя свои поля в памяти до retry.
Первичный bootstrap по-прежнему ждёт проверки; Firebase guard сохраняет прежнее
поведение. Фоновое обновление коллекции отложено, пока есть открытый редактор
или текст черновика, и выполняется после сохранения/отмены. Polling нет.

Фото — placeholder в прежнем месте карточки. FirebasePlantPhoto вызывается
только Firebase-сборкой; photo keys остаются в DTO и не отправляются редактором.
Upload/read фото, запись ухода, статистика, wishlist, продажи и корзина недоступны.
Уход/statistics/корзина отключены с пояснением; другие неподключённые команды
показывают сообщение без запроса и ложного успеха. CSS/размеры/иконки не менялись.

### Коллекционный smoke и замеры

На новом fixture по инструкции 7А задать `FICUS_SQL_COLLECTION_SMOKE=1`, затем
запустить `node scripts/sql-smoke.cjs`. Harness использует тот же HTTPS gateway,
PHP, реальные PlantApi/PlantStore/SqlSession и disposable MySQL. Проверяет lost
create reply с подтверждением той же session, notes, pin/hide/replant, watering
settings, preferences, глобальный поиск/пагинацию и очистку logout.

`php ... php/dev/sql-local.php seed-collection` разрешён только CLI isolated
fixture с `FICUS_LOCAL_COLLECTION_SIZE=100`, `500` или `1000`. Он добавляет
synthetic plants local account без фотографий/истории. Smoke использует его
для ограниченных замеров и печатает только размеры/счётчики. Масштабная SQL
performance matrix не запускается. Fixture остаётся в ignored .tools.
Целевые regressions: `php -d extension=pdo_mysql php/tests/sql-collection.php`
с прежним isolated MySQL environment; собственная ficus_test_ БД удаляется
finally, permanent delete и SMTP выключены.

### Ручная проверка коллекции

1. Войти в свежий synthetic fixture, открыть `/plants`: loading, затем пустой
   список. Создать растение без фото, с 0 ценой и календарной датой, отдельно
   без цены. Обновить страницу и проверить значения.
2. Открыть редактор: имя/дата/цена/описание/ссылки/полив. Отмена не делает PATCH.
   Сохранить fixed 1/365, off/smart. Upload отсутствует, photo refs сохраняются.
3. Из меню закрепить, скрыть, найти через «Скрытые», вернуть видимость,
   поменять пересадку и её фильтр. Неперенесённые команды не меняют данные.
4. Добавить четыре заметки: на карточке три. Открыть все, изменить/удалить одну,
   проверить порядок. При network/409 текст редактора должен остаться;
   legacy-текст не обрезается. Explicit reload сохраняет введённый текст.
5. Создать dataset через seed-collection/smoke. Дозагрузить страницу кнопкой.
   Найти незагруженное растение, сменить сортировки и комбинировать фильтры:
   результаты должны относиться ко всей коллекции.
6. Проверить regular/compact desktop grid, mobile width ≤480 и mobile compact.
   Поменять доступные колонки, обновить страницу: SQL preferences сохраняются.
7. В двух вкладках открыть одну карточку. В первой изменить описание, во второй
   имя со старой revision: получить 409, сохранить имя в форме. Нажать загрузку
   актуальной версии: описание первой вкладки сохраняется. Проверить поля,
   повторить save. Аналогично проверить notes и preferences conflicts.
8. На медленном соединении сменить поиск/фильтр: старые ответы не появляются.
   Остановить PHP: initial/load-more errors имеют retry; уже загруженные
   страницы при ошибке дозагрузки сохраняются.
9. Проверить focus/online без черновиков (session, затем settings/первая страница)
   и с несохранённой заметкой (текст остаётся, refresh отложен). При ошибке session
   защищённый UI скрыт до retry. После подтверждённого отзыва данных нет.
10. Выйти во время загрузки/сохранения, войти другим synthetic account: старые
    карточки/формы/notes/prefs и поздние ответы не показываются. В Network только
    localhost `/api/v1`, нет Firebase, `/api/photos`, внешних фото и полной истории
    для каждой карточки.

HTTP smoke и jsdom/component tests не являются визуальной браузерной проверкой.
Если browser access host недоступен, сценарий выполняет владелец с доверенным
локальным TLS; тяжёлый browser stack не требуется.

## Этап 7В: вишлист, корзина и продажи

`/plants` и `/wishlist` находятся под общим SqlPlantDomain provider. PlantStore
сохраняет одну entities map и независимые query states: collection, wishlist,
sold, trash (коллекция/продажи), wishlistTrash. На переходе отменяется старый
list request; search/sort/filters сохраняются раздельно. Inactive-разделы не
подгружаются. Все страницы используют прежние limit50/offset, explicit load-more,
initial/more errors, retry, deduplication и account generation. Новый query не
смешивается со старым, включая быстрый выход из продаж до загрузки сводки.

Переиспользованы WishlistCard/WishlistForm/WishlistDetails, PlantCard,
PlantSaleDialog, SalesSummary, PlantsToolbar/navigation, ModalDialog и SCSS.
В основной коллекции кнопка «Архив» открывает прежние вкладки «Проданные» и
«Корзина». У вишлиста отдельная корзина, wishlistSortMode и wishlistGridColumns.
Показатели заголовка приходят из total текущего SQL query; незагруженные архивные
счётчики не выдумываются. Notes UI в WishlistCard раньше отсутствовал и не
добавлялся; серверные заметки вишлиста сохраняются при переходах. В проданных
и корзине заметки доступны для чтения с явной lazy-дозагрузкой.

Дополнительно подключены POST `/plants/{id}/acquire`, `/trash`, `/restore`, `/sale`,
DELETE `/plants/{id}/sale`, GET `/plants/sales-summary` под `/api/v1`.
Create вишлиста отправляет isWishlisted:true, edit — обычный allowlisted PATCH.
Photo upload/read по-прежнему отсутствует; placeholder сохраняет место фото.
Ни один lifecycle запрос не отправляет owner/photo/archive/source fields.

SQL-семантика сохранена:

- Acquire сохраняет ID/описание/ссылки/notes/refs/цену, снимает wishlist,
  pin/hidden/replanted и задаёт createdAt/acquiredAt по серверному контракту.
  Без явной acquiredAt день выбирает сервер в timezone аккаунта. Примерная
  wishlist цена может оставаться текстом; серверная нормализация определяет
  применимую numeric acquisition price. Редактор не очищает raw price сам.
- Trash задаёт deletedAt, снимает pin/hidden, сохраняет остальные flags,
  acquisition/sale/content/photo/history. Restore снимает только deletedAt:
  wishlist имеет приоритет над sold, затем active collection. Поэтому legacy
  wishlist+sold после restore остаётся wishlist; acquire такой записи сохраняет
  sold flag и переводит её в проданные. Restore не отменяет продажу.
- Sale сохраняет acquisition отдельно, записывает salePrice/soldAt и снимает
  pin/hidden. Cancel-sale очищает только salePrice/soldAt и pin/hidden, сохраняя
  ID, acquisition, notes, refs и care archive. Проданные не входят в active care.
- Permanent delete/очистка корзины в SQL UI отключены. Firebase-компоненты
  сохранены. Никакого возрастного удаления, physical photo delete или cleanup
  jobs из-за trash нет; gate и SMTP остаются выключены.

После lifecycle читается актуальный компактный DTO, инвалидируются затронутые
membership caches, обновляется только активная первая страница. Неперенесённые
секции не перечитываются. Если открыт sold, обновляется сводка; иначе она только
инвалидируется до следующего открытия. Revision монотонна во всех разделах.
При 409 формы сохраняются и требуют explicit reload. Sale dialog удерживает
исходную revision до reload; поля и дата при этом сохраняются. Меню закрываются
после SQL-действия. Успех mutation с ошибкой последующего refresh не запускает
её повторно.

При неизвестном результате immutable payload/key/revision остаются в store.
«Повторить незавершённое действие/создание» использует именно исходный запрос,
даже после смены раздела/закрытия формы. Auth/rate отказ replay не меняет key.
Между вкладками CAS/серверная идемпотентность остаются обязательными; frontend
guards не заменяют owner checks. Logout сбрасывает все query states, finance
и replay snapshots и отменяет запросы предыдущего аккаунта.

SalesSummary читает серверные агрегаты всех применимых продаж, независимо от
загруженных карточек и текущего текстового поиска. Показывает прежние count,
«Получено с продаж», acquisition cost и «Разница», без новых графиков/методологии.
Trash/wishlist/отменённые продажи исключаются согласно API; hidden учитывается
сервером. Неполные суммы помечены, неизвестная цена не выдаётся за ноль, разница
не называется чистой прибылью. При ошибке есть retry без fallback к карточкам.
SQL money форматируется строками/BigInt cents в decimalMoney.ts, без float;
календарные acquisition/sale dates не преобразуются через UTC Date.

### Проверки 7В

На новом isolated fixture из инструкции7А установить
`FICUS_SQL_LIFECYCLE_SMOKE=1`, затем `node scripts/sql-smoke.cjs`.
Не включать одновременно collection measurement flag7Б: повтор 100/500/1000
для этого этапа не требуется. Harness сохраняет реальный HTTPS/CSRF/Origin/
HttpOnly contract, использует PlantStore/PlantApi и проверяет acquire→sale→
trash→restore→cancel-sale, ordinary/wishlist restore, lost sale reply/replay,
finance и logout. Он не исполняет React в браузере.

`seed-lifecycle-reference` и `seed-lifecycle-pages` — CLI-only команды existing
isolated fixture. Первая требует FICUS_LOCAL_PLANT_ID синтетического local
account и задаёт только синтетические imported refs/operative projection.
Вторая создаёт по5 synthetic позиций wishlist/trash/sold для небольших замеров.
Файлы фотографий не создаются/не читаются. Эти команды не применять вне fixture.

Целевые SQL regressions: прежний `php ... php/tests/sql-collection.php` с
`FICUS_SQL_LIFECYCLE_TESTS=isolated`. Дополняет41 базовую проверку142 lifecycle/
finance assertions, включая32 комбинации flags, сохранение care archive,
DECIMAL, replay, owner checks и отсутствие cleanup intents. Собственная test DB
удаляется finally. Production PHP handlers/API/schema не менялись.

### Ручная проверка 7В

1. Войти в свежий synthetic fixture, открыть wishlist напрямую. В Network должен
   загружаться wishlist, без collection/sold/trash prefetch. Создать без фото
   описание/ссылки/примерную цену, сохранить/отменить редактор. Изменить wishlist
   sort/grid: collection preferences сохраняются отдельно.
2. Поискать незагруженную позицию, дозагрузить50, сменить раздел и вернуться:
   параметры не смешиваются. На медленном соединении старый ответ не появляется.
3. Нажать «Уже у меня»: тот же ID/content/refs/notes сохраняются, позиция исчезает
   из wishlist и попадает в раздел по серверным flags. Проверить acquisition day.
4. Открыть sale dialog, ввести 0/0.10 и дату. При network/409 ввод сохраняется;
   reload обновляет revision, поля остаются до проверки/повторного save. При
   неизвестном результате выполнить replay с исходными данными.
5. Открыть архив продаж: проверить карточку и финансовую сводку. Search/pagination
   не должны менять общую серверную сумму. Исходная цена покупки не заменяется
   продажной. Неполные данные помечены; unknown отличается от0.
6. Проданное растение переместить в корзину: оно исчезает из sales/агрегатов.
   Restore возвращает его в sold с ценой/датой продажи. Только отдельная
   «Отменить продажу» возвращает обычную запись в active collection.
7. Отдельно trash/restore обычного растения и wishlist. Проверить даты удаления,
   notes/refs/history и flags. Окончательное удаление отключено и не делает
   запросов, никакого physical cleanup. Legacy wishlist+sold сохраняет приоритет.
8. Проверить обычную/компактную сетку, mobile/desktop, иконки и закрытие меню;
   фото остаются placeholder. В двух вкладках проверить stale revision и retry.
9. При неизвестном ответе закрыть форму/сменить раздел и выполнить глобальное
   «Повторить незавершённое действие»: новый key не создаётся, дубликата нет.
10. Выйти во время mutation/загрузки и войти другим synthetic account: старые
    разделы/финансы/поздние ответы не показываются. В Network нет Firebase,
    legacy `/api/photos`, signed photo reads, полной care history на карточку.

Визуальная проверка требует доступного браузера и доверенного local TLS.
При недоступности CUA helper эти пункты выполняет владелец, без установки
дополнительного тяжёлого browser stack и без обхода предупреждений TLS.

## Этап 7Г — уход

`/plants`, `/wishlist` и `/care` используют один домен аккаунта. PlantStore
хранит полные карточки, а CareStore хранит выборку задач, серверные счётчики и
состояние массовой операции. Прямой вход в `/care` загружает dashboard без
коллекции. Возврат в коллекцию обновляет её активную выборку. Выход очищает обе
выборки и незавершённые операции.

Карточки показывают прогноз SQL для smart, fixed и off. GET списка и детали
активного растения возвращает серверные forecast, nextCheck, wateringAt и
ссылки на записи оперативной истории. Dashboard отдаёт ту же оперативную историю
без заметок и полного архива. Ревизии в ссылках используются для удаления.
Отображение срока использует календарную дату аккаунта. Смена дня, возврат
фокуса и восстановление соединения обновляют данные без постоянного опроса.

POST `/api/v1/plants/{id}/care` принимает один запрос на полив, удобрение, проверку,
перенос или удаление записи. Проверка с немедленным поливом отправляется одной
командой. Переносы на 1, 2, 3 и 5 дней считает сервер. Если ответ потерялся,
повтор использует исходный запрос и ключ. При конфликте обновите данные и
снова откройте проверку. После обычного действия в коллекции обновляется одна
карточка. При фильтре по сроку проверки или сортировке по уходу перечитывается
активная страница, поскольку растение может сменить позицию или выйти из выборки.

GET `/api/v1/care` отвечает за поиск, пагинацию по 50 задач, порядок по сроку,
группы и глобальные счётчики. Режим «Предстоящие» показывает все будущие задачи,
а быстрый фильтр «В ближайшие 7 дней» ограничен неделей. Сортировка внутри группы
задана сервером, при равном сроке действует порядок по названию. Скрытые растения
исключены из задач, но могут учитываться в глобальном «Полито сегодня».

POST `/api/v1/care/bulk` обрабатывает группы по пять. Страница показывает
подтверждённый результат, пропуски с причинами, ошибки и остаток. При выходе
со страницы клиент заканчивает текущий запрос и оставляет продолжение на
кнопке «Продолжить массовое действие». Оно отправляет прежний operation ID,
момент, набор растений, исходные циклы и интервал. Продолжение доступно в
текущей сессии вкладки. Серверное окно продолжения составляет семь дней.

Для HTTPS smoke подготовьте новый синтетический fixture по инструкции 7А.
Установите `FICUS_SQL_CARE_SMOKE=1` и запустите `node scripts/sql-smoke.cjs`.
Локальная CLI-команда `seed-care-bulk` добавляет 20 записей для контрольного прогона.
Для целевых PHP проверок запустите изолированный `php/tests/sql-collection.php`
с `FICUS_SQL_CARE_TESTS=isolated`.

### Ручная проверка 7Г

1. В синтетической коллекции настройте smart, fixed и off. Проверьте диапазон
   fixed 1–365, срок на карточке, прогресс и состояние обучения.
2. Запишите полив и удобрение. Откройте краткую историю, проверьте дату и
   интервал, удалите одну запись. В Network проверьте care POST с If-Match,
   затем обновление карточки или текущей выборки.
3. Проверьте три состояния грунта и кнопку полива в диалоге готового грунта.
   Для атомарной проверки с поливом должен уйти один care POST. Проверьте
   переносы на 1, 2, 3 и 5 дней и дату повторной проверки.
4. Откройте `/care` напрямую. Проверьте группы и глобальные счётчики, быстрые
   фильтры, поиск за пределами первой страницы и ручную дозагрузку. Сверьте
   счётчики до и после поиска.
5. Проверьте компактные карточки на телефоне и desktop. На широком экране
   сетка доходит до четырёх колонок, на меньшем до трёх. Сверьте кнопку полива,
   размещение проверки и переноса, цвета и закрытие меню.
6. Выберите несколько растений, выполните массовый полив и перенос. Проверьте
   прогресс, пропуски, ошибки и завершённые группы. Прервите соединение после
   записи группы, смените страницу и продолжите с прежним operation ID.
7. Вызовите конфликт сменой цикла из другой вкладки. Проверьте сообщение
   и явное обновление данных. При потере ответа используйте повтор исходного
   запроса. При выходе прежняя операция должна исчезнуть.
8. Сверьте `/plants` и `/care` после одиночного и массового ухода. В Network
   проверьте отсутствие запросов к Firebase, legacy Node, загрузки полного
   архива и отдельного обновления каждого растения после bulk.

Визуальная проверка запланирована на 7Ж.
