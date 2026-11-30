<?php
declare(strict_types=1);
require_once __DIR__.'/../src/AccountingClosureState.php';
require_once __DIR__.'/../src/AccountingRemoteWitness.php';
try {
    if($argc!==3)throw new InvalidArgumentException('Expected subject and events.');
    $events=json_decode($argv[2],true,32,JSON_THROW_ON_ERROR);
    $state=['version'=>1,'events'=>$events,'confirmed'=>count($events)];
    AccountingClosureState::assertWritable($argv[1],$state,...AccountingRemoteWitness::trust());
    echo "Verified current accounting witness over pinned HTTPS.\n";
}catch(DomainException $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(2);}
catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
