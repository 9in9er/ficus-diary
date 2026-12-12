<?php
declare(strict_types=1);
use Ficus\Next\{Api,AuthMiddleware,Config,Connection,Migrations,PlantRepository,PlantService,RateLimiter,SessionRepository};
require __DIR__.'/vendor/autoload.php';
return static function(Config $config): Api {
    $pdo=Connection::open($config);
    // Verify only: HTTP must never apply migrations.
    (new Migrations($pdo,__DIR__.'/migrations'))->assertCompatible();
    return new Api(new AuthMiddleware(new SessionRepository($pdo,$config),$config->origin),new PlantService(new PlantRepository($pdo)),new RateLimiter($pdo),
        static function(array $entry): void { error_log(json_encode($entry,JSON_THROW_ON_ERROR)); });
};
