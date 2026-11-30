<?php
declare(strict_types=1);
require_once __DIR__.'/../src/AdminAccess.php';
function check(bool $ok):void{if(!$ok)throw new RuntimeException('Admin test failed.');}
$password='synthetic-test-secret';$hash=password_hash($password,PASSWORD_BCRYPT);
$server=['HTTPS'=>'on','PHP_AUTH_USER'=>'operator','PHP_AUTH_PW'=>$password];
check(AdminAccess::authorize($server,'1','operator',$hash)===200);
check(AdminAccess::authorize($server,'0','operator',$hash)===404);
check(AdminAccess::authorize($server,'1','operator','plaintext')===404);
check(AdminAccess::authorize(array_replace($server,['HTTPS'=>'off','HTTP_X_FORWARDED_PROTO'=>'https']),'1','operator',$hash)===403);
check(AdminAccess::authorize(array_replace($server,['PHP_AUTH_PW'=>'wrong']),'1','operator',$hash)===401);
check(AdminAccess::authorize(array_replace($server,['PHP_AUTH_USER'=>'wrong']),'1','operator',$hash)===401);
check(!AdminAccess::csrf(null,null)&&!AdminAccess::csrf('x','x'));
$token=bin2hex(random_bytes(32));check(AdminAccess::csrf($token,$token)&&!AdminAccess::csrf($token,str_repeat('0',64)));
$data=['site'=>'TEST','kind'=>'USLUGE','identifier'=>'12345678903','rows'=>[['naziv'=>'Test','maloprodajna_cijena'=>'12.50','bazna_cijena'=>'10.00','poseban_oblik_prodaje'=>false]]];
check(AdminAccess::publication(json_encode($data,JSON_THROW_ON_ERROR))===$data);
foreach(['{}','[]','{"site":"a","kind":"USLUGE","identifier":"1","rows":[]}',str_repeat('x',1000001)] as $bad){
    try{AdminAccess::publication($bad);throw new RuntimeException('Invalid publication accepted.');}
    catch(InvalidArgumentException|JsonException){}
}

$blank=array_fill_keys(array_keys(AdminAccess::editorColumns('USLUGE')),'');
$blank['poseban_oblik_prodaje']='0';
$form=['site'=>'TEST','kind'=>'USLUGE','identifier'=>'12345678903','location'=>'TEST Zagreb','rows'=>array_fill(0,AdminAccess::EDITOR_ROWS,$blank)];
$form['rows'][0]=array_replace($blank,['naziv'=>'Test','maloprodajna_cijena'=>'12.50','bazna_cijena'=>'10.00','poseban_oblik_prodaje'=>'1']);
$parsed=AdminAccess::editor($form,'1');
check(count($parsed['rows'])===1&&$parsed['rows'][0]['poseban_oblik_prodaje']===true&&$parsed['rows'][0]['bazna_cijena']==='10.00');
$short=$form;array_pop($short['rows']);
$badFlag=$form;$badFlag['rows'][0]['poseban_oblik_prodaje']='true';
$extra=$form;$extra['rows'][0]['unknown']='x';
$nested=$form;$nested['rows'][0]['naziv']=['x'];
$empty=$form;$empty['rows']=array_fill(0,AdminAccess::EDITOR_ROWS,$blank);
foreach([[$short,'1'],[$badFlag,'1'],[$extra,'1'],[$nested,'1'],[$empty,'1'],[$form,null]] as [$input,$complete]){
    try{AdminAccess::editor($input,$complete);throw new RuntimeException('Invalid editor accepted.');}
    catch(InvalidArgumentException|JsonException){}
}
$directory=json_encode([
    ['username'=>'owner','passwordHash'=>$hash,'role'=>'OWNER'],
    ['username'=>'accountant','passwordHash'=>$hash,'role'=>'ACCOUNTANT'],
    ['username'=>'publisher','passwordHash'=>$hash,'role'=>'PUBLISHER'],
    ['username'=>'viewer','passwordHash'=>$hash,'role'=>'VIEWER']
],JSON_THROW_ON_ERROR);
$expected=['OWNER'=>[true,true,true,true,true],'ACCOUNTANT'=>[false,false,true,true,false],
    'PUBLISHER'=>[true,true,false,false,false],'VIEWER'=>[true,false,true,false,false]];
$permissions=['prices.read','prices.write','accounting.read','accounting.write','accounting.close'];
$identities=[];
foreach($expected as $role=>$allowed){
    $principal=AdminAccess::principal(array_replace($server,['PHP_AUTH_USER'=>strtolower($role)]),'1','operator',$hash,$directory);
    check($principal['status']===200&&$principal['role']===$role);
    $identities[]=$principal['identity'];
    foreach($permissions as $i=>$permission)check(AdminAccess::permits($role,$permission)===$allowed[$i]);
}
check(count(array_unique($identities))===4);
check(AdminAccess::principal($server,'1','operator',$hash,$directory)['status']===401);
check(AdminAccess::principal($server,'1','operator',$hash,false)['role']==='OWNER');
check(AdminAccess::principal($server,'1','operator',$hash,'')['status']===404);
check(AdminAccess::principal($server,'1','operator',$hash,'[]')['status']===404);
check(AdminAccess::principal($server,'1','operator',$hash,'{}')['status']===404);
check(AdminAccess::principal($server,'1','operator',$hash,'invalid')['status']===404);
$duplicate=json_decode($directory,true,8,JSON_THROW_ON_ERROR);$duplicate[]=$duplicate[0];
check(AdminAccess::principal($server,'1','operator',$hash,json_encode($duplicate))['status']===404);
check(AdminAccess::principal(array_replace($server,['HTTPS'=>'off','HTTP_X_FORWARDED_PROTO'=>'https']),'1','operator',$hash,$directory)['status']===403);
check(!AdminAccess::permits('UNKNOWN','prices.read')&&!AdminAccess::permits('OWNER','unknown'));
echo "Admin access, HTTPS, CSRF, role policy and publication validation passed.\n";
