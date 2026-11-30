<?php
declare(strict_types=1);
require_once __DIR__.'/WorkingAccounting.php';
// Included by AdminPage only after HTTPS authorization, recovery check, session and CSRF setup.
$subject=getenv('FISKAI_WORK_ACCOUNTING_OIB');
if(getenv('FISKAI_WORK_ACCOUNTING_ENABLED')!=='1'||!is_string($subject)||!WorkingAccounting::validOib($subject)){
    session_write_close();http_response_code(404);exit;
}
function workField(array $source,string $key):string {
    $v=$source[$key]??null;if(!is_string($v))throw new InvalidArgumentException('Invalid field.');return $v;
}
function workMoney(int $c):string {return intdiv($c,100).','.str_pad((string)($c%100),2,'0',STR_PAD_LEFT);}
$today=(new DateTimeImmutable('today',new DateTimeZone('Europe/Zagreb')))->format('Y-m-d');
$from=$_GET['from']??substr($today,0,4).'-01-01';$until=$_GET['until']??$today;
$message='';$report=null;$accounts=[];
try{
    $ledger=new WorkingAccounting(db(),$subject);
    if($_SERVER['REQUEST_METHOD']==='POST'){
        if(!AdminAccess::csrf($csrf,$_POST['csrf']??null)){session_write_close();http_response_code(403);exit;}
        $action=workField($_POST,'work_action');
        if(!AdminAccess::permits($role,$action==='close'?'accounting.close':'accounting.write')){
            session_write_close();http_response_code(403);echo 'Nemate ovlasti za ovu radnju.';exit;
        }
        if($action==='account'){$ledger->addAccount(workField($_POST,'code'),workField($_POST,'name'));$message='Konto je spremljen.';}
        elseif($action==='entry'){
            $input=$_POST['lines']??null;
            if(!is_array($input)||!array_is_list($input)||count($input)!==4||($_POST['complete']??null)!=='1')
                throw new InvalidArgumentException('Incomplete form.');
            $lines=[];
            foreach($input as $row){
                if(!is_array($row)||count($row)!==3)throw new InvalidArgumentException('Invalid line.');
                $line=['account'=>workField($row,'account'),'debit'=>workField($row,'debit'),'credit'=>workField($row,'credit')];
                if(implode('',$line)!=='')$lines[]=$line;
            }
            $added=$ledger->post(workField($_POST,'entry_id'),workField($_POST,'posting_date'),workField($_POST,'description'),$lines);
            $message=$added?'Temeljnica je spremljena.':'Temeljnica je već spremljena.';
        }elseif($action==='close'&&($_POST['confirm']??null)==='1'){
            $ledger->closeThrough(workField($_POST,'closed_through'));$message='Radno razdoblje je zaključano.';
        }else throw new InvalidArgumentException('Unknown action.');
        $_SESSION['work_notice']=$message;
        // Keep the CSRF token for a safe idempotent retry of the same request.
        session_write_close();header('Location: admin.php?section=accounting',true,303);exit;
    }
    if(is_string($_SESSION['work_notice']??null)){$message=$_SESSION['work_notice'];unset($_SESSION['work_notice']);}
    if(!is_string($from)||!is_string($until))throw new InvalidArgumentException('Invalid report period.');
    $report=$ledger->report($from,$until);$accounts=$ledger->accounts();
    if(count($accounts)>10000)throw new DomainException('Account capacity exceeded.');
}catch(InvalidArgumentException|DomainException|TypeError){http_response_code(400);$message='Provjerite podatke, ravnotežu temeljnice i zaključano razdoblje.';}
catch(Throwable $e){http_response_code(503);error_log('FiskAI working ledger: '.get_class($e));$message='Radna evidencija nije dostupna ili upis nije potvrđen.';}
session_write_close();
?><!doctype html><html lang="hr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>FiskAI | Računovodstvo</title><link rel="stylesheet" href="style.css"></head><body>
<header><a class="brand" href="./">Fisk<span>AI</span></a><nav><?php if(AdminAccess::permits($role,'prices.read')):?><a href="admin.php">Cjenici</a><?php endif;?><a href="./">Javni cjenici</a></nav></header>
<main><section><p class="eyebrow">UPRAVLJANJE POSLOVANJEM</p><h1>Radno računovodstvo</h1>
<p>OIB: <?=h($subject)?>. Radna evidencija dvojnog knjigovodstva, bez službenih poreznih obrazaca ili automatske fiskalizacije.</p>
<?php if($message!==''):?><p role="status"><?=h($message)?></p><?php endif;?>
<?php if($report!==null):?>
<form method="get" action="admin.php"><input type="hidden" name="section" value="accounting"><label>Od <input type="date" name="from" value="<?=h($from)?>" required></label><label>Do <input type="date" name="until" value="<?=h($until)?>" required></label><button>Prikaži razdoblje</button></form>
<div class="grid"><article><h2>Promet duguje</h2><p><?=h(workMoney($report['debit']))?> EUR</p></article><article><h2>Promet potražuje</h2><p><?=h(workMoney($report['credit']))?> EUR</p></article><article><h2>Temeljnice</h2><p><?=count($report['entries'])?></p></article></div>
<?php if($report['hold']):?><p>Obnovljena evidencija je zaključana za upise do neovisne provjere oporavka.</p><?php elseif(AdminAccess::permits($role,'accounting.write')):?>
<h2>Kontni plan</h2><p>Unesite konta prema primjenjivom kontnom planu. FiskAI ne dodjeljuje zakonsku klasifikaciju automatski.</p>
<form action="admin.php?section=accounting" method="post" class="editor-form"><input type="hidden" name="csrf" value="<?=h((string)$csrf)?>"><input type="hidden" name="work_action" value="account"><div class="editor-fields"><label>Broj konta<input name="code" pattern="[0-9]{1,16}" required></label><label>Naziv konta<input name="name" maxlength="160" required></label></div><button>Spremi konto</button></form>
<?php if(count($accounts)>=2):?>
<h2>Nova temeljnica</h2><form action="admin.php?section=accounting" method="post" class="editor-form" id="work-entry"><input type="hidden" name="csrf" value="<?=h((string)$csrf)?>"><input type="hidden" name="work_action" value="entry"><input type="hidden" name="entry_id" value="<?=bin2hex(random_bytes(16))?>"><div class="editor-fields"><label>Datum knjiženja<input type="date" name="posting_date" value="<?=h($today)?>" required></label><label>Opis temeljnice<input name="description" maxlength="240" required></label></div>
<?php for($i=0;$i<4;$i++):?><div class="editor-fields"><label>Konto <?=$i+1?><select name="lines[<?=$i?>][account]"><option value="">Odaberite</option><?php foreach($accounts as $account):?><option value="<?=h($account['code'])?>"><?=h($account['code'].' '.$account['name'])?></option><?php endforeach;?></select></label><label>Duguje (EUR)<input name="lines[<?=$i?>][debit]" inputmode="decimal"></label><label>Potražuje (EUR)<input name="lines[<?=$i?>][credit]" inputmode="decimal"></label></div><?php endfor;?>
<input type="hidden" name="complete" value="1"><button>Knjiži temeljnicu</button></form><?php endif;?>
<?php if(AdminAccess::permits($role,'accounting.close')):?>
<h2>Zaključavanje radnog razdoblja</h2><p>Zaključano do: <?=h($report['closed']??'Nije zaključano')?>. Zaključavanje se ne može poništiti ovim sučeljem.</p>
<form action="admin.php?section=accounting" method="post" class="editor-form"><input type="hidden" name="csrf" value="<?=h((string)$csrf)?>"><input type="hidden" name="work_action" value="close"><label>Zaključno s datumom <input type="date" name="closed_through" max="<?=h($today)?>" required></label><label><input type="checkbox" name="confirm" value="1" required> Potvrđujem zaključavanje</label><button>Zaključi razdoblje</button></form>
<?php endif;?>
<?php elseif(!$report['hold']):?><p>Imate ovlast za pregled računovodstvene evidencije.</p><?php endif;?>
<h2>Bruto bilanca — radni pregled</h2><p>Početno i završno stanje prikazuju neto saldo konta na temelju evidentiranih temeljnica. Svi iznosi su u EUR.</p><div class="work-table"><table><thead><tr><th>Konto</th><th>Naziv</th><th>Početno D</th><th>Početno P</th><th>Promet D</th><th>Promet P</th><th>Završno D</th><th>Završno P</th></tr></thead><tbody>
<?php foreach($report['accounts'] as $a):?><tr><td><?=h($a['account'])?></td><td><?=h($a['name'])?></td><td><?=h(workMoney($a['opening_debit']))?></td><td><?=h(workMoney($a['opening_credit']))?></td><td><?=h(workMoney($a['debit']))?></td><td><?=h(workMoney($a['credit']))?></td><td><?=h(workMoney($a['closing_debit']))?></td><td><?=h(workMoney($a['closing_credit']))?></td></tr><?php endforeach;?>
</tbody></table></div><h2>Dnevnik knjiženja</h2>
<?php foreach($report['entries'] as $entry):?><article><h3><?=h($entry['date'].' · '.$entry['description'])?></h3><?php foreach($entry['lines'] as $line):?><p><?=h($line['account'].' '.$line['name'])?> · D <?=h(workMoney($line['debit']))?> · P <?=h(workMoney($line['credit']))?></p><?php endforeach;?></article><?php endforeach;?>
<?php endif;?></section></main><footer>FiskAI · Računovodstvo</footer></body></html>
