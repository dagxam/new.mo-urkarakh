<?php
declare(strict_types=1);
function check(bool $ok,string $name):void{if(!$ok)throw new RuntimeException('FAILED: '.$name);echo 'PASS '.$name.PHP_EOL;}
if(PHP_SAPI==='cli'&&in_array('--legacy-only',$argv??[],true)){
    require dirname(__DIR__).'/site/core/license.php';
$issuer=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
$public=preg_replace('/-----[^-]+-----|\s/','',openssl_pkey_get_details($issuer)['key']);
$customer=['domain'=>'test.example','id'=>'1234','public'=>$public];
openssl_sign("KH1\ntest.example\n1234",$sig,$issuer,OPENSSL_ALGO_SHA256);
$license='KH1.1234.'.rtrim(strtr(base64_encode($sig),'+/','-_'),'=');
check(kh_verify_license($license,'TEST.example:443',$customer),'valid domain license');
check(!kh_verify_license($license,'other.example',$customer),'wrong domain rejected');
check(!kh_verify_license('KH1.1234.'.base64_encode(str_repeat('a',256)),'test.example',$customer),'invalid signature rejected');
check(!kh_verify_license($license,'test.example',array_replace($customer,['id'=>'5678'])),'different order rejected');

$siteCustomer=kh_customer();
check($siteCustomer===null||($siteCustomer['domain']==='new.mo-urkarakh.ru'&&strlen($siteCustomer['public'])===392),'separate public license record');

$exampleToken='KH3.5f714acf7488f0718b1c0113.BisrQLaOjkNny-yxRPyDEXv8bdd_GNCNDT4JlM0sCvsnns03nTznywL9ngRpyXp8I8UfEHWyxJYDLelRiwkjCDYAuA-H9WMUnYM1cj2H54l2wps89Z9Vsgjj1Z6v6fs4bBTEoKa7scxSyAygMOusgZQF_WRNVKLuhpqZ6R30n-tgKJyxKSCXUxh1wRGRFkkFF10xp96t-WFAUYDn_3_U-zhpnDz1vUzD8ixcUR7XIjrpiAo_MLiNOsEl8v-W1thOnEfk_GcHeVGQ5qrePbFA6u71dGr7P0l8djgF-4Wm2vMJfudPIo8xeMm4qVrdmk4GP4kWYv5OxhX7-RAc_DMGZQ';
check(kh_activate($exampleToken,'EXAMPLE.org:443',null)['version']===3,'Desktop v3 license accepted for example.org');
check(kh_activate($license,'test.example',$customer)['version']===1,'legacy activation preserved');
foreach([[$exampleToken,'other.example'],[substr($exampleToken,0,50),'example.org'],[substr_replace($exampleToken,'00',40,2),'example.org']] as [$input,$host]){
    $rejected=false;
    try{kh_activate($input,$host,null);}catch(DomainException $ex){$rejected=true;}
    check($rejected,'reject invalid domain or modified KH3 token');
}

    exit(0);
}
require dirname(__DIR__).'/site/core/bootstrap.php';
require CMS_ROOT.'/core/schema.php';

check(urlsafe('javascript:alert(1)')==='','unsafe URL rejected');
check(urlsafe('//example.com')==='','protocol-relative URL rejected');
check(urlsafe('/media.php?id=1')==='/media.php?id=1','local media accepted');
check(slug_valid('municipal-news')&&!slug_valid('../bad'),'slug validation');
check(str_contains(tpl('dakhadaev','card',['title'=>'<x>']), '&lt;x&gt;'),'template escaping');
if(class_exists(DOMDocument::class)){
    $body=public_body('<p onclick="evil()">Текст</p><script>alert(1)</script><a href="javascript:alert(1)">ссылка</a><img src="/media.php?id=1" onerror="evil()">');
    check(!str_contains($body,'script')&&!str_contains($body,'onclick')&&!str_contains($body,'onerror')&&!str_contains($body,'javascript:'),'HTML sanitizer');
    check(str_contains($body,'Текст')&&str_contains($body,'/media.php?id=1'),'allowed HTML preserved');
}
template_validate(template_source('dakhadaev','main'),'main');
try{template_validate('<script>bad()</script>{!content!}','main');throw new LogicException('Forbidden template accepted');}catch(RuntimeException $e){check(true,'template rejects executable code');}
check(str_contains(template_source('dakhadaev','article'),'{!body!}'),'article placeholder');
check(publication_link('acts','/index.php?slug=act')!=='','official section local link');
check(publication_link('acts','//example.org')===''&&publication_link('acts',"/\\example.org")===''&&publication_link('acts',"/bad\npath")==='','unsafe official links rejected');
check(publication_link('reception','/index.php?slug=contacts')===''&&publication_link('reception','https://user@example.org/')===''&&publication_link('reception','https://example.org/reception')!=='','reception requires a clean HTTPS link');
check(str_contains(publication_directory(['acts'=>'/index.php?slug=act&x=1']),'<h2><a href="/index.php?slug=act&amp;x=1">'),'official link rendered and escaped');
check(!str_contains(publication_cards(['reception'=>'javascript:alert(1)','acts'=>'']),'href='),'empty and disallowed links omitted');
foreach(['dakhadaev','classic'] as $activeTheme){
    $main=template_source($activeTheme,'main');
    template_validate($main,'main');
    check(str_contains($main,'value="200"')&&str_contains($main,'href="#main"')&&str_contains($main,'view=official'),'accessibility controls and official directory in '.$activeTheme);
}

require CMS_ROOT.'/core/admin-publication.php';
function can_admin():bool{return $GLOBALS['publication_test_can_admin'];}
function field(string $key):string{return $GLOBALS['publication_test_fields'][$key]??'';}
function exec_sql(string $sql,array $args=[]):void{$GLOBALS['publication_test_writes'][]=[$sql,$args];}
$GLOBALS['publication_test_can_admin']=false;
$GLOBALS['publication_test_fields']=['news_count'=>'4','show_quick'=>'1','publication_acts'=>'/index.php?slug=acts'];
$GLOBALS['publication_test_writes']=[];
$blocked=false;
try{publication_admin_save();}catch(RuntimeException){$blocked=true;}
check($blocked&&!$GLOBALS['publication_test_writes'],'editor cannot change official links');
$GLOBALS['publication_test_can_admin']=true;
$GLOBALS['publication_test_fields']['publication_reception']='/index.php?slug=contacts';
$blocked=false;
try{publication_admin_save();}catch(RuntimeException){$blocked=true;}
check($blocked&&!$GLOBALS['publication_test_writes'],'invalid form makes no partial write');
unset($GLOBALS['publication_test_fields']['publication_reception']);
publication_admin_save();
$saved=json_decode($GLOBALS['publication_test_writes'][0][1][0],true);
check(count($GLOBALS['publication_test_writes'])===1&&$saved['news_count']===4&&$saved['show_quick']===true&&$saved['show_head']===false&&$saved['links']['acts']==='/index.php?slug=acts','administrator saves settings in a single write');
check(isset(municipal_card_styles()['tiles'],municipal_card_styles()['outline'],municipal_card_styles()['compact']),'three selectable card styles');
$menuCards=[['id'=>1,'parent_id'=>null,'url'=>'/index.php?type=page','label'=>'Раздел & один'],['id'=>2,'parent_id'=>1,'url'=>'/two','label'=>'Подраздел'],['id'=>3,'parent_id'=>null,'url'=>'javascript:alert(1)','label'=>'Пока нет страницы']];
foreach(array_keys(municipal_card_styles()) as $style){
    $cards=municipal_cards($menuCards,$style);
    check(str_contains($cards,'municipal-'.$style)&&str_contains($cards,'Раздел &amp; один')&&!str_contains($cards,'Подраздел')&&!str_contains($cards,'javascript:')&&substr_count($cards,'href=')===1,'section cards '.$style);
}
check(str_contains(municipal_cards($menuCards,'bad'),'municipal-tiles'),'unknown card style falls back to tiles');
check(str_contains(admin_identity(['title'=>'Район & город','admin_logo'=>'/media.php?id=5']),'Район &amp; город')&&str_contains(admin_identity(['title'=>'Район','admin_logo'=>'/media.php?id=5']),'src="/media.php?id=5"'),'separate admin logo and municipality title');
check(!str_contains(admin_identity(['title'=>'<Test>','admin_logo'=>'javascript:alert(1)']),'javascript:')&&str_contains(admin_identity(['title'=>'<Test>','admin_logo'=>'']),'&lt;Test&gt;'),'admin identity escaping and fallback');
$_POST=['quick_style'=>'outline','quick_title'=>'Районные разделы'];
$GLOBALS['publication_test_fields']+=['quick_style'=>'outline','quick_title'=>'Районные разделы'];
publication_admin_save();
$saved=json_decode($GLOBALS['publication_test_writes'][1][1][0],true);
check($saved['quick_style']==='outline'&&$saved['quick_title']==='Районные разделы','card style and title included in admin settings');
require CMS_ROOT.'/core/admin-settings.php';
$adminHub=admin_settings_hub(false);$ownerHub=admin_settings_hub(true);
foreach(['appearance','publication','menu','media'] as $view)check(str_contains($adminHub,'?view='.$view),'settings hub links '.$view);
foreach(['templates','users'] as $view)check(!str_contains($adminHub,'?view='.$view)&&str_contains($ownerHub,'?view='.$view),'settings hub respects owner role for '.$view);
$releaseFixture=str_repeat('a',40);
if(is_file(CMS_ROOT.'/deploy-version.txt'))throw new RuntimeException('Run this smoke test in a clean checkout, not a deployed web root.');
file_put_contents(CMS_ROOT.'/deploy-version.txt',$releaseFixture."\n");
try{
    check(release_id()===$releaseFixture&&version()==='aaaaaaa','valid full deployed version with short display');
    check(str_contains(release_assets(),'data-khaib-release="'.$releaseFixture.'"'),'release assets carry the rendered version');
    check(str_contains(tpl('dakhadaev','main'),'/assets/release.js?v='.$releaseFixture),'release notice injected in public layout');
    $_SERVER['REQUEST_METHOD']='POST';
    check(str_contains(release_assets(),'data-post-page="true"'),'POST page marked for protection');
}finally{unlink(CMS_ROOT.'/deploy-version.txt');}

check(!setup_enabled([])&&!setup_enabled(['setup_key'=>'short']),'owner setup disabled without long key');
check(!setup_enabled(['admin_hash'=>'existing','setup_key'=>str_repeat('x',40)]),'existing owner disables setup');
check(isset(municipal_card_styles()['panorama']),'mountain cards selectable');

require_once CMS_ROOT.'/core/installer.php';
check(!file_exists(CMS_ROOT.'/khconfig.php')&&!file_exists(CMS_ROOT.'/kh-install.php')&&!glob(CMS_ROOT.'/kh-tmp-*.php'),'never deploy runtime configuration');
$fixture=sys_get_temp_dir().'/kh-'.bin2hex(random_bytes(16)).'.php';
try{
    check(kh_write_once($fixture,['title'=>"Район '1'"]),'protected file created');
    check(!kh_write_once($fixture,['title'=>'changed']),'config overwrite refused');
    check((require $fixture)['title']==="Район '1'",'config round trip');
}finally{if(is_file($fixture))unlink($fixture);}

check(!kh_installed([])&&!kh_installed(['dsn'=>'mysql:host=localhost']),'fresh domain starts installation');
check(kh_installed(['admin_user'=>'owner','admin_hash'=>'hash']),'configured domain opens public site');


$legacyCommand=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' --legacy-only';
passthru($legacyCommand,$legacyStatus);
check($legacyStatus===0,'all pre-existing legacy license checks run in an isolated PHP process');
