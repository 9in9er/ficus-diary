<?php
declare(strict_types=1);
namespace Ficus\Next;

final class FirebaseMigrationError extends \RuntimeException
{
    public function __construct(public readonly string $codeName,public readonly ?string $dataset=null,public readonly ?int $record=null)
    {parent::__construct($codeName);}
}
