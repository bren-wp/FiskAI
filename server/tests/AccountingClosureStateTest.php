<?php
declare(strict_types=1);
require_once __DIR__.'/../src/AccountingClosureState.php';
function closureCheck(bool $ok):void {if(!$ok)throw new RuntimeException('Test failed');}
function closureReject(callable $fn):void {try{$fn();}catch(DomainException|InvalidArgumentException $e){return;}throw new RuntimeException('Expected rejection');}
$s='a1000000-0000-4000-8000-000000000001';$other='a1000000-0000-4000-8000-000000000002';$key=random_bytes(32);
$private=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);$pub=openssl_pkey_get_details($private)['key'];$pin=hash('sha256',$pub);
$event=['closedThrough'=>'2026-11-30','fiscalHead'=>str_repeat('1',64),'chartSha256'=>str_repeat('2',64)];
$state=AccountingClosureState::genesis($s);$remote=$state;$lastNonce=null;
$fetch=function($subject,$nonce)use(&$remote,&$lastNonce,$private,$pin){closureCheck($lastNonce!==$nonce);$lastNonce=$nonce;$statement=json_encode(AccountingClosureTrust::checkpoint(AccountingClosureTrust::history($subject,$remote['events'])),JSON_THROW_ON_ERROR);openssl_sign("FISKAI-ACCOUNTING-CLOSURE-FRESH-V1\n".$nonce."\n".$statement,$sig,$private,OPENSSL_ALGO_SHA256);return ['statement'=>base64_encode($statement),'signature'=>base64_encode($sig),'nonce'=>$nonce,'publicKeySha256'=>$pin];};
AccountingClosureState::assertWritable($s,$state,$fetch,$pub,$pin);
$pending=AccountingClosureState::prepare($s,$state,$event);closureCheck(AccountingClosureState::pending($s,$pending));
$sealed=AccountingClosureState::seal($s,$pending,$key);closureCheck(AccountingClosureState::open($s,$sealed,$key)===$pending);
closureReject(fn()=>AccountingClosureState::open($other,$sealed,$key));closureReject(fn()=>AccountingClosureState::open($s,$sealed,random_bytes(32)));
$bad=$sealed;$bad[30]=chr(ord($bad[30])^1);closureReject(fn()=>AccountingClosureState::open($s,$bad,$key));
closureReject(fn()=>AccountingClosureState::prepare($s,$pending,$event));closureReject(fn()=>AccountingClosureState::assertWritable($s,$pending,$fetch,$pub,$pin));
closureReject(fn()=>AccountingClosureState::reconcile($s,$pending,$fetch,$pub,$pin));
$remote=$pending;$confirmed=AccountingClosureState::reconcile($s,$pending,$fetch,$pub,$pin);closureCheck(!AccountingClosureState::pending($s,$confirmed));
closureCheck(AccountingClosureState::reconcile($s,$confirmed,$fetch,$pub,$pin)===$confirmed);
AccountingClosureState::assertWritable($s,$confirmed,$fetch,$pub,$pin);
closureReject(fn()=>AccountingClosureState::assertWritable($s,$state,$fetch,$pub,$pin));closureReject(fn()=>AccountingClosureState::prepare($s,$confirmed,$event));
closureReject(fn()=>AccountingClosureState::assertWritable($s,$confirmed,fn()=>null,$pub,$pin));
echo "Closure state tests passed.\n";
