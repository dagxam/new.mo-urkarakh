<?php
declare(strict_types=1);

function owner_file(): string {
    return dirname(CMS_ROOT).'/'.basename(CMS_ROOT).'.owner.php';
}

function owner_config(array $config): array {
    if(!empty($config['admin_hash']) || !empty($config['admin_user']))return $config;
    $path=owner_file();
    if(is_file($path)){
        $owner=require $path;
        if(is_array($owner))return array_replace($config,$owner);
    }
    return $config;
}

function setup_enabled(array $config): bool {
    return empty($config['admin_hash']) && empty($config['admin_user'])
        && !file_exists(owner_file()) && is_string($config['setup_key']??null)
        && strlen(trim($config['setup_key']))>=32;
}


function kh_write_once(string $target,array $data):bool {
    if(file_exists($target)||is_link($target))return false;
    $code="<?php\nif (!defined('CMS_ROOT')) { http_response_code(404); exit; }\nreturn ".var_export($data,true).";\n";
    $tmp=dirname($target).'/kh-tmp-'.bin2hex(random_bytes(16)).'.php';
    $mask=umask(0077);
    try {
        if(@file_put_contents($tmp,$code,LOCK_EX)!==strlen($code))return false;
        // Serialize publication even on shared hosts with link() disabled.
        $lock=@fopen(__FILE__,'rb');
        if(!$lock||!flock($lock,LOCK_EX))return false;
        clearstatcache(true,$target);
        return !file_exists($target)&&!is_link($target)&&@rename($tmp,$target);
    } finally {
        if(isset($lock)&&is_resource($lock))fclose($lock);
        umask($mask);
        if(is_file($tmp))@unlink($tmp);
    }
}

function kh_save(array $data):bool {
    unset($data['setup_key']);
    return kh_write_once(CMS_ROOT.'/khconfig.php',$data);
}
