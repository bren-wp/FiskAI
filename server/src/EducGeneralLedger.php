<?php
declare(strict_types=1);
require_once __DIR__.'/EducDoubleEntry.php';
require_once __DIR__.'/AccountingClosureStore.php';
require_once __DIR__.'/AccountingRemoteWitness.php';
require_once __DIR__.'/EducPersistentVat.php';

/** Bounded encrypted EDUC general ledger, rule version 1 (technical accounts only).
 * The fiscal subject lock serializes every operation. No production authorization. */
final class EducGeneralLedger {
    private const LIMIT=2097152;
    public function __construct(private PDO $db,private ?array $witness=null) {}
    private function trust():array {return $this->witness??AccountingRemoteWitness::trust();}
    private function key(string $key):string {
        if(strlen($key)!==32)throw new InvalidArgumentException('Storage key required.');
        return hash_hkdf('sha256',$key,32,'FiskAI EDUC general ledger v1');
    }
    private function aad(string $subject):string {return "FISKAI-EDUC-GENERAL-LEDGER-V1\0".$subject;}
    private function report(array $rows):array {return EducDoubleEntry::project($rows,'0001-01-01','9999-12-31');}
    private function transaction(string $subject,string $key,callable $work):mixed {
        require_once __DIR__.'/EducBusinessLedger.php';
        if($this->db->inTransaction())throw new LogicException('Own ledger transaction required.');
        $this->db->beginTransaction();
        try{
            $rows=(new EducBusinessLedger($this->db))->verifySubject($subject,$key);
            $result=$work($rows);$this->db->commit();return $result;
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    private function writable(string $subject):void {
        $s=$this->db->prepare('SELECT subject_id FROM educ_recovery_quarantine WHERE subject_id=? FOR UPDATE');
        $s->execute([$subject]);
        if($s->fetchColumn()!==false)throw new DomainException('Restored subject is quarantined.');
    }
    /** Internal: call only under fiscal subject lock, with authenticated document rows. */
    public function checked(string $subject,array $rows,string $key,bool $allowMissing=false):?array {
        if(!$this->db->inTransaction())throw new LogicException('Fiscal transaction required.');
        $enc=$this->key($key);
        $s=$this->db->prepare('SELECT sealed_state FROM educ_general_ledger WHERE subject_id=? FOR UPDATE');
        $s->execute([$subject]);$blob=$s->fetchColumn();
        if($blob===false){
            if($allowMissing)return null;
            throw new DomainException('Missing general ledger; explicit legacy initialization required.');
        }
        if(!is_string($blob)||strlen($blob)<29||strlen($blob)>self::LIMIT+28)throw new RuntimeException('Invalid general ledger state.');
        $plain=openssl_decrypt(substr($blob,28),'aes-256-gcm',$enc,OPENSSL_RAW_DATA,substr($blob,0,12),substr($blob,12,16),$this->aad($subject));
        if($plain===false)throw new RuntimeException('General ledger authentication failed.');
        $state=json_decode($plain,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($state)||array_keys($state)!==['version','closedThrough','report']||$state['version']!==1||$state['report']!==$this->report($rows))
            throw new RuntimeException('General ledger does not match fiscal evidence.');
        if($state['closedThrough']!==null)LegalCompliance::validateDate($state['closedThrough']);
        return $state;
    }
    private function persist(string $subject,array $rows,string $key,?string $closed,bool $insert):array {
        if(!$this->db->inTransaction())throw new LogicException('Fiscal transaction required.');
        $state=['version'=>1,'closedThrough'=>$closed,'report'=>$this->report($rows)];
        $plain=json_encode($state,JSON_THROW_ON_ERROR);
        if(strlen($plain)>self::LIMIT)throw new RuntimeException('General ledger capacity exceeded.');
        $nonce=random_bytes(12);$tag='';
        $cipher=openssl_encrypt($plain,'aes-256-gcm',$this->key($key),OPENSSL_RAW_DATA,$nonce,$tag,$this->aad($subject),16);
        if($cipher===false||strlen($tag)!==16)throw new RuntimeException('General ledger encryption failed.');
        $blob=$nonce.$tag.$cipher;
        if($insert){
            $s=$this->db->prepare('INSERT INTO educ_general_ledger(subject_id,sealed_state) VALUES (?,?)');$s->execute([$subject,$blob]);
        }else{
            $s=$this->db->prepare('UPDATE educ_general_ledger SET sealed_state=? WHERE subject_id=?');$s->execute([$blob,$subject]);
            if($s->rowCount()!==1)throw new RuntimeException('General ledger update failed.');
        }
        return $state;
    }
    /** Called under the same lock as invoice allocation; no silent legacy backfill. */
    public function beforePosting(string $subject,array $rows,string $key):?array {
        $state=$this->checked($subject,$rows,$key,$rows===[]);
        (new EducPersistentVat($this->db))->verify($subject,$rows,$key,true);
        $store=new AccountingClosureStore($this->db);
        if($store->exists($subject)||($state['closedThrough']??null)!==null||getenv('FISKAI_ACCOUNTING_WITNESS_REQUIRED')==='1'||getenv('FISKAI_ACCOUNTING_WITNESS_URL')!==false){
            $store->assertPostingAllowed($subject,$key,$state['closedThrough']??null,...$this->trust());
        }
        return $state;
    }
    public function post(string $subject,array $prior,array $entry,string $key,?array $state):void {
        $date=DateTimeImmutable::createFromFormat('!d.m.Y H:i:s',$entry['document']['issuedAt'],new DateTimeZone('Europe/Zagreb'));
        if(!$date)throw new DomainException('Invalid posting date.');
        $closed=$state['closedThrough']??null;
        if($closed!==null&&$date->format('Y-m-d')<=$closed)throw new DomainException('Accounting period is closed.');
        $vat=new EducPersistentVat($this->db);
        $previous=$vat->verify($subject,$prior,$key,true);
        $rows=[...$prior,$entry];
        $this->persist($subject,$rows,$key,$closed,$state===null);
        $vat->save($subject,$rows,$key,$previous===null);
    }
    public function read(string $subject,string $key):array {
        return $this->transaction($subject,$key,fn($rows)=>$this->checked($subject,$rows,$key));
    }
    /** Explicit operator-controlled migration of legacy EDUC history; never overwrites a state. */
    public function initializeLegacy(string $subject,string $key):array {
        return $this->transaction($subject,$key,function($rows)use($subject,$key){
            $this->writable($subject);
            if($this->checked($subject,$rows,$key,true)!==null)throw new DomainException('General ledger already initialized.');
            $state=$this->persist($subject,$rows,$key,null,true);
            (new EducPersistentVat($this->db))->save($subject,$rows,$key,true);
            return $state;
        });
    }
    /** Rebuilds only derived VAT evidence from the authenticated source; never overwrites an existing record. */
    public function initializeVat(string $subject,string $key):array {
        return $this->transaction($subject,$key,function($rows)use($subject,$key){
            $this->writable($subject);$this->checked($subject,$rows,$key);
            $vat=new EducPersistentVat($this->db);
            if($vat->verify($subject,$rows,$key,true)!==null)throw new DomainException('VAT journal already initialized.');
            return $vat->save($subject,$rows,$key,true);
        });
    }
    public function provisionClosure(string $subject,string $key):void {
        $this->transaction($subject,$key,function($rows)use($subject,$key){
            $this->writable($subject);$state=$this->checked($subject,$rows,$key);
            [$fetch,$public,$pin]=$this->trust();
            (new AccountingClosureStore($this->db))->provision($subject,$key,$fetch,$public,$pin,$state['closedThrough']);
        });
    }
    public function closureHistory(string $subject,string $key):array {
        return $this->transaction($subject,$key,function($rows)use($subject,$key){
            $state=$this->checked($subject,$rows,$key);
            return (new AccountingClosureStore($this->db))->history($subject,$key,$state['closedThrough']);
        });
    }
    public function reconcileClosure(string $subject,string $key):array {
        return $this->transaction($subject,$key,function($rows)use($subject,$key){
            $state=$this->checked($subject,$rows,$key);
            return (new AccountingClosureStore($this->db))->reconcile($subject,$key,$state['closedThrough'],...$this->trust());
        });
    }
    public function closeThrough(string $subject,string $date,string $key):array {
        LegalCompliance::validateDate($date);
        return $this->transaction($subject,$key,function($rows)use($subject,$key,$date){
            $this->writable($subject);$state=$this->checked($subject,$rows,$key);
            if($state['closedThrough']!==null&&$date<$state['closedThrough'])throw new DomainException('Cannot reopen a closed period.');
            if($date===$state['closedThrough'])return $state;
            // Bind the event to actual verified fiscal evidence and the immutable EDUC rule set.
            $last=$rows?end($rows)['mac']:str_repeat('0',64);
            $chart=hash('sha256','FISKAI-EDUC-TECHNICAL-CHART-V1|DOCUMENT_CLEARING|NET_SALES|OUTPUT_TAX');
            (new AccountingClosureStore($this->db))->prepare($subject,$key,
                ['closedThrough'=>$date,'fiscalHead'=>$last,'chartSha256'=>$chart],$state['closedThrough'],...$this->trust());
            return $this->persist($subject,$rows,$key,$date,false);
        });
    }
}
