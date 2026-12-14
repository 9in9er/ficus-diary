<?php
declare(strict_types=1);
// Test-only private process telemetry. No diagnostic HTTP endpoint or response headers.
if(PHP_SAPI!=='cli-server'||getenv('FICUS_SQL_TESTS')!=='isolated'||!in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)){http_response_code(404);exit;}
register_shutdown_function(static function(){error_log('PHOTO_HTTP_PEAK '.memory_get_peak_usage(true));});
require __DIR__.'/../next-public/index.php';
