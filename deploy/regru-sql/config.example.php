<?php
// Copy privately to the SQL release's private/config.php. Fill only on the host.
return [
    'FICUS_DB_SOCKET'=>'/path/to/mysql.sock',
    'FICUS_DB_NAME'=>'example_database',
    'FICUS_DB_USER'=>'example_app',
    'FICUS_DB_PASSWORD'=>'',
    'FICUS_API_ORIGIN'=>'https://diary.example.invalid',
    'FICUS_AUTH_KEY_BASE64'=>'',
    'FICUS_PHOTO_STORAGE_ROOT'=>'/private/example/photos',
    'FICUS_CLI_PRIVATE_DIR'=>'/private/example/receipts',
    'FICUS_SQL_READ_ONLY'=>'1',
];
