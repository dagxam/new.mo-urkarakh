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
