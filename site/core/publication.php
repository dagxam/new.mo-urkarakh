<?php
declare(strict_types=1);

function publication_sections(): array {
    return [
        'authority'=>['Об администрации', 'Полномочия, структура, руководство и подведомственные организации.'],
        'acts'=>['Муниципальные правовые акты', 'Опубликованные акты, проекты и сведения об их изменениях.'],
        'budget'=>['Бюджет и отчётность', 'Бюджет муниципального образования, исполнение бюджета и отчёты.'],
        'purchases'=>['Закупки', 'Информация о закупках и ссылки на официальные публикации.'],
        'services'=>['Муниципальные услуги', 'Перечни услуг, регламенты и способы их получения.'],
        'hearings'=>['Публичные слушания и обсуждения', 'Объявления, материалы и результаты обсуждений.'],
        'staffing'=>['Вакансии и кадровое обеспечение', 'Вакансии, условия поступления на службу и контакты.'],
        'integrity'=>['Противодействие коррупции', 'Документы, меры и официальные каналы связи.'],
        'contacts'=>['Контакты и личный приём', 'Адреса, телефоны, режим работы и график приёма.'],
        'appeals'=>['Обращения граждан', 'Порядок рассмотрения и официальный канал подачи обращения.'],
        'reception'=>['Подать электронное обращение', 'Ссылка на подтверждённую электронную приёмную с идентификацией.'],
    ];
}

function publication_link(string $key, string $url): string {
    if(strlen($url)>2048 || preg_match('/[\x00-\x20\\\\]/',$url))return '';
    $url=urlsafe($url);
    if($key==='reception'&&(!str_starts_with($url,'https://')||parse_url($url,PHP_URL_USER)!==null))return '';
    return $url;
}

function publication_settings(): array {
    $out=['news_count'=>3,'show_head'=>true,'show_quick'=>true,'show_resources'=>true,'links'=>[]];
    $r=rows("SELECT value FROM cms_settings WHERE name='publication'")[0]??null;
    $raw=json_decode((string)($r['value']??''),true);
    if(!is_array($raw))return $out;
    $out['news_count']=max(1,min(12,(int)($raw['news_count']??3)));
    foreach(['show_head','show_quick','show_resources'] as $key)$out[$key]=($raw[$key]??true)!==false;
    foreach(publication_sections() as $key=>$_){
        $value=$raw['links'][$key]??null;
        if(is_string($value)&&($url=publication_link($key,$value))!=='')$out['links'][$key]=$url;
    }
    return $out;
}

function publication_cards(array $links, bool $standalone=false): string {
    $heading=$standalone?'h2':'h3';$out='';
    foreach(publication_sections() as $key=>[$title,$detail]){
        $url=$links[$key]??'';
        $url=publication_link($key,$url);
        if($url==='')continue;
        $out.='<article class="official-card"><'.$heading.'><a href="'.esc($url).'">'.esc($title).'</a></'.$heading.'><p>'.esc($detail).'</p></article>';
    }
    return $out;
}

function publication_directory(array $links): string {
    $cards=publication_cards($links,true);
    return '<section class="panel official-directory"><h1>Сведения о деятельности администрации</h1>'
        .($cards===''?'<p>На тестовом сайте сведения пока не опубликованы.</p>':'<div class="official-grid">'.$cards.'</div>')
        .'</section>';
}
