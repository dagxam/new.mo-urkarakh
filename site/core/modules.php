<?php
declare(strict_types=1);
function slug_valid(string $s):bool{return preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D',$s)===1&&strlen($s)<=190;}
function public_body(string $raw):string {
    // Strict allowlist. Imported and manually entered HTML are equally untrusted.
    if(!class_exists(DOMDocument::class))return nl2br(esc($raw));
    $doc=new DOMDocument('1.0','UTF-8');
    $old=libxml_use_internal_errors(true);
    try{$ok=$doc->loadHTML('<?xml encoding="UTF-8"><div id="khaib-body">'.$raw.'</div>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING); }finally{libxml_clear_errors();libxml_use_internal_errors($old);}
    if(!$ok)return nl2br(esc($raw));
    $root=$doc->getElementById('khaib-body');if(!$root)return '';
    $tags=['p','div','br','strong','b','em','i','u','s','h2','h3','h4','h5','h6','ul','ol','li','blockquote','pre','code','table','thead','tbody','tr','td','th','caption','a','img','figure','figcaption','hr','span'];
    $drop=['script','style','iframe','object','embed','svg','math','template','noscript','form','input','button','link','meta','base'];
    $clean=function(DOMNode $parent)use(&$clean,$tags,$drop):void{
        foreach(iterator_to_array($parent->childNodes) as $node){
            if($node instanceof DOMComment){$parent->removeChild($node);continue;}
            if(!$node instanceof DOMElement)continue;
            $tag=strtolower($node->tagName);
            if(in_array($tag,$drop,true)){$parent->removeChild($node);continue;}
            $clean($node);
            if(!in_array($tag,$tags,true)){while($node->firstChild)$parent->insertBefore($node->firstChild,$node);$parent->removeChild($node);continue;}
            $keep=[];
            if($tag==='a'&&($url=urlsafe($node->getAttribute('href')))!=='')$keep=['href'=>$url,'rel'=>'noopener noreferrer'];
            if($tag==='img'&&($url=urlsafe($node->getAttribute('src')))!=='')$keep=['src'=>$url,'alt'=>$node->getAttribute('alt'),'loading'=>'lazy'];
            if($tag==='img'&&!$keep){$parent->removeChild($node);continue;}
            if(in_array($tag,['td','th'],true))foreach(['colspan','rowspan'] as $k){$n=(int)$node->getAttribute($k);if($n>1&&$n<=20)$keep[$k]=(string)$n;}
            foreach(iterator_to_array($node->attributes) as $attr)$node->removeAttributeNode($attr);
            foreach($keep as $k=>$v)$node->setAttribute($k,$v);
        }
    };
    $clean($root);
    $out='';foreach($root->childNodes as $n)$out.=$doc->saveHTML($n);return $out;
}
function category_options():array{
    $out=[];foreach(rows('SELECT id,name FROM cms_categories ORDER BY name') as $r)$out[(string)$r['id']]=$r['name'];return $out;
}
function media_root():string{return dirname(CMS_ROOT,2).'/'.basename(CMS_ROOT).'-media';}
function media_types():array{return ['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp','application/pdf'=>'pdf'];}
function audit_event(string $action,string $subject):void{
    $p=db();if(!$p)return;
    try{$p->prepare('INSERT INTO cms_audit(actor,action,subject,created_at) VALUES(?,?,?,NOW())')->execute([(string)($_SESSION['actor']??cfg()['admin_user']??''),$action,substr($subject,0,190)]);}catch(Throwable $e){error_log('KHAIB CMS audit unavailable');}
}
function cms_ready():bool{
    $p=db();if(!$p)return false;
    try{$p->query('SELECT id FROM cms_categories LIMIT 1');$p->query('SELECT id FROM cms_media LIMIT 1');$p->query('SELECT id FROM cms_audit LIMIT 1');$p->query('SELECT content_id FROM cms_content_categories LIMIT 1');$p->query('SELECT content_id FROM cms_trash LIMIT 1');$p->query('SELECT id FROM cms_users LIMIT 1');$p->query('SELECT name FROM cms_templates LIMIT 1');return true;}catch(Throwable $e){return false;}
}
function public_categories():string {
    $out='';foreach(rows('SELECT id,name,slug FROM cms_categories ORDER BY name') as $r)$out.='<a href="/index.php?type=news&amp;category='.esc($r['slug']).'">'.esc($r['name']).'</a>';return $out;
}

function template_override(string $theme,string $name):?string{
    static $cache=[];
    $key=$theme.'/'.$name;if(array_key_exists($key,$cache))return $cache[$key];
    if(!db())return $cache[$key]=null;
    try{$q=db()->prepare('SELECT body FROM cms_templates WHERE theme=? AND name=?');$q->execute([$theme,$name]);$v=$q->fetchColumn();return $cache[$key]=is_string($v)?$v:null;}catch(Throwable $e){return $cache[$key]=null;}
}
function template_source(string $theme,string $name):string{
    if(!isset(themes()[$theme])||!in_array($name,['main','home','card','article'],true))throw new RuntimeException('Неизвестный шаблон.');
    $file=CMS_ROOT.'/templates/'.$theme.'/'.$name.'.tpl';
    if(!is_file($file))$file=CMS_ROOT.'/templates/dakhadaev/'.$name.'.tpl';
    return (string)file_get_contents($file);
}
function template_validate(string $body,string $name):void{
    if($body===''||strlen($body)>200000||str_contains($body,'<?'))throw new RuntimeException('Шаблон должен содержать HTML, без PHP.');
    $clean=str_replace('<script src="/assets/site.js?v={{version}}" defer></script>','',$body);
    if(preg_match('/<\s*\/?\s*(script|iframe|object|embed|base|meta\s+http-equiv)\b|\bon[a-z]+\s*=|javascript\s*:/i',$clean))throw new RuntimeException('Скрипты, обработчики событий и встраиваемые объекты запрещены.');
    if($name==='main'&&!str_contains($body,'{!content!}'))throw new RuntimeException('Главный шаблон должен содержать {!content!}.');
    if($name==='article'&&!str_contains($body,'{!body!}'))throw new RuntimeException('Шаблон статьи должен содержать {!body!}.');
}
