<?php
// Copy privately to private/roles.php; this is used only by the CLI.
return [
    'mig'=>['FICUS_DB_USER'=>'example_migrator','FICUS_DB_PASSWORD'=>''],
    'ro'=>['FICUS_DB_USER'=>'example_reader','FICUS_DB_PASSWORD'=>''],
    'smtp'=>[
        'FICUS_SMTP_HOST'=>'smtp.example.invalid','FICUS_SMTP_PORT'=>'465','FICUS_SMTP_ENCRYPTION'=>'smtps',
        'FICUS_SMTP_FROM'=>'diary@example.invalid','FICUS_SMTP_USERNAME'=>'diary@example.invalid','FICUS_SMTP_PASSWORD'=>'',
    ],
];
