<?php
declare(strict_types=1);
namespace Ficus\Next;
interface MailTransport { public function send(array $message): void; }
