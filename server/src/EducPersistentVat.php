<?php
declare(strict_types=1);
require_once __DIR__.'/EducVatJournal.php';

/** Encrypted, reproducible EDUC output VAT journal. No independently editable tax records. */
final class EducPersistentVat {
    private const LIMIT=2097152;
    public function __construct(private PDO $db) {}
    private function lock(string $subject):void {
        if(!$this->db->inTransaction())throw new LogicException('Fiscal transaction required.');
        $s=$this->db->prepare('SELECT subject_id FROM educ_business_subject WHERE subject_id=? FOR UPDATE');
        $s->execute([$subject]);if($s->fetchColumn()!==$subject)throw new DomainException('Unknown subject.');
    }
    private static function key(string $key):string {
        if(strlen($key)!==32)throw new InvalidArgumentException('32-byte storage key required.');
        return hash_hkdf('sha256',$key,32,'FiskAI EDUC output VAT journal v1');
    }
    private static function aad(string $subject):string {return "FISKAI-EDUC-VAT-JOURNAL-V1\0".$subject;}
    private static function expected(array $rows):array {
        return ['version'=>1,'position'=>count($rows),'fiscalHead'=>$rows?end($rows)['mac']:str_repeat('0',64),
            'journal'=>EducVatJournal::project($rows,'0001-01-01','9999-12-31')];
    }
    /** Requires authenticated fiscal rows and caller's transaction. Missing legacy evidence is distinct from verified evidence. */
    public function verify(string $subject,array $rows,string $key,bool $allowMissing=false):?array {
        $this->lock($subject);
        $s=$this->db->prepare('SELECT sealed_state FROM educ_vat_journal WHERE subject_id=? FOR UPDATE');
        $s->execute([$subject]);$blob=$s->fetchColumn();
        if($blob===false){
            if($allowMissing)return null;
            throw new DomainException('VAT journal not initialized.');
        }
        if(!is_string($blob)||strlen($blob)<29||strlen($blob)>self::LIMIT+28)throw new RuntimeException('Invalid VAT journal size.');
        $plain=openssl_decrypt(substr($blob,28),'aes-256-gcm',self::key($key),OPENSSL_RAW_DATA,substr($blob,0,12),substr($blob,12,16),self::aad($subject));
        if($plain===false)throw new RuntimeException('VAT journal authentication failed.');
        $state=json_decode($plain,true,32,JSON_THROW_ON_ERROR);
        if($state!==self::expected($rows))throw new RuntimeException('VAT journal differs from authenticated fiscal history.');
        return $state;
    }
    /** Writes only deterministic evidence from the verified fiscal chain. No manual entries. */
    public function save(string $subject,array $rows,string $key,bool $insert):array {
        $this->lock($subject);
        $s=$this->db->prepare('SELECT subject_id FROM educ_recovery_quarantine WHERE subject_id=? FOR UPDATE');
        $s->execute([$subject]);if($s->fetchColumn()!==false)throw new DomainException('Recovery quarantine.');
        $state=self::expected($rows);$plain=json_encode($state,JSON_THROW_ON_ERROR);
        if(strlen($plain)>self::LIMIT)throw new RuntimeException('VAT journal capacity exceeded.');
        $nonce=random_bytes(12);$tag='';
        $cipher=openssl_encrypt($plain,'aes-256-gcm',self::key($key),OPENSSL_RAW_DATA,$nonce,$tag,self::aad($subject),16);
        if($cipher===false||strlen($tag)!==16)throw new RuntimeException('VAT journal encryption failed.');
        $s=$this->db->prepare($insert?'INSERT INTO educ_vat_journal(sealed_state,subject_id) VALUES (?,?)':
            'UPDATE educ_vat_journal SET sealed_state=? WHERE subject_id=?');
        $s->execute([$nonce.$tag.$cipher,$subject]);
        if($s->rowCount()!==1)throw new RuntimeException('VAT journal write failed.');
        return $state;
    }
    public function read(string $subject,string $key):array {
        require_once __DIR__.'/EducBusinessLedger.php';
        if($this->db->inTransaction())throw new LogicException('Own transaction required.');
        $this->db->beginTransaction();
        try{
            $rows=(new EducBusinessLedger($this->db))->verifySubject($subject,$key);
            $state=$this->verify($subject,$rows,$key);
            $this->db->commit();return $state;
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
}
