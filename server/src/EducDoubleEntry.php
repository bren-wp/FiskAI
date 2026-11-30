<?php
declare(strict_types=1);
require_once __DIR__.'/LegalCompliance.php';

/** Deterministic EDUC journal over authenticated invoice evidence, not statutory books.
 * Technical accounts are deliberately not a Croatian chart of accounts. */
final class EducDoubleEntry {
    public function __construct(private PDO $db) {}
    public function period(string $subject,string $from,string $until,string $key):array {
        require_once __DIR__.'/EducBusinessLedger.php';
        if($this->db->inTransaction())throw new LogicException('Own transaction required.');
        $this->db->beginTransaction();
        try {
            $ledger=new EducBusinessLedger($this->db);
            $result=self::project($ledger->verifySubject($subject,$key),$from,$until);
            $result['checkpoint']=$ledger->checkpoint($subject,$key);
            $this->db->commit();return $result;
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    private static function add(int $a,int $b):int {
        $result=$a+$b;if(!is_int($result))throw new OverflowException('Journal amount overflow.');return $result;
    }
    public static function project(array $entries,string $from,string $until):array {
        LegalCompliance::validateDate($from);LegalCompliance::validateDate($until);
        if($from>$until)throw new InvalidArgumentException('Invalid period.');
        $journal=[];$accounts=[];$seen=[];$debit=0;$credit=0;
        foreach($entries as $entry){
            $d=$entry['document'];$id=$d['documentId'];$digest=$entry['digest'];
            if(!is_string($id)||isset($seen[$id])||!is_string($digest)||!preg_match('/\A[0-9a-f]{64}\z/D',$digest))throw new DomainException('Invalid or duplicate document evidence.');
            $seen[$id]=true;
            $date=DateTimeImmutable::createFromFormat('!d.m.Y H:i:s',$d['issuedAt'],new DateTimeZone('Europe/Zagreb'));
            if(!$date||$date->format('d.m.Y H:i:s')!==$d['issuedAt'])throw new DomainException('Invalid document date.');
            $date=$date->format('Y-m-d');if($date<$from||$date>$until)continue;
            $net=$d['netCents'];$tax=$d['taxCents'];$gross=$d['totalCents'];$kind=$d['kind']??'INVOICE';
            if(!is_int($net)||!is_int($tax)||!is_int($gross)||$gross===0||self::add($net,$tax)!==$gross||
                !in_array($kind,['INVOICE','CREDIT','PARTIAL_CREDIT'],true)||
                ($kind==='INVOICE'?($net<=0||$tax<0||$gross<=0):($net>=0||$tax>0||$gross>=0)))
                throw new DomainException('Document totals or direction do not reconcile.');
            if(min($net,$tax,$gross)===PHP_INT_MIN)throw new OverflowException('Unrepresentable amount.');
            // No payment is assumed: the clearing balance must be reconciled separately.
            $signed=['DOCUMENT_CLEARING'=>$gross,'NET_SALES'=>-$net,'OUTPUT_TAX'=>-$tax];
            $lines=[];$jd=0;$jc=0;
            foreach($signed as $account=>$amount){
                if($amount===0)continue;
                $dr=max(0,$amount);$cr=max(0,-$amount);
                $lines[]=['account'=>$account,'debitCents'=>$dr,'creditCents'=>$cr];
                $accounts[$account]??=['account'=>$account,'debitCents'=>0,'creditCents'=>0];
                $accounts[$account]['debitCents']=self::add($accounts[$account]['debitCents'],$dr);
                $accounts[$account]['creditCents']=self::add($accounts[$account]['creditCents'],$cr);
                $jd=self::add($jd,$dr);$jc=self::add($jc,$cr);
            }
            if($jd!==$jc)throw new LogicException('Unbalanced journal.');
            $debit=self::add($debit,$jd);$credit=self::add($credit,$jc);
            $journal[]=['documentId'=>$id,'documentSha256'=>$digest,'date'=>$date,'kind'=>$kind,
                'correctionOf'=>$d['correctionOf']??null,'lines'=>$lines];
        }
        ksort($accounts,SORT_STRING);
        foreach($accounts as &$account)$account['netDebitCents']=self::add($account['debitCents'],-$account['creditCents']);unset($account);
        return ['status'=>'EDUC_DOUBLE_ENTRY_PREVIEW','ruleVersion'=>1,'from'=>$from,'until'=>$until,
            'journal'=>$journal,'trialBalance'=>array_values($accounts),'debitCents'=>$debit,'creditCents'=>$credit];
    }
}
