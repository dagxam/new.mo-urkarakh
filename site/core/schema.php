<?php
declare(strict_types=1);
function install_schema(PDO $db):void {
    $ddl=[
      "CREATE TABLE IF NOT EXISTS cms_settings (name VARCHAR(100) PRIMARY KEY,value TEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "CREATE TABLE IF NOT EXISTS cms_content (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,wp_id BIGINT UNSIGNED NULL UNIQUE,kind ENUM('news','page','document') NOT NULL,slug VARCHAR(190) NOT NULL UNIQUE,title VARCHAR(500) NOT NULL,excerpt TEXT NOT NULL,body MEDIUMTEXT NOT NULL,image VARCHAR(2048) NOT NULL,status ENUM('draft','published') NOT NULL DEFAULT 'draft',published_at DATETIME NOT NULL,INDEX idx_public(kind,status,published_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "CREATE TABLE IF NOT EXISTS cms_menu (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,wp_id BIGINT UNSIGNED NULL UNIQUE,parent_id BIGINT UNSIGNED NULL,label VARCHAR(500) NOT NULL,url VARCHAR(2048) NOT NULL,sort_order INT NOT NULL DEFAULT 0,INDEX idx_parent(parent_id,sort_order)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
      "CREATE TABLE IF NOT EXISTS cms_migration_map (source_type VARCHAR(50) NOT NULL,source_id BIGINT UNSIGNED NOT NULL,target_id BIGINT UNSIGNED NULL,source_url TEXT,PRIMARY KEY(source_type,source_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    ];foreach($ddl as $sql)$db->exec($sql);
}
