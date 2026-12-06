<?php
declare(strict_types=1);
function root_admin():bool{return ($_SESSION['role']??'')==='root';}
function can_admin():bool{return in_array($_SESSION['role']??'',['root','admin'],true);}
function authenticate_editor(string $login,string $password):?array{
    if(!db())return null;
    $r=rows('SELECT id,login,password_hash,role,active FROM cms_users WHERE login=? LIMIT 1',[$login])[0]??null;
    if(!$r||!$r['active']||!password_verify($password,$r['password_hash']))return null;
    return ['id'=>(int)$r['id'],'actor'=>$r['login'],'role'=>$r['role']];
}
function validate_session_account():void{
    if(empty($_SESSION['admin'])||empty($_SESSION['user_id']))return;
    $r=rows('SELECT id,login,role,active FROM cms_users WHERE id=?',[(int)$_SESSION['user_id']])[0]??null;
    if(!$r||!$r['active']){$_SESSION=[];session_regenerate_id(true);return;}
    $_SESSION['role']=$r['role'];$_SESSION['actor']=$r['login'];
}
function management_action(string $action):bool{
    if(!in_array($action,['user_save','user_disable','template_save','template_reset'],true))return false;
    if(!root_admin())throw new RuntimeException('Требуются права владельца CMS.');
    if(!cms_ready())throw new RuntimeException('Обновите таблицы CMS.');
    if($action==='user_save'){
        $id=(int)field('id');$login=field('login');$name=field('display_name');$role=field('role');$pw=(string)($_POST['new_password']??'');
        if(!preg_match('/^[a-zA-Z0-9_.-]{3,80}$/D',$login)||$login===(cfg()['admin_user']??'')||$name===''||strlen($name)>760||!in_array($role,['editor','admin'],true))throw new RuntimeException('Проверьте логин, имя и роль.');
        if((!$id||$pw!=='')&&(strlen($pw)<12||strlen($pw)>72))throw new RuntimeException('Пароль: от 12 до 72 байт.');
        if($id){
            exec_sql('UPDATE cms_users SET login=?,display_name=?,role=?,active=? WHERE id=?',[$login,$name,$role,field('active')==='1'?1:0,$id]);
            if($pw!=='')exec_sql('UPDATE cms_users SET password_hash=? WHERE id=?',[password_hash($pw,PASSWORD_DEFAULT),$id]);
        }else exec_sql('INSERT INTO cms_users(login,display_name,password_hash,role,active,created_at) VALUES(?,?,?,?,1,NOW())',[$login,$name,password_hash($pw,PASSWORD_DEFAULT),$role]);
        audit_event($action,$login);return true;
    }
    if($action==='user_disable'){exec_sql('UPDATE cms_users SET active=0 WHERE id=?',[(int)field('id')]);audit_event($action,field('id'));return true;}
    $theme=field('theme');$name=field('template');template_source($theme,$name);
    if($action==='template_reset')exec_sql('DELETE FROM cms_templates WHERE theme=? AND name=?',[$theme,$name]);
    else{$body=(string)($_POST['template_body']??'');template_validate($body,$name);exec_sql('INSERT INTO cms_templates(theme,name,body,updated_at) VALUES(?,?,?,NOW()) ON DUPLICATE KEY UPDATE body=VALUES(body),updated_at=NOW()',[$theme,$name,$body]);}
    audit_event($action,$theme.'/'.$name);return true;
}
function management_view(string $view):void{
    if(!root_admin()){echo '<p>Недостаточно прав.</p>';return;}
    if(!cms_ready()){echo '<p class="error">Обновите таблицы CMS в разделе «Обзор».</p>';return;}
    if($view==='users'){
        $id=(int)($_GET['id']??0);$r=$id?rows('SELECT id,login,display_name,role,active FROM cms_users WHERE id=?',[$id])[0]??[]:[];
        echo '<h1>Пользователи и роли</h1><p>Владелец управляет всеми настройками. Администратор управляет сайтом и контентом. Редактор работает с материалами, рубриками и медиатекой.</p><form method="post">'.csrf_input().'<input type="hidden" name="action" value="user_save"><input type="hidden" name="id" value="'.$id.'">';
        input('Логин','login',$r['login']??'');input('Имя','display_name',$r['display_name']??'');select_field('Роль','role',['editor'=>'Редактор','admin'=>'Администратор'],$r['role']??'editor');input($id?'Новый пароль (необязательно)':'Пароль, от 12 символов','new_password','','password');select_field('Доступ','active',['1'=>'Активен','0'=>'Отключён'],(string)($r['active']??1));echo '<button>Сохранить</button><a href="?view=users">Добавить пользователя</a></form><div class="table-wrap"><table><tr><th>Имя</th><th>Логин</th><th>Роль</th><th>Статус</th><th></th></tr>';
        foreach(rows('SELECT id,login,display_name,role,active FROM cms_users ORDER BY id DESC') as $u)echo '<tr><td><a href="?view=users&amp;id='.(int)$u['id'].'">'.esc($u['display_name']).'</a></td><td>'.esc($u['login']).'</td><td>'.esc($u['role']).'</td><td>'.($u['active']?'Активен':'Отключён').'</td><td>'.action_button('user_disable',(int)$u['id'],'Отключить','secondary').'</td></tr>';echo '</table></div>';
    }elseif($view==='templates'){
        $theme=(string)($_GET['theme']??settings()['theme']);if(!isset(themes()[$theme]))$theme='dakhadaev';
        $name=(string)($_GET['template']??'main');if(!in_array($name,['main','home','card','article'],true))$name='main';
        $original=template_source($theme,$name);$override=template_override($theme,$name);
        echo '<h1>Редактор шаблонов .tpl</h1><p>Изменения сохраняются в БД поверх исходных файлов. FTP-обновления их не затирают. PHP и произвольные скрипты запрещены.</p><form class="filters" method="get"><input type="hidden" name="view" value="templates">';
        select_field('Тема','theme',themes(),$theme);select_field('Файл','template',['main'=>'main.tpl — каркас','home'=>'home.tpl — главная','card'=>'card.tpl — карточка','article'=>'article.tpl — материал'],$name);echo '<button>Открыть</button></form><p>'.($override===null?'Исходный файл':'Пользовательская редакция').'</p><form method="post">'.csrf_input().'<input type="hidden" name="action" value="template_save"><input type="hidden" name="theme" value="'.esc($theme).'"><input type="hidden" name="template" value="'.esc($name).'">';
        echo '<label>HTML-шаблон<textarea class="code-editor" name="template_body" rows="22" spellcheck="false">'.esc($override??$original).'</textarea></label><button>Сохранить шаблон</button></form><form method="post">'.csrf_input().'<input type="hidden" name="action" value="template_reset"><input type="hidden" name="theme" value="'.esc($theme).'"><input type="hidden" name="template" value="'.esc($name).'"><button class="secondary" data-confirm="Вернуть исходный файл шаблона?">Сбросить изменения</button></form>';
    }
}
