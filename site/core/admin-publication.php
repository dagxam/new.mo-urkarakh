<?php
declare(strict_types=1);

function publication_admin_save(): void {
    if(!can_admin())throw new RuntimeException('Недостаточно прав.');
    $count=filter_var(field('news_count'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>12]]);
    if($count===false)throw new RuntimeException('Количество новостей: от 1 до 12.');
    $old=null;
    if(!isset($_POST['quick_style'])||!isset($_POST['quick_title']))$old=publication_settings();
    $style=$old!==null&&!isset($_POST['quick_style'])?$old['quick_style']:field('quick_style');
    $title=$old!==null&&!isset($_POST['quick_title'])?$old['quick_title']:field('quick_title');
    if(!isset(municipal_card_styles()[$style])||$title===''||strlen($title)>240)throw new RuntimeException('Проверьте заголовок и вид карточек.');
    $data=['news_count'=>$count,'quick_style'=>$style,'quick_title'=>$title,'links'=>[]];
    foreach(['show_head','show_quick','show_resources'] as $key)$data[$key]=field($key)==='1';
    foreach(publication_sections() as $key=>[$title]){
        $value=field('publication_'.$key);
        if($value==='')continue;
        $url=publication_link($key,$value);
        if($url==='')throw new RuntimeException('Проверьте адрес раздела «'.$title.'».');
        $data['links'][$key]=$url;
    }
    exec_sql("INSERT INTO cms_settings(name,value) VALUES ('publication',?) ON DUPLICATE KEY UPDATE value=VALUES(value)",[json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
    audit_event('publication_save','site');
}

function publication_admin_view(): void {
    if(!can_admin()){echo '<p>Недостаточно прав.</p>';return;}
    $s=publication_settings();
    echo '<h1>Главная и официальные разделы</h1><p>Заполнено: '.count($s['links']).' из '.count(publication_sections()).'. Заполняйте после проверки содержания; наличие ссылки не подтверждает полноту сведений.</p>';
    $missing=array_diff_key(publication_sections(),$s['links']);
    if($missing){
        echo '<details class="publication-missing"><summary>Без ссылки ('.count($missing).')</summary><ul>';
        foreach($missing as [$label])echo '<li>'.esc($label).'</li>';
        echo '</ul></details>';
    }
    echo '<p><a href="/index.php?view=official">Открыть публичный раздел</a></p><form method="post">'.csrf_input().'<input type="hidden" name="action" value="publication_save"><fieldset><legend>Блоки главной страницы</legend>';
    echo '<label>Количество новостей<input name="news_count" type="number" min="1" max="12" required value="'.(int)$s['news_count'].'"></label>';
    foreach(['show_head'=>'Глава района','show_quick'=>'Разделы администрации','show_resources'=>'Ссылки на официальные ресурсы'] as $key=>$label){
        echo '<label><input type="checkbox" name="'.$key.'" value="1"'.($s[$key]?' checked':'').'> '.esc($label).'</label>';
    }
    input('Заголовок блока разделов','quick_title',$s['quick_title']);
    echo '<fieldset class="card-style-control"><legend>Вид карточек разделов администрации</legend><div class="card-style-options">';
    foreach(municipal_card_styles() as $key=>[$label,$detail]){
        echo '<label class="card-style-option card-style-'.esc($key).'"><input type="radio" name="quick_style" value="'.esc($key).'"'.($s['quick_style']===$key?' checked':'').' required><span><strong>'.esc($label).'</strong><small>'.esc($detail).'</small><span class="card-style-example" aria-hidden="true">01&nbsp; Раздел →</span></span></label>';
    }
    echo '</div><p>Названия, порядок и ссылки карточек берутся из <a href="?view=menu">главного меню</a>. Подразделы остаются в меню.</p></fieldset>';
    echo '</fieldset><fieldset><legend>Официальные разделы</legend><p>Укажите адрес опубликованной страницы CMS или официальный HTTPS-адрес. Пустые ссылки не показываются. Для электронной приёмной укажите только согласованный канал с идентификацией; сайт не принимает обращения через обычную форму.</p><p>Для документов используйте файл с доступной разметкой или опубликуйте доступную текстовую версию рядом с файлом. Указывайте тип и содержание в названии ссылки.</p>';
    foreach(publication_sections() as $key=>[$label,$detail]){
        input($label,'publication_'.$key,$s['links'][$key]??'');
        echo '<p class="publication-help">'.esc($detail).'</p>';
    }
    echo '</fieldset><button type="submit">Сохранить</button></form>';
}
