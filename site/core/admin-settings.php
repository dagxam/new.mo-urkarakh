<?php
declare(strict_types=1);

function admin_settings_pages(bool $owner): array {
    $pages=[
        'appearance'=>['Оформление и реквизиты','Название района, города или поселения, два логотипа, контакты и шаблон.','01'],
        'publication'=>['Главная и разделы','Вид карточек администрации, блоки главной, официальные разделы и приёмная.','02'],
        'menu'=>['Главное меню','Названия, ссылки, вложенность и порядок карточек на главной.','03'],
        'media'=>['Медиатека','Загрузка изображений для логотипов и файлов для материалов.','04'],
    ];
    if($owner){
        $pages['templates']=['Редактор шаблонов','Шаблоны страниц, новостей и карточек.','05'];
        $pages['users']=['Пользователи','Учётные записи и роли сотрудников CMS.','06'];
    }
    return $pages;
}

function admin_settings_hub(bool $owner): string {
    $out='<div class="settings-intro"><p class="settings-kicker">Управление сайтом</p><h1>Настройки</h1><p>Оформление, главная и меню в одном месте.</p></div><ul class="settings-grid">';
    foreach(admin_settings_pages($owner) as $key=>[$title,$detail,$number]){
        $out.='<li><a class="settings-tile" href="?view='.esc($key).'"><span class="settings-index" aria-hidden="true">'.esc($number).'</span><span><strong>'.esc($title).'</strong><small>'.esc($detail).'</small></span><span class="settings-arrow" aria-hidden="true">→</span></a></li>';
    }
    return $out.'</ul>';
}
