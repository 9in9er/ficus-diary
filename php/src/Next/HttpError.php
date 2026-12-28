<?php
declare(strict_types=1);
namespace Ficus\Next;
final class HttpError extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode,public readonly ?int $retryAfter=null) { parent::__construct($errorCode); }
}
