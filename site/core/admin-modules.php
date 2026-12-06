<?php
declare(strict_types=1);
function module_action(string $action):bool{
    if(!in_array($action,['category_save','category_delete','trash','restore','purge','menu_delete','upload','save_categories'],true))return false;
    $p=db();if(!$p||!cms_ready())throw new RuntimeException('Сначала обновите таблицы CMS в разделе Обзор.');
    $id=max(0,(int)field('id'));
    if($action==='category_save'){
        $name=field('name');$slug=field('slug');
        if($name===''||!slug_valid($slug)||strlen($name)>760)throw new RuntimeException('Укажите название и корректный URL рубрики.');
        if($id)exec_sql('UPDATE cms_categories SET name=?,slug=? WHERE id=?',[$name,$slug,$id]);else exec_sql('INSERT INTO cms_categories(name,slug) VALUES(?,?)',[$name,$slug]);
        audit_event($action,$slug);return true;
    }
    if($action==='category_delete'){exec_sql('DELETE FROM cms_categories WHERE id=?',[$id]);audit_event($action,(string)$id);return true;}
    if($action==='menu_delete'){
        $p->beginTransaction();try{exec_sql('UPDATE cms_menu SET parent_id=NULL WHERE parent_id=?',[$id]);exec_sql('DELETE FROM cms_menu WHERE id=?',[$id]);$p->commit();}catch(Throwable $e){$p->rollBack();throw $e;}audit_event($action,(string)$id);return true;
    }
    if(in_array($action,['trash','restore','purge'],true)){
        $p->beginTransaction();try{
            if($action==='trash'){exec_sql('INSERT IGNORE INTO cms_trash(content_id,previous_status,deleted_at) SELECT id,status,NOW() FROM cms_content WHERE id=?',[$id]);exec_sql("UPDATE cms_content SET status='draft' WHERE id=?",[$id]);}
            elseif($action==='restore'){exec_sql("UPDATE cms_content c JOIN cms_trash t ON t.content_id=c.id SET c.status=t.previous_status WHERE c.id=?",[$id]);exec_sql('DELETE FROM cms_trash WHERE content_id=?',[$id]);}
            else{exec_sql('DELETE c FROM cms_content c JOIN cms_trash t ON t.content_id=c.id WHERE c.id=?',[$id]);}
            $p->commit();
        }catch(Throwable $e){$p->rollBack();throw $e;}audit_event($action,(string)$id);return true;
    }
    if($action==='save_categories'){save_categories($id);return true;}
    if($action==='upload'){
        $f=$_FILES['media']??null;
        if(!is_array($f)||($f['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)$f['tmp_name']))throw new RuntimeException('Не удалось принять файл.');
        $size=filesize($f['tmp_name']);if(!$size||$size>20*1024*1024)throw new RuntimeException('Максимальный размер — 20 МБ.');
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);$types=media_types();
        if(!isset($types[$mime]))throw new RuntimeException('Разрешены JPEG, PNG, GIF, WebP и PDF.');
        if(str_starts_with($mime,'image/')&&!getimagesize($f['tmp_name']))throw new RuntimeException('Некорректное изображение.');
        $dir=media_root();if(is_link($dir)||(!is_dir($dir)&&!mkdir($dir,0700)))throw new RuntimeException('Каталог хранения недоступен.');
        $name=bin2hex(random_bytes(24)).'.'.$types[$mime];$dest=$dir.'/'.$name;
        if(!move_uploaded_file($f['tmp_name'],$dest))throw new RuntimeException('Не удалось сохранить файл.');
        chmod($dest,0600);
        $original=basename(str_replace('\\','/',(string)$f['name']));
        try{exec_sql('INSERT INTO cms_media(storage_name,original_name,mime,size_bytes,created_at) VALUES(?,?,?,?,NOW())',[$name,mb_strcut($original,0,255,'UTF-8'),$mime,$size]);}catch(Throwable $e){@unlink($dest);throw $e;}
        audit_event($action,$name);return true;
    }
    return false;
}
function save_categories(int $id):void{
    if(!cms_ready()||$id<=0)return;
    $p=db();$ids=$_POST['categories']??[];if(!is_array($ids))$ids=[];
    $valid=category_options();$ids=array_unique(array_filter(array_map('intval',$ids),fn($x)=>isset($valid[(string)$x])));
    $p->beginTransaction();try{exec_sql('DELETE FROM cms_content_categories WHERE content_id=?',[$id]);foreach($ids as $category)exec_sql('INSERT INTO cms_content_categories(content_id,category_id) VALUES(?,?)',[$id,$category]);$p->commit();}catch(Throwable $e){$p->rollBack();throw $e;}
}
function action_button(string $action,int $id,string $label,string $style=''):string{
    return '<form class="inline-form" method="post">'.csrf_input().'<input type="hidden" name="action" value="'.esc($action).'"><input type="hidden" name="id" value="'.$id.'"><button class="'.esc($style).'" data-confirm="'.esc($action==='purge'?'Удалить безвозвратно?':($action==='category_delete'||$action==='menu_delete'?'Удалить выбранный пункт?':'')).'">'.esc($label).'</button></form>';
}
function content_categories(int $id):void{
    if(!cms_ready())return;
    $checked=array_column(rows('SELECT category_id FROM cms_content_categories WHERE content_id=?',[$id]),'category_id');
    echo '<fieldset><legend>Рубрики</legend><div class="checks">';
    foreach(category_options() as $key=>$name)echo '<label><input type="checkbox" name="categories[]" value="'.(int)$key.'" '.(in_array((int)$key,array_map('intval',$checked),true)?'checked':'').'>'.esc($name).'</label>';
    echo '</div></fieldset>';
}
function content_listing():void{
    $search=trim((string)($_GET['search']??''));$kind=(string)($_GET['kind']??'');$status=(string)($_GET['status']??'');$page=max(1,min(10000,(int)($_GET['p']??1)));$offset=($page-1)*25;
    $sql=' FROM cms_content c';$where=['1=1'];$args=[];
    if(cms_ready()){$sql.=' LEFT JOIN cms_trash t ON t.content_id=c.id';$where[]=$status==='trash'?'t.content_id IS NOT NULL':'t.content_id IS NULL';}
    if(in_array($kind,['news','page','document'],true)){$where[]='c.kind=?';$args[]=$kind;}
    if(in_array($status,['draft','published'],true)){$where[]='c.status=?';$args[]=$status;}
    if($search!==''){$where[]='c.title LIKE ?';$args[]='%'.$search.'%';}
    $sql.=' WHERE '.implode(' AND ',$where);
    $total=(int)(rows('SELECT COUNT(*) AS n'.$sql,$args)[0]['n']??0);
    $items=rows('SELECT c.id,c.title,c.slug,c.kind,c.status,c.published_at'.$sql.' ORDER BY c.id DESC LIMIT 25 OFFSET '.$offset,$args);
    echo '<h2>Список материалов <small>('.$total.')</small></h2><form class="filters" method="get"><input type="hidden" name="view" value="content">';
    input('Поиск','search',$search);select_field('Тип','kind',[''=>'Все','news'=>'Новости','page'=>'Страницы','document'=>'Документы'],$kind);select_field('Статус','status',[''=>'Все','draft'=>'Черновики','published'=>'Опубликовано','trash'=>'Корзина'],$status);echo '<button>Найти</button></form><div class="table-wrap"><table><thead><tr><th>Заголовок</th><th>Тип</th><th>Дата</th><th>Действия</th></tr></thead><tbody>';
    foreach($items as $r){$id=(int)$r['id'];echo '<tr><td><a href="?view=content&amp;id='.$id.'">'.esc($r['title']).'</a><small class="muted">'.esc($r['status']).'</small></td><td>'.esc(['news'=>'Новость','page'=>'Страница','document'=>'Документ'][$r['kind']]??$r['kind']).'</td><td>'.esc(substr($r['published_at'],0,10)).'</td><td class="actions">';
        if($status==='trash')echo action_button('restore',$id,'Восстановить').(can_admin()?action_button('purge',$id,'Удалить','danger'):'');else echo '<a href="?view=content&amp;id='.$id.'">Изменить</a>'.action_button('trash',$id,'В корзину','secondary');echo '</td></tr>';
    }
    if(!$items)echo '<tr><td colspan="4">Материалов нет.</td></tr>';
    echo '</tbody></table></div><div class="pagination">';foreach([$page-1=>'← Назад',$page+1=>'Далее →'] as $p=>$label)if($p>0&&($p<$page||$p<=ceil($total/25)))echo '<a href="?'.esc(http_build_query(['view'=>'content','p'=>$p,'search'=>$search,'kind'=>$kind,'status'=>$status])).'">'.esc($label).'</a>';echo '</div>';
}
function module_view(string $view):void{
    if(!cms_ready()){echo '<p class="error">Обновите таблицы CMS в разделе «Обзор».</p>';return;}
    if($view==='categories'){
        $id=(int)($_GET['id']??0);$r=rows('SELECT * FROM cms_categories WHERE id=?',[$id])[0]??[];
        echo '<h1>Рубрики</h1><form method="post" class="panel-form">'.csrf_input().'<input type="hidden" name="action" value="category_save"><input type="hidden" name="id" value="'.$id.'">';
        input('Название','name',$r['name']??'');input('Адрес рубрики','slug',$r['slug']??'');echo '<button>Сохранить рубрику</button><a href="?view=categories">Новая рубрика</a></form><div class="table-wrap"><table><tr><th>Рубрика</th><th>Адрес</th><th></th></tr>';
        foreach(rows('SELECT * FROM cms_categories ORDER BY name') as $c)echo '<tr><td><a href="?view=categories&amp;id='.(int)$c['id'].'">'.esc($c['name']).'</a></td><td>'.esc($c['slug']).'</td><td>'.action_button('category_delete',(int)$c['id'],'Удалить','danger').'</td></tr>';echo '</table></div>';
    }elseif($view==='media'){
        echo '<h1>Медиатека</h1><p>Изображения и PDF до 20 МБ. Загруженные файлы доступны публично по ссылке. Не загружайте персональные или закрытые документы.</p><form method="post" enctype="multipart/form-data" class="panel-form">'.csrf_input().'<input type="hidden" name="action" value="upload"><label>Файл<input type="file" name="media" accept="image/jpeg,image/png,image/gif,image/webp,application/pdf" required></label><button>Загрузить</button></form><div class="media-grid">';
        foreach(rows('SELECT * FROM cms_media ORDER BY id DESC LIMIT 200') as $r){$url='/media.php?id='.(int)$r['id'];echo '<article class="media-card">'.(str_starts_with($r['mime'],'image/')?'<img src="'.$url.'" alt="" loading="lazy">':'<div class="file-icon">PDF</div>').'<strong>'.esc($r['original_name']).'</strong><small>'.number_format($r['size_bytes']/1024,0,'.',' ').' КБ</small><input readonly value="'.$url.'" aria-label="Адрес файла"><a href="'.$url.'" target="_blank" rel="noopener">Открыть</a></article>';}echo '</div>';
    }elseif($view==='audit'){
        echo '<h1>Журнал действий</h1><div class="table-wrap"><table><tr><th>Дата</th><th>Пользователь</th><th>Действие</th><th>Объект</th></tr>';foreach(rows('SELECT * FROM cms_audit ORDER BY id DESC LIMIT 200') as $r)echo '<tr><td>'.esc($r['created_at']).'</td><td>'.esc($r['actor']).'</td><td>'.esc($r['action']).'</td><td>'.esc($r['subject']).'</td></tr>';echo '</table></div>';
    }
}
