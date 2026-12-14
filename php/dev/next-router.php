<?php
declare(strict_types=1);
// Dedicated loopback development server only. Never deploy this directory as a webroot.
if(PHP_SAPI!=='cli-server'||!in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)){http_response_code(404);exit;}
require dirname(__DIR__).'/next-http.php';