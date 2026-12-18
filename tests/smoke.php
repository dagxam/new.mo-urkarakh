<?php
declare(strict_types=1);
require dirname(__DIR__).'/site/core/bootstrap.php';
require CMS_ROOT.'/core/schema.php';
function check(bool $ok,string $name):void{if(!$ok)throw new RuntimeException('FAILED: '.$name);echo 'PASS '.$name.PHP_EOL;}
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
