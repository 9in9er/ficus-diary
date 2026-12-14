<?php
declare(strict_types=1);
namespace Ficus\Next;
// Test-only deterministic write failure (e.g. ENOSPC), never loaded by production.
function fwrite($stream,string $bytes):int|false
{return ($GLOBALS['ficus_backup_test_write_failure']??false)?false:\fwrite($stream,$bytes);}
