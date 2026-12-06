<?php
// Copy OUTSIDE the public document root as <document-root-directory-name>.config.php.
// Never commit or deploy a real configuration. Generate admin_hash locally using password_hash().
return [
    'dsn'=>'mysql:host=localhost;dbname=NEW_DATABASE;charset=utf8mb4',
    'db_user'=>'NEW_DATABASE_USER',
    'db_password'=>'REPLACE_LOCALLY',
    'admin_user'=>'REPLACE_LOCALLY',
    'admin_hash'=>'REPLACE_WITH_PASSWORD_HASH'
];
