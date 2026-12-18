<?php
declare(strict_types=1);
define('CMS_ROOT', dirname(__DIR__));
define('CMS_VERSION', '0.3.0');
ini_set('display_errors','0');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' https:; style-src 'self'; script-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
function esc(mixed $s): string { return htmlspecialchars((string)$s, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
require_once __DIR__.'/owner.php';
function cfg(): array {
    static $c=null; if ($c!==null) return $c;
    if(is_file(CMS_ROOT.'/khconfig.php')){
        $saved=require CMS_ROOT.'/khconfig.php';
        if(!is_array($saved))throw new RuntimeException('Invalid khconfig.php');
        return $c=$saved;
    }
    $file=dirname(CMS_ROOT).'/'.basename(CMS_ROOT).'.config.php';
    $c=is_file($file)?require $file:[];
    return $c=owner_config(is_array($c)?$c:[]);
}
function db(): ?PDO {
    static $p=null,$tried=false; if($tried)return $p; $tried=true; $c=cfg();
    if(empty($c['dsn']))return null;
    try { $p=new PDO($c['dsn'],$c['db_user']??'',$c['db_password']??'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]); }
    catch(Throwable $e){ error_log('KHAIB CMS: database unavailable'); }
    return $p;
}
function rows(string $sql,array $args=[]): array {
    $p=db(); if(!$p)return [];
    try{$q=$p->prepare($sql);$q->execute($args);return $q->fetchAll();}catch(Throwable $e){error_log('KHAIB CMS: query unavailable');return [];}
}
function settings(): array {
    $s=['title'=>'Муниципальное образование «Дахадаевский район»','subtitle'=>'Официальный сайт администрации','address'=>'Республика Дагестан, Дахадаевский район, с. Уркарах','theme'=>'dakhadaev','head_name'=>'','head_title'=>'Глава муниципального образования','head_photo'=>'','logo'=>'','admin_logo'=>'','phone'=>'','email'=>'','hours'=>'','stage_notice'=>'Тестовая версия · архив WordPress пока не перенесён'];
    foreach(rows('SELECT name,value FROM cms_settings') as $r)if(array_key_exists($r['name'],$s))$s[$r['name']]=$r['value'];return $s;
}
function themes(): array {
    $out=[];foreach(glob(CMS_ROOT.'/templates/*/theme.json')?:[] as $f){$id=basename(dirname($f));$m=json_decode((string)file_get_contents($f),true);if(preg_match('/^[a-z0-9-]+$/D',$id)&&is_array($m)&&isset($m['name'])&&is_file(dirname($f).'/main.tpl'))$out[$id]=$m['name'];}return $out;
}
function theme(array $s): string {return isset(themes()[$s['theme']])?$s['theme']:'dakhadaev';}
function tpl(string $theme,string $name,array $vars=[],array $html=[]): string {
    if(!isset(themes()[$theme])||!preg_match('/^[a-z]+$/D',$name))throw new RuntimeException('Invalid template');
    $f=CMS_ROOT.'/templates/'.$theme.'/'.$name.'.tpl';
    if(!is_file($f))$f=CMS_ROOT.'/templates/dakhadaev/'.$name.'.tpl';
    $source=template_override($theme,$name)??(string)file_get_contents($f);
    $rendered=preg_replace_callback('/\{\{([a-z_]+)\}\}|\{\!([a-z_]+)\!\}/',fn($m)=>isset($m[2])&&$m[2]!==''?($html[$m[2]]??''):esc($vars[$m[1]]??''),$source);
    if($name==='main'&&($assets=release_assets())!==''){
        $end=stripos($rendered,'</head>');
        if($end!==false)$rendered=substr_replace($rendered,$assets."\n",$end,0);
    }
    return $rendered;
}
function urlsafe(string $url): string {
    if($url!==''&&$url[0]==='/'&&!str_starts_with($url,'//')&&!str_contains($url,'\\')&&!preg_match('/[\x00-\x20]/',$url))return $url;
    return filter_var($url,FILTER_VALIDATE_URL)&&str_starts_with($url,'https://')?$url:'';
}
function menu(): array {
    $r=rows('SELECT * FROM cms_menu ORDER BY sort_order,id');
    if($r)return $r;
    $labels=['Глава администрации','Районное собрание','Новости','Контакты','Вакансии','Информирует прокуратура','СМИ','Сельские поселения','Карта сайта','Спорт','Электронные услуги','Обратная связь','Нормативно-правовые акты','Муниципальные услуги','Противодействие коррупции'];
    return array_map(fn($v,$i)=>['id'=>$i+1,'parent_id'=>null,'label'=>$v,'url'=>$v==='Новости'?'/index.php?type=news':'','sort_order'=>$i],$labels,array_keys($labels));
}
function menu_html(array $items,?int $parent=null,array $seen=[]): string {
    $out='';foreach($items as $r){$p=$r['parent_id']===null?null:(int)$r['parent_id'];$id=(int)$r['id'];if($p!==$parent||isset($seen[$id]))continue;$children=menu_html($items,$id,$seen+[$id=>true]);$url=urlsafe((string)$r['url']);$label=esc($r['label']);$link=$url?'<a href="'.esc($url).'">'.$label.'</a>':'<span>'.$label.'</span>'; $out.='<li>'.$link.($children?'<details><summary aria-label="Подразделы: '.$label.'">▾</summary><ul>'.$children.'</ul></details>':'').'</li>';}return $out;
}
function page_link(array $r): string {return '/index.php?slug='.rawurlencode($r['slug']);}
function cards(array $items,string $t): string {
    if(!$items)return '<p class="empty">Материалов пока нет.</p>';
    $out='';foreach($items as $r){$photo=urlsafe((string)($r['image']??''));$out.=tpl($t,'card',['title'=>$r['title'],'date'=>substr((string)$r['published_at'],0,10),'url'=>page_link($r),'excerpt'=>$r['excerpt']??''],['image'=>$photo?'<img loading="lazy" src="'.esc($photo).'" alt="">':'']);}return $out;
}
function release_id(): ?string {
    static $read=false,$id=null;
    if(!$read){
        $read=true;$file=CMS_ROOT.'/deploy-version.txt';
        if(is_file($file)){
            $value=trim((string)file_get_contents($file,false,null,0,128));
            if(preg_match('/^[a-f0-9]{40}$/D',$value))$id=$value;
        }
    }
    return $id;
}
function version(): string {return ($id=release_id())!==null?substr($id,0,7):CMS_VERSION; }

function release_assets(): string {
    $id=release_id();if($id===null)return '';
    $v=esc($id);
    $post=($_SERVER['REQUEST_METHOD']??'GET')==='POST'?' data-post-page="true"':'';
    return '<link rel="stylesheet" href="/assets/release.css?v='.$v.'"><script src="/assets/release.js?v='.$v.'" data-khaib-release="'.$v.'"'.$post.' defer></script>';
}

require_once __DIR__.'/modules.php';
require_once __DIR__.'/publication.php';

function admin_identity(array $settings): string {
    $title=(string)($settings['title']??'');
    $url=urlsafe((string)($settings['admin_logo']??''));
    $mark=$url!==''?'<img src="'.esc($url).'" alt="" width="44" height="44">':'<span class="admin-brand-mark" aria-hidden="true">МО</span>';
    return '<a class="admin-brand" href="/admin/">'.$mark.'<span class="admin-brand-copy"><strong>'.esc($title).'</strong><small>Панель управления</small></span></a>';
}

function kh_installed(array $config):bool {
    return !empty($config['admin_user']) && !empty($config['admin_hash']);
}
