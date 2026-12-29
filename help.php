<?php
namespace WebSouth\ContentLode;
if (!defined('ABSPATH')) exit;
// All documentation is bundled locally. No network requests, writes, or AI calls.
function help_catalog() {
    static $catalog=null;
    if($catalog!==null)return $catalog;
    $catalog=[];
    $path=__DIR__.'/help/index.json';
    if(!is_readable($path))return $catalog;
    $raw=file_get_contents($path);
    $rows=json_decode($raw,true);
    if(!is_array($rows))return $catalog;
    foreach($rows as $row) {
        if(!is_array($row)||!isset($row['slug'],$row['title'],$row['category'],$row['tabs'],$row['text'])||!preg_match('/^[a-z0-9-]+$/D',$row['slug'])||!is_array($row['tabs']))continue;
        $catalog[$row['slug']]=$row;
    }
    return $catalog;
}
function help_query($key) {
    return clipped(query_text($key),120);
}
function help_matches($row,$query) {
    $hay=$row['title'].' '.$row['category'].' '.$row['text'];
    foreach(preg_split('/\s+/',trim($query),-1,PREG_SPLIT_NO_EMPTY) as $term) {
        if(stripos($hay,$term)===false)return false;
    }
    return true;
}
function help_link($slug='') {
    return $slug?add_query_arg('article',$slug,page_url('help')):page_url('help');
}
function help_context($tab) {
    if($tab==='help')return;
    $related=array_filter(help_catalog(),function($r)use($tab) {
        return in_array($tab,$r['tabs'],true);
    });
    echo '<nav class="clode-help-context" aria-label="Help for this screen"><span>Need a hand?</span> ';
    foreach(array_slice($related,0,3) as $a)echo '<a href="'.esc_url(help_link($a['slug'])).'">'.esc_html($a['title']).'</a> ';
    echo '<a href="'.esc_url(help_link()).'">All help articles</a></nav>';
}
function help_page() {
    $catalog=help_catalog();
    $query=help_query('help_q');
    $slug=sanitize_key(help_query('article'));
    echo '<section class="clode-card clode-help-hero"><span class="ux-eyebrow">LEARN / TROUBLESHOOT / MASTER</span><h2>How can we help?</h2><p>Step-by-step guidance for beginners, plus technical reference for professionals. No AI credits are used to read or search these guides.</p><form method="get" action="'.esc_url(admin_url('admin.php')).'" class="clode-help-search"><input type="hidden" name="page" value="contentlode"><input type="hidden" name="tab" value="help"><label for="clode-help-q">Search all help articles</label><div><input id="clode-help-q" type="search" name="help_q" value="'.esc_attr($query).'" placeholder="Try Google, budgets, images, redirects…"><button class="button button-primary" type="submit">Search help</button></div></form><p class="clode-help-meta">'.count($catalog).' guides · Version '.esc_html(VERSION).'</p></section>';
    if($query===' ') {
        $query='';
    }
    if($query===''&&$slug!=='') {
        if(isset($catalog[$slug])) {
            $a=$catalog[$slug];
            $path=__DIR__.'/help/'.$a['slug'].'.html';
            echo '<p><a href="'.esc_url(help_link()).'">← All help articles</a></p><article class="clode-card clode-help-article"><span class="ux-eyebrow">'.esc_html($a['category']).'</span><h2>'.esc_html($a['title']).'</h2>';
            if(is_readable($path))echo wp_kses_post(file_get_contents($path));
            else echo '<p>This guide is missing from the installed package. Reinstall the trusted release.</p>';
            $tabs=ux_tabs();
            echo '<div class="clode-help-tool-links"><h3>Open a related tool</h3>';
            foreach($a['tabs'] as $t)if(isset($tabs[$t])&&$t!=='help')echo '<a class="button" href="'.esc_url(page_url($t)).'">'.esc_html($tabs[$t]).'</a> ';
            echo '</div></article>';
            $related=array_filter($catalog,function($r)use($a) {
                return $r['category']===$a['category']&&$r['slug']!==$a['slug'];
            });
            if($related) {
                echo '<section class="clode-card"><h3>Related help articles</h3><ul class="clode-help-links">';
                foreach($related as $r)echo '<li><a href="'.esc_url(help_link($r['slug'])).'">'.esc_html($r['title']).'</a></li>';
                echo '</ul></section>';
            }
            return;
        }
        echo '<p>That help article could not be found. Choose another guide below.</p>';
    }
    $rows=$query===''?$catalog:array_filter($catalog,function($r)use($query) {
        return help_matches($r,$query);
    });
    if($query!=='')echo '<p><strong>'.count($rows).' matching articles</strong> · <a href="'.esc_url(help_link()).'">Clear search</a></p>';
    if(!$rows) {
        echo '<section class="clode-card"><h3>No matching articles</h3><p>Try fewer words, a tool name, or a term from the error message.</p></section>';
        return;
    }
    $groups=[];
    foreach($rows as $r)$groups[$r['category']][]=$r;
    echo '<div class="clode-help-grid">';
    foreach($groups as $category=>$list) {
        echo '<section class="clode-card"><h3>'.esc_html($category).'</h3><ul class="clode-help-links">';
        foreach($list as $r)echo '<li><a href="'.esc_url(help_link($r['slug'])).'">'.esc_html($r['title']).'</a></li>';
        echo '</ul></section>';
    }
    echo '</div>';
}

