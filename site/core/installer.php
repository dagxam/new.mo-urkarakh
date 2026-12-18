<?php
declare(strict_types=1);

require_once __DIR__.'/license.php';

function kh_start_install(array $c):never {
    header('Cache-Control: no-store');
    session_name('KHINSTALL');
    session_set_cookie_params(['secure'=>true,'httponly'=>true,'samesite'=>'Strict','path'=>'/']);
    session_start();
    $_SESSION['csrf']??=bin2hex(random_bytes(32));
    kh_install($c);
}

function kh_next_step():never {
    header('Location: /index.php',true,303);
    exit;
}

function kh_field(string $key):string {
    return is_string($_POST[$key]??null)?trim($_POST[$key]):'';
}

function kh_database(array $c):PDO {
    $db=new PDO($c['dsn'],$c['db_user'],$c['db_password'],[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>5,
        PDO::ATTR_EMULATE_PREPARES=>false
    ]);
    $name=(string)$db->query('SELECT DATABASE()')->fetchColumn();
    $wp=(string)($c['wordpress']['dsn']??'');
    if($name===''||(preg_match('/dbname=([^;]+)/i',$wp,$m)&&strcasecmp($m[1],$name)===0))
        throw new DomainException('Укажите отдельную базу для CMS.');
    foreach($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table){
        if(!str_starts_with($table,'cms_'))throw new DomainException('В базе есть сторонние таблицы. Выберите отдельную базу CMS.');
    }
    return $db;
}

function kh_install(array $c):never {
    $file=CMS_ROOT.'/kh-install.php';
    $manual=setup_enabled($c);
    $error='';
    $key='';
    if(!empty($c['admin_hash'])||!empty($c['admin_user'])||file_exists(owner_file())||file_exists(CMS_ROOT.'/khconfig.php')){
        http_response_code(409);exit('Проверьте конфигурацию владельца. Повторная установка заблокирована.');
    }
    $customer=kh_customer();
    if($customer!==null){
        $host=(string)($_SERVER['HTTP_HOST']??'');
        $key=hash('sha256',json_encode($customer).$host);
    }elseif($manual)$key=$c['setup_key'];
    else{
        if(!is_file($file))kh_write_once($file,['code'=>bin2hex(random_bytes(20))]);
        if(is_file($file))$key=(require $file)['code']??'';
    }
    $ready=($customer===null||function_exists('openssl_verify'))&&strlen($key)>=32&&is_writable(CMS_ROOT)&&extension_loaded('pdo_mysql');
    if(($_SESSION['install_until']??0)<time())unset($_SESSION['install_proof'],$_SESSION['install_db']);
    $proof=hash('sha256',$key);
    $step=($ready&&hash_equals($proof,$_SESSION['install_proof']??''))?(isset($_SESSION['install_db'])?3:2):1;
    if($ready&&$_SERVER['REQUEST_METHOD']==='POST'){
        if(!hash_equals($_SESSION['csrf'],kh_field('csrf'))){http_response_code(403);exit('Обновите страницу.');}
        try{
            if(kh_field('back')==='db'){
                unset($_SESSION['install_db']);
                kh_next_step();
            }
            if((int)kh_field('step')!==$step)kh_next_step();
            if($step===1){
                if($customer!==null){
                    if(!kh_verify_license(kh_field('code'),$host,$customer))throw new DomainException('Ключ не соответствует этой сборке или домену. Вставьте полный ключ из TXT, выпущенного вместе с архивом для '.$customer['domain'].'.');
                }elseif(str_starts_with(kh_field('code'),'KH1.')){
                    throw new DomainException('На сервере установлена обычная сборка. Загрузите ZIP из генератора для этого домена и затем введите ключ из соответствующего TXT.');
                }elseif(!hash_equals($key,kh_field('code')))throw new DomainException('Код не подошёл. Скопируйте значение без кавычек.');
                session_regenerate_id(true);
                $_SESSION=['csrf'=>bin2hex(random_bytes(32)),'install_proof'=>$proof,'install_until'=>time()+1200];
            }elseif($step===2){
                if(kh_field('existing')==='1'&&!empty($c['dsn'])){
                    $data=['dsn'=>$c['dsn'],'db_user'=>$c['db_user']??'','db_password'=>$c['db_password']??''];
                }else{
                    $host=kh_field('host');$name=kh_field('db');$port=(int)kh_field('port');
                    if(!preg_match('/^[a-zA-Z0-9.-]+$/D',$host)||!preg_match('/^[a-zA-Z0-9_-]+$/D',$name)||$port<1||$port>65535||kh_field('login')==='')
                        throw new DomainException('Проверьте адрес сервера, порт, имя базы и пользователя.');
                    $data=['dsn'=>"mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",'db_user'=>kh_field('login'),'db_password'=>(string)($_POST['dbpass']??'')];
                }
                kh_database(array_replace($c,$data));
                $_SESSION['install_db']=$data;
            }else{
                $user=kh_field('user');$pass=(string)($_POST['password']??'');$title=kh_field('title');
                if(!preg_match('/^[a-zA-Z0-9._-]{3,48}$/D',$user)||strlen($pass)<14||strlen($pass)>72||str_contains($pass,"\0")||$pass!==($_POST['repeat']??'')||$title===''||strlen($title)>500)
                    throw new DomainException('Проверьте название, логин и совпадение паролей. Пароль должен занимать от 14 до 72 байт.');
                $data=array_replace($c,$_SESSION['install_db'],['admin_user'=>$user,'admin_hash'=>password_hash($pass,PASSWORD_DEFAULT)]);
                $db=kh_database($data);
                install_schema($db);
                $db->prepare("INSERT INTO cms_settings(name,value) VALUES ('title',?) ON DUPLICATE KEY UPDATE name=name")->execute([$title]);
                if($customer!==null)$data['license']=['id'=>$customer['id'],'domain'=>$customer['domain']];
                if(!kh_save($data))throw new DomainException('Не удалось записать khconfig.php. Проверьте права на папку и обновите страницу.');
                if($customer===null&&is_file($file))@unlink($file);
                $_SESSION=[];
                session_destroy();
                header('Location: /admin/',true,303);
                exit;
            }
            kh_next_step();
        }catch(DomainException $e){$error=$e->getMessage();}
        catch(Throwable $e){$error=$step===2?'Нет подключения. Проверьте параметры MySQL и доступ пользователя к базе.':'Не удалось завершить установку. Проверьте права на создание таблиц и запись файлов.';}
    }
    $steps=[1=>($customer===null?'Доступ':'Лицензия'),2=>'База данных',3=>'Владелец'];
    ?><!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Установка · KHAIB CMS</title><link rel="stylesheet" href="/assets/install.css?v=<?=esc(version())?>"><?=release_assets()?></head>
    <body><main><aside><b>KHAIB <span>CMS</span></b><p>Муниципальный портал</p><ol>
    <?php foreach($steps as $i=>$label):?><li <?=$i===$step?'aria-current="step"':''?>><span><?=$i<$step?'✓':'0'.$i?></span><?=$label?></li><?php endforeach;?>
    </ol></aside><section><small>УСТАНОВКА &nbsp; / &nbsp; <?=$step?> ИЗ 3</small>
    <?php if($error):?><p role="alert"><?=esc($error)?></p><?php endif;?>
    <form method="post" action="/index.php"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="step" value="<?=$step?>">
    <?php if(!$ready):?><h1>Проверка сервера</h1><p>Для установки нужны PHP 8.2+, OpenSSL, PDO MySQL и запись в корневую папку CMS.</p>
    <p><?=extension_loaded('pdo_mysql')?'✓ PDO MySQL':'Включите PDO MySQL'?></p><p><?=is_writable(CMS_ROOT)&&strlen($key)>=32?'✓ Запись доступна':'Проверьте права на запись и создание ключа'?></p><a href="/index.php">Проверить снова</a>
    <?php elseif($step===1):?><?php if($customer!==null):?>
    <h1>Активация KHAIB CMS</h1><p>Лицензия для <strong><?=esc($customer['domain'])?></strong></p>
    <p>Вставьте ключ из письма продавца. Укажите полный ключ из TXT, выпущенного для этой сборки, вместе с префиксом KH1.</p>
    <label>Лицензионный ключ<input name="code" type="password" maxlength="1024" autocomplete="off" required autofocus></label>
    <button>Активировать →</button>
    <?php else:?><h1>Добро пожаловать</h1><p>Подтвердите доступ к файлам сайта. Это защитит панель от регистрации посторонних.</p>
    <?php if($manual):?><p>Введите <code>setup_key</code> из действующей конфигурации.</p>
    <?php else:?><p>Через файловый менеджер хостинга или FileZilla откройте <code>kh-install.php</code> рядом с index.php. В браузере этот файл закрыт. Скопируйте значение <code>code</code> между кавычками.</p><?php endif;?>
    <p>Если у вас ключ KH1, сначала загрузите архив CMS, созданный генератором вместе с ключом.</p><label>Код установки<input name="code" type="password" autocomplete="off" required autofocus></label><button>Продолжить →</button>
    <?php endif;?>
    <?php elseif($step===2):?><h1>Подключение MySQL</h1><p>Используйте отдельную базу CMS. Таблицы создадутся автоматически на последнем шаге.</p>
    <?php if(!empty($c['dsn'])):?><button name="existing" value="1" formnovalidate>Проверить сохранённое подключение →</button><p>Или задайте новое подключение</p><?php endif;?>
    <div class="pair"><label>Сервер<input name="host" value="<?=esc(kh_field('host')?:'localhost')?>" required></label><label>Порт<input type="number" name="port" min="1" max="65535" value="<?=esc(kh_field('port')?:'3306')?>" required></label></div>
    <label>Имя базы<input name="db" value="<?=esc(kh_field('db'))?>" required></label><label>Пользователь базы<input name="login" value="<?=esc(kh_field('login'))?>" required></label><label>Пароль базы<input name="dbpass" type="password" autocomplete="off"></label><button>Проверить подключение →</button>
    <?php else:?><h1>Настройка портала</h1><p>Соединение установлено. Если название уже сохранено в базе, оно останется прежним.</p>
    <label>Название муниципалитета<input name="title" value="<?=esc(kh_field('title')?:settings()['title'])?>" required></label>
    <label>Логин владельца<input name="user" autocomplete="username" pattern="[A-Za-z0-9._\-]{3,48}" required></label>
    <label>Пароль · от 14 символов<input name="password" type="password" minlength="14" maxlength="72" autocomplete="new-password" required></label>
    <label>Повторите пароль<input name="repeat" type="password" autocomplete="new-password" required></label>
    <button>Установить KHAIB CMS</button><button class="back" name="back" value="db" formnovalidate>Изменить подключение</button>
    <?php endif;?></form></section></main></body></html><?php exit;
}
