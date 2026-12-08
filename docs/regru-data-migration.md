# Подготовка и однократный перенос данных на Рег.ру

Статус после перехода: DNS и HTTPS работают на Рег.ру, фотографии перенесены,
исходный ruleset Firestore восстановлен и ручная проверка владельцем пройдена.
Vercel отключён от Git-репозитория, блокировка старого backend сохранена.
Дальнейшие команды ниже — архивная процедура переноса, а не текущий план действий.
Резервные копии, исходные фотографии Yandex и проект Vercel сохраняются.

Для завершения работы с временным migration SSH-ключом сначала сравнить его
публичный SHA-256 fingerprint со строкой restricted key в `authorized_keys`.
Удалять только эту строку и соответствующий локальный private key; connection
profile и receipts не переносить. GitHub Actions deploy key и его Secrets
не менять. Перед удалением проверить успешный автоматический деплой из `main`.
Удаление ключа выполняется отдельным действием владельца после подготовки.

Ключи Yandex остаются на компьютере оператора. Фотографии передаются с этого
компьютера напрямую на Рег.ру по SSH. GitHub не получает ключи Yandex, фотографии,
резервные копии или приватные receipts. Новых bucket и промежуточных облачных
хранилищ нет. Firestore остаётся тем же: документы, ключи и структура не меняются.

## Граница подготовки

Сейчас разрешены read-only инвентаризация/backup, сохранение действующих Rules,
установка приватных инструментов приёма и проверка доступа/свободного места.
Не применять Vercel Deny, не запускать `--freeze` и `--copy` до отдельной команды
владельца начать миграцию. Перед остановкой сообщить, что подготовка завершена.

Все пути и project ID ниже фиктивные. Настоящие значения находятся только в
приватных файлах вне Git. Shell-команды даны отдельными однострочными блоками.

## Резервная копия и план

```sh
node --env-file=/PRIVATE/source.env scripts/backup-firestore-complete.cjs --project example-project
```

`backups/<unique-run>/` исключён из Git. Копируются все поля всех `plants`
(wishlist, корзина, владельцы, история, legacy-фото и ключи), остальные корневые
коллекции и tickets. Все чтения и контрольные aggregation count выполняются на
одном серверном `readTime`. ProtoJSON сохраняет типы Firestore. В конце проверяется
отсутствие подколлекций: неожиданная вложенная коллекция останавливает процедуру,
чтобы не объявить неполный backup полным. Для каждого файла записан SHA-256;
`complete-integrity.json` создаётся только после проверок всей копии.

```sh
node scripts/backup-firestore-complete.cjs --verify /PRIVATE/BACKUP_RUN
```

Сохранить опубликованный ruleset без изменения production:

```sh
node --env-file=/PRIVATE/source.env scripts/regru-freeze.cjs --prepare /PRIVATE/BACKUP_RUN/freeze-state.json
```

Исходный `firestore.rules` сохраняется. Отдельный `firestore.migration-freeze.rules`
с deny-all не применяется обычным деплоем. Создать локальный предварительный план:

```sh
node --env-file=/PRIVATE/source.env scripts/prepare-regru-migration.cjs --snapshot /PRIVATE/BACKUP_RUN --output /PRIVATE/preparation-receipt.json
```

Проверяются наличие всех photoKey/photoThumbKey в Yandex, принадлежность ключей
владельцу/растению и размеры. План имеет `freezeConfirmed=false` и **не разрешает
копирование**. Подготовительный snapshot не заменяет окончательную копию после
остановки записи. Фотографии можно заранее сохранить в том же приватном backup:

```sh
node --env-file=/PRIVATE/source.env scripts/export-regru-photos.cjs --destination /PRIVATE/BACKUP_RUN/photo-export
```

Это read-only выгрузка на компьютер, без передачи на хостинг. Экспорт внутрь
публичных/отслеживаемых каталогов репозитория запрещён; допускаются только
игнорируемые `backups/`, `migration-data/` или приватная директория вне репозитория.

## Однократная настройка прямого SSH

Приватный профиль по образцу `deploy/regru/ssh-migration.example.json` хранится вне
Git. В нём адрес/порт SSH, пользователь, BASE, путь к локальному private key и
known_hosts. Для нового ключа рекомендуется `restricted=true` и строка
authorized_keys с опциями `restrict,command="bash BASE/private/app/bin/regru-ssh-migration.sh"`.
Dispatcher принимает только `preflight`, `copy`, `verify`: без shell/SFTP,
форвардинга портов и доступа к произвольным командам. Private key никогда не
передаётся на сервер или GitHub. На сервер добавляется только public key.

Для первого подключения укажите `hostKeySha256`, полученный по доверенному
каналу — из ISPmanager/поддержки или из публичного host key на самом сервере:

```sh
ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub -E sha256 | awk '{print $2}'
```

Это отпечаток публичного ключа сервера, не приватный ключ. Если файл недоступен,
нужно получить отпечаток в поддержке или использовать уже проверенный known_hosts.
Один только ssh-keyscan не является подтверждением доверия. Клиент сначала
сравнивает результат сканирования с указанным отпечатком и лишь затем сохраняет
known_hosts. Всегда применяется `StrictHostKeyChecking=yes`.

Если Windows `ssh-keyscan` завершается ошибкой `Unsupported KEX`, это ещё не
означает несовпадение отпечатка. Можно использовать ранее доверенную строку
из Windows known_hosts, предварительно сопоставив точный адрес/порт и SHA-256
с приватным профилем. Не принимать новый ключ автоматически и не отключать
проверку сервера. Тайм-аут до SSH-баннера также предшествует проверке ключа:
это отдельная ошибка соединения, а не повод менять доверенный отпечаток.

Перед остановкой приложения проверить прямой доступ без передачи фото:

```sh
node --env-file=/PRIVATE/source.env scripts/transfer-regru-photos.cjs --check --connection /PRIVATE/connection.json --receipt /PRIVATE/preparation-receipt.json
```

На сервере проверяются CLI PHP 8.4, проект, приватные пути/права, свободное место,
IAM-чтение Firestore и соответствие подготовленному snapshot. Пользовательские
данные не печатаются, файлы фотографий не создаются. При изменении живых документов
после предварительного backup нужно обновить backup и план, а не игнорировать ошибку.

Для подготовки приватного receiver и независимой проверки места используется
`.github/workflows/regru-data.yml`. Он запускается только push в feature-ветку
с точным сообщением `migration: preflight REG.RU data transfer`. Используются
только существующие SSH Secrets и публичный project ID. Он устанавливает
миграционные CLI helpers в `BASE/private/app`, проверяет права, минимум 48 MiB
места, hard-link publication и IAM-чтение. Он не получает исходные ключи/receipts,
не копирует фото и не останавливает приложение. Обычный push и PR пропускают job.

## Остановка записи — только после разрешения владельца

Для автоматического выполнения описанной ниже последовательности предусмотрен
один локальный запуск. Сначала можно выполнить `--prepare`: он создаёт свежий
backup/план, сохраняет Rules и проверяет прямой SSH, не останавливая приложение.
`--execute` допустим только после отдельного разрешения владельца и ручного
Vercel Deny; он выполняет freeze, выдержку 360 секунд, окончательный backup,
пакетный copy и проверку. Результат сохраняется приватно. При ошибке запись
остаётся заблокированной: автоматического rollback, DNS или удаления нет.

```sh
node --env-file=/PRIVATE/source.env scripts/run-regru-migration.cjs --prepare --connection /PRIVATE/connection.json --output /PRIVATE/prepared-result.json
```

```sh
node --env-file=/PRIVATE/source.env --env-file=/PRIVATE/migration.env scripts/run-regru-migration.cjs --execute --connection /PRIVATE/connection.json --output /PRIVATE/completed-result.json
```

Следующие шаги объясняют эту процедуру и позволяют отдельно повторить проверку
или продолжить копирование после обрыва. Не запускать одновременно с controller.

1. Владелец выходит из старого приложения и закрывает вкладки на устройствах.
   Останавливаются другие административные скрипты, способные писать в Firestore
   или Yandex. До окончания не редактировать данные на новом хостинге.
2. В Vercel создать временное проектное Firewall Custom Rule: Deny для всех путей,
   методов и production/preview URL, без исключений. Сохранить исходное состояние
   firewall для отката. Не удалять проект, deployments, домен или environment.
   Пауза только production недостаточна, если preview API ещё доступен.
3. Приватная переменная `REGRU_OLD_ORIGINS` содержит JSON-массив всех старых origins:
   основной `https://ficus-diary.ru`, production `.vercel.app` и доступные preview/
   deployment aliases. Проверяются GET/POST `/api/photos`: допустим только
   платформенный 403/503. Ответ приложения 401/405 не подтверждает блокировку.
   Без Vercel-токена это одно действие оператора в Vercel; сам скрипт не меняет firewall.
4. Закрыть прямую запись браузеров временными Rules. Vercel API использует IAM,
   поэтому его блокировка отдельно обязательна, даже при запрете клиентской записи.

```sh
node --env-file=/PRIVATE/source.env --env-file=/PRIVATE/migration.env scripts/regru-freeze.cjs --freeze /PRIVATE/BACKUP_RUN/freeze-state.json
```

Команда сначала проверяет старые API и неизменность исходного ruleset. Затем
сохраняет приватный intent, публикует временный deny-all и перечитывает его.
Исходный ruleset не удаляется. Полученный `.frozen.json` хранится приватно.
При неоднозначной сетевой ошибке не повторять операцию вслепую: сравнить текущий
ruleset с сохранённым состоянием. Сейчас временные Rules не опубликованы.

5. Выдержать минимум 360 секунд после подтверждения freeze: старые функции
   завершаются, ранее выданные PUT URL истекают. Агент может выдержать интервал
   автоматически. Затем создать новую **полную** резервную копию; старую не заменять.
6. Создать окончательный локальный receipt из новой копии и frozen state:

```sh
node --env-file=/PRIVATE/source.env scripts/prepare-regru-migration.cjs --snapshot /PRIVATE/FINAL_BACKUP_RUN --output /PRIVATE/frozen-receipt.json --freeze-state /PRIVATE/BACKUP_RUN/freeze-state.json.frozen.json
```

Перепроверяются live frozen ruleset и блокировка старых API. Snapshot должен
следовать за выдержкой; receipt для copy действует один час. Он содержит только
project ID, времена, количества/размеры, origins и digest ID/updateTime документов,
без полей документов, UID и ключей файлов. Receipt остаётся на компьютере и
передаётся только непосредственно в приватный receiver Рег.ру через SSH.

## Одно пакетное копирование

```sh
node --env-file=/PRIVATE/source.env scripts/transfer-regru-photos.cjs --copy --connection /PRIVATE/connection.json --receipt /PRIVATE/frozen-receipt.json --export-dir /PRIVATE/FINAL_BACKUP_RUN/photo-export
```

Клиент выполняет exporter локально и использует один SSH-сеанс для всех недостающих
файлов. Данные не проходят через GitHub. Переносится весь опубликованный
`plants/<sha256(uid)>/<plantId>/photos/<uuid>.webp`: оригиналы, миниатюры, wishlist,
корзина и старые версии. Staging `uploads/` не переносится. Структура и байты
сохраняются без декодирования или перекодирования. Новых bucket/архивов/облачных
хранилищ нет; локальный export — часть существующей приватной резервной копии.

Exporter проверяет If-Match, размер, обычный MD5 ETag, SHA-256 локальной записи и
неизменность полного списка ключей/размеров/ETag до/после. Multipart ETag не
трактуется как MD5. Манифест завершения публикуется атомарно.

Receiver работает только через авторизованный SSH, вне document root. До записи
он проверяет receipt, соответствие live Firestore окончательному snapshot и
все существующие целевые файлы. Совпадающие файлы пропускаются. Несовпадение
останавливает процесс, существующие файлы не заменяются. Каждая новая фотография
пишется временно в ту же приватную директорию, проверяется SHA-256 и публикуется
через hard link без возможности заменить существующий файл. Права 0700/0600.

После копирования перечитываются все файлы, сверяются количество/размеры/SHA-256,
все photoKey/photoThumbKey и их принадлежность, а также digest ID/updateTime всех
документов. Любое изменение заметок, корзины или других полей после окончательной
копии не позволяет подтвердить миграцию. Только после проверки сохраняются
приватные manifest/receipt и `verified.txt` в `BASE/private/migration/<run>/`.
Ни один документ Firestore не изменяется. В Yandex используются только LIST/GET.

При обрыве связи уже проверенные новые файлы сохраняются, незавершённый файл
не публикуется. Повторить один пакетный запуск: он докопирует недостающее, без
ручного выбора файлов, перезаписи или удаления. Если receipt устарел, обновить
окончательную копию/план, сохраняя блокировку записи.

Отдельная повторная проверка в том же окне до открытия записи:

```sh
node --env-file=/PRIVATE/source.env scripts/transfer-regru-photos.cjs --verify --connection /PRIVATE/connection.json --receipt /PRIVATE/frozen-receipt.json --export-dir /PRIVATE/FINAL_BACKUP_RUN/photo-export
```

## После переноса

Сообщить результат и остановиться перед DNS. Переключение DNS, выпуск SSL и
проверка авторизации выполняются отдельным согласованным действием. До валидного
HTTPS не входить в аккаунт на Рег.ру. После готовности нового сайта восстановить
ровно исходный ruleset; старые API должны оставаться заблокированными:

```sh
node --env-file=/PRIVATE/source.env scripts/regru-freeze.cjs --restore /PRIVATE/BACKUP_RUN/freeze-state.json.frozen.json
```

После проверки нового приложения удалить только строку временного restricted SSH
ключа из authorized_keys и его локальную приватную копию. Существующий GitHub
deploy key, конфигурация, резервные копии и исходные объекты Yandex сохраняются.

При ошибке до открытия записи можно оставить freeze для исправления или вернуть
исходные Rules, затем отдельно убрать Vercel Deny. После новых записей на Рег.ру
простой возврат Node/S3 уже не является корректным откатом. Автоматического удаления
целевых фотографий, восстановления документов или изменения DNS нет.

Источники: [Vercel WAF Custom Rules](https://vercel.com/docs/vercel-firewall/vercel-waf/custom-rules),
[Firestore Rules и серверный IAM](https://firebase.google.com/docs/firestore/security/rules-conditions).
