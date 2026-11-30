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
echo "Working accounting: double entry, exact cents, isolation, replay and period lock passed.\n";
