<?php
declare(strict_types=1);
require_once __DIR__.'/../src/EducDoubleEntry.php';
function journalCheck(bool $ok):void {if(!$ok)throw new RuntimeException('Double-entry test failed.');}
function journalReject(string $type,callable $call):void {try{$call();}catch(Throwable $e){if($e instanceof $type)return;throw $e;}throw new RuntimeException('Expected rejection missing.');}
function journalFixture(string $id,int $net,int $tax,string $kind='INVOICE',string $date='27.11.2026 09:00:00'):array {
    return ['digest'=>hash('sha256',$id),'document'=>['documentId'=>$id,'issuedAt'=>$date,'kind'=>$kind,
        'netCents'=>$net,'taxCents'=>$tax,'totalCents'=>$net+$tax,'correctionOf'=>$kind==='INVOICE'?null:'original']];
}
$invoice=journalFixture('original',1000,250);
$credit=journalFixture('credit',-400,-100,'PARTIAL_CREDIT');
$outside=journalFixture('outside',100,25,'INVOICE','01.12.2026 00:00:00');
$report=EducDoubleEntry::project([$invoice,$credit,$outside],'2026-11-01','2026-11-30');
journalCheck(count($report['journal'])===2&&$report['debitCents']===1750&&$report['creditCents']===1750);
$balances=array_column($report['trialBalance'],'netDebitCents','account');
journalCheck($balances===['DOCUMENT_CLEARING'=>750,'NET_SALES'=>-600,'OUTPUT_TAX'=>-150]);
journalCheck($report['journal'][1]['correctionOf']==='original'&&$report['journal'][1]['documentSha256']===$credit['digest']);
journalCheck(EducDoubleEntry::project([$invoice,$credit,$outside],'2026-11-01','2026-11-30')===$report);
$full=EducDoubleEntry::project([$invoice,journalFixture('full',-1000,-250,'CREDIT')],'2026-11-01','2026-11-30');
journalCheck(array_column($full['trialBalance'],'netDebitCents')===[0,0,0]);
$zero=EducDoubleEntry::project([$outside],'2026-11-01','2026-11-30');
journalCheck($zero['journal']===[]&&$zero['debitCents']===0);
$bad=$invoice;$bad['document']['totalCents']=1200;
journalReject(DomainException::class,fn()=>EducDoubleEntry::project([$bad],'2026-11-01','2026-11-30'));
journalReject(DomainException::class,fn()=>EducDoubleEntry::project([$invoice,$invoice],'2026-11-01','2026-11-30'));
journalReject(DomainException::class,fn()=>EducDoubleEntry::project([journalFixture('bad',100,25,'CREDIT')],'2026-11-01','2026-11-30'));
journalReject(InvalidArgumentException::class,fn()=>EducDoubleEntry::project([],'2026-12-01','2026-11-30'));
echo "EDUC double-entry projection tests passed.\n";
