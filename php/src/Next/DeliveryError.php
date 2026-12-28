<?php
declare(strict_types=1);
namespace Ficus\Next;
final class DeliveryError extends \RuntimeException
{
    public function __construct(public readonly bool $permanent=false) { parent::__construct('Mail delivery failed'); }
}
