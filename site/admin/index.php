<?php
declare(strict_types=1);
require dirname(__DIR__).'/core/bootstrap.php';require CMS_ROOT.'/core/schema.php';require CMS_ROOT.'/core/admin-modules.php';require CMS_ROOT.'/core/management.php';require CMS_ROOT.'/core/admin-publication.php';require CMS_ROOT.'/core/admin-settings.php';
header('Cache-Control: no-store');
session_set_cookie_params(['secure'=>true,'httponly'=>true,'samesite'=>'Strict','path'=>'/admin/']);
session_start();$c=cfg();if(!empty($_SESSION['last_activity'])&&time()-(int)$_SESSION['last_activity']>3600){$_SESSION=[];session_regenerate_id(true);}$_SESSION['last_activity']=time();validate_session_account();$configured=!empty($c['admin_hash'])&&!empty($c['admin_user']);
$_SESSION['csrf']??=bin2hex(random_bytes(32));$csrf=$_SESSION['csrf'];$msg=(string)($_SESSION['flash']??'');unset($_SESSION['flash']);$err='';
function field(string $key):string{return trim((string)($_POST[$key]??''));}
function csrf_input():string{return '<input type="hidden" name="csrf" value="'.esc($_SESSION['csrf']).'">';}
function exec_sql(string $sql,array $args=[]):void{$p=db();if(!$p)throw new RuntimeException('Подключите отдельную базу данных');$p->prepare($sql)->execute($args);}
function redirect_admin(string $to=''):never{header('Location: /admin/'.($to?'?view='.$to:''),true,303);exit;}
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!hash_equals($csrf,(string)($_POST['csrf']??''))){http_response_code(403);exit('Недействительный запрос');}
    $action=field('action');
    if($action==='setup'&&!$configured){
        if(create_owner($c,field('setup_key'),field('user'),(string)($_POST['password']??''))){
            session_regenerate_id(true);
            $_SESSION=['flash'=>'Владелец создан. Удалите setup_key из конфигурации и войдите.'];
            redirect_admin();
        }
        $err='Проверьте ключ, логин, длину пароля и права на запись в каталог конфигурации.';
    }
    elseif($action==='login'&&$configured){if(($_SESSION['retry_at']??0)>time()){$err='Повторите попытку позже.';}elseif(hash_equals((string)$c['admin_user'],field('user'))&&password_verify((string)($_POST['password']??''),(string)$c['admin_hash'])){session_regenerate_id(true);$_SESSION['admin']=true;$_SESSION['role']='root';$_SESSION['actor']=$c['admin_user'];unset($_SESSION['user_id']);$_SESSION['csrf']=bin2hex(random_bytes(32));redirect_admin();}elseif($user=authenticate_editor(field('user'),(string)($_POST['password']??''))){session_regenerate_id(true);$_SESSION['admin']=true;$_SESSION['user_id']=$user['id'];$_SESSION['role']=$user['role'];$_SESSION['actor']=$user['actor'];$_SESSION['csrf']=bin2hex(random_bytes(32));redirect_admin();}else{$_SESSION['retry_at']=time()+3;$err='Неверные данные.';}}
    elseif(!empty($_SESSION['admin'])&&$configured){
      try{
        if(!can_admin()&&!in_array($action,['logout','content','category_save','upload','trash','restore','save_categories'],true))throw new RuntimeException('Недостаточно прав.');
        if(management_action($action))$msg='Изменения сохранены.';
        if($action==='logout'){session_destroy();redirect_admin();}
        if($action==='install'){if(!db())throw new RuntimeException('База недоступна');install_schema(db());$msg='Таблицы готовы.';}if(module_action($action))$msg='Изменения сохранены.';
        if($action==='publication_save'){publication_admin_save();$msg='Настройки главной сохранены.';}
        if($action==='settings'){
            $current=settings();$values=[];$slots=[];
            foreach(array_keys($current) as $k){
                if(!array_key_exists($k,$_POST))continue;
                $v=field($k);
                if($k==='title'&&($v===''||strlen($v)>500))throw new RuntimeException('Укажите название сайта (до 500 байт).');
                if($k==='theme'&&!isset(themes()[$v]))throw new RuntimeException('Неизвестный шаблон');
                if(in_array($k,['logo','admin_logo','head_photo'],true)&&$v!==''&&(strlen($v)>2048||!publication_link('image',$v)))throw new RuntimeException('Недопустимый адрес изображения');
                $slots[]='(?,?)';array_push($values,$k,$v);
            }
            if($slots)exec_sql('INSERT INTO cms_settings(name,value) VALUES '.implode(',',$slots).' ON DUPLICATE KEY UPDATE value=VALUES(value)',$values);
            audit_event('settings_save','site');$msg='Настройки сохранены.';
        }
        if($action==='content'){ $kind=field('kind');$slug=field('slug');$title=field('title');$status=field('status');$id=(int)field('id');$image=field('image');if(!in_array($kind,['news','page','document'],true)||!preg_match('/^[a-z0-9-]{1,190}$/D',$slug)||$title===''||!in_array($status,['draft','published'],true)||($image!==''&&!urlsafe($image)))throw new RuntimeException('Проверьте поля материала.');$date=DateTimeImmutable::createFromFormat('Y-m-d\TH:i',field('published_at'));if(!$date||$date->format('Y-m-d\TH:i')!==field('published_at'))throw new RuntimeException('Некорректная дата');$args=[$kind,$slug,$title,field('excerpt'),field('body'),$image,$status,$date->format('Y-m-d H:i:s')];if($id>0){if(cms_ready()&&rows('SELECT content_id FROM cms_trash WHERE content_id=?',[$id]))throw new RuntimeException('Сначала восстановите материал из корзины.');$args[]=$id;exec_sql('UPDATE cms_content SET kind=?,slug=?,title=?,excerpt=?,body=?,image=?,status=?,published_at=? WHERE id=?',$args);}else exec_sql('INSERT INTO cms_content(kind,slug,title,excerpt,body,image,status,published_at) VALUES(?,?,?,?,?,?,?,?)',$args);$savedId=$id?:((int)db()->lastInsertId());save_categories($savedId);audit_event('content_save',(string)$savedId);$msg='Материал сохранён.';}
        if($action==='menu'){ $id=(int)field('id');$parent=(int)field('parent_id');$url=field('url');$label=field('label');if($label===''||($url!==''&&!urlsafe($url)))throw new RuntimeException('Проверьте пункт меню');if($parent&&(!rows('SELECT id FROM cms_menu WHERE id=?',[$parent])||($id&&$parent>=$id)))throw new RuntimeException('Выберите существующий более ранний родительский пункт');$args=[$parent?:null,$label,$url,(int)field('sort_order')];if($id){$args[]=$id;exec_sql('UPDATE cms_menu SET parent_id=?,label=?,url=?,sort_order=? WHERE id=?',$args);}else exec_sql('INSERT INTO cms_menu(parent_id,label,url,sort_order) VALUES(?,?,?,?)',$args);audit_event('menu_save',$label);$msg='Пункт меню сохранён.';}
      }catch(Throwable $e){$err=$e instanceof PDOException?'Ошибка базы: проверьте поля и уникальность адреса.':$e->getMessage();}
      if($msg!==''&&$err===''){
          $_SESSION['flash']=$msg;
          $to=match($action){'category_save','category_delete'=>'categories','upload'=>'media','user_save','user_disable'=>'users','template_save','template_reset'=>'templates','menu','menu_delete'=>'menu','content','trash','restore','purge','save_categories'=>'content','settings'=>'appearance','publication_save'=>'publication',default=>'dashboard'};
          redirect_admin($to);
      }
    }
}
$auth=$configured&&!empty($_SESSION['admin']);$view=(string)($_GET['view']??'dashboard');if(!in_array($view,['dashboard','content','menu','settings','appearance','migration','categories','media','audit','templates','users','publication'],true))$view='dashboard';
if(!can_admin()&&!in_array($view,['dashboard','content','categories','media'],true))$view='dashboard';
if(!root_admin()&&in_array($view,['users','templates'],true))$view='dashboard';
function input(string $label,string $name,string $value='',string $type='text'):void{echo '<label>'.esc($label).'<input type="'.esc($type).'" name="'.esc($name).'" value="'.esc($value).'"></label>';}
function area(string $label,string $name,string $v=''):void{echo '<label>'.esc($label).'<textarea name="'.esc($name).'" rows="5">'.esc($v).'</textarea></label>';}
function select_field(string $label,string $name,array $options,string $selected=''):void{echo '<label>'.esc($label).'<select name="'.esc($name).'">';foreach($options as $k=>$v)echo '<option value="'.esc($k).'"'.((string)$k===$selected?' selected':'').'>'.esc($v).'</option>';echo '</select></label>';}
$brandSettings=settings();
?><!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Управление · <?=esc($brandSettings['title'])?></title><link rel="stylesheet" href="/assets/admin.css?v=<?=esc(version())?>"><script defer src="/assets/admin.js?v=<?=esc(version())?>"></script><?=release_assets()?></head><body><header><?=admin_identity($brandSettings)?><a class="admin-site-link" href="/index.php">На сайт ↗</a></header>
<?php if(!$auth):?><main class="login"><h1>Панель управления</h1><?php if($msg):?><p role="status"><?=esc($msg)?></p><?php endif;?><?php if(setup_enabled($c)):?>
<form method="post"><?=csrf_input()?><input type="hidden" name="action" value="setup">
<h2>Создание владельца</h2>
<label>Ключ из конфигурации<input type="password" name="setup_key" autocomplete="off" required minlength="32"></label>
<label>Логин (латиница, цифры, точка, дефис или подчёркивание)<input name="user" required minlength="3" maxlength="48" autocomplete="username"></label>
<label>Пароль (14–72 байта)<input type="password" name="password" autocomplete="new-password" minlength="14" maxlength="72" required></label>
<button>Создать владельца</button></form>
<?php elseif(!$configured):?><p>Установка не завершена. Администратор хостинга должен создать защищённую конфигурацию вне публичной папки. Для первого входа задайте setup_key в закрытой конфигурации. Публичная регистрация отключена.</p><?php else:?><form method="post"><?=csrf_input()?><input type="hidden" name="action" value="login"><?php input('Логин','user');input('Пароль','password','','password');?><button>Войти</button></form><?php endif;?><?php if($err):?><p class="error"><?=esc($err)?></p><?php endif;?></main>
<?php else:?><div class="layout"><aside><nav aria-label="Меню админки"><?php foreach(['dashboard'=>'Обзор','content'=>'Материалы','categories'=>'Рубрики','media'=>'Медиатека','settings'=>'Настройки','audit'=>'Журнал действий','migration'=>'Миграция WordPress'] as $k=>$v):?><?php if(!can_admin()&&!in_array($k,['dashboard','content','categories','media'],true))continue;$active=$view===$k||($k==='settings'&&in_array($view,['appearance','publication','menu','templates','users'],true));?><a class="<?=$active?'active':''?>"<?=$view===$k?' aria-current="page"':''?> href="?view=<?=esc($k)?>"><?=esc($v)?></a><?php endforeach;?></nav><form method="post"><?=csrf_input()?><input type="hidden" name="action" value="logout"><button>Выйти</button></form></aside><main>
<?php if(can_admin()&&in_array($view,['appearance','publication','menu','templates','users'],true)):?><nav class="settings-breadcrumb" aria-label="Путь к настройкам"><a href="?view=settings">← Все настройки</a></nav><?php endif;?>
<?php if($msg):?><p class="ok"><?=esc($msg)?></p><?php endif;if($err):?><p class="error"><?=esc($err)?></p><?php endif;?>
<?php if($view==='dashboard'):?><h1>Обзор</h1><p>База данных: <?=db()?'подключена':'не подключена'?>. Версия <?=esc(version())?>.</p><div class="stats"><?php foreach(['news'=>'Новости','page'=>'Страницы','document'=>'Документы'] as $k=>$label):?><div><strong><?=esc(rows('SELECT COUNT(*) AS n FROM cms_content WHERE kind=?',[$k])[0]['n']??'—')?></strong><?=esc($label)?></div><?php endforeach;?></div><?php if(can_admin()):?><form method="post"><?=csrf_input()?><input type="hidden" name="action" value="install"><button>Создать и обновить таблицы CMS</button></form><?php endif;?><p>Исходные таблицы WordPress не затрагиваются.</p>
<?php elseif($view==='publication'):publication_admin_view();?>
<?php elseif($view==='settings'):echo admin_settings_hub(root_admin());?>
<?php elseif($view==='appearance'):?><h1>Оформление и реквизиты</h1><p>Название используется на главной странице и в панели управления. Логотипы сайта и админки можно настроить отдельно.</p><form method="post"><?=csrf_input()?><input type="hidden" name="action" value="settings"><?php $s=$brandSettings;?>
<fieldset><legend>Название и логотипы</legend><?php input('Официальное название района, города или поселения','title',$s['title']);input('Подзаголовок сайта','subtitle',$s['subtitle']);input('Адрес логотипа сайта','logo',$s['logo']);input('Адрес логотипа админки','admin_logo',$s['admin_logo']);?>
<p>Загрузите изображение в <a href="?view=media">медиатеку</a> и вставьте его адрес. Пустое поле возвращает стандартный знак «МО».</p>
<?php if($preview=publication_link('image',$s['admin_logo'])):?><img class="admin-logo-preview" src="<?=esc($preview)?>" alt="Текущий логотип админки"><?php endif;?>
</fieldset><fieldset><legend>Руководитель и контакты</legend><?php foreach(['address'=>'Адрес','head_name'=>'ФИО главы','head_title'=>'Должность','head_photo'=>'Адрес фотографии','phone'=>'Телефон','email'=>'Электронная почта','hours'=>'Режим работы'] as $k=>$v)input($v,$k,$s[$k]);?></fieldset>
<fieldset><legend>Внешний вид сайта</legend><?php input('Уведомление на сайте','stage_notice',$s['stage_notice']);select_field('Шаблон','theme',themes(),$s['theme']);?></fieldset><button type="submit">Сохранить</button></form>
<?php elseif($view==='content'): $id=(int)($_GET['id']??0);$r=$id?rows('SELECT * FROM cms_content WHERE id=?',[$id])[0]??[]:[];?><h1>Материалы</h1><a href="?view=content">Новый материал</a><form method="post"><?=csrf_input()?><input type="hidden" name="action" value="content"><input type="hidden" name="id" value="<?=$id?>"><?php select_field('Тип','kind',['news'=>'Новость','page'=>'Страница','document'=>'Документ'],$r['kind']??'news');input('Заголовок','title',$r['title']??'');input('Адрес (латиница, дефис)','slug',$r['slug']??'');area('Краткое описание','excerpt',$r['excerpt']??'');echo '<div class="editor-toolbar"><button type="button" data-tag="strong">Жирный</button><button type="button" data-tag="em">Курсив</button><button type="button" data-tag="h2">Заголовок</button><button type="button" data-tag="p">Абзац</button><button type="button" data-tag="blockquote">Цитата</button></div>';area('Текст (HTML или обычный текст)','body',$r['body']??'');content_categories($id);input('Адрес изображения','image',$r['image']??'');input('Дата публикации','published_at',isset($r['published_at'])?str_replace(' ','T',substr($r['published_at'],0,16)):date('Y-m-d\TH:i'),'datetime-local');select_field('Статус','status',['draft'=>'Черновик','published'=>'Опубликовано'],$r['status']??'draft');?><button>Сохранить материал</button></form><?php content_listing();?>
<?php elseif($view==='menu'): $id=(int)($_GET['id']??0);$r=$id?rows('SELECT * FROM cms_menu WHERE id=?',[$id])[0]??[]:[];$opts=['0'=>'Верхний уровень'];foreach(rows('SELECT id,label FROM cms_menu ORDER BY id') as $a)if(!$id||$a['id']<$id)$opts[(string)$a['id']]=$a['label'];?><h1>Главное меню</h1><a href="?view=menu">Добавить пункт</a><form method="post"><?=csrf_input()?><input type="hidden" name="action" value="menu"><input type="hidden" name="id" value="<?=$id?>"><?php input('Название','label',$r['label']??'');input('Ссылка','url',$r['url']??'');select_field('Родительский пункт','parent_id',$opts,(string)($r['parent_id']??0));input('Порядок','sort_order',(string)($r['sort_order']??0),'number');?><button>Сохранить пункт</button></form><ul><?php foreach(rows('SELECT * FROM cms_menu ORDER BY sort_order,id') as $a):?><li><a href="?view=menu&amp;id=<?=(int)$a['id']?>"><?=esc($a['label'])?></a> · родитель <?=esc($a['parent_id']??'—')?> <?=cms_ready()?action_button('menu_delete',(int)$a['id'],'Удалить','secondary'):''?></li><?php endforeach;?></ul>
<?php elseif(in_array($view,['categories','media','audit'],true)):module_view($view);?>
<?php elseif(in_array($view,['users','templates'],true)):management_view($view);?>
<?php else:?><h1>Миграция WordPress</h1><p>Импорт не запускался. Для полного переноса необходимы резервная копия, доступ на чтение к исходной БД и каталогам файлов. Добавлена CLI-инвентаризация и пакетный импорт записей и страниц. Перенос меню, рубрик, файлов и старых адресов ещё не завершён.</p><?php endif;?></main></div><?php endif;?></body></html>
