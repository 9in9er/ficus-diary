<?php
// Copy to BASE/private/config.php. Never place this file or credentials in document root.
return [
    'project_id' => 'example-firebase-project',
    'service_account_file' => '/home/EXAMPLE/ficus/private/firebase-service-account.json',
    'storage_root' => '/home/EXAMPLE/ficus/private/photos',
    'public_origin' => 'https://diary.example.com',
    'signing_key_base64' => '', // base64_encode(random_bytes(32)), generated privately on the host
    'enable_permanent_delete' => false,
    'diagnostic_token' => '', // empty disables diagnostics; independent random secret, >=32 characters
    'diagnostic_until' => 0, // Unix timestamp, <= one hour ahead; reset to 0 after checking
];
