<?php
declare(strict_types=1);
namespace Ficus\Next;
final readonly class DomainConfig
{
    public function __construct(public int $notesBytes=65536,public int $noteBytes=4096,public int $noteCount=100,public bool $permanentDelete=false,public int $readPerMinute=120,public int $writePerMinute=60,public int $photoFilesPerMinute=600)
    {
        if(min($notesBytes,$noteBytes,$noteCount,$readPerMinute,$writePerMinute,$photoFilesPerMinute)<1||$notesBytes<$noteBytes||$noteBytes>65535)throw new \InvalidArgumentException('Invalid domain limits');
    }
    public static function environment():self
    {
        $number=static function(string $key,int $default):int{$v=getenv($key);if($v===false)return $default;if(!ctype_digit($v))throw new \InvalidArgumentException('Invalid note policy');return (int)$v;};
        return new self($number('FICUS_NOTES_BYTES',65536),$number('FICUS_NOTE_BYTES',4096),$number('FICUS_NOTES_COUNT',100),getenv('FICUS_PERMANENT_DELETE_ENABLED')==='1',$number('FICUS_DOMAIN_READ_PER_MINUTE',120),$number('FICUS_DOMAIN_WRITE_PER_MINUTE',60),$number('FICUS_PHOTO_FILES_PER_MINUTE',600));
    }
}
