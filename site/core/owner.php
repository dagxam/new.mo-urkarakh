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

function create_owner(array $config,string $key,string $user,string $password): bool {
    if(!function_exists('link')||!setup_enabled($config)||!hash_equals($config['setup_key'],$key)
        ||!preg_match('/^[a-zA-Z0-9._-]{3,48}$/D',$user)
        ||strlen($password)<14||strlen($password)>72||str_contains($password,"\0"))return false;
    $data=['admin_user'=>$user,'admin_hash'=>password_hash($password,PASSWORD_DEFAULT)];
    $code="<?php\nreturn ".var_export($data,true).";\n";
    $target=owner_file();
    $temp=$target.'.'.bin2hex(random_bytes(16)).'.php';
    $mask=umask(0077);
    try{
        // A hard link publishes a complete file and cannot replace an existing owner.
        return @file_put_contents($temp,$code,LOCK_EX)===strlen($code) && @link($temp,$target);
    }finally{
        umask($mask);
        if(is_file($temp))@unlink($temp);
    }
}
