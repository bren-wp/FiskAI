<?php
declare(strict_types=1);
require_once __DIR__.'/../src/WorkingAccounting.php';
function ensureWork(bool $ok):void{if(!$ok)throw new RuntimeException('Working accounting test failed.');}
function rejectWork(callable $fn):void{
    try{$fn();}catch(InvalidArgumentException|DomainException){return;}
    throw new RuntimeException('Expected business rejection.');
}
$db=db();$a=new WorkingAccounting($db,'12345678903');$b=new WorkingAccounting($db,'00000000001');
$a->addAccount('1000','Banka');$a->addAccount('2000','Obveze');$a->addAccount('1000','Banka');
$b->addAccount('1000','Drugi subjekt');$b->addAccount('2000','Drugi konto');
rejectWork(fn()=>$a->addAccount('1000','Drugi naziv'));
$lines=[['account'=>'1000','debit'=>'12,50','credit'=>''],['account'=>'2000','debit'=>'','credit'=>'12.50']];
$id=bin2hex(random_bytes(16));$date='2026-01-01';
ensureWork($a->post($id,$date,'Test',$lines));ensureWork(!$a->post($id,$date,'Test',$lines));
rejectWork(fn()=>$a->post($id,$date,'Promjena',$lines));
$bad=$lines;$bad[1]['credit']='12.49';rejectWork(fn()=>$a->post(bin2hex(random_bytes(16)),$date,'Neuravnoteženo',$bad));
$unknown=$lines;$unknown[0]['account']='9999';rejectWork(fn()=>$a->post(bin2hex(random_bytes(16)),$date,'Nepoznato',$unknown));
ensureWork($a->report($date,$date)['debit']===1250);
ensureWork($b->report($date,$date)['debit']===0);
ensureWork($b->post($id,$date,'Drugi subjekt',$lines));
$a->closeThrough($date);rejectWork(fn()=>$a->post(bin2hex(random_bytes(16)),$date,'Zaključano',$lines));
ensureWork(!$a->post($id,$date,'Test',$lines));
ensureWork($a->report($date,$date)['closed']===$date);
ensureWork($a->post(bin2hex(random_bytes(16)),'2026-01-02','Otvoreno',$lines));
$report=$a->report('2026-01-02','2026-01-02');
ensureWork($report['accounts'][0]['opening_debit']===1250);
ensureWork($report['accounts'][0]['debit']===1250);
ensureWork($report['accounts'][0]['closing_debit']===2500);
ensureWork($report['accounts'][1]['opening_credit']===1250);
ensureWork($report['accounts'][1]['closing_credit']===2500);
$empty=$a->report('2026-01-03','2026-01-03');
ensureWork($empty['debit']===0&&count($empty['entries'])===0);
ensureWork($empty['accounts'][0]['closing_debit']===2500);
$isolated=$b->report('2026-01-03','2026-01-03');
ensureWork($isolated['accounts'][0]['opening_debit']===1250);
$corruptId=bin2hex(random_bytes(16));
$db->prepare('INSERT INTO work_journal(subject_id,entry_id,posting_date,description,recorded_at) VALUES (?,?,?,?,UTC_TIMESTAMP(6))')->execute(['12345678903',$corruptId,'2026-01-02','Missing lines']);
try{
    try{$a->report('2026-01-03','2026-01-03');throw new LogicException('Missing journal was not rejected.');}
    catch(RuntimeException $e){ensureWork($e->getMessage()==='Invalid stored journal history.');}
}finally{
    $db->prepare('DELETE FROM work_journal WHERE subject_id=? AND entry_id=?')->execute(['12345678903',$corruptId]);
}
echo "Working accounting: double entry, exact cents, isolation, replay and period lock passed.\n";
