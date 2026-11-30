<?php
declare(strict_types=1);

/** Single-merchant administration; no default credentials and no trust in forwarding headers. */
final class AdminAccess {
    public static function authorize(array $server,string|false $enabled,string|false $username,string|false $passwordHash):int {
        if($enabled!=='1'||!is_string($username)||!preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/D',$username)||
            !is_string($passwordHash)||strlen($passwordHash)>255||
            !in_array(password_get_info($passwordHash)['algoName'],['bcrypt','argon2id'],true))return 404;
        if(!in_array(strtolower((string)($server['HTTPS']??'')),['on','1'],true))return 403;
        $user=$server['PHP_AUTH_USER']??null;$password=$server['PHP_AUTH_PW']??null;
        if(!is_string($user)||!is_string($password)||strlen($user)>128||strlen($password)>256)return 401;
        $match=password_verify($password,$passwordHash);
        return hash_equals($username,$user)&&$match?200:401;
    }
    /** Operator-managed, single-merchant role directory. When configured, legacy credentials are disabled.
     * Password hashes are deployment secrets; no account or credential data is accepted from a request. */
    public static function principal(array $server,string|false $enabled,string|false $username,string|false $passwordHash,
        string|false $directory):array {
        $deny=static fn(int $status):array=>['status'=>$status,'username'=>null,'role'=>null,'identity'=>null];
        if($directory===false){
            $status=self::authorize($server,$enabled,$username,$passwordHash);
            if($status!==200)return $deny($status);
            return ['status'=>200,'username'=>$username,'role'=>'OWNER',
                'identity'=>hash('sha256',$username."\0".$passwordHash)];
        }
        if($enabled!=='1'||strlen($directory)>65536)return $deny(404);
        try{$rows=json_decode($directory,true,8,JSON_THROW_ON_ERROR);}
        catch(JsonException){return $deny(404);}
        if(!is_array($rows)||!array_is_list($rows)||count($rows)<1||count($rows)>100)return $deny(404);
        $users=[];$owner=false;
        foreach($rows as $row){
            if(!is_array($row)||count($row)!==3||
                !is_string($row['username']??null)||!preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/D',$row['username'])||
                !is_string($row['passwordHash']??null)||strlen($row['passwordHash'])>255||
                !in_array(password_get_info($row['passwordHash'])['algoName'],['bcrypt','argon2id'],true)||
                !is_string($row['role']??null)||!in_array($row['role'],['OWNER','ACCOUNTANT','PUBLISHER','VIEWER'],true))
                return $deny(404);
            $key='u:'.$row['username'];
            if(isset($users[$key]))return $deny(404);
            $users[$key]=$row;$owner=$owner||$row['role']==='OWNER';
        }
        if(!$owner)return $deny(404);
        if(!in_array(strtolower((string)($server['HTTPS']??'')),['on','1'],true))return $deny(403);
        $user=$server['PHP_AUTH_USER']??null;$password=$server['PHP_AUTH_PW']??null;
        if(!is_string($user)||!is_string($password)||strlen($user)>128||strlen($password)>256)return $deny(401);
        $entry=$users['u:'.$user]??null;
        // Perform one password verification even for a missing identity.
        $fallback=$rows[0]['passwordHash'];
        $verified=password_verify($password,$entry['passwordHash']??$fallback);
        if(!$entry||!$verified)return $deny(401);
        return ['status'=>200,'username'=>$user,'role'=>$entry['role'],
            'identity'=>hash('sha256',"FISKAI_ADMIN_RBAC_V1\0".$user."\0".$entry['role']."\0".$entry['passwordHash'])];
    }
    public static function permits(string $role,string $permission):bool {
        return in_array($permission,match($role){
            'OWNER'=>['prices.read','prices.write','accounting.read','accounting.write','accounting.close'],
            'ACCOUNTANT'=>['accounting.read','accounting.write'],
            'PUBLISHER'=>['prices.read','prices.write'],
            'VIEWER'=>['prices.read','accounting.read'],
            default=>[]
        },true);
    }
    public static function csrf(mixed $expected,mixed $provided):bool {
        return is_string($expected)&&is_string($provided)&&preg_match('/\A[0-9a-f]{64}\z/D',$expected)===1&&hash_equals($expected,$provided);
    }

    /** Fixed-size HTML forms: reject truncated, ambiguous or incomplete input. */
    public const EDITOR_ROWS=10;
    public static function editorColumns(string $kind):array {
        $common=['naziv'=>'Naziv','maloprodajna_cijena'=>'Maloprodajna cijena (EUR)','bazna_cijena'=>'Bazna cijena (EUR)','poseban_oblik_prodaje'=>'Poseban oblik prodaje'];
        return match($kind){
            'USLUGE'=>$common,
            'ROBA'=>$common+['sifra'=>'Šifra','marka'=>'Marka','neto_kolicina'=>'Neto količina','jedinica_mjere'=>'Jedinica mjere','cijena_za_jedinicu_mjere'=>'Cijena po jedinici mjere (EUR)','barkod'=>'Barkod','ean'=>'EAN'],
            default=>throw new InvalidArgumentException('Invalid price list kind.')
        };
    }
    public static function editor(mixed $form,mixed $complete):array {
        if($complete!=='1'||!is_array($form)||array_diff(array_keys($form),['site','kind','identifier','location','rows']))
            throw new InvalidArgumentException('Incomplete editor submission.');
        foreach(['site','kind','identifier','location'] as $key){
            if(!is_string($form[$key]??null)||strlen($form[$key])>2000)throw new InvalidArgumentException('Invalid editor field.');
        }
        $columns=self::editorColumns($form['kind']);
        if(!is_array($form['rows']??null)||!array_is_list($form['rows'])||count($form['rows'])!==self::EDITOR_ROWS)
            throw new InvalidArgumentException('Incomplete editor rows.');
        $rows=[];
        foreach($form['rows'] as $row){
            if(!is_array($row)||count($row)!==count($columns)||array_diff(array_keys($row),array_keys($columns)))
                throw new InvalidArgumentException('Invalid row fields.');
            $nonempty=false;
            foreach($columns as $key=>$label){
                if(!is_string($row[$key]??null)||strlen($row[$key])>2000)throw new InvalidArgumentException('Invalid row field.');
                if($key!=='poseban_oblik_prodaje'&&$row[$key]!=='')$nonempty=true;
            }
            if(!in_array($row['poseban_oblik_prodaje'],['0','1'],true))throw new InvalidArgumentException('Invalid sale flag.');
            if(!$nonempty&&$row['poseban_oblik_prodaje']==='0')continue;
            $row['poseban_oblik_prodaje']=$row['poseban_oblik_prodaje']==='1';
            $rows[]=$row;
        }
        $form['rows']=$rows;
        return self::publication(json_encode($form,JSON_THROW_ON_ERROR));
    }
    public static function publication(string $json):array {
        if(strlen($json)>1000000||$json==='')throw new InvalidArgumentException('Invalid publication size.');
        $data=json_decode($json,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($data)||array_is_list($data)||array_diff(array_keys($data),['site','kind','identifier','location','rows'])||
            !isset($data['site'],$data['kind'],$data['identifier'],$data['rows'])||
            !is_string($data['site'])||!is_string($data['kind'])||!is_string($data['identifier'])||
            (isset($data['location'])&&!is_string($data['location']))||!is_array($data['rows'])||!array_is_list($data['rows'])||!$data['rows'])
            throw new InvalidArgumentException('Invalid publication.');
        return $data;
    }
}
