<?php
declare(strict_types=1);
use Ficus\Next\{Api,AuthMiddleware,Config,Connection,Migrations,PlantRepository,PlantService,RateLimiter,SessionRepository};
use Ficus\Next\{AuthApi,AuthConfig,AuthRepository,AuthService,MailQueue,Passwords};
use Ficus\Next\{CollectionService,DomainApi,DomainConfig,DomainMutations,NoteService,PlantDomainService,SettingsService};
require __DIR__.'/vendor/autoload.php';
return static function(Config $config): Api {
    $readOnly=getenv('FICUS_SQL_READ_ONLY');
    if($readOnly!==false&&!in_array($readOnly,['0','1'],true))throw new RuntimeException('Invalid read-only configuration');
    $mode=getenv('FICUS_ACCOUNT_DELETION');
    if(in_array($mode,['recovery','operator-recovery','beta-init','beta-recovery','beta-locked'],true))throw new RuntimeException('Offline restore');
    $pdo=Connection::open($config);
    // Verify only: HTTP must never apply migrations.
    (new Migrations($pdo,__DIR__.'/migrations'))->assertCompatible();
    $security=AuthConfig::environment();$sessions=new SessionRepository($pdo,$config,$security);$rates=new RateLimiter($pdo);$db=new AuthRepository($pdo);
    if(in_array($mode,['production','operator','beta','paused'],true)||getenv('FICUS_DELETION_JOURNAL_DIR')!==false){
        \Ficus\Next\AccountDeletion::assertReady($db,new \Ficus\Next\DeletionJournal());
    }
    $auth=new AuthService($db,$sessions,new Passwords(),new MailQueue($db,$config,$security),$rates,$config,$security);
    $policy=DomainConfig::environment();$mutations=new DomainMutations($db,$sessions);$plants=new PlantRepository($pdo);$domain=new PlantDomainService($db,$plants,$mutations,$config,$policy);
    $domainApi=new DomainApi(new AuthMiddleware($sessions,$config->origin),$sessions,$rates,$security,$domain,new CollectionService($db,$plants,$domain),new NoteService($db,$domain,$mutations,$policy),new SettingsService($db,$mutations),$policy,new \Ficus\Next\CareService($db,$plants,$mutations),new \Ficus\Next\CareHistory($db,$security),new \Ficus\Next\BulkCare($db,$plants,$mutations,new \Ficus\Next\CareService($db,$plants,$mutations)),new \Ficus\Next\CareDashboard($db),new \Ficus\Next\CareStatistics($db,\Ficus\Next\StatisticsRead::environment($db)),new \Ficus\Next\FinancialStatistics($db,\Ficus\Next\StatisticsRead::environment($db)));
    $tickets=new \Ficus\Next\PhotoTickets($db,$sessions,$mutations);
    $storage=static function(): \Ficus\LocalFiles {
            $root=getenv('FICUS_PHOTO_STORAGE_ROOT');if(!$root)throw new \RuntimeException('Private storage unavailable');
            $files=new \Ficus\LocalFiles($root);
            foreach([__DIR__.'/public',__DIR__.'/next-public',dirname(__DIR__).'/public',getenv('FICUS_PUBLIC_ROOT')?:__DIR__.'/public'] as $public){
                $resolved=realpath($public);if($resolved!==false&&($files->root===$resolved||str_starts_with($files->root,$resolved.DIRECTORY_SEPARATOR)))throw new \RuntimeException('Private storage unavailable');
            }
            return $files;
        };
    $middleware=new AuthMiddleware($sessions,$config->origin);
    $photoApi=new \Ficus\Next\PhotoApi($middleware,$sessions,$rates,$security,$tickets,
        new \Ficus\Next\PhotoDrafts($db,$sessions,$mutations,$domain,$tickets),new \Ficus\Next\PhotoReferences($db,$mutations,$domain,$plants),new \Ficus\Next\PhotoReads($db,$sessions),
        $storage,$policy);
    $export=new \Ficus\Next\AccountExportApi($middleware,$rates,$security,new \Ficus\Next\AccountExport($db,$sessions,$storage));
    return new Api($middleware,new PlantService(new PlantRepository($pdo)),$rates,
        static function(array $entry): void { error_log(json_encode($entry,JSON_THROW_ON_ERROR)); },new AuthApi($auth,$config,$security,new \Ficus\Next\AdminApi($db,$sessions,$config,$security,$storage)),$domainApi,$photoApi,$export,$readOnly==='1');
};
