<?php
declare(strict_types=1);
require_once __DIR__.'/AccountingClosureState.php';

/** Caller owns the fiscal transaction and subject row lock. */
final class AccountingClosureStore {
    public function __construct(private PDO $db) {}
    private function lock(string $subject):void {
        if(!$this->db->inTransaction())throw new LogicException('Fiscal transaction required.');
        $s=$this->db->prepare('SELECT subject_id FROM educ_business_subject WHERE subject_id=? FOR UPDATE');
        $s->execute([$subject]);if($s->fetchColumn()!==$subject)throw new DomainException('Unknown subject.');
        $s=$this->db->prepare('SELECT subject_id FROM educ_recovery_quarantine WHERE subject_id=? FOR UPDATE');
        $s->execute([$subject]);if($s->fetchColumn()!==false)throw new DomainException('Recovery quarantine.');
    }
    public function exists(string $subject):bool {
        $this->lock($subject);
        $s=$this->db->prepare('SELECT subject_id FROM educ_accounting_closure_state WHERE subject_id=? FOR UPDATE');
        $s->execute([$subject]);return $s->fetchColumn()!==false;
    }
    private function load(string $subject,string $key):array {
        $s=$this->db->prepare('SELECT sealed_state FROM educ_accounting_closure_state WHERE subject_id=? FOR UPDATE');
        $s->execute([$subject]);$blob=$s->fetchColumn();
        if(!is_string($blob))throw new DomainException('Closure history missing; explicit provisioning required.');
        return AccountingClosureState::open($subject,$blob,$key);
    }
    private function save(string $subject,string $key,array $state):void {
        $s=$this->db->prepare('UPDATE educ_accounting_closure_state SET sealed_state=? WHERE subject_id=?');
        $s->execute([AccountingClosureState::seal($subject,$state,$key),$subject]);
        if($s->rowCount()!==1)throw new RuntimeException('Closure update failed.');
    }
    public function provision(string $subject,string $key,callable $fetch,string $public,string $pin,?string $ledgerCutoff):void {
        $this->lock($subject);if($ledgerCutoff!==null)throw new DomainException('Legacy closure requires independent historical evidence.');
        $state=AccountingClosureState::genesis($subject);AccountingClosureState::verifyLatest($subject,$state,$fetch,$public,$pin);
        $s=$this->db->prepare('INSERT INTO educ_accounting_closure_state(subject_id,sealed_state) VALUES (?,?)');
        $s->execute([$subject,AccountingClosureState::seal($subject,$state,$key)]);
    }
    private function matchCutoff(array $state,?string $cutoff):void {
        $events=$state['events'];$last=$events?end($events)['closedThrough']:null;
        if($last!==$cutoff)throw new DomainException('Closure history disagrees with general ledger.');
    }
    public function prepare(string $subject,string $key,array $event,?string $ledgerCutoff,callable $fetch,string $public,string $pin):array {
        $this->lock($subject);$state=$this->load($subject,$key);$this->matchCutoff($state,$ledgerCutoff);
        AccountingClosureState::assertWritable($subject,$state,$fetch,$public,$pin);
        $state=AccountingClosureState::prepare($subject,$state,$event);$this->save($subject,$key,$state);return $state;
    }
    public function history(string $subject,string $key,?string $ledgerCutoff):array {
        $this->lock($subject);$state=$this->load($subject,$key);$this->matchCutoff($state,$ledgerCutoff);
        return AccountingClosureTrust::history($subject,$state['events']);
    }
    public function reconcile(string $subject,string $key,?string $ledgerCutoff,callable $fetch,string $public,string $pin):array {
        $this->lock($subject);$state=$this->load($subject,$key);$this->matchCutoff($state,$ledgerCutoff);
        $state=AccountingClosureState::reconcile($subject,$state,$fetch,$public,$pin);$this->save($subject,$key,$state);return $state;
    }
    public function assertPostingAllowed(string $subject,string $key,?string $ledgerCutoff,callable $fetch,string $public,string $pin):void {
        $this->lock($subject);$state=$this->load($subject,$key);$this->matchCutoff($state,$ledgerCutoff);
        AccountingClosureState::assertWritable($subject,$state,$fetch,$public,$pin);
    }
}
