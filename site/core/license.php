<?php
declare(strict_types=1);

// The offline publisher replaces this constant in customer packages.
const KH_CUSTOMER = null;

function kh_verify_license(string $license,string $host,array $customer):bool {
    $host=strtolower(rtrim(preg_replace('/:[0-9]+$/D','',$host),'.'));
    if($host!==$customer['domain']||strlen($license)>1024||!function_exists('openssl_verify'))return false;
    $parts=explode('.',$license);
    if(count($parts)!==3||$parts[0]!=='KH1'||$parts[1]!==$customer['id'])return false;
    $signature=base64_decode(strtr($parts[2],'-_','+/'),true);
    if($signature===false||strlen($signature)!==256)return false;
    $pem="-----BEGIN PUBLIC KEY-----\n".chunk_split($customer['public'],64,"\n")."-----END PUBLIC KEY-----\n";
    return openssl_verify("KH1\n".$host."\n".$customer['id'],$signature,$pem,OPENSSL_ALGO_SHA256)===1;
}

/** A separately deployed public order record keeps the generic generator source reusable. */
function kh_customer(): ?array {
    if(KH_CUSTOMER!==null)return KH_CUSTOMER;
    $path=__DIR__.'/license-site.php';
    if(!is_file($path))return null;
    $record=require $path;
    if(!is_array($record)
        ||!is_string($record['domain']??null)||!preg_match('/^[a-z0-9.-]{3,253}$/D',$record['domain'])
        ||!is_string($record['id']??null)||!preg_match('/^[a-f0-9]{24}$/D',$record['id'])
        ||!is_string($record['public']??null)||strlen($record['public'])!==392
        ||base64_decode($record['public'],true)===false){
        throw new RuntimeException('Invalid site license record.');
    }
    return $record;
}

const KH_ISSUER_PUBLIC = 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAqbaebGSa97RKutF4p4/bvMcJnpC6YwKasJPaYeowoNzxml1NOid0MQpomgzzSChkBhSarGUIboDUp9BIdwC6IOKfg0jacfjxpSlDMohTrsUora2lFfk+UWW9rDwPrKOYH6wNme7uQxH1h7ZZ/Bcdf6puuDeM3jzE048vzVOabqVKtYZN8QumPBxvLn8jWlfL72e9BkFImaNxt2LdkpNEQ0wsmYhSFXvzk7+p7ukw46gBcnJD2wpzHeQB6IunxSsh5k1zxILfCn0LSPYlGqfQ5ovJPOUPoHRpD5fKvJsL2uxqqryoTpLrl2+v6ZV3EAnooHmZwCHJELpMfnq1Wug/sQIDAQAB';

function kh_domain(string $host):string {
    $host=strtolower(rtrim(preg_replace('/:[0-9]+$/D','',$host),'.'));
    return str_contains($host,'.') && filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) ? $host : '';
}

function kh_activate(string $code,string $host,?array $legacy):array {
    $domain=kh_domain($host);
    if($domain===''||($legacy!==null&&$legacy['domain']!==$domain))
        throw new DomainException('Откройте установщик на домене, для которого выдан ключ.');
    $code=preg_replace('/[\r\n\t ]+/','',trim($code));
    if($legacy!==null&&str_starts_with($code,'KH1.')&&kh_verify_license($code,$domain,$legacy))
        return ['domain'=>$domain,'id'=>$legacy['id'],'version'=>1];
    if(str_starts_with($code,'KH1.'))
        throw new DomainException('Ключ KH1 привязан к прежней сборке. Выпустите ключ KH3 в генераторе версии 3.');
    if(strlen($code)!==371||!preg_match('/^KH3\.([a-f0-9]{24})\.([A-Za-z0-9_-]{342})$/D',$code,$parts))
        throw new DomainException('Скопируйте ключ полностью, начиная с KH3.');
    $signature=base64_decode(strtr($parts[2],'-_','+/').'==',true);
    $pem="-----BEGIN PUBLIC KEY-----\n".chunk_split(KH_ISSUER_PUBLIC,64,"\n")."-----END PUBLIC KEY-----\n";
    if($signature===false||strlen($signature)!==256||openssl_verify("KH3\n".$domain."\n".$parts[1],$signature,$pem,OPENSSL_ALGO_SHA256)!==1)
        throw new DomainException('Подпись не подошла. Проверьте домен в генераторе и скопируйте ключ ещё раз.');
    return ['domain'=>$domain,'id'=>$parts[1],'version'=>3];
}
