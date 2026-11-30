<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../src/bootstrap.php';
require_once __DIR__.'/../src/RecoveryKeyFile.php';
require_once __DIR__.'/../src/EducBusinessLedger.php';
require_once __DIR__.'/../src/EducExternalCheckpoint.php';
require_once __DIR__.'/../src/EducAccountingPreview.php';
require_once __DIR__.'/../src/EducDoubleEntry.php';
require_once __DIR__.'/../src/EducVatJournal.php';
require_once __DIR__.'/../src/EducGeneralLedger.php';
try{
    $service=new EducBusinessLedger(db());
    if($argc===5&&$argv[1]==='provision'){
        $service->provision($argv[2],$argv[3],$argv[4]);echo "EDUC subject registered.\n";
    }elseif($argc===5&&$argv[1]==='merge'){
        if(getenv('FISKAI_EDUC_IMPORT_SUBJECT')!==$argv[2])throw new LogicException('Import signer not authorized for subject.');
        $publicPath=getenv('FISKAI_EDUC_IMPORT_PUBLIC_KEY');
        $pin=getenv('FISKAI_EDUC_IMPORT_PUBLIC_KEY_SHA256');
        if(!is_string($publicPath)||!is_string($pin))throw new LogicException('Import trust not configured.');
        $public=file_get_contents($publicPath,false,null,0,8193);
        $statement=file_get_contents($argv[3],false,null,0,262145);
        $signature=file_get_contents($argv[4],false,null,0,81);
        if($public===false||$statement===false||$signature===false)throw new RuntimeException('Import material unavailable.');
        $result=$service->mergeSigned($argv[2],$statement,$signature,$public,$pin,RecoveryKeyFile::read('FISKAI_CIS_STORAGE_KEY_FILE'));
        echo json_encode(['status'=>$result['status'],'count'=>count($result['documents']),'checkpoint'=>$result['checkpoint']],JSON_THROW_ON_ERROR).PHP_EOL;
    }elseif($argc===3&&$argv[1]==='persistent-vat'){
        echo json_encode((new EducPersistentVat(db()))->read($argv[2],RecoveryKeyFile::read('FISKAI_CIS_STORAGE_KEY_FILE')),JSON_THROW_ON_ERROR).PHP_EOL;
    }elseif($argc===3&&$argv[1]==='initialize-vat'){
        if(getenv('FISKAI_EDUC_LEDGER_INIT_SUBJECT')!==$argv[2])throw new LogicException('Explicit VAT initialization authorization required.');
        echo json_encode((new EducGeneralLedger(db()))->initializeVat($argv[2],RecoveryKeyFile::read('FISKAI_CIS_STORAGE_KEY_FILE')),JSON_THROW_ON_ERROR).PHP_EOL;
    }elseif($argc===3&&$argv[1]==='general-ledger'){
        echo json_encode((new EducGeneralLedger(db()))->read($argv[2],RecoveryKeyFile::read('FISKAI_CIS_STORAGE_KEY_FILE')),JSON_THROW_ON_ERROR).PHP_EOL;
    }elseif($argc===3&&$argv[1]==='initialize-legacy-ledger'){
        if(getenv('FISKAI_EDUC_LEDGER_INIT_SUBJECT')!==$argv[2])throw new LogicException('Explicit legacy migration authorization required.');
        $state=(new EducGeneralLedger(db()))->initializeLegacy($argv[2],RecoveryKeyFile::read('FISKAI_CIS_STORAGE_KEY_FILE'));
        echo json_encode(['status'=>'EDUC_LEDGER_INITIALIZED','documents'=>count($state['report']['journal'])],JSON_THROW_ON_ERROR).PHP_EOL;
    }elseif($argc===3&&in_array($argv[1],['provision-closure','closure-history','reconcile-closure'],true)){
        if(getenv('FISKAI_EDUC_LEDGER_CLOSE_SUBJECT')!==$argv[2])throw new LogicException('Explicit closure operation authorization required.');
        $general=new EducGeneralLedger(db());$key=RecoveryKeyFile::read('FISKAI_CIS_STORAGE_KEY_FILE');
        if($argv[1]==='provision-closure'){$general->provisionClosure($argv[2],$key);echo "EDUC closure initialized.\n";}
        elseif($argv[1]==='closure-history')echo json_encode($general->closureHistory($argv[2],$key),JSON_THROW_ON_ERROR).PHP_EOL;
        else echo json_encode($general->reconcileClosure($argv[2],$key),JSON_THROW_ON_ERROR).PHP_EOL;
    }elseif($argc===4&&$argv[1]==='close-accounting-through'){
        if(getenv('FISKAI_EDUC_LEDGER_CLOSE_SUBJECT')!==$argv[2])throw new LogicException('Explicit period close authorization required.');
        $state=(new EducGeneralLedger(db()))->closeThrough($argv[2],$argv[3],RecoveryKeyFile::read('FISKAI_CIS_STORAGE_KEY_FILE'));
        echo json_encode(['status'=>'EDUC_PERIOD_CLOSED','closedThrough'=>$state['closedThrough']],JSON_THROW_ON_ERROR).PHP_EOL;
    }elseif($argc===5&&$argv[1]==='vat-evidence'){
        echo json_encode((new EducVatJournal(db()))->period($argv[2],$argv[3],$argv[4],RecoveryKeyFile::read('FISKAI_CIS_STORAGE_KEY_FILE')),JSON_THROW_ON_ERROR).PHP_EOL;
    }elseif($argc===5&&$argv[1]==='double-entry-preview'){
        echo json_encode((new EducDoubleEntry(db()))->period($argv[2],$argv[3],$argv[4],RecoveryKeyFile::read('FISKAI_CIS_STORAGE_KEY_FILE')),JSON_THROW_ON_ERROR).PHP_EOL;
    }elseif($argc===5&&$argv[1]==='accounting-preview'){
        echo json_encode((new EducAccountingPreview(db()))->period($argv[2],$argv[3],$argv[4],RecoveryKeyFile::read('FISKAI_CIS_STORAGE_KEY_FILE')),JSON_THROW_ON_ERROR).PHP_EOL;
    }elseif($argc===3&&$argv[1]==='history'){
        echo json_encode($service->checkpointHistory($argv[2],RecoveryKeyFile::read('FISKAI_CIS_STORAGE_KEY_FILE')),JSON_THROW_ON_ERROR);
    }elseif($argc===3&&$argv[1]==='checkpoint'){
        echo EducExternalCheckpoint::bytes($service->checkpoint($argv[2],RecoveryKeyFile::read('FISKAI_CIS_STORAGE_KEY_FILE')));
    }elseif($argc===4&&in_array($argv[1],['append','issue'],true)){
        $json=file_get_contents($argv[3],false,null,0,16385);
        if($json===false||strlen($json)>16384)throw new InvalidArgumentException('Invalid document file.');
        $input=json_decode($json,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($input))throw new InvalidArgumentException('Invalid document.');
        $key=RecoveryKeyFile::read('FISKAI_CIS_STORAGE_KEY_FILE');
        $entry=$argv[1]==='issue'?$service->issue($argv[2],$input,$key):$service->append($argv[2],$input,$key);
        echo json_encode(['documentId'=>$entry['document']['documentId'],'number'=>$entry['document']['number'],'digest'=>$entry['digest'],'status'=>'EDUC_RECORDED'],JSON_THROW_ON_ERROR).PHP_EOL;
    }else throw new InvalidArgumentException('Usage: provision SUBJECT_UUID OIB KEY_ID | append|issue SUBJECT_UUID DOCUMENT_JSON | checkpoint|history SUBJECT_UUID | accounting-preview|double-entry-preview|vat-evidence SUBJECT_UUID FROM UNTIL | general-ledger|initialize-legacy-ledger|persistent-vat|initialize-vat SUBJECT_UUID | close-accounting-through SUBJECT_UUID DATE | provision-closure|closure-history|reconcile-closure SUBJECT_UUID | merge SUBJECT_UUID STATEMENT_JSON SIGNATURE_DER');
}catch(Throwable $e){fwrite(STDERR,"EDUC ledger operation failed: ".get_class($e).".\n");exit(1);}
