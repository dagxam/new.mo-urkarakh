<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/schema.php';
function source():array{
    $c=cfg()['wordpress']??[];
    foreach(['dsn','user','password','prefix'] as $k)if(!isset($c[$k])||!is_string($c[$k]))throw new RuntimeException('Configure source outside document root.');
    if(!preg_match('/^[A-Za-z0-9_]+$/D',$c['prefix']))throw new RuntimeException('Invalid prefix');
    $p=new PDO($c['dsn'],$c['user'],$c['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    // MariaDB 5.5 does not implement SET SESSION TRANSACTION READ ONLY.
    // Enforce least privilege on every server version, rather than silently
    // weakening source protection when a transaction feature is unavailable.
    $grants=$p->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
    if(!$grants)throw new RuntimeException('Source grants unavailable');
    foreach($grants as $grant){
        if(!preg_match('/^GRANT\s+(.+?)\s+ON\s+/i',$grant,$m)||preg_match('/\bWITH\s+GRANT\s+OPTION\b/i',$grant))
            throw new RuntimeException('Source requires a dedicated SELECT-only account');
        foreach(explode(',',$m[1]) as $privilege)
            if(!in_array(strtoupper(trim($privilege)),['SELECT','USAGE'],true))
                throw new RuntimeException('Source requires a dedicated SELECT-only account');
    }
    $p->query("SELECT ID FROM {$c['prefix']}posts LIMIT 1");
    return [$p,$c['prefix'],$c];
}
function fetch_rows(PDO $p,string $sql,array $a=[]):array{$s=$p->prepare($sql);$s->execute($a);return $s->fetchAll();}
function media_path(string $s):?string{
    if($s===''||str_starts_with($s,'/')||str_contains($s,'\\')||preg_match('/[\x00-\x1f]/',$s))return null;
    foreach(explode('/',$s) as $part)if($part===''||str_starts_with($part,'.'))return null;return $s;
}
function inventory(PDO $p,string $pre,array $c):array{
    $r=['posts'=>fetch_rows($p,"SELECT post_type,post_status,COUNT(*) AS total FROM {$pre}posts GROUP BY post_type,post_status"),'taxonomies'=>fetch_rows($p,"SELECT taxonomy,COUNT(*) AS total FROM {$pre}term_taxonomy GROUP BY taxonomy"),'relationships'=>fetch_rows($p,"SELECT COUNT(*) AS total FROM {$pre}term_relationships"),'tables'=>fetch_rows($p,'SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,?)=? ORDER BY TABLE_NAME',[strlen($pre),$pre]),'media'=>['available'=>false,'files'=>0,'bytes'=>0,'missing_attachments'=>0,'unsafe_paths'=>0]];
    if(!empty($c['uploads'])&&($root=realpath($c['uploads']))!==false&&is_dir($root)){
        $r['media']['available']=true;
        foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $f){if($f->isFile()&&!$f->isLink()){$r['media']['files']++;$r['media']['bytes']+=$f->getSize();}}
        $q=$p->query("SELECT meta_value FROM {$pre}postmeta WHERE meta_key='_wp_attached_file'");
        while(($v=$q->fetchColumn())!==false){$rel=media_path((string)$v);if($rel===null){$r['media']['unsafe_paths']++;continue;}$f=realpath($root.'/'.$rel);if($f===false||!str_starts_with($f,$root.DIRECTORY_SEPARATOR)||!is_file($f))$r['media']['missing_attachments']++;}
    }return $r;
}
function target_guard(PDO $p,PDO $d):void{
    $a=$p->query('SELECT DATABASE()')->fetchColumn();$b=$d->query('SELECT DATABASE()')->fetchColumn();
    if(!$a||!$b||strcasecmp($a,$b)===0)throw new RuntimeException('Target must be a separate database with a different name.');
}
function archive_batch(PDO $p,PDO $d,string $pre,string $table,int $after,int $limit):array{
    $keys=['posts'=>'ID','postmeta'=>'meta_id','terms'=>'term_id','term_taxonomy'=>'term_taxonomy_id','termmeta'=>'meta_id'];
    if(!isset($keys[$table]))throw new RuntimeException('Unsupported table');
    $key=$keys[$table];$rows=fetch_rows($p,"SELECT * FROM {$pre}{$table} WHERE $key>? ORDER BY $key LIMIT $limit",[$after]);
    $d->exec("CREATE TABLE IF NOT EXISTS cms_wp_archive (source_table VARCHAR(64) NOT NULL,source_id BIGINT UNSIGNED NOT NULL,payload LONGTEXT NOT NULL,PRIMARY KEY(source_table,source_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $s=$d->prepare('INSERT INTO cms_wp_archive(source_table,source_id,payload) VALUES(?,?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)');
    $d->beginTransaction();try{foreach($rows as $r)$s->execute([$table,$r[$key],json_encode($r,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE)]);$d->commit();}catch(Throwable $e){$d->rollBack();throw $e;}
    return ['table'=>$table,'processed'=>count($rows),'next_after'=>$rows?(int)end($rows)[$key]:$after,'complete'=>count($rows)<$limit];
}
function content_batch(PDO $p,PDO $d,string $pre,int $after,int $limit):array{
    $rows=fetch_rows($p,"SELECT ID,post_type,post_status,post_name,post_title,post_excerpt,post_content,post_date FROM {$pre}posts WHERE ID>? AND post_type IN ('post','page') AND post_status IN ('publish','draft','pending','private','future') ORDER BY ID LIMIT $limit",[$after]);
    $photo=$p->prepare("SELECT a.meta_value FROM {$pre}postmeta t JOIN {$pre}postmeta a ON a.post_id=CAST(t.meta_value AS UNSIGNED) AND a.meta_key='_wp_attached_file' WHERE t.post_id=? AND t.meta_key='_thumbnail_id' ORDER BY a.meta_id LIMIT 1");
    $exists=$d->prepare('SELECT id FROM cms_content WHERE wp_id=?');
    $insert=$d->prepare('INSERT INTO cms_content(wp_id,kind,slug,title,excerpt,body,image,status,published_at) VALUES(?,?,?,?,?,?,?,?,?)');
    $map=$d->prepare("INSERT INTO cms_migration_map(source_type,source_id,target_id,source_url) VALUES('post',?,?,?) ON DUPLICATE KEY UPDATE target_id=VALUES(target_id),source_url=VALUES(source_url)");
    $n=0;$skip=0;$d->beginTransaction();
    try{foreach($rows as $r){$id=(int)$r['ID'];$exists->execute([$id]);if($exists->fetchColumn()!==false){$skip++;continue;}
        $photo->execute([$id]);$rel=media_path((string)$photo->fetchColumn());$url=$rel?'/wp-content/uploads/'.implode('/',array_map('rawurlencode',explode('/',$rel))):'';
        $date=$r['post_date'];if(!preg_match('/^[1-9]\d{3}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$date))$date='1970-01-01 00:00:00';
        $insert->execute([$id,$r['post_type']==='post'?'news':'page','wp-'.$id,$r['post_title'],$r['post_excerpt'],$r['post_content'],$url,$r['post_status']==='publish'?'published':'draft',$date]);
        $map->execute([$id,$d->lastInsertId(),$r['post_name']]);$n++;
    }$d->commit();}catch(Throwable $e){$d->rollBack();throw $e;}
    return ['inserted'=>$n,'already_present'=>$skip,'next_after'=>$rows?(int)end($rows)['ID']:$after,'complete'=>count($rows)<$limit];
}

function relation_batch(PDO $p,PDO $d,string $pre,int $object,int $taxonomy,int $limit):array{
    $rows=fetch_rows($p,"SELECT * FROM {$pre}term_relationships WHERE object_id>? OR (object_id=? AND term_taxonomy_id>?) ORDER BY object_id,term_taxonomy_id LIMIT $limit",[$object,$object,$taxonomy]);
    $d->exec("CREATE TABLE IF NOT EXISTS cms_wp_relationships (object_id BIGINT UNSIGNED NOT NULL,term_taxonomy_id BIGINT UNSIGNED NOT NULL,term_order INT NOT NULL,PRIMARY KEY(object_id,term_taxonomy_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $q=$d->prepare('INSERT INTO cms_wp_relationships(object_id,term_taxonomy_id,term_order) VALUES(?,?,?) ON DUPLICATE KEY UPDATE term_order=VALUES(term_order)');
    $d->beginTransaction();try{foreach($rows as $r)$q->execute([$r['object_id'],$r['term_taxonomy_id'],$r['term_order']]);$d->commit();}catch(Throwable $e){$d->rollBack();throw $e;}
    $last=$rows?end($rows):['object_id'=>$object,'term_taxonomy_id'=>$taxonomy];
    return ['processed'=>count($rows),'next_object'=>(int)$last['object_id'],'next_taxonomy'=>(int)$last['term_taxonomy_id'],'complete'=>count($rows)<$limit];
}
function menu_inventory(PDO $p,string $pre):array{
    return fetch_rows($p,"SELECT t.term_id,t.name,t.slug,tt.term_taxonomy_id,COUNT(r.object_id) AS items FROM {$pre}terms t JOIN {$pre}term_taxonomy tt ON tt.term_id=t.term_id LEFT JOIN {$pre}term_relationships r ON r.term_taxonomy_id=tt.term_taxonomy_id WHERE tt.taxonomy='nav_menu' GROUP BY t.term_id,t.name,t.slug,tt.term_taxonomy_id ORDER BY t.term_id");
}
function private_media(PDO $p,array $c):array{
    $src=realpath((string)($c['uploads']??''));$dst=realpath((string)($c['archive_dir']??''));
    if(empty($c['uploads'])||empty($c['archive_dir'])||!$src||!$dst||!is_dir($src)||!is_dir($dst))throw new RuntimeException('Configure existing private archive directory and source uploads directory.');
    foreach([$src,CMS_ROOT] as $root)if($dst===$root||str_starts_with($dst,$root.'/')||str_starts_with($root,$dst.'/'))throw new RuntimeException('Archive directory must be separate from source and public root.');
    $root=realpath($dst);$result=['copied'=>0,'verified_existing'=>0,'bytes'=>0,'conflicts'=>0,'skipped'=>0,'errors'=>0,'source_files'=>0];
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src,FilesystemIterator::SKIP_DOTS));
    foreach($it as $entry){
        if($entry->isLink()||!$entry->isFile()){$result['skipped']++;continue;}
        $path=$entry->getPathname();$rel=substr($path,strlen($src)+1);$result['source_files']++;
        if(media_path($rel)===null){$result['skipped']++;continue;}
        $dir=$root;$parts=explode('/',$rel);$name=array_pop($parts);$ok=true;
        foreach($parts as $part){$dir.='/'.$part;if(is_link($dir)||(!is_dir($dir)&&!mkdir($dir,0700))){$ok=false;break;}if(realpath($dir)!==$dir){$ok=false;break;}}
        if(!$ok){$result['errors']++;continue;}
        $target=$dir.'/'.$name;$hash=hash_file('sha256',$path);if($hash===false){$result['errors']++;continue;}
        if(is_link($target)){$result['conflicts']++;continue;}
        if(file_exists($target)){if(is_file($target)&&hash_file('sha256',$target)===$hash)$result['verified_existing']++;else $result['conflicts']++;continue;}
        $in=fopen($path,'rb');$out=fopen($target,'xb');if(!$in||!$out){if(is_resource($in))fclose($in);if(is_resource($out)){fclose($out);unlink($target);}$result['errors']++;continue;}
        chmod($target,0600);$bytes=stream_copy_to_stream($in,$out);fclose($in);fclose($out);
        if($bytes===false||hash_file('sha256',$target)!==$hash||hash_file('sha256',$path)!==$hash){unlink($target);$result['errors']++;continue;}
        $result['copied']++;$result['bytes']+=$bytes;
    }return $result;
}

if(PHP_SAPI!=='cli')return;
try{
    $cmd=$argv[1]??'help';if(!in_array($cmd,['inventory','archive','content','relationships','menus','media-archive'],true)){echo "Commands: inventory | menus | archive TABLE AFTER LIMIT | relationships OBJECT TAXONOMY LIMIT | content AFTER LIMIT | media-archive\n";exit($cmd==='help'?0:1);}
    [$p,$pre,$c]=source();
    if($cmd==='inventory')$r=inventory($p,$pre,$c);
    elseif($cmd==='menus')$r=menu_inventory($p,$pre);
    elseif($cmd==='media-archive')$r=private_media($p,$c);
    else{$d=db();if(!$d)throw new RuntimeException('Target DB unavailable');target_guard($p,$d);install_schema($d);
        if($cmd==='relationships')$r=relation_batch($p,$d,$pre,max(0,(int)($argv[2]??0)),max(0,(int)($argv[3]??0)),max(1,min(500,(int)($argv[4]??100))));
        else $r=$cmd==='archive'?archive_batch($p,$d,$pre,$argv[2]??'',max(0,(int)($argv[3]??0)),max(1,min(500,(int)($argv[4]??100)))):content_batch($p,$d,$pre,max(0,(int)($argv[2]??0)),max(1,min(500,(int)($argv[3]??100))));}
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,($e instanceof PDOException?'Database error: check configuration and permissions.':$e->getMessage()).PHP_EOL);exit(1);}
