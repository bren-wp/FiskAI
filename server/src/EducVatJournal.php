<?php
declare(strict_types=1);
require_once __DIR__.'/EducDoubleEntry.php';

/** Read-only output VAT evidence derived from authenticated EDUC documents.
 * Not a statutory IRA, VAT return, input VAT ledger or tax liability calculation. */
final class EducVatJournal {
    public function __construct(private PDO $db) {}
    private static function add(int $a,int $b):int {
        $v=$a+$b;if(!is_int($v))throw new OverflowException('VAT amount overflow.');return $v;
    }
    public static function project(array $entries,string $from,string $until):array {
        $journal=EducDoubleEntry::project($entries,$from,$until);
        $documents=[];foreach($entries as $entry)$documents[$entry['document']['documentId']]=$entry['document'];
        $rows=[];$totals=[];$net=0;$tax=0;
        foreach($journal['journal'] as $entry){
            $d=$documents[$entry['documentId']];
            $groups=($d['schemaVersion']??1)===2?($d['vatBreakdown']??null):
                [['rate'=>$d['rate']??null,'netCents'=>$d['netCents'],'taxCents'=>$d['taxCents']]];
            if(!is_array($groups)||!array_is_list($groups)||count($groups)<1||count($groups)>3)throw new DomainException('Invalid VAT breakdown.');
            $n=0;$t=0;$rates=[];
            foreach($groups as $g){
                if(!is_array($g)||array_keys($g)!==['rate','netCents','taxCents']||
                    !in_array($g['rate'],[5,13,25],true)||isset($rates[$g['rate']])||
                    !is_int($g['netCents'])||!is_int($g['taxCents'])||
                    min($g['netCents'],$g['taxCents'])===PHP_INT_MIN)
                    throw new DomainException('Invalid VAT group.');
                $r=$g['rate'];$base=$g['netCents'];$amount=$g['taxCents'];
                if(abs($base)>99999999999||abs($amount)>99999999999||
                    ($entry['kind']==='INVOICE'?($base<0||$amount<0):($base>0||$amount>0))||
                    intdiv(abs($base)*$r+50,100)!==abs($amount))
                    throw new DomainException('VAT evidence does not reconcile.');
                $rates[$r]=true;$n=self::add($n,$base);$t=self::add($t,$amount);
                $totals[$r]??=['rate'=>$r,'netCents'=>0,'taxCents'=>0,'totalCents'=>0];
                $totals[$r]['netCents']=self::add($totals[$r]['netCents'],$base);
                $totals[$r]['taxCents']=self::add($totals[$r]['taxCents'],$amount);
                $totals[$r]['totalCents']=self::add($totals[$r]['totalCents'],self::add($base,$amount));
                $rows[]=['documentId'=>$entry['documentId'],'documentSha256'=>$entry['documentSha256'],'date'=>$entry['date'],
                    'kind'=>$entry['kind'],'correctionOf'=>$entry['correctionOf'],'rate'=>$r,'netCents'=>$base,'taxCents'=>$amount,'totalCents'=>self::add($base,$amount)];
            }
            if($n!==$d['netCents']||$t!==$d['taxCents'])throw new DomainException('VAT totals differ from fiscal evidence.');
            $net=self::add($net,$n);$tax=self::add($tax,$t);
        }
        ksort($totals,SORT_NUMERIC);
        return ['status'=>'EDUC_OUTPUT_VAT_EVIDENCE','ruleVersion'=>1,'from'=>$from,'until'=>$until,'rows'=>$rows,
            'byRate'=>array_values($totals),'netCents'=>$net,'taxCents'=>$tax,'totalCents'=>self::add($net,$tax)];
    }
    public function period(string $subject,string $from,string $until,string $key):array {
        require_once __DIR__.'/EducBusinessLedger.php';
        if($this->db->inTransaction())throw new LogicException('Own transaction required.');
        $this->db->beginTransaction();
        try{
            $ledger=new EducBusinessLedger($this->db);
            $result=self::project($ledger->verifySubject($subject,$key),$from,$until);
            $result['checkpoint']=$ledger->checkpoint($subject,$key);
            $this->db->commit();return $result;
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
}
