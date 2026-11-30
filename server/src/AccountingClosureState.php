<?php
declare(strict_types=1);
require_once __DIR__.'/AccountingClosureTrust.php';
/** Authenticated closure/outbox state. Never treat a local seal as a fresh witness proof. */
final class AccountingClosureState {
    private const DOMAIN="FISKAI-ACCOUNTING-CLOSURE-STATE-V1\0";
    private const MAX=4194304;
    private static function key(string $key):string {
        if(strlen($key)!==32)throw new InvalidArgumentException('32-byte key required.');
        return hash_hkdf('sha256',$key,32,'FiskAI accounting closure state v1');
    }
    public static function genesis(string $subject):array {
        AccountingClosureTrust::history($subject,[]);
        return ['version'=>1,'events'=>[],'confirmed'=>0];
    }
    public static function validate(string $subject,array $state):void {
        if(array_keys($state)!==['version','events','confirmed']||$state['version']!==1||!is_array($state['events'])||!is_int($state['confirmed']))throw new DomainException('Invalid closure state.');
        AccountingClosureTrust::history($subject,$state['events']);
        $n=count($state['events']);
        if($state['confirmed']<0||$state['confirmed']>$n||$n-$state['confirmed']>1)throw new DomainException('Invalid outbox position.');
    }
    public static function pending(string $subject,array $state):bool {
        self::validate($subject,$state);return count($state['events'])!==$state['confirmed'];
    }
    public static function prepare(string $subject,array $state,array $event):array {
        if(self::pending($subject,$state))throw new DomainException('Previous closure pending reconciliation.');
        $state['events'][]=$event;self::validate($subject,$state);return $state;
    }
    public static function verifyLatest(string $subject,array $state,callable $fetch,string $public,string $pin):void {
        self::validate($subject,$state);
        $nonce=bin2hex(random_bytes(32));
        $reply=$fetch($subject,$nonce);
        if(!is_array($reply))throw new DomainException('Witness unavailable.');
        AccountingClosureTrust::verifyFresh($subject,$state['events'],$nonce,$reply,$public,$pin);
    }
    public static function reconcile(string $subject,array $state,callable $fetch,string $public,string $pin):array {
        self::verifyLatest($subject,$state,$fetch,$public,$pin);
        $state['confirmed']=count($state['events']);return $state;
    }
    public static function assertWritable(string $subject,array $state,callable $fetch,string $public,string $pin):void {
        if(self::pending($subject,$state))throw new DomainException('Pending closure blocks posting.');
        self::verifyLatest($subject,$state,$fetch,$public,$pin);
    }
    public static function seal(string $subject,array $state,string $key):string {
        self::validate($subject,$state);$plain=json_encode($state,JSON_THROW_ON_ERROR);
        if(strlen($plain)>self::MAX)throw new RuntimeException('Closure state capacity exceeded.');
        $nonce=random_bytes(12);$tag='';
        $cipher=openssl_encrypt($plain,'aes-256-gcm',self::key($key),OPENSSL_RAW_DATA,$nonce,$tag,self::DOMAIN.$subject,16);
        if($cipher===false||strlen($tag)!==16)throw new RuntimeException('Closure state encryption failed.');
        return $nonce.$tag.$cipher;
    }
    public static function open(string $subject,string $blob,string $key):array {
        if(strlen($blob)<29||strlen($blob)>self::MAX+28)throw new DomainException('Invalid state size.');
        $plain=openssl_decrypt(substr($blob,28),'aes-256-gcm',self::key($key),OPENSSL_RAW_DATA,substr($blob,0,12),substr($blob,12,16),self::DOMAIN.$subject);
        if($plain===false)throw new DomainException('Closure state authentication failed.');
        $state=json_decode($plain,true,32,JSON_THROW_ON_ERROR);if(!is_array($state))throw new DomainException('Invalid state.');
        self::validate($subject,$state);return $state;
    }
}
