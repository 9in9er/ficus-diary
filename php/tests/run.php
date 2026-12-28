<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});

use Ficus\{ApiError, LocalFiles, Rules};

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
$tests = [];
$tests['strict formats, dimensions, animation and truncated upload rejection'] = function (): void {
    foreach (['not an image', webp(1601, 1), '<svg/>'] as $bytes) rejects(fn() => LocalFiles::normalize($bytes), 400);
    $valid = webp();
    rejects(fn() => LocalFiles::normalize(substr($valid, 0, -5)), 400);
    $animated = substr($valid, 0, 12).'ANIM'.pack('V', 0).substr($valid, 12);
    $animated = substr_replace($animated, pack('V', strlen($animated) - 8), 4, 4);
    rejects(fn() => LocalFiles::normalize($animated), 400);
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
$tests['path traversal, foreign keys, symlink defenses'] = function (): void {
    global $testRoot;
    $files = new LocalFiles($testRoot);
    foreach (['../x', '/tmp/x', 'plants/../../x', LocalFiles::prefix('owner', 'p1').'photos/../x.webp'] as $key) rejects(fn() => $files->path($key), 400);
    ok(!LocalFiles::owns('intruder', 'p1', LocalFiles::prefix('owner', 'p1').'photos/'.LocalFiles::uuid().'.webp'));
    if (PHP_OS_FAMILY !== 'Windows') {
        $public = $testRoot.'/public'; mkdir($public);
        symlink($public, $files->root.'/plants');
        fails(fn() => $files->path(LocalFiles::prefix('owner', 'p1').'photos/'.LocalFiles::uuid().'.webp', true));
        unlink($files->root.'/plants');
    }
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
