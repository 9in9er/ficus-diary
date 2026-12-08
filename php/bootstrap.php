<?php
declare(strict_types=1);

use Ficus\Application;
use Ficus\Firestore;
use Ficus\LocalFiles;
use Ficus\PhotoService;
use Ficus\SignedLinks;
use Google\Auth\Credentials\ServiceAccountCredentials;
use GuzzleHttp\Client;
use Kreait\Firebase\Factory;

require __DIR__.'/vendor/autoload.php';

return static function (string $configFile): Application {
    $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    Application::privatePath(__DIR__, $documentRoot);
    $config = require Application::privatePath($configFile, $documentRoot);
    if (!is_array($config)) throw new RuntimeException('Invalid private configuration');
    $credentialsFile = Application::privatePath($config['service_account_file'] ?? '', $documentRoot);
    $credentials = json_decode(file_get_contents($credentialsFile), true, 32, JSON_THROW_ON_ERROR);
    if (($credentials['project_id'] ?? null) !== ($config['project_id'] ?? null)) throw new RuntimeException('Firebase project mismatch');
    $files = new LocalFiles(Application::privatePath($config['storage_root'] ?? '', $documentRoot));
    $key = base64_decode($config['signing_key_base64'] ?? '', true);
    if ($key === false) throw new RuntimeException('Invalid signing key');
    $links = new SignedLinks($key, $config['public_origin'] ?? '');
    // createFirestore() is deliberately never used; Firestore uses REST, no ext-grpc.
    $auth = (new Factory())->withServiceAccount($credentials)->withProjectId($config['project_id'])->createAuth();
    $db = new Firestore(new Client(), new ServiceAccountCredentials(['https://www.googleapis.com/auth/datastore'], $credentials), $config['project_id']);
    $photos = new PhotoService($db, $files, $links, ($config['enable_permanent_delete'] ?? false) === true);
    return new Application($photos, $files, $links,
        static fn(string $token): string => $auth->verifyIdToken($token, true)->claims()->get('sub'), $config);
};
