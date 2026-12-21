<?php
declare(strict_types=1);
require dirname(__DIR__).'/site/core/license-v4.php';
function check(bool $ok,string $name):void{if(!$ok)throw new RuntimeException('FAILED: '.$name);echo 'PASS '.$name.PHP_EOL;}
function rejects(string $token,string $host,array $context):bool{try{kh_activate($token,$host,$context);return false;}catch(DomainException $e){return true;}}
$target='new.mo-urkarakh.ru';
$kid='091d998d8e46cc9384e73608';
$context=kh_activation_context($target);
check(array_keys($context['issuers'])===[$kid],'pinned installed KH4 public issuer');
$legacy=kh_customer();
check(isset($context['migration']['kh3']),'previous KH3 supported');
check(($context['migration']['kh1']??null)===(is_array($legacy)&&($legacy['domain']??'')===$target?$legacy:null),'existing domain-specific KH1 preserved when configured');
check(kh_migration('other.example')===[],'explicit legacy migration is site-domain only');
$pub=base64_decode($context['issuers'][$kid]['public'],true);
check(is_string($pub)&&hash('sha256',$pub)==='091d998d8e46cc9384e73608e1c229fe8c72f87bd07e12f10c95482bfe64fcc7','pinned SPKI fingerprint');
$testKey=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>3072]);
$spki=preg_replace('/-----[^-]+-----|\s/','',openssl_pkey_get_details($testKey)['key']);
$testID=substr(hash('sha256',base64_decode($spki,true)),0,24);
$order='0123456789abcdef01234567';
$testDomain='municipality.example';
$testContext=['issuers'=>[$testID=>['version'=>4,'kid'=>$testID,'public'=>$spki]],'migration'=>[]];
openssl_sign("KH4\nKHAIB-CMS\n$testID\n$order\n$testDomain",$signature,$testKey,OPENSSL_ALGO_SHA256);
$token="KH4.$testID.$order.".rtrim(strtr(base64_encode($signature),'+/','-_'),'=');
check(kh_activate($token,'MUNICIPALITY.example:443',$testContext)['kid']===$testID,'KH4 synthetic domain signature accepted');
check(rejects($token,'other.example',$testContext),'KH4 wrong domain refused');
$altered=substr($token,0,-1).(substr($token,-1)==='A'?'B':'A');
check(rejects($altered,$testDomain,$testContext),'KH4 tampered signature refused');
check(rejects($token,$testDomain,['issuers'=>[],'migration'=>[]]),'untrusted synthetic issuer refused');
$installer=file_get_contents(dirname(__DIR__).'/site/core/installer.php');
check(is_string($installer)&&str_contains($installer,"require_once __DIR__.'/license-v4.php';"),'installer directly loads complete KH4 module');
check(str_contains($installer,'id="activation-domain"')&&str_contains($installer,'<button class="activate-button" type="submit">Активировать</button>'),'activation domain and submit are present');
preg_match('/<input\s+id="license-code"[^>]*>/', $installer, $field);
check(isset($field[0])&&!preg_match('/\b(?:placeholder|value)\s*=/', $field[0]),'activation field empty without placeholder');
check(!file_exists(dirname(__DIR__).'/site/khconfig.php')&&!file_exists(dirname(__DIR__).'/site/kh-install.php'),'no runtime config in checkout');
