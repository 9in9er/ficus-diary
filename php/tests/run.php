<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});

use Ficus\{ApiError, Application, Database, Firestore, LocalFiles, MigrationVerifier, PhotoService, Rules, SignedLinks};
use Google\Auth\Credentials\ServiceAccountCredentials;
use GuzzleHttp\{Client, HandlerStack};
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

final class MemoryDatabase implements Database
{
    public array $records = [];
    public mixed $beforeTransaction = null;
    public mixed $afterCommit = null;
    public function get(string $path): ?array { return $this->records[$path] ?? null; }
    public function create(string $path, array $data): void {
        if (isset($this->records[$path])) throw new ApiError(409, 'Exists');
        $this->records[$path] = $data;
    }
    public function update(string $path, array $data): void {
        if (!isset($this->records[$path])) throw new ApiError(409, 'Missing');
        $this->records[$path] = $data + $this->records[$path];
    }
    public function delete(string $path): void { unset($this->records[$path]); }
    public function deleteCareEvents(string $plantId): void {
        foreach (array_keys($this->records) as $path) if (str_starts_with($path, 'plants/'.$plantId.'/careEvents/')) unset($this->records[$path]);
    }
    public function transaction(callable $callback): mixed {
        if ($this->beforeTransaction) { $hook = $this->beforeTransaction; $this->beforeTransaction = null; $hook($this); }
        $backup = $this->records;
        try { $result = $callback($this); } catch (Throwable $e) { $this->records = $backup; throw $e; }
        if ($this->afterCommit) { $hook = $this->afterCommit; $this->afterCommit = null; $hook(); }
        return $result;
    }
}

function eq(mixed $actual, mixed $expected): void { if ($actual !== $expected) throw new RuntimeException('Assertion failed'); }
function ok(bool $value): void { eq($value, true); }
function rejects(callable $callback, int $status): void {
    try { $callback(); } catch (ApiError $e) { eq($e->status, $status); return; }
    throw new RuntimeException('Expected API rejection');
}
function fails(callable $callback): void {
    try { $callback(); } catch (Throwable) { return; }
    throw new RuntimeException('Expected failure');
}
function webp(int $w = 800, int $h = 400): string {
    $image = imagecreatetruecolor($w, $h);
    imagefill($image, 0, 0, imagecolorallocate($image, 50, 180, 90));
    ob_start(); imagewebp($image, null, 80); $bytes = ob_get_clean(); imagedestroy($image); return $bytes;
}
$testRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ficus-tests-'.bin2hex(random_bytes(8));
mkdir($testRoot, 0700);
$roots = [];
function fixture(bool $plant = true, bool $delete = true): array {
    global $testRoot, $roots;
    $root = $testRoot.DIRECTORY_SEPARATOR.bin2hex(random_bytes(6)); mkdir($root, 0700); $roots[] = $root;
    $db = new MemoryDatabase();
    if ($plant) $db->records['plants/p1'] = ['userId' => 'owner', 'name' => 'Ficus', 'deletedAt' => null,
        'photo' => 'data:image/jpeg;base64,bGVnYWN5', 'notes' => ['keep'], 'isWishlisted' => false];
    $files = new LocalFiles($root);
    $links = new SignedLinks(str_repeat('x', 32), 'https://diary.example.com');
    $service = new PhotoService($db, $files, $links, $delete);
    return [$db, $files, $links, $service];
}
function claims(SignedLinks $links, string $url, string $purpose): array {
    parse_str(parse_url($url, PHP_URL_QUERY), $query); return $links->verify($query['token'], $purpose);
}
function upload(PhotoService $service, SignedLinks $links, string $bytes, bool $creating = false): array {
    $ticket = $service->run('owner', ['action' => 'upload', 'plantId' => 'p1', 'size' => strlen($bytes), 'creating' => $creating]);
    $service->put(claims($links, $ticket['url'], 'upload'), $bytes);
    return $ticket;
}
$fields = ['name' => 'Updated', 'acquiredAt' => '2026-11-19'];
$tests = [];
$tests['all five operations, immutable keys, dimensions, protected fields, legacy preservation and idempotency'] = function () use ($fields): void {
    [$db, $files, $links, $service] = fixture();
    $bytes = webp();
    $ticket = upload($service, $links, $bytes);
    $body = ['action' => 'commit', 'plantId' => 'p1', 'uploadId' => $ticket['uploadId'], 'fields' => $fields + ['userId' => 'intruder', '_photoDeleting' => true, 'photoKey' => 'forged', 'price' => 0, 'soldAt' => '2026-12-01', 'salePrice' => 100]];
    $keys = $service->run('owner', $body);
    ok(LocalFiles::owns('owner', 'p1', $keys['photoKey'])); ok($keys['photoKey'] !== $keys['photoThumbKey']);
    eq(array_slice(getimagesize($files->path($keys['photoKey'])), 0, 2), [800, 400]);
    eq(array_slice(getimagesize($files->path($keys['photoThumbKey'])), 0, 2), [300, 150]);
    eq($db->records['plants/p1']['userId'], 'owner'); eq($db->records['plants/p1']['notes'], ['keep']);
    eq($db->records['plants/p1']['photo'], 'data:image/jpeg;base64,bGVnYWN5');
    eq($db->records['plants/p1']['salePrice'], 100); ok(!isset($db->records['plants/p1']['_photoDeleting']));
    eq($service->run('owner', $body), $keys);
    rejects(fn() => $service->put(claims($links, $ticket['url'], 'upload'), $bytes), 409);
    $read = $service->run('owner', ['action' => 'read', 'plantId' => 'p1', 'variant' => 'thumbnail']);
    eq(claims($links, $read['url'], 'read')['key'], $keys['photoThumbKey']); eq($read['expiresIn'], 600);
    $service->run('owner', ['action' => 'link', 'plantId' => 'p1', 'photo' => 'https://example.com/image.jpg', 'fields' => $fields]);
    eq($db->records['plants/p1']['photoKey'], null); ok(is_file($files->path($keys['photoKey'])));
    eq($service->run('owner', ['action' => 'read', 'plantId' => 'p1']), ['url' => null]);
    rejects(fn() => $service->run('owner', $body), 409);
    rejects(fn() => $service->run('owner', ['action' => 'delete', 'plantId' => 'p1']), 409);
    $db->records['plants/p1']['deletedAt'] = '2026-12-01';
    $db->records['plants/p1/careEvents/watering_20261201'] = ['type' => 'watering'];
    $db->records['plants/other/careEvents/watering_20261201'] = ['type' => 'watering'];
    eq($service->run('owner', ['action' => 'delete', 'plantId' => 'p1']), ['deleted' => true]);
    ok(!isset($db->records['plants/p1/careEvents/watering_20261201']));
    ok(isset($db->records['plants/other/careEvents/watering_20261201']));
    ok(!isset($db->records['plants/p1'])); ok(!file_exists($files->path($keys['photoKey'])));
    eq($service->run('owner', ['action' => 'delete', 'plantId' => 'p1']), ['deleted' => true]);
};
$tests['atomic creation and wishlist field validation'] = function () use ($fields): void {
    [$db, $files, $links, $service] = fixture(false);
    $ticket = upload($service, $links, webp(20, 10), true);
    ok(!isset($db->records['plants/p1']));
    $result = $service->run('owner', ['action' => 'commit', 'plantId' => 'p1', 'uploadId' => $ticket['uploadId'], 'fields' => $fields]);
    eq($db->records['plants/p1']['photoKey'], $result['photoKey']); eq($db->records['plants/p1']['wateringLog'], []);
    eq(array_slice(getimagesize($files->path($result['photoThumbKey'])), 0, 2), [20, 10]);
    $wish = ['name' => 'Wish', 'description' => '', 'price' => '100', 'links' => ['https://example.com']];
    $service->run('owner', ['action' => 'link', 'plantId' => 'wish', 'creating' => true, 'isWishlisted' => true, 'photo' => 'https://example.com/p.webp', 'fields' => $wish]);
    ok($db->records['plants/wish']['isWishlisted']); ok(!isset($db->records['plants/wish']['wateringLog']));
    rejects(fn() => Rules::fields($wish + [], false), 400);
};
$tests['owner, ticket scope, expiry, trash and deletion locks'] = function () use ($fields): void {
    [$db, $files, $links, $service] = fixture();
    $ticket = upload($service, $links, webp());
    foreach (['read', 'upload', 'commit', 'link', 'delete'] as $action) {
        rejects(fn() => $service->run('intruder', ['action' => $action, 'plantId' => 'p1', 'uploadId' => $ticket['uploadId'], 'size' => 10, 'photo' => 'https://example.com/a', 'fields' => $fields]), 403);
    }
    $body = ['action' => 'commit', 'plantId' => 'p1', 'uploadId' => $ticket['uploadId'], 'fields' => $fields];
    $db->records['_photoUploads/'.$ticket['uploadId']]['expiresAt'] = 1; rejects(fn() => $service->run('owner', $body), 410);
    $db->records['_photoUploads/'.$ticket['uploadId']]['expiresAt'] = PHP_INT_MAX;
    $db->records['plants/p1']['deletedAt'] = '2026-12-01'; rejects(fn() => $service->run('owner', $body), 409);
    $db->records['plants/p1']['deletedAt'] = '0'; rejects(fn() => $service->run('owner', $body), 409);
    $db->records['plants/p1']['deletedAt'] = null; $db->records['plants/p1']['_photoDeleting'] = true;
    rejects(fn() => $service->run('owner', ['action' => 'read', 'plantId' => 'p1']), 409);
    $disabled = new PhotoService($db, $files, $links, false); rejects(fn() => $disabled->run('owner', ['action' => 'delete', 'plantId' => 'p1']), 409);
};
$tests['transaction conflict rechecks and ambiguous commit retry'] = function () use ($fields): void {
    [$db, $files, $links, $service] = fixture();
    $ticket = upload($service, $links, webp());
    $body = ['action' => 'commit', 'plantId' => 'p1', 'uploadId' => $ticket['uploadId'], 'fields' => $fields];
    $db->beforeTransaction = static function ($db) { $db->records['plants/p1']['photoKey'] = LocalFiles::prefix('owner', 'p1').'photos/'.LocalFiles::uuid().'.webp'; };
    rejects(fn() => $service->run('owner', $body), 409); ok(!isset($db->records['_photoUploads/'.$ticket['uploadId']]['committedKey']));
    unset($db->records['plants/p1']['photoKey']);
    $db->afterCommit = static function () { throw new RuntimeException('Simulated lost commit response'); };
    fails(fn() => $service->run('owner', $body));
    $result = $service->run('owner', $body);
    eq($db->records['plants/p1']['photoKey'], $result['photoKey']); ok(is_file($files->path($result['photoKey'])));
    foreach ([['userId', 'intruder', 403], ['deletedAt', '2026-12-01', 409], ['_photoDeleting', true, 409], ['isWishlisted', true, 409]] as [$field, $value, $status]) {
        [$db, $files, $links, $service] = fixture();
        $ticket = upload($service, $links, webp(20, 10));
        $db->beforeTransaction = static function ($db) use ($field, $value) { $db->records['plants/p1'][$field] = $value; };
        rejects(fn() => $service->run('owner', ['action' => 'commit', 'plantId' => 'p1', 'uploadId' => $ticket['uploadId'], 'fields' => $fields]), $status);
        ok(!isset($db->records['_photoUploads/'.$ticket['uploadId']]['committedKey']));
    }
};
$tests['strict formats, dimensions, animation, tampered upload and replay rejection'] = function (): void {
    [$db, $files, $links, $service] = fixture();
    foreach (['not an image', webp(1601, 1), '<svg/>'] as $bytes) rejects(fn() => LocalFiles::normalize($bytes), 400);
    $valid = webp();
    rejects(fn() => LocalFiles::normalize(substr($valid, 0, -5)), 400);
    $animated = substr($valid, 0, 12).'ANIM'.pack('V', 0).substr($valid, 12);
    $animated = substr_replace($animated, pack('V', strlen($animated) - 8), 4, 4);
    rejects(fn() => LocalFiles::normalize($animated), 400);
    $ticket = upload($service, $links, $valid);
    $c = claims($links, $ticket['url'], 'upload');
    $service->put($c, $valid); // exact retry allowed
    rejects(fn() => $service->put($c, str_repeat('z', strlen($valid))), 409);
    rejects(fn() => $service->put($c, $valid.'x'), 400);
    foreach ([0, -1, 5 * 1024 * 1024 + 1, '10', 1.5] as $size) rejects(fn() => $service->run('owner', ['action' => 'upload', 'plantId' => 'p1', 'size' => $size]), 400);
};
$tests['WebP EXIF orientation is applied and stripped during normalization'] = function (): void {
    $bytes = webp(80, 40);
    foreach ([1 => [80, 40], 3 => [80, 40], 5 => [40, 80], 6 => [40, 80], 7 => [40, 80], 8 => [40, 80]] as $orientation => $size) {
        $exif = 'II'.pack('vV', 42, 8).pack('v', 1).pack('vvVvvV', 0x112, 3, 1, $orientation, 0, 0);
        $input = $bytes.'EXIF'.pack('V', strlen($exif)).$exif;
        $input = substr_replace($input, pack('V', strlen($input) - 8), 4, 4);
        $output = LocalFiles::normalize($input);
        eq(array_slice(getimagesizefromstring($output), 0, 2), $size);
        ok(!str_contains($output, 'EXIF'));
    }
};
$tests['signed capabilities bind method, key and size and expire'] = function (): void {
    $now = 1000;
    $links = new SignedLinks(str_repeat('s', 32), 'https://diary.example.com', static function () use (&$now) { return $now; });
    $key = LocalFiles::prefix('owner', 'p1').'photos/'.LocalFiles::uuid().'.webp';
    $url = $links->issue('read', ['uid' => 'owner', 'plantId' => 'p1', 'key' => $key], 600);
    eq(claims($links, $url, 'read')['key'], $key);
    eq(parse_url($url, PHP_URL_PATH), '/api/files');
    eq(parse_url($url, PHP_URL_HOST), null);
    $uploadKey = LocalFiles::prefix('owner', 'p1').'uploads/'.LocalFiles::uuid().'.webp';
    $uploadUrl = $links->issue('upload', ['uid' => 'owner', 'plantId' => 'p1', 'key' => $uploadKey, 'size' => 100], 300);
    eq(parse_url($uploadUrl, PHP_URL_HOST), null);
    eq(claims($links, $uploadUrl, 'upload')['size'], 100);
    rejects(fn() => claims($links, $url, 'upload'), 403);
    parse_str(parse_url($url, PHP_URL_QUERY), $q);
    rejects(fn() => $links->verify('A'.$q['token'], 'read'), 403);
    $now = 1600; rejects(fn() => claims($links, $url, 'read'), 403);
    fails(fn() => new SignedLinks('short', 'https://diary.example.com'));
};
$tests['path traversal, foreign keys, symlink defenses and private paths'] = function (): void {
    [$db, $files] = fixture();
    foreach (['../x', '/tmp/x', 'plants/../../x', LocalFiles::prefix('owner', 'p1').'photos/../x.webp'] as $key) rejects(fn() => $files->path($key), 400);
    ok(!LocalFiles::owns('intruder', 'p1', LocalFiles::prefix('owner', 'p1').'photos/'.LocalFiles::uuid().'.webp'));
    fails(fn() => Application::privatePath($files->root, $files->root));
    $public = $files->root.DIRECTORY_SEPARATOR.'public'; mkdir($public); ok(Application::privatePath($files->root, $public) === $files->root);
    // Windows may deny symlink creation without developer mode. Linux CI always checks this.
    if (PHP_OS_FAMILY !== 'Windows') {
        symlink($public, $files->root.'/plants');
        fails(fn() => $files->path(LocalFiles::prefix('owner', 'p1').'photos/'.LocalFiles::uuid().'.webp', true));
        unlink($files->root.'/plants');
    }
};
$tests['validation rejects malformed sale/price/URL and ignores protected input'] = function () use ($fields): void {
    foreach ([['price' => -1], ['price' => '100'], ['price' => INF], ['soldAt' => '2026-02-30', 'salePrice' => 1], ['soldAt' => '0000-01-01', 'salePrice' => 1], ['salePrice' => 1]] as $patch) rejects(fn() => Rules::fields($patch + $fields, false), 400);
    eq(Rules::fields($fields + ['userId' => 'x', 'photoKey' => 'x'], false), $fields);
    eq(Rules::fields(['name' => '0'] + $fields, false)['name'], '0');
    rejects(fn() => Rules::fields(['name' => str_repeat('🌱', 101)] + $fields, false), 400);
    rejects(fn() => Rules::fields(['name' => "\u{00a0}"] + $fields, false), 400);
    foreach (['javascript:alert(1)', 'data:image/png;base64,abc', 'file:///etc/passwd', "https://example.com/\r\n"] as $url) ok(!Rules::url($url));
    foreach (['../p', '', ['p']] as $id) ok(!Rules::id($id));
};
$tests['watering settings validate nested values across photo paths and retain old-client settings'] = function () use ($fields): void {
    $valid = [['mode' => 'smart'], ['mode' => 'fixed', 'fixedIntervalDays' => 1],
        ['mode' => 'fixed', 'fixedIntervalDays' => 365], ['mode' => 'off', 'fixedIntervalDays' => 12]];
    foreach ($valid as $settings) {
        eq(Rules::fields($fields + ['wateringSettings' => $settings], false)['wateringSettings'], $settings);
        foreach (['link', 'commit'] as $action) {
            [$db, $files, $links, $service] = fixture();
            $ticket = $action === 'commit' ? upload($service, $links, webp()) : [];
            $service->run('owner', ['action' => $action, 'plantId' => 'p1', 'uploadId' => $ticket['uploadId'] ?? null,
                'photo' => 'https://example.com/image', 'fields' => $fields + ['wateringSettings' => $settings]]);
            eq($db->records['plants/p1']['wateringSettings'], $settings);
            $service->run('owner', ['action' => 'link', 'plantId' => 'p1', 'photo' => 'https://example.com/next', 'fields' => $fields]);
            eq($db->records['plants/p1']['wateringSettings'], $settings);
        }
    }
    eq(Rules::wateringSettings(['mode' => 'fixed', 'fixedIntervalDays' => 7.0]), ['mode' => 'fixed', 'fixedIntervalDays' => 7]);
    foreach ([null, [], 'off', ['mode' => 'wrong'], ['mode' => true], ['mode' => 'fixed'],
        ['mode' => 'smart', 'extra' => 1], ['mode' => 'off', 'fixedIntervalDays' => 0]] as $settings) {
        rejects(fn() => Rules::fields($fields + ['wateringSettings' => $settings], false), 400);
    }
    foreach ([0, 366, 1.5, '7', null, false, [], INF, NAN] as $days) {
        rejects(fn() => Rules::wateringSettings(['mode' => 'fixed', 'fixedIntervalDays' => $days]), 400);
    }
};
$tests['HTTP auth, bounded JSON, errors, signed file responses and disabled diagnostics'] = function () use ($fields): void {
    [$db, $files, $links, $service] = fixture();
    $calls = [];
    $auth = static function ($token) use (&$calls) { $calls[] = $token; if ($token !== 'valid-test-token') throw new RuntimeException('sensitive-sentinel'); return 'owner'; };
    $app = new Application($service, $files, $links, $auth, []);
    $server = ['REQUEST_URI' => '/api/photos', 'REQUEST_METHOD' => 'POST'];
    eq($app->handle($server, [], '{}')[0], 401);
    eq($app->handle($server + ['HTTP_AUTHORIZATION' => 'Bearer invalid'], [], '{}')[0], 401);
    $server['HTTP_AUTHORIZATION'] = 'Bearer valid-test-token';
    foreach (['{', '[]', 'null', 'true'] as $bytes) eq($app->handle($server, [], $bytes)[0], 400);
    eq($app->handle($server, [], '{"action":true,"plantId":"p1"}')[0], 400);
    eq($app->handle($server, [], '{"action":"link","plantId":"p1","fields":{"links":{}}}')[0], 400);
    eq($app->handle($server, [], str_repeat(' ', 32769))[0], 413);
    eq($app->handle(array_replace($server, ['REQUEST_METHOD' => 'GET']), [], '')[0], 405);
    eq($app->handle(array_replace($server, ['REQUEST_URI' => '/api/runtime']), [], '')[0], 404);
    eq($app->handle(array_replace($server, ['REQUEST_URI' => '/api/unknown']), [], '')[0], 404);
    $db->beforeTransaction = static function () { throw new RuntimeException('sensitive-sentinel'); };
    $failure = $app->handle($server, [], json_encode(['action' => 'link', 'plantId' => 'p1', 'photo' => 'https://example.com/p.webp', 'fields' => $fields]));
    eq($failure[0], 503); ok(!str_contains(json_encode($failure), 'sensitive-sentinel'));
    $ticket = upload($service, $links, webp());
    $keys = $service->run('owner', ['action' => 'commit', 'plantId' => 'p1', 'uploadId' => $ticket['uploadId'], 'fields' => $fields]);
    $read = $service->run('owner', ['action' => 'read', 'plantId' => 'p1']); parse_str(parse_url($read['url'], PHP_URL_QUERY), $query);
    $response = $app->handle(['REQUEST_URI' => '/api/files', 'REQUEST_METHOD' => 'GET'], $query, '');
    eq($response[0], 200); eq($response[1]['Content-Type'], 'image/webp'); eq($response[1]['Cache-Control'], 'private, max-age=300'); eq($response[3], $files->path($keys['photoKey']));
    eq($app->handle(['REQUEST_URI' => '/api/files', 'REQUEST_METHOD' => 'PUT', 'CONTENT_TYPE' => 'image/webp'], $query, webp())[0], 403);
    $diagnostic = new Application($service, $files, $links, $auth, ['diagnostic_token' => str_repeat('d', 32), 'diagnostic_until' => time() + 300]);
    $diag = $diagnostic->handle(['REQUEST_URI' => '/api/runtime', 'REQUEST_METHOD' => 'POST', 'HTTP_AUTHORIZATION' => 'Bearer '.str_repeat('d', 32)], [], '');
    eq($diag[0], 200); eq($diag[2]['webp'], true); ok(!str_contains(json_encode($diag), $files->root));
};
$tests['REST transaction retry, masks, typed serialization and sanitized failures'] = function (): void {
    // A real Google credential provider with a cached fake access token avoids network calls.
    // No private key is needed: the fixture overrides token fetching, never signs JWTs.
    $credential = new class(['https://www.googleapis.com/auth/datastore'], ['type' => 'service_account', 'client_email' => 'test@example.invalid', 'private_key' => 'unused-test-fixture']) extends ServiceAccountCredentials {
        public function fetchAuthToken(?callable $httpHandler = null, array $headers = []): array { return ['access_token' => 'synthetic-test-token']; }
    };
    $base = 'projects/example-project/databases/(default)/documents';
    $mock = new MockHandler([
        new Response(200, [], '{"transaction":"tx1"}'), new Response(200, [], json_encode(['name' => $base.'/plants/p1', 'fields' => ['userId' => ['stringValue' => 'owner']]])),
        new Response(409, [], '{"error":{"status":"ABORTED"}}'), new Response(200, [], '{}'),
        new Response(200, [], '{"transaction":"tx2"}'), new Response(200, [], json_encode(['name' => $base.'/plants/p1', 'fields' => ['userId' => ['stringValue' => 'owner']]])), new Response(200, [], '{}'),
    ]);
    $history = []; $stack = HandlerStack::create($mock); $stack->push(Middleware::history($history));
    $db = new Firestore(new Client(['handler' => $stack]), $credential, 'example-project');
    $count = 0;
    eq($db->transaction(function () use ($db, &$count) { $count++; eq($db->get('plants/p1')['userId'], 'owner'); $db->update('plants/p1', ['photoKey' => 'test-key']); return 'done'; }), 'done');
    eq($count, 2); eq(count($history), 7);
    $commit = json_decode((string) $history[6]['request']->getBody(), true);
    eq($commit['transaction'], 'tx2'); eq($commit['writes'][0]['updateMask']['fieldPaths'], ['photoKey']); eq($commit['writes'][0]['currentDocument']['exists'], true);
    ok(str_contains((string) $history[1]['request']->getUri(), 'transaction=tx1'));
    $value = ['empty' => [], 'nested' => ['a' => true], 'n' => null, 'i' => 123, 'd' => 1.5];
    eq(Firestore::decode(Firestore::encode($value)), $value);
};
$tests['migration manifest detects missing, corrupt and duplicate objects'] = function (): void {
    [$db, $files] = fixture();
    $key = LocalFiles::prefix('owner', 'p1').'photos/'.LocalFiles::uuid().'.webp'; $bytes = webp();
    $files->accept($key, $bytes, strlen($bytes));
    $manifest = ['version' => 1, 'complete' => true, 'count' => 1, 'totalBytes' => strlen($bytes), 'objects' => [['key' => $key, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]]];
    $file = $files->root.DIRECTORY_SEPARATOR.'manifest.json'; file_put_contents($file, json_encode($manifest));
    eq(MigrationVerifier::verify($files, $file)['count'], 1);
    file_put_contents($files->path($key), str_repeat('x', strlen($bytes))); fails(fn() => MigrationVerifier::verify($files, $file));
    fails(fn() => MigrationVerifier::verify($files, $file, true)); // Existing mismatches can never be overwritten by copy.
    unlink($files->path($key)); fails(fn() => MigrationVerifier::verify($files, $file));
    eq(MigrationVerifier::verify($files, $file, true)['missingCount'], 1);
    eq(MigrationVerifier::verify($files, $file, true)['missingBytes'], strlen($bytes));
    $manifest['objects'][] = $manifest['objects'][0]; $manifest['count'] = 2; file_put_contents($file, json_encode($manifest)); fails(fn() => MigrationVerifier::verify($files, $file));
};
$tests['migration snapshot digest is order independent and notices changes beyond photo fields'] = function (): void {
    $a = ['one' => '2026-12-08T11:00:00Z', 'two' => '2026-12-08T11:01:00Z'];
    eq(MigrationVerifier::snapshotDigest($a), MigrationVerifier::snapshotDigest(array_reverse($a, true)));
    ok(MigrationVerifier::snapshotDigest($a) !== MigrationVerifier::snapshotDigest(['one' => $a['one']]));
    ok(MigrationVerifier::snapshotDigest($a) !== MigrationVerifier::snapshotDigest(['one' => $a['one'], 'two' => '2026-12-08T11:02:00Z']));
};
$tests['direct SSH receiver preserves bytes and keys, skips matching files and never overwrites conflicts'] = function (): void {
    [$db, $files] = fixture();
    $bytes = webp(40, 20);
    $key = LocalFiles::prefix('owner', 'p1').'photos/'.LocalFiles::uuid().'.webp';
    $manifest = ['version' => 1, 'complete' => true, 'count' => 1, 'totalBytes' => strlen($bytes),
        'objects' => [['key' => $key, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)]]];
    $missing = Ficus\PhotoCopyReceiver::missing($files, $manifest);
    eq(count($missing), 1);
    $stream = fopen('php://temp', 'w+b'); fwrite($stream, $bytes); rewind($stream);
    Ficus\PhotoCopyReceiver::receive($files, $missing, $stream); fclose($stream);
    eq(file_get_contents($files->path($key)), $bytes);
    eq(Ficus\PhotoCopyReceiver::missing($files, $manifest), []);
    $bad = $manifest; $bad['objects'][0]['sha256'] = str_repeat('0', 64);
    fails(fn() => Ficus\PhotoCopyReceiver::missing($files, $bad));
    eq(file_get_contents($files->path($key)), $bytes);
};
$tests['direct receiver rejects corrupt, truncated and excess streams without publishing invalid files'] = function (): void {
    [$db, $files] = fixture();
    $bytes = webp(40, 20);
    foreach ([substr($bytes, 0, -1), str_repeat('x', strlen($bytes))] as $input) {
        $key = LocalFiles::prefix('owner', 'p1').'photos/'.LocalFiles::uuid().'.webp';
        $entry = ['key' => $key, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        $stream = fopen('php://temp', 'w+b'); fwrite($stream, $input); rewind($stream);
        fails(fn() => Ficus\PhotoCopyReceiver::receive($files, [$entry], $stream)); fclose($stream);
        ok(!is_file($files->path($key)));
    }
    $stream = fopen('php://temp', 'w+b'); fwrite($stream, 'unexpected'); rewind($stream);
    fails(fn() => Ficus\PhotoCopyReceiver::receive($files, [], $stream)); fclose($stream);
};

$tests['soil feedback validates all nested dates, fields, conditions and the 32-entry limit'] = function (): void {
    $check = ['checkedAt' => '2026-12-09T10:00:00.000Z', 'wateringAt' => '2026-12-01', 'condition' => 'wet'];
    $override = ['until' => '2026-12-11', 'wateringAt' => '2026-12-01', 'reason' => 'soilCheck', 'createdAt' => $check['checkedAt']];
    eq(count(Rules::feedbackFields(['soilCheckLog' => array_fill(0, 32, $check)])['soilCheckLog']), 32);
    eq(Rules::feedbackFields(['wateringCheckOverride' => $override])['wateringCheckOverride'], $override);
    foreach (['ready', 'slightlyMoist', 'wet'] as $condition) eq(Rules::feedbackFields(['soilCheckLog' => [array_replace($check, ['condition' => $condition])]])['soilCheckLog'][0]['condition'], $condition);
    foreach ([
        ['soilCheckLog' => null], ['soilCheckLog' => array_fill(0, 33, $check)],
        ['soilCheckLog' => [array_replace($check, ['condition' => 'dry'])]], ['soilCheckLog' => [$check + ['extra' => true]]],
        ['soilCheckLog' => [array_replace($check, ['checkedAt' => '2026-02-30T10:00:00.000Z'])]],
        ['soilCheckLog' => [array_replace($check, ['checkedAt' => '2026-12-09T24:00:00.000Z'])]],
        ['wateringCheckOverride' => array_replace($override, ['until' => '2026-02-29'])],
        ['wateringCheckOverride' => array_replace($override, ['reason' => 'wet'])],
        ['wateringCheckOverride' => $override + ['extra' => true]],
    ] as $invalid) rejects(fn() => Rules::feedbackFields($invalid), 400);
    eq(Rules::feedbackFields(['wateringCheckOverride' => null]), ['wateringCheckOverride' => null]);
    eq(Rules::feedbackPatch(['wateringSettings' => ['mode' => 'smart']], ['wateringSettings' => ['mode' => 'off']])['wateringCheckOverride'], null);
    eq(Rules::feedbackPatch([], ['name' => 'Keep']), ['name' => 'Keep']);
    foreach ([['isWishlisted' => true], ['soldAt' => '2026-12-01'], ['deletedAt' => '2026-12-01'], ['wateringSettings' => ['mode' => 'off']]] as $plant) rejects(fn() => Rules::feedbackPatch($plant, ['soilCheckLog' => [$check]]), 400);
};

$tests['photo paths retain soil history and reset overrides atomically on settings changes'] = function () use ($fields): void {
    [$db, $files, $links, $service] = fixture();
    $check = ['checkedAt' => '2026-12-09T10:00:00.000Z', 'wateringAt' => null, 'condition' => 'wet'];
    $override = ['until' => '2026-12-11', 'wateringAt' => null, 'reason' => 'soilCheck', 'createdAt' => $check['checkedAt']];
    $db->records['plants/p1']['soilCheckLog'] = [$check]; $db->records['plants/p1']['wateringCheckOverride'] = $override;
    $service->run('owner', ['action' => 'link', 'plantId' => 'p1', 'photo' => 'https://example.com/image.jpg', 'fields' => $fields]);
    eq($db->records['plants/p1']['wateringCheckOverride'], $override);
    $ticket = upload($service, $links, webp());
    $service->run('owner', ['action' => 'commit', 'plantId' => 'p1', 'uploadId' => $ticket['uploadId'], 'fields' => $fields + ['wateringSettings' => ['mode' => 'fixed', 'fixedIntervalDays' => 12]]]);
    eq($db->records['plants/p1']['wateringCheckOverride'], null); eq($db->records['plants/p1']['soilCheckLog'], [$check]);
    foreach ([['soilCheckLog' => [$check]], ['wateringCheckOverride' => $override], ['wateringCheckOverride' => null]] as $extra) {
        rejects(fn() => $service->run('owner', ['action' => 'link', 'plantId' => 'p1', 'photo' => 'https://example.com/image.jpg', 'fields' => $fields + $extra]), 400);
    }
};

$failed = 0;
foreach ($tests as $name => $test) {
    try { $test(); echo 'PASS '.$name."\n"; }
    catch (Throwable $e) { $failed++; echo 'FAIL '.$name.' ('.get_class($e).': '.$e->getMessage().') at '.$e->getFile().':'.$e->getLine()."\n"; }
}
// Dedicated random temporary root only. Never traverse symlinks.
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $entry) { if ($entry->isLink() || !$entry->isDir()) unlink($entry->getPathname()); else rmdir($entry->getPathname()); }
rmdir($testRoot);
echo count($tests).' tests, '.$failed." failures\n";
exit($failed ? 1 : 0);
