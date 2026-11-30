<?php
declare(strict_types=1);
require_once __DIR__.'/../src/EducVatJournal.php';
function vatCheck(bool $ok):void {if(!$ok)throw new RuntimeException('VAT journal test failed.');}
function vatReject(callable $fn):void {try{$fn();}catch(DomainException|InvalidArgumentException $e){return;}throw new RuntimeException('Expected VAT rejection.');}
function vatDoc(string $id,array $groups,string $kind='INVOICE',string $date='27.11.2026 09:00:00'):array {
    $net=array_sum(array_column($groups,'netCents'));$tax=array_sum(array_column($groups,'taxCents'));
    return ['digest'=>hash('sha256',$id),'document'=>['schemaVersion'=>2,'documentId'=>$id,'issuedAt'=>$date,'kind'=>$kind,
        'correctionOf'=>$kind==='INVOICE'?null:'original','netCents'=>$net,'taxCents'=>$tax,'totalCents'=>$net+$tax,'vatBreakdown'=>$groups]];
}
$original=vatDoc('original',[['rate'=>5,'netCents'=>1000,'taxCents'=>50],['rate'=>13,'netCents'=>2000,'taxCents'=>260],['rate'=>25,'netCents'=>4000,'taxCents'=>1000]]);
$credit=vatDoc('credit',[['rate'=>25,'netCents'=>-1000,'taxCents'=>-250]],'PARTIAL_CREDIT');
$legacy=vatDoc('legacy',[['rate'=>13,'netCents'=>1000,'taxCents'=>130]]);
unset($legacy['document']['schemaVersion'],$legacy['document']['vatBreakdown']);$legacy['document']['rate']=13;
$outside=vatDoc('outside',[['rate'=>25,'netCents'=>1000,'taxCents'=>250]],'INVOICE','01.12.2026 00:00:00');
$report=EducVatJournal::project([$original,$credit,$legacy,$outside],'2026-11-01','2026-11-30');
vatCheck(count($report['rows'])===5&&$report['netCents']===7000&&$report['taxCents']===1190&&$report['totalCents']===8190);
vatCheck(array_column($report['byRate'],'taxCents','rate')===[5=>50,13=>390,25=>750]);
vatCheck(EducVatJournal::project([$original,$credit,$legacy,$outside],'2026-11-01','2026-11-30')===$report);
$bad=$original;$bad['document']['vatBreakdown'][0]['taxCents']=51;
vatReject(fn()=>EducVatJournal::project([$bad],'2026-11-01','2026-11-30'));
$bad=$original;$bad['document']['vatBreakdown'][1]['rate']=5;
vatReject(fn()=>EducVatJournal::project([$bad],'2026-11-01','2026-11-30'));
vatReject(fn()=>EducVatJournal::project([$original,$original],'2026-11-01','2026-11-30'));
vatCheck(EducVatJournal::project([$outside],'2026-11-01','2026-11-30')['rows']===[]);
echo "EDUC output VAT journal tests passed.\n";
