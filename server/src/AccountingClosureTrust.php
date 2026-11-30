<?php
declare(strict_types=1);
/** Canonical closure history independent of the invoice sequence. EDUC only. */
final class AccountingClosureTrust {
    private const ZERO='0000000000000000000000000000000000000000000000000000000000000000';
    private const DOMAIN="FISKAI-ACCOUNTING-CLOSURE-V1\n";
    private const FRESH="FISKAI-ACCOUNTING-CLOSURE-FRESH-V1\n";
    private static function hex(mixed $v):bool {return is_string($v)&&preg_match('/\A[0-9a-f]{64}\z/D',$v)===1;}
    private static function subject(string $subject):void {
        if(!preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/D',$subject)||$subject==='00000000-0000-0000-0000-000000000000')throw new InvalidArgumentException('Invalid subject.');
    }
    private static function date(mixed $date):void {
        if(!is_string($date)||!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))throw new InvalidArgumentException('Invalid closure date.');
    }
    public static function history(string $subject,array $closures):array {
        self::subject($subject);
        if(!array_is_list($closures)||count($closures)>10000)throw new InvalidArgumentException('Invalid closure history.');
        $previous=self::ZERO;$last=null;$heads=[$previous];
        foreach($closures as $i=>$event){
            if(!is_array($event)||array_keys($event)!==['closedThrough','fiscalHead','chartSha256']||!self::hex($event['fiscalHead'])||!self::hex($event['chartSha256']))throw new InvalidArgumentException('Invalid closure evidence.');
            self::date($event['closedThrough']);
            if($last!==null&&$event['closedThrough']<=$last)throw new DomainException('Closure must advance monotonically.');
            $last=$event['closedThrough'];
            $previous=hash('sha256',self::DOMAIN.implode('|',[$subject,(string)($i+1),$previous,$last,$event['fiscalHead'],$event['chartSha256']])."\n");
            $heads[]=$previous;
        }
        return ['protocol'=>'FISKAI-ACCOUNTING-CLOSURE-HISTORY-V1','subject'=>$subject,'heads'=>$heads];
    }
    public static function checkpoint(array $history):array {
        $subject=$history['subject']??''; self::subject($subject);
        $heads=$history['heads']??null;
        if(array_keys($history)!==['protocol','subject','heads']||$history['protocol']!=='FISKAI-ACCOUNTING-CLOSURE-HISTORY-V1'||!is_array($heads)||!array_is_list($heads)||count($heads)<1||count($heads)>10001||$heads[0]!==self::ZERO||count(array_filter($heads,[self::class,'hex']))!==count($heads)||count(array_unique($heads))!==count($heads))throw new InvalidArgumentException('Invalid closure chain.');
        return ['protocol'=>'FISKAI-ACCOUNTING-CLOSURE-HEAD-V1','subject'=>$subject,'position'=>count($heads)-1,'head'=>end($heads)];
    }
    public static function verifyFresh(string $subject,array $closures,string $nonce,array $reply,string $public,string $pin):void {
        if(!self::hex($nonce)||!self::hex($pin)||strlen($public)>8192||!hash_equals($pin,hash('sha256',$public))||count($reply)!==4||array_diff(['statement','signature','nonce','publicKeySha256'],array_keys($reply))||$reply['nonce']!==$nonce||$reply['publicKeySha256']!==$pin||!is_string($reply['statement'])||strlen($reply['statement'])>2048||!is_string($reply['signature'])||strlen($reply['signature'])>128)throw new InvalidArgumentException('Invalid witness material.');
        $statement=base64_decode($reply['statement'],true);$signature=base64_decode($reply['signature'],true);
        $expected=json_encode(self::checkpoint(self::history($subject,$closures)),JSON_THROW_ON_ERROR);
        if($statement===false||$signature===false||base64_encode($statement)!==$reply['statement']||base64_encode($signature)!==$reply['signature']||!hash_equals($expected,$statement))throw new DomainException('Latest closure checkpoint mismatch.');
        $key=openssl_pkey_get_public($public);$details=$key===false?false:openssl_pkey_get_details($key);
        if(!$details||$details['type']!==OPENSSL_KEYTYPE_EC||($details['ec']['curve_name']??'')!=='prime256v1'||openssl_verify(self::FRESH.$nonce."\n".$statement,$signature,$key,OPENSSL_ALGO_SHA256)!==1)throw new DomainException('Closure witness signature invalid.');
    }
}
