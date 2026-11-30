<?php
declare(strict_types=1);
require_once __DIR__.'/AdminAccess.php';
require_once __DIR__.'/PriceLists.php';

header("Content-Security-Policy: default-src 'self'; style-src 'self'; img-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Content-Type: text/html; charset=utf-8');
$principal=AdminAccess::principal($_SERVER,getenv('FISKAI_ADMIN_ENABLED'),getenv('FISKAI_ADMIN_USERNAME'),getenv('FISKAI_ADMIN_PASSWORD_HASH'),getenv('FISKAI_ADMIN_USERS_JSON'));
$status=$principal['status'];
if($status!==200){
    http_response_code($status);
    if($status===401)header('WWW-Authenticate: Basic realm="FiskAI Administration", charset="UTF-8"');
    echo 'Administracija nije dostupna ili pristup nije odobren.';exit;
}
if(!in_array($_SERVER['REQUEST_METHOD']??'',['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit;}
if(getenv('FISKAI_SERVER_RECOVERY_MODE')==='1'){http_response_code(503);echo 'Administracija privremeno nije dostupna.';exit;}
$role=$principal['role'];
$accounting=($_GET['section']??null)==='accounting';
if($accounting===false&&isset($_GET['section'])){http_response_code(404);exit;}
if(!$accounting&&$_SERVER['REQUEST_METHOD']==='GET'&&!AdminAccess::permits($role,'prices.read')&&AdminAccess::permits($role,'accounting.read')){
    header('Location: admin.php?section=accounting',true,303);exit;
}
$permission=$accounting?'accounting.read':'prices.read';
if(!AdminAccess::permits($role,$permission)||
    ($_SERVER['REQUEST_METHOD']==='POST'&&!AdminAccess::permits($role,$accounting?'accounting.write':'prices.write'))){
    http_response_code(403);echo 'Nemate ovlasti za ovu radnju.';exit;
}
ini_set('session.use_strict_mode','1');
ini_set('session.use_only_cookies','1');
session_name('FISKAIADMIN');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
session_cache_limiter('');
if(!session_start()){http_response_code(503);echo 'Sesija nije dostupna.';exit;}
$identity=$principal['identity'];
if(($_SESSION['identity']??null)!==$identity){
    $_SESSION=[];
    if(!session_regenerate_id(true)){session_write_close();http_response_code(503);exit;}
    $_SESSION['identity']=$identity;
    $_SESSION['csrf']=bin2hex(random_bytes(32));
}
$csrf=$_SESSION['csrf']??null;
if($accounting){require __DIR__.'/WorkingAccountingPage.php';exit;}
$message='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!AdminAccess::csrf($csrf,$_POST['csrf']??null)){session_write_close();http_response_code(403);echo 'Zahtjev nije potvrđen.';exit;}
    $raw=$_POST['publication']??null;
    try{
        if(isset($_POST['editor'])){
            if($raw!==null)throw new InvalidArgumentException('Ambiguous publication.');
            $data=AdminAccess::editor($_POST['editor'],$_POST['form_complete']??null);
        }else{
            if(!is_string($raw))throw new InvalidArgumentException('Missing publication.');
            $data=AdminAccess::publication($raw);
        }
        $result=PriceLists::publish(db(),$data);
        $_SESSION['notice']=$result['unchanged']?'Cjenik je već objavljen.':'Objavljena je verzija '.$result['version'].'.';
        $_SESSION['csrf']=bin2hex(random_bytes(32));
        session_write_close();header('Location: admin.php',true,303);exit;
    }catch(InvalidArgumentException|JsonException|TypeError){$message='Provjerite sadržaj cjenika. Objava nije izvršena.';http_response_code(400);}
    catch(Throwable $e){error_log('FiskAI admin publication: '.get_class($e));$message='Objava nije potvrđena. Provjerite trenutno stanje prije ponavljanja.';http_response_code(503);}
}
if(isset($_SESSION['notice'])&&is_string($_SESSION['notice'])){$message=$_SESSION['notice'];unset($_SESSION['notice']);}
session_write_close();
$rows=[];$unavailable=false;
try{
    $rows=db()->query('SELECT p.site_key,p.kind,p.version_no,p.filename,p.published_at FROM price_heads h JOIN price_lists p ON h.current_id=p.id ORDER BY p.site_key,p.kind LIMIT 501')->fetchAll();
    if(count($rows)>500)throw new RuntimeException('Administration capacity exceeded.');
}catch(Throwable){$rows=[];$unavailable=true;http_response_code(503);}
?><!doctype html><html lang="hr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>FiskAI | Administracija</title><link rel="stylesheet" href="style.css"></head><body>
<header><a class="brand" href="./">Fisk<span>AI</span></a><nav><a href="./">Javni cjenici</a><?php if(getenv('FISKAI_WORK_ACCOUNTING_ENABLED')==='1'&&AdminAccess::permits($role,'accounting.read')):?><a href="admin.php?section=accounting">Računovodstvo</a><?php endif;?></nav></header>
<main><section><p class="eyebrow">UPRAVLJANJE POSLOVANJEM</p><h1>Administracija cjenika</h1><p>Pregled trenutačno objavljenih cjenika i objava nove verzije.</p>
<?php if($message!==''):?><p role="status"><?=h($message)?></p><?php endif;?>
<?php if($unavailable):?><p>Pregled trenutačno nije dostupan.</p><?php else:?>
<h2>Aktualne verzije</h2><p>Broj cjenika: <?=count($rows)?></p>
<div class="grid"><?php foreach($rows as $row):$query=['action'=>'download','site'=>$row['site_key'],'kind'=>$row['kind'],'version'=>$row['version_no']];?>
<article><h3><?=h($row['site_key'])?> · <?=h($row['kind'])?></h3><p>Verzija <?=h((string)$row['version_no'])?> · <?=h($row['published_at'])?> UTC</p><p><?=h($row['filename'])?></p><a href="api.php?<?=h(http_build_query($query+['format'=>'csv']))?>">CSV</a> · <a href="api.php?<?=h(http_build_query($query+['format'=>'xml']))?>">XML</a></article>
<?php endforeach;?></div>

<?php if(AdminAccess::permits($role,'prices.write')):?>
<h2>Uređivanje cjenika</h2><p>Unesite potpuni novi cjenik (do 10 stavki po obrascu). Prazne stavke se izostavljaju. Objava zamjenjuje aktualnu verziju odabranog prodajnog mjesta; prethodna ostaje u arhivi. Za veće popise koristite JSON obrazac.</p>
<?php foreach(['USLUGE'=>'Usluge','ROBA'=>'Roba'] as $editorKind=>$editorTitle):?>
<details class="price-editor"><summary><?=h($editorTitle)?> — novi cjenik</summary>
<form method="post" action="admin.php" class="editor-form" id="editor-<?=h($editorKind)?>">
<input type="hidden" name="csrf" value="<?=h((string)$csrf)?>">
<input type="hidden" name="editor[kind]" value="<?=h($editorKind)?>">
<div class="editor-fields">
<label>Oznaka prodajnog mjesta<input name="editor[site]" required maxlength="100"></label>
<label>OIB ili matični broj<input name="editor[identifier]" required inputmode="numeric" pattern="[0-9]{8,13}" maxlength="13"></label>
<label>Vrsta, adresa i oznaka prodajnog mjesta<input name="editor[location]" maxlength="100"></label>
</div>
<?php for($i=0;$i<AdminAccess::EDITOR_ROWS;$i++):?>
<details class="editor-row" <?=$i===0?'open':''?>><summary>Stavka <?=$i+1?></summary><div class="editor-fields">
<?php foreach(AdminAccess::editorColumns($editorKind) as $key=>$label):?>
<label><?=h($label)?>
<?php if($key==='poseban_oblik_prodaje'):?>
<select name="editor[rows][<?=$i?>][<?=h($key)?>]"><option value="0">Ne</option><option value="1">Da</option></select>
<?php else:?>
<input name="editor[rows][<?=$i?>][<?=h($key)?>]" maxlength="2000" <?php if(in_array($key,['maloprodajna_cijena','bazna_cijena','cijena_za_jedinicu_mjere'],true)):?>inputmode="decimal" pattern="(0|[1-9][0-9]{0,9})\.[0-9]{2}" placeholder="0.00"<?php endif;?>>
<?php endif;?></label>
<?php endforeach;?></div></details>
<?php endfor;?>
<input type="hidden" name="form_complete" value="1">
<button type="submit">Objavi cijeli cjenik</button>
</form></details>
<?php endforeach;?>
<h2>Objava nove verzije (JSON)</h2><p>Unesite pripremljeni JSON cjenika s oznakom prodajnog mjesta, vrstom, identifikatorom i stavkama. Provjerite podatke prije objave. Prethodna verzija ostaje u arhivi.</p>
<form action="admin.php" method="post" class="admin-form"><input type="hidden" name="csrf" value="<?=h((string)$csrf)?>"><label for="publication">Sadržaj cjenika (JSON)</label><textarea id="publication" name="publication" rows="12" maxlength="1000000" required spellcheck="false"></textarea><button type="submit">Objavi cjenik</button></form>
<?php else:?><p>Imate ovlast za pregled cjenika.</p><?php endif;?>
<?php endif;?></section></main><footer>FiskAI · Administracija</footer></body></html>
