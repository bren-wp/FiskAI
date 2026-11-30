<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';

/** Single-merchant, operator-entered working ledger. Not statutory books, not fiscal issuance. */
final class WorkingAccounting {
    public function __construct(private PDO $db,private string $subject){
        if(!self::validOib($subject))throw new InvalidArgumentException('Invalid business identifier.');
    }
    public static function validOib(string $value):bool {
        if(!preg_match('/\A[0-9]{11}\z/D',$value))return false;
        $a=10;
        for($i=0;$i<10;$i++){
            $a=($a+(int)$value[$i])%10;
            if($a===0)$a=10;
            $a=($a*2)%11;
        }
        return (11-$a)%10===(int)$value[10];
    }
    private static function date(string $value):string {
        if(!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D',$value)||substr($value,0,4)<'2000')
            throw new InvalidArgumentException('Invalid date.');
        $d=DateTimeImmutable::createFromFormat('!Y-m-d',$value,new DateTimeZone('Europe/Zagreb'));
        if(!$d||$d->format('Y-m-d')!==$value)throw new InvalidArgumentException('Invalid date.');
        return $value;
    }
    private static function text(string $value,int $max):string {
        $value=trim($value);
        if($value===''||strlen($value)>$max||!preg_match('//u',$value)||preg_match('/[\x00-\x1f\x7f]/',$value))
            throw new InvalidArgumentException('Invalid text.');
        return $value;
    }
    private static function code(string $value):string {
        if(!preg_match('/\A[0-9]{1,16}\z/D',$value))throw new InvalidArgumentException('Invalid account.');
        return $value;
    }
    public static function cents(string $value):int {
        if($value==='')return 0;
        if(!preg_match('/\A(0|[1-9][0-9]{0,9})(?:[.,]([0-9]{1,2}))?\z/D',$value,$m))
            throw new InvalidArgumentException('Invalid amount.');
        return (int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
    }
    private static function add(int $a,int $b):int {
        $n=$a+$b;if(!is_int($n))throw new OverflowException('Amount overflow.');return $n;
    }
    private function query(string $sql,array $args=[]):PDOStatement {
        $s=$this->db->prepare($sql);$s->execute($args);return $s;
    }
    /** Serialize all subject writes; do not silently bypass a restored workspace hold. */
    private function transaction(callable $fn):mixed {
        if($this->db->inTransaction())throw new LogicException('Own transaction required.');
        $this->db->beginTransaction();
        try{
            $this->query('INSERT INTO work_accounting_subject(subject_id) VALUES (?) ON DUPLICATE KEY UPDATE subject_id=subject_id',[$this->subject]);
            $state=$this->query('SELECT closed_through,recovery_hold FROM work_accounting_subject WHERE subject_id=? FOR UPDATE',[$this->subject])->fetch(PDO::FETCH_ASSOC);
            if(!$state||(int)$state['recovery_hold']!==0)throw new DomainException('Recovered workspace is on hold.');
            $result=$fn($state);
            $this->db->commit();return $result;
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    public function addAccount(string $code,string $name):void {
        $code=self::code($code);$name=self::text($name,160);
        $this->transaction(function()use($code,$name){
            $old=$this->query('SELECT name FROM work_account WHERE subject_id=? AND code=?',[$this->subject,$code])->fetchColumn();
            if($old!==false){if($old!==$name)throw new DomainException('Account already exists with different name.');return;}
            $this->query('INSERT INTO work_account(subject_id,code,name) VALUES (?,?,?)',[$this->subject,$code,$name]);
        });
    }
    public function accounts():array {
        return $this->query('SELECT code,name FROM work_account WHERE subject_id=? ORDER BY code LIMIT 10001',[$this->subject])->fetchAll(PDO::FETCH_ASSOC);
    }
    public function post(string $id,string $date,string $description,array $input):bool {
        if(!preg_match('/\A[0-9a-f]{32}\z/D',$id)||!array_is_list($input)||count($input)<2||count($input)>20)
            throw new InvalidArgumentException('Invalid journal shape.');
        $date=self::date($date);$description=self::text($description,240);
        $lines=[];$debit=0;$credit=0;
        foreach($input as $row){
            if(!is_array($row)||array_keys($row)!==['account','debit','credit'])throw new InvalidArgumentException('Invalid line.');
            foreach($row as $v)if(!is_string($v))throw new InvalidArgumentException('Invalid line value.');
            $account=self::code($row['account']);$dr=self::cents($row['debit']);$cr=self::cents($row['credit']);
            if(($dr>0)===($cr>0))throw new InvalidArgumentException('One-sided nonzero line required.');
            $debit=self::add($debit,$dr);$credit=self::add($credit,$cr);
            $lines[]=[$account,$dr,$cr];
        }
        if($debit!==$credit)throw new InvalidArgumentException('Unbalanced journal.');
        return $this->transaction(function($state)use($id,$date,$description,$lines){
            $prior=$this->query('SELECT posting_date,description FROM work_journal WHERE subject_id=? AND entry_id=?',[$this->subject,$id])->fetch(PDO::FETCH_ASSOC);
            if($prior){
                $old=$this->query('SELECT account_code,debit_cents,credit_cents FROM work_journal_line WHERE subject_id=? AND entry_id=? ORDER BY line_no',[$this->subject,$id])->fetchAll(PDO::FETCH_NUM);
                $old=array_map(fn($r)=>[$r[0],(int)$r[1],(int)$r[2]],$old);
                if($prior['posting_date']!==$date||$prior['description']!==$description||$old!==$lines)
                    throw new DomainException('Conflicting journal identity.');
                return false;
            }
            if($state['closed_through']!==null&&$date<=$state['closed_through'])throw new DomainException('Period is closed.');
            foreach($lines as [$account])if($this->query('SELECT code FROM work_account WHERE subject_id=? AND code=?',[$this->subject,$account])->fetchColumn()===false)
                throw new InvalidArgumentException('Unknown account.');
            $this->query('INSERT INTO work_journal(subject_id,entry_id,posting_date,description,recorded_at) VALUES (?,?,?,?,UTC_TIMESTAMP(6))',[$this->subject,$id,$date,$description]);
            foreach($lines as $i=>[$account,$dr,$cr]){
                $this->query('INSERT INTO work_journal_line(subject_id,entry_id,line_no,account_code,debit_cents,credit_cents) VALUES (?,?,?,?,?,?)',[$this->subject,$id,$i+1,$account,$dr,$cr]);
            }
            return true;
        });
    }
    public function closeThrough(string $date):void {
        $date=self::date($date);
        if($date>(new DateTimeImmutable('today',new DateTimeZone('Europe/Zagreb')))->format('Y-m-d'))throw new InvalidArgumentException('Future closing date.');
        $this->transaction(function($state)use($date){
            if($state['closed_through']!==null&&$date<$state['closed_through'])throw new DomainException('Cannot reopen period.');
            $this->query('UPDATE work_accounting_subject SET closed_through=? WHERE subject_id=?',[$date,$this->subject]);
        });
    }
    public function report(string $from,string $until):array {
        $from=self::date($from);$until=self::date($until);
        if($from>$until)throw new InvalidArgumentException('Invalid period.');
        if($this->db->inTransaction())throw new LogicException('Own report snapshot required.');
        // All reads use the same consistent InnoDB snapshot, including opening balances.
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->beginTransaction();
        try{
            $result=$this->reportSnapshot($from,$until);
            $this->db->commit();return $result;
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    private function reportSnapshot(string $from,string $until):array {
        // LEFT JOIN also detects journal headers whose entire set of lines has disappeared.
        $invalid=$this->query('SELECT j.entry_id FROM work_journal j
            LEFT JOIN work_journal_line l ON l.subject_id=j.subject_id AND l.entry_id=j.entry_id
            LEFT JOIN work_account a ON a.subject_id=l.subject_id AND a.code=l.account_code
            WHERE j.subject_id=? AND j.posting_date<=?
            GROUP BY j.entry_id
            HAVING COUNT(l.line_no)<2 OR COUNT(l.line_no)>20 OR MIN(l.line_no)<>1
                OR MAX(l.line_no)<>COUNT(l.line_no) OR COUNT(a.code)<>COUNT(l.line_no)
                OR SUM(CASE WHEN (l.debit_cents=0)=(l.credit_cents=0)
                    OR l.debit_cents>999999999999 OR l.credit_cents>999999999999 THEN 1 ELSE 0 END)>0
                OR SUM(l.debit_cents)<>SUM(l.credit_cents) LIMIT 1',[$this->subject,$until])->fetchColumn();
        if($invalid!==false)throw new RuntimeException('Invalid stored journal history.');
        $rows=$this->query('SELECT j.entry_id,j.posting_date,j.description,l.line_no,l.account_code,l.debit_cents,l.credit_cents,a.name FROM work_journal j JOIN work_journal_line l ON l.subject_id=j.subject_id AND l.entry_id=j.entry_id JOIN work_account a ON a.subject_id=l.subject_id AND a.code=l.account_code WHERE j.subject_id=? AND j.posting_date BETWEEN ? AND ? ORDER BY j.posting_date,j.entry_id,l.line_no LIMIT 20001',[$this->subject,$from,$until])->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>20000)throw new DomainException('Narrow the report period.');
        $entries=[];$accounts=[];$dr=0;$cr=0;
        foreach($rows as $r){
            $id=$r['entry_id'];$code=$r['account_code'];$d=(int)$r['debit_cents'];$c=(int)$r['credit_cents'];
            if($d<0||$c<0||(($d>0)===($c>0)))throw new RuntimeException('Invalid stored line.');
            $entries[$id]??=['id'=>$id,'date'=>$r['posting_date'],'description'=>$r['description'],'debit'=>0,'credit'=>0,'lines'=>[]];
            $e=&$entries[$id];$e['debit']=self::add($e['debit'],$d);$e['credit']=self::add($e['credit'],$c);
            if((int)$r['line_no']!==count($e['lines'])+1)throw new RuntimeException('Incomplete stored journal.');
            $e['lines'][]=['account'=>$code,'name'=>$r['name'],'debit'=>$d,'credit'=>$c];unset($e);
            $accounts[$code]??=['account'=>$code,'name'=>$r['name'],'debit'=>0,'credit'=>0];
            $accounts[$code]['debit']=self::add($accounts[$code]['debit'],$d);
            $accounts[$code]['credit']=self::add($accounts[$code]['credit'],$c);
            $dr=self::add($dr,$d);$cr=self::add($cr,$c);
        }
        foreach($entries as $e)if($e['debit']!==$e['credit']||count($e['lines'])<2)throw new RuntimeException('Unbalanced stored journal.');
        if($dr!==$cr)throw new RuntimeException('Unbalanced report.');
        // Aggregate prior history in SQL instead of loading every historical line into PHP.
        $opening=$this->query('SELECT l.account_code,a.name,
            SUM(CAST(l.debit_cents AS DECIMAL(30,0)))-SUM(CAST(l.credit_cents AS DECIMAL(30,0))) AS net
            FROM work_journal j JOIN work_journal_line l ON l.subject_id=j.subject_id AND l.entry_id=j.entry_id
            JOIN work_account a ON a.subject_id=l.subject_id AND a.code=l.account_code
            WHERE j.subject_id=? AND j.posting_date<? GROUP BY l.account_code,a.name LIMIT 10001',
            [$this->subject,$from])->fetchAll(PDO::FETCH_ASSOC);
        if(count($opening)>10000)throw new DomainException('Account capacity exceeded.');
        foreach($opening as $row){
            $code=$row['account_code'];
            $net=filter_var((string)$row['net'],FILTER_VALIDATE_INT);
            if($net===false||$net===PHP_INT_MIN)throw new OverflowException('Opening balance overflow.');
            $accounts[$code]??=['account'=>$code,'name'=>$row['name'],'debit'=>0,'credit'=>0];
            $accounts[$code]['opening_net']=$net;
        }
        if(count($accounts)>10000)throw new DomainException('Account capacity exceeded.');
        foreach($accounts as &$account){
            $net=$account['opening_net']??0;
            $closing=self::add($net,$account['debit']-$account['credit']);
            if($closing===PHP_INT_MIN)throw new OverflowException('Closing balance overflow.');
            $account['opening_debit']=max(0,$net);
            $account['opening_credit']=max(0,-$net);
            $account['closing_debit']=max(0,$closing);
            $account['closing_credit']=max(0,-$closing);
            unset($account['opening_net']);
        }
        unset($account);
        ksort($accounts,SORT_STRING);
        $state=$this->query('SELECT closed_through,recovery_hold FROM work_accounting_subject WHERE subject_id=?',[$this->subject])->fetch(PDO::FETCH_ASSOC);
        return ['entries'=>array_values($entries),'accounts'=>array_values($accounts),'debit'=>$dr,'credit'=>$cr,
            'closed'=>$state['closed_through']??null,'hold'=>(int)($state['recovery_hold']??0)!==0];
    }
}
