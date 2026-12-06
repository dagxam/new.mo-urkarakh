<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/bootstrap.php';
require __DIR__.'/schema.php';
function source():array{
    $c=cfg()['wordpress']??[];
    foreach(['dsn','user','password','prefix'] as $k)if(!isset($c[$k])||!is_string($c[$k]))throw new RuntimeException('Configure source outside document root.');
    if(!preg_match('/^[A-Za-z0-9_]+$/D',$c['prefix']))throw new RuntimeException('Invalid prefix');
    $p=new PDO($c['dsn'],$c['user'],$c['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $p->exec('SET SESSION TRANSACTION READ ONLY');return [$p,$c['prefix'],$c];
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
try{
    $cmd=$argv[1]??'help';if(!in_array($cmd,['inventory','archive','content'],true)){echo "Commands: inventory | archive TABLE AFTER LIMIT | content AFTER LIMIT\n";exit($cmd==='help'?0:1);}
    [$p,$pre,$c]=source();
    if($cmd==='inventory')$r=inventory($p,$pre,$c);
    else{$d=db();if(!$d)throw new RuntimeException('Target DB unavailable');target_guard($p,$d);install_schema($d);
        $r=$cmd==='archive'?archive_batch($p,$d,$pre,$argv[2]??'',max(0,(int)($argv[3]??0)),max(1,min(500,(int)($argv[4]??100)))):content_batch($p,$d,$pre,max(0,(int)($argv[2]??0)),max(1,min(500,(int)($argv[3]??100))));}
    echo json_encode($r,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,($e instanceof PDOException?'Database error: check configuration and permissions.':$e->getMessage()).PHP_EOL);exit(1);}
