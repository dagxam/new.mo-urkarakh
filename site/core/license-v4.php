<?php
declare(strict_types=1);

/** KHAIB CMS offline licensing. The CMS contains public verification keys only. */
const KH_CUSTOMER = null; // Legacy customer archive record, used only by explicit migration.
const KH_ISSUER_PUBLIC = 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAqbaebGSa97RKutF4p4/bvMcJnpC6YwKasJPaYeowoNzxml1NOid0MQpomgzzSChkBhSarGUIboDUp9BIdwC6IOKfg0jacfjxpSlDMohTrsUora2lFfk+UWW9rDwPrKOYH6wNme7uQxH1h7ZZ/Bcdf6puuDeM3jzE048vzVOabqVKtYZN8QumPBxvLn8jWlfL72e9BkFImaNxt2LdkpNEQ0wsmYhSFXvzk7+p7ukw46gBcnJD2wpzHeQB6IunxSsh5k1zxILfCn0LSPYlGqfQ5ovJPOUPoHRpD5fKvJsL2uxqqryoTpLrl2+v6ZV3EAnooHmZwCHJELpMfnq1Wug/sQIDAQAB';

/** Strict HTTP authority -> normalized DNS A-labels. Never accept credentials, URL paths, wildcard or IP. */
function kh_domain(string $host):string {
    if($host===''||strlen($host)>1024||preg_match('/[\x00-\x20\x7f\/\\\\?#@%\[\]*]/',$host))return '';
    if(!preg_match('/^([^:]+)(?::([0-9]{1,5}))?$/D',$host,$m))return '';
    if(isset($m[2])&&((int)$m[2]<1||(int)$m[2]>65535))return '';
    $name=str_replace(['。','．','｡'],'.',$m[1]);
    if(str_ends_with($name,'..'))return '';
    if(str_ends_with($name,'.'))$name=substr($name,0,-1);
    // UTS #46 nontransitional with STD3 rules. Browsers send ASCII punycode even without PHP intl.
    if(function_exists('idn_to_ascii')){
        $info=[];
        $ascii=idn_to_ascii($name,IDNA_NONTRANSITIONAL_TO_ASCII|IDNA_USE_STD3_RULES|IDNA_CHECK_BIDI|IDNA_CHECK_CONTEXTJ,INTL_IDNA_VARIANT_UTS46,$info);
        if($ascii===false||($info['errors']??1)!==0)return '';
        $name=$ascii;
    }elseif(!preg_match('/^[\x00-\x7f]+$/D',$name))return '';
    $name=strtolower($name);
    if(strlen($name)>253||filter_var($name,FILTER_VALIDATE_IP)!==false)return '';
    $labels=explode('.',$name);
    if(count($labels)<2||preg_match('/^(?:[0-9]+|0x[0-9a-f]+)$/D',(string)end($labels)))return '';
    foreach($labels as $label){
        if(strlen($label)>63||!preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/D',$label))return '';
        if(substr($label,2,2)==='--'&&!str_starts_with($label,'xn--'))return '';
    }
    return $name;
}

/** Ignore all forwarding headers. Optional fixed vhost identity, set by the hosting administrator. */
function kh_request_domain(array $server):string {
    $host=is_string($server['HTTP_HOST']??null)?kh_domain($server['HTTP_HOST']):'';
    if($host==='')return '';
    $configured=$server['KHAIB_INSTALL_DOMAIN']??getenv('KHAIB_INSTALL_DOMAIN');
    if(is_string($configured)&&$configured!==''){
        return kh_domain($configured)===$host?$host:'';
    }
    // Use a qualified SERVER_NAME to reject mismatching Host when the webserver exposes canonical vhost names.
    // Some shared hosts expose SERVER_NAME from Host, or return localhost; the fixed setting above is stronger.
    $canonical=is_string($server['SERVER_NAME']??null)?kh_domain($server['SERVER_NAME']):'';
    return $canonical===''||$canonical===$host?$host:'';
}

function kh_pem(string $public):string {
    return "-----BEGIN PUBLIC KEY-----\n".chunk_split($public,64,"\n")."-----END PUBLIC KEY-----\n";
}

/** A bounded JSON file with exact fields, a canonical SPKI RSA-3072 public key and verified fingerprint. */
function kh_read_issuer(string $path,string $kid):?array {
    if(!function_exists('openssl_pkey_get_public')||is_link($path)||!is_file($path))return null;
    $raw=@file_get_contents($path,false,null,0,4097);
    if(!is_string($raw)||strlen($raw)>4096)return null;
    try{$record=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}catch(JsonException){return null;}
    if(!is_array($record)||count($record)!==3||($record['version']??null)!==4||($record['kid']??null)!==$kid||!is_string($record['public']??null))return null;
    $public=$record['public'];
    $der=base64_decode($public,true);
    if($der===false||strlen($der)<400||strlen($der)>600||base64_encode($der)!==$public||!hash_equals($kid,substr(hash('sha256',$der),0,24)))return null;
    $key=@openssl_pkey_get_public(kh_pem($public));
    if($key===false)return null;
    $details=openssl_pkey_get_details($key);
    if(!is_array($details)||$details['type']!==OPENSSL_KEYTYPE_RSA||$details['bits']!==3072)return null;
    $canonical=preg_replace('/-----BEGIN PUBLIC KEY-----|-----END PUBLIC KEY-----|\s+/','',$details['key']);
    if(!is_string($canonical)||!hash_equals($public,$canonical))return null;
    return ['version'=>4,'kid'=>$kid,'public'=>$public];
}

function kh_issuers():array {
    $directory=__DIR__.'/license-issuers';
    if(is_link($directory)||!is_dir($directory))return [];
    $result=[];
    foreach(glob($directory.'/khaib-issuer-*.json')?:[] as $path){
        if(!preg_match('/^khaib-issuer-([a-f0-9]{24})\.json$/D',basename($path),$m))continue;
        $record=kh_read_issuer($path,$m[1]);
        if($record!==null)$result[$m[1]]=$record;
    }
    ksort($result,SORT_STRING);
    return $result;
}

/** Legacy KH1 site-specific key (only loaded for a deliberately enabled migration). */
function kh_customer():?array {
    if(KH_CUSTOMER!==null)$record=KH_CUSTOMER;
    else{
        $path=__DIR__.'/license-site.php';
        if(!is_file($path)||is_link($path))return null;
        $record=require $path;
    }
    if(!is_array($record)||!is_string($record['domain']??null)||kh_domain($record['domain'])!==$record['domain']
        ||!is_string($record['id']??null)||!preg_match('/^[a-f0-9]{24}$/D',$record['id'])
        ||!is_string($record['public']??null)||strlen($record['public'])!==392
        ||base64_decode($record['public'],true)===false)return null;
    return $record;
}

/** No legacy key works in a new distribution. Migration is explicit and scoped to named domains. */
function kh_migration(string $domain):array {
    $path=__DIR__.'/license-migration.php';
    if($domain===''||!is_file($path)||is_link($path))return [];
    $record=require $path;
    if(!is_array($record)||!is_array($record['domains']??null)||!in_array($domain,$record['domains'],true))return [];
    $result=[];
    if(($record['allow_kh1']??false)===true){
        $legacy=kh_customer();
        if($legacy!==null&&$legacy['domain']===$domain)$result['kh1']=$legacy;
    }
    if(($record['allow_kh3']??false)===true)$result['kh3']=KH_ISSUER_PUBLIC;
    return $result;
}

function kh_activation_context(string $domain):array {
    return ['issuers'=>kh_issuers(),'migration'=>kh_migration($domain)];
}

function kh_b64url_decode(string $value):string|false {
    $decoded=base64_decode(strtr($value,'-_','+/').str_repeat('=',(4-strlen($value)%4)%4),true);
    return $decoded!==false&&rtrim(strtr(base64_encode($decoded),'+/','-_'),'=')===$value?$decoded:false;
}

function kh_activate(string $code,string $host,array $context):array {
    $domain=kh_domain($host);
    if($domain==='')throw new DomainException('Откройте установщик на домене, для которого выдан ключ.');
    if(strlen($code)>2048)throw new DomainException('Ключ слишком длинный. Скопируйте ключ полностью.');
    $code=preg_replace('/[\r\n\t ]+/','',trim($code));
    if(!function_exists('openssl_verify'))throw new DomainException('Включите OpenSSL на сервере.');
    if(preg_match('/^KH4\.([a-f0-9]{24})\.([a-f0-9]{24})\.([A-Za-z0-9_-]{512})$/D',$code,$parts)){
        [, $kid,$id,$encoded]=$parts;
        $issuer=$context['issuers'][$kid]??null;
        if(!is_array($issuer))throw new DomainException('Ключ этого издателя не подключён к данной сборке CMS. Обратитесь к издателю.');
        $signature=kh_b64url_decode($encoded);
        if($signature===false||strlen($signature)!==384||@openssl_verify("KH4\nKHAIB-CMS\n$kid\n$id\n$domain",$signature,kh_pem($issuer['public']),OPENSSL_ALGO_SHA256)!==1)
            throw new DomainException('Подпись не подошла. Проверьте домен в генераторе и скопируйте ключ ещё раз.');
        return ['domain'=>$domain,'id'=>$id,'version'=>4,'kid'=>$kid];
    }
    if(preg_match('/^(KH1|KH3)\.([a-f0-9]{24})\.([A-Za-z0-9_-]{342})$/D',$code,$parts)){
        [, $format,$id,$encoded]=$parts;
        $migration=$context['migration']??[];
        if($format==='KH1'){
            $legacy=$migration['kh1']??null;
            $public=is_array($legacy)&&$legacy['id']===$id&&$legacy['domain']===$domain?$legacy['public']:null;
        }else $public=$migration['kh3']??null;
        if(!is_string($public))throw new DomainException('Ключ прежнего формата не разрешён для новой установки. Обратитесь к издателю за ключом KH4.');
        $signature=kh_b64url_decode($encoded);
        if($signature===false||strlen($signature)!==256||@openssl_verify("$format\n$domain\n$id",$signature,kh_pem($public),OPENSSL_ALGO_SHA256)!==1)
            throw new DomainException('Подпись прежнего ключа не подошла.');
        return ['domain'=>$domain,'id'=>$id,'version'=>$format==='KH1'?1:3];
    }
    throw new DomainException('Скопируйте лицензионный ключ целиком, начиная с KH4.');
}
