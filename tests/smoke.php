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
