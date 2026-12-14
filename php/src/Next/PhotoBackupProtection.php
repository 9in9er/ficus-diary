<?php
declare(strict_types=1);
namespace Ficus\Next;

/** 6B.3 must implement generation/manifest pins under the same deletion fence.
 * Until then the normal guard blocks deletion. The only exemption is a disposable
 * synthetic test root; it is deliberately not a production configuration switch.
 */
final readonly class PhotoBackupProtection
{
    private function __construct(private bool $isolated) {}
    public static function unavailable(): self { return new self(false); }
    public static function isolated(\Ficus\LocalFiles $files): self
    {
        $temp=realpath(sys_get_temp_dir());
        if (getenv('FICUS_SQL_TESTS')!=='isolated' || !$temp
            || dirname($files->root)!==$temp || !preg_match('/^ficus-photo-cleanup-[a-f0-9]{16}$/D',basename($files->root))) {
            throw new \RuntimeException('Isolated cleanup root required');
        }
        return new self(true);
    }
    public function protected(): bool { return !$this->isolated; }
}
