<?php
// Copy OUTSIDE the public document root as <document-root-directory-name>.config.php.
// Never commit or deploy a real configuration. Generate admin_hash locally using password_hash().
return [
    'dsn'=>'mysql:host=localhost;dbname=NEW_DATABASE;charset=utf8mb4',
    'db_user'=>'NEW_DATABASE_USER',
    'db_password'=>'REPLACE_LOCALLY',
    'admin_user'=>'REPLACE_LOCALLY',
    'admin_hash'=>'REPLACE_WITH_PASSWORD_HASH',
    'wordpress'=>[
        'dsn'=>'mysql:unix_socket=/var/lib/mysql/mysql.sock;dbname=mourkarakh05;charset=utf8mb4',
        'user'=>'READ_ONLY_WORDPRESS_USER',
        'password'=>'REPLACE_LOCALLY',
        'prefix'=>'urkar',
        'uploads'=>'/absolute/path/to/old/wp-content/uploads',
        'archive_dir'=>'/absolute/private/non-web-accessible/wordpress-media'
    ]
];
