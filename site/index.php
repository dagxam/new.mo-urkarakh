<?php
declare(strict_types=1);
require __DIR__.'/core/bootstrap.php';
if(!kh_installed(cfg())){
    require CMS_ROOT.'/core/schema.php';
    require CMS_ROOT.'/core/installer.php';
    kh_start_install(cfg());
}
header('Cache-Control: no-cache');
$s=settings();$t=theme($s);$title=$s['title'];$content='';$slug=(string)($_GET['slug']??'');$q=trim((string)($_GET['q']??''));$type=(string)($_GET['type']??'');$category=(string)($_GET['category']??'');
$home=$slug===''&&$q===''&&!in_array($type,['news','page','document'],true);
if($home&&($_GET['view']??'')==='official'){
    $title='Сведения о деятельности администрации';$content=publication_directory(publication_settings()['links']);
}elseif($slug!==''){
    $r=rows("SELECT * FROM cms_content WHERE slug=? AND status='published' AND published_at<=NOW() LIMIT 1",[$slug])[0]??null;
    if(!$r){http_response_code(404);$content='<section class="panel"><h1>Страница не найдена</h1><p>Материал ещё не перенесён или адрес изменён.</p></section>';}
    else{$title=$r['title'];$photo=urlsafe($r['image']);$content=tpl($t,'article',['title'=>$title,'date'=>substr($r['published_at'],0,10)],['body'=>str_contains($r['body'],'<')?public_body($r['body']):nl2br(esc($r['body'])),'image'=>$photo?'<img class="article-photo" src="'.esc($photo).'" alt="">':'']);}
}elseif($q!==''||in_array($type,['news','page','document'],true)){
    $title=$q!==''?'Поиск':(['news'=>'Новости','page'=>'Страницы','document'=>'Документы'][$type]);$p=max(1,min(100000,(int)($_GET['p']??1)));$off=($p-1)*20;
    $sql="SELECT * FROM cms_content WHERE status='published' AND published_at<=NOW()";$a=[];
    if($q!==''){$sql.=" AND (title LIKE ? OR body LIKE ?)";$a=['%'.$q.'%','%'.$q.'%'];}else{$sql.=" AND kind=?";$a=[$type];}if($category!==''&&cms_ready()){$sql.=' AND id IN (SELECT cc.content_id FROM cms_content_categories cc JOIN cms_categories cat ON cat.id=cc.category_id WHERE cat.slug=?)';$a[]=$category;}
    $r=rows($sql." ORDER BY published_at DESC,id DESC LIMIT 21 OFFSET ".$off,$a);$more=count($r)>20;$r=array_slice($r,0,20);$nav='';
    foreach([$p-1=>'Назад',$p+1=>'Далее'] as $n=>$label)if($n>0&&($n<$p||$more))$nav.='<a href="/index.php?'.esc(http_build_query(['q'=>$q,'type'=>$type,'category'=>$category,'p'=>$n])).'">'.esc($label).'</a> ';
    $content='<section class="panel"><h1>'.esc($title).'</h1><div class="news-grid">'.cards($r,$t).'</div><nav class="pages">'.$nav.'</nav></section>';
}else{
    $pub=publication_settings();$photo=urlsafe($s['head_photo']);$news=rows("SELECT * FROM cms_content WHERE kind='news' AND status='published' AND published_at<=NOW() ORDER BY published_at DESC,id DESC LIMIT ".(int)$pub['news_count']);
    $quick=municipal_cards(menu(),$pub['quick_style']);
    $official=publication_cards($pub['links']);
    $content=tpl($t,'home',['head_name'=>$s['head_name']?:'Информация о главе района','head_title'=>$s['head_title'],'quick_title'=>$pub['quick_title']],['head_photo'=>$photo?'<img src="'.esc($photo).'" alt="">':'<div class="portrait-placeholder" aria-hidden="true">МО</div>','news'=>cards($news,$t),'quick'=>$quick,'categories'=>public_categories(),'official'=>$official?'<section class="panel official-directory"><div class="section-title"><h2>Официальные сведения</h2><a href="/index.php?view=official">Все разделы →</a></div><div class="official-grid">'.$official.'</div></section>':'']);
    $hidden=[];
    foreach(['head','quick','resources'] as $key)if(!$pub['show_'.$key])$hidden[]='hide-'.$key;
    if($hidden)$content='<div class="'.esc(implode(' ',$hidden)).'">'.$content.'</div>';
}
$logo=urlsafe($s['logo']);
echo tpl($t,'main',['title'=>$title,'site_title'=>$s['title'],'subtitle'=>$s['subtitle'],'address'=>$s['address'],'phone'=>$s['phone'],'email'=>$s['email'],'hours'=>$s['hours'],'stage_notice'=>$s['stage_notice'],'year'=>date('Y'),'theme'=>$t,'version'=>version(),'q'=>$q],['logo'=>$logo?'<img src="'.esc($logo).'" alt="">':'<span class="brand-mark" aria-hidden="true">МО</span>','menu'=>menu_html(menu()),'content'=>$content]);
