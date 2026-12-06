<?php
declare(strict_types=1);
require __DIR__.'/core/bootstrap.php';
$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT);
$r=$id?rows('SELECT * FROM cms_media WHERE id=?',[$id])[0]??null:null;
if(!$r||!isset(media_types()[$r['mime']])||!preg_match('/^[a-f0-9]{48}\.(jpg|png|gif|webp|pdf)$/D',$r['storage_name'])){http_response_code(404);exit;}
$root=realpath(media_root());$path=$root?realpath($root.'/'.$r['storage_name']):false;
if(!$path||dirname($path)!==$root||!is_file($path)||is_link($root.'/'.$r['storage_name'])){http_response_code(404);exit;}
header('Content-Type: '.$r['mime']);header('Content-Length: '.filesize($path));header('Cache-Control: public, max-age=86400');
header('Content-Disposition: '.($r['mime']==='application/pdf'?'attachment':'inline').'; filename="'.$r['storage_name'].'"');
readfile($path);
