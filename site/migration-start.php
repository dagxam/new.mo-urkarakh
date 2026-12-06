<?php
declare(strict_types=1);
// Temporary, proof-of-FTP-control migration endpoint. Only HTTPS POST; no public installer.
ini_set('display_errors','0');
header('Cache-Control: no-store, private');
header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
function result(array $data,int $status=200):never{http_response_code($status);echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);exit;}
if($_SERVER['REQUEST_METHOD']!=='POST'||strtolower((string)($_SERVER['HTTP_HOST']??''))!=='new.mo-urkarakh.ru'||empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off')result(['error'=>'not_found'],404);
$nonce=(string)($_POST['nonce']??'');$token=(string)($_POST['token']??'');
if(!preg_match('/^[a-f0-9]{32}$/D',$nonce)||!preg_match('/^[a-f0-9]{64}$/D',$token))result(['error'=>'not_found'],404);
$marker=__DIR__.'/.khaib-migrate-'.$nonce;
if(is_link($marker)||!is_file($marker)||time()-filemtime($marker)>1200||!hash_equals(trim((string)file_get_contents($marker)),hash('sha256',$token)))result(['error'=>'not_found'],404);
define('KHAIB_AUTHORIZED_MIGRATION',true);
require __DIR__.'/core/wordpress.php';
function open_db(string $dsn,string $user,string $password):PDO{
    return new PDO($dsn,$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>8]);
}
function literal_value(string $text,string $key):string{
    // Only accept static single-quoted definitions; never include/execute old wp-config.php.
    $pattern="/define\s*\(\s*'".preg_quote($key,'/')."'\s*,\s*'([^'\\\\\r\n]*)'\s*\)\s*;/";
    if(!preg_match($pattern,$text,$m))throw new RuntimeException('source_config_format');
    return $m[1];
}
function provision():array{
    $file=dirname(CMS_ROOT).'/'.basename(CMS_ROOT).'.config.php';
    if(is_link($file))throw new RuntimeException('private_config_symlink');
    if(is_file($file)){
        [$p,$pre,$old]=source();$d=db();if(!$d)throw new RuntimeException('target_connection_failed');target_guard($p,$d);
        if($p->query('SELECT DATABASE()')->fetchColumn()!=='mourkarakh05'||$d->query('SELECT DATABASE()')->fetchColumn()!=='urkarakh')throw new RuntimeException('unexpected_database');
        install_schema($d);return ['configuration'=>'already_present','target'=>'urkarakh'];
    }
    $oldRoot=realpath(dirname(CMS_ROOT).'/mo-urkarakh.ru');
    if(!$oldRoot||$oldRoot===CMS_ROOT||!is_readable($oldRoot.'/wp-config.php'))throw new RuntimeException('source_config_not_readable');
    $raw=file_get_contents($oldRoot.'/wp-config.php');if($raw===false)throw new RuntimeException('source_config_not_readable');
    $name=literal_value($raw,'DB_NAME');$user=literal_value($raw,'DB_USER');$password=literal_value($raw,'DB_PASSWORD');$host=literal_value($raw,'DB_HOST');
    if($name!=='mourkarakh05'||$host!=='localhost'||!preg_match('/\$table_prefix\s*=\s*\'([A-Za-z0-9_]+)\'\s*;/',$raw,$m)||$m[1]!=='urkar')throw new RuntimeException('unexpected_source_identity');
    $src='mysql:host=localhost;dbname=mourkarakh05;charset=utf8mb4';
    try{$p=open_db($src,$user,$password);$p->exec('SET SESSION TRANSACTION READ ONLY');$p->query('SELECT ID FROM urkarposts LIMIT 1');}catch(Throwable $e){throw new RuntimeException('source_connection_failed');}
    // Owner confirmed that the new DB user currently uses the same password.
    $dsn='mysql:host=185.9.147.250;port=3312;dbname=urkarakh;charset=utf8mb4';
    try{$d=open_db($dsn,'dagxam2025',$password);}catch(Throwable $e){throw new RuntimeException('target_connection_failed');}
    target_guard($p,$d);if($d->query('SELECT DATABASE()')->fetchColumn()!=='urkarakh')throw new RuntimeException('unexpected_target_identity');
    $names=$d->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach($names as $n)if(!str_starts_with($n,'cms_'))throw new RuntimeException('target_contains_unrelated_tables');
    $config=['dsn'=>$dsn,'db_user'=>'dagxam2025','db_password'=>$password,'admin_user'=>'','admin_hash'=>'','wordpress'=>['dsn'=>$src,'user'=>$user,'password'=>$password,'prefix'=>'urkar','uploads'=>$oldRoot.'/wp-content/uploads']];
    $oldMask=umask(0077);$h=@fopen($file,'xb');umask($oldMask);
    if(!$h)throw new RuntimeException('private_config_write_failed');
    $payload="<?php\nreturn ".var_export($config,true).";\n";
    $ok=chmod($file,0600)&&fwrite($h,$payload)===strlen($payload);fclose($h);
    if(!$ok){@unlink($file);throw new RuntimeException('private_config_write_failed');}
    install_schema($d);
    return ['configuration'=>'created','target'=>'urkarakh','admin'=>'not_configured'];
}
try{
    $mode=(string)($_POST['mode']??'');
    if($mode==='bootstrap')result(provision());
    [$p,$pre,$c]=source();$d=db();if(!$d)throw new RuntimeException('target_connection_failed');target_guard($p,$d);
    if($p->query('SELECT DATABASE()')->fetchColumn()!=='mourkarakh05'||$d->query('SELECT DATABASE()')->fetchColumn()!=='urkarakh'||$pre!=='urkar')throw new RuntimeException('unexpected_database');
    if($mode==='inventory'){
        $counts=fetch_rows($p,"SELECT post_type,post_status,COUNT(*) AS total FROM urkarposts GROUP BY post_type,post_status ORDER BY post_type,post_status");
        result(['source'=>$counts,'menus'=>menu_inventory($p,$pre)]);
    }
    if($mode==='content'){
        result(content_batch($p,$d,$pre,max(0,(int)($_POST['after']??0)),100));
    }
    if($mode==='verify'){
        $old=fetch_rows($p,"SELECT post_type,post_status,COUNT(*) AS total FROM urkarposts WHERE post_type IN ('post','page') AND post_status IN ('publish','draft','pending','private','future') GROUP BY post_type,post_status");
        $new=fetch_rows($d,"SELECT kind,status,COUNT(*) AS total FROM cms_content WHERE wp_id IS NOT NULL GROUP BY kind,status");
        result(['source'=>$old,'target'=>$new,'scope'=>'news_pages_only']);
    }
    result(['error'=>'invalid_mode'],400);
}catch(Throwable $e){$safe=['source_config_format','source_config_not_readable','unexpected_source_identity','source_connection_failed','target_connection_failed','unexpected_target_identity','target_contains_unrelated_tables','private_config_write_failed','private_config_symlink','unexpected_database'];result(['error'=>in_array($e->getMessage(),$safe,true)?$e->getMessage():'migration_failed'],409);}
