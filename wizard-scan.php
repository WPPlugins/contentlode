<?php
namespace WebSouth\ContentLode;
if (!defined('ABSPATH')) exit;
/** Read stored public-page data only. No HTTP, shortcode execution, AI calls or option writes. */
function wiz_scan_text($value,$limit=240) {
    if(!is_string($value))return '';
    $value=clipped($value,12000);
    $value=preg_replace('~</(?:p|div|li|h[1-6])\s*>|<br\s*/?>~i',"\n",$value);
    $value=strip_shortcodes($value);
    $value=html_entity_decode(wp_strip_all_tags($value),ENT_QUOTES|ENT_HTML5,'UTF-8');
    return clipped(trim(preg_replace('/\s+/u',' ',sanitize_textarea_field($value))??''),$limit);
}
function wiz_scan_public($p) {
    return is_object($p)&&isset($p->ID)&&($p->post_type??'')==='page'&&($p->post_status??'')==='publish'&&empty($p->post_password)&&current_user_can('edit_post',$p->ID);
}
function wiz_scan_area($p) {
    $title=wiz_scan_text($p->post_title??'',140);
    if(!preg_match('/\b(?:service areas?|areas we serve|locations|where we serve|our service area)\b/i',$title))return '';
    // A matching title alone is not proof of a location. Offer only a bounded quotation of the page.
    return wiz_scan_text($p->post_excerpt??'',200)?:wiz_scan_text($p->post_content??'',200);
}
function wiz_scan_collect() {
    $name=wiz_scan_text(get_bloginfo('name'),120);
    $tagline=wiz_scan_text(get_bloginfo('description'),160);
    $home=null;
    $id=(int)get_option('page_on_front',0);
    if(get_option('show_on_front','posts')==='page'&&$id>0) {
        $p=get_post($id);
        if(wiz_scan_public($p))$home=$p;
    }
    $posts=get_posts(['post_type'=>'page','post_status'=>'publish','has_password'=>false,'numberposts'=>30,'orderby'=>'ID','order'=>'ASC','no_found_rows'=>true,'update_post_meta_cache'=>false,'update_post_term_cache'=>false]);
    $pages=[];
    if($home)$pages[$home->ID]=$home;
    foreach($posts as $p) {
        if(count($pages)>=30)break;
        if(wiz_scan_public($p))$pages[$p->ID]=$p;
    }
    $titles=[];
    $area='';
    $area_title='';
    $about='';
    $about_title='';
    foreach($pages as $p) {
        $t=wiz_scan_text($p->post_title??'',100);
        if(!$t)continue;
        if(count($titles)<8)$titles[]=$t;
        if(!$area&&($v=wiz_scan_area($p))) {
            $area=$v;
            $area_title=$t;
        }
        if(!$about&&preg_match('/^(?:about(?: us)?|our story|who we are)\b/i',$t)) {
            $about=wiz_scan_text($p->post_excerpt??'',240)?:wiz_scan_text($p->post_content??'',240);
            $about_title=$t;
        }
    }
    $home_copy=$home?(wiz_scan_text($home->post_excerpt??'',240)?:wiz_scan_text($home->post_content??'',240)):'';
    $desc=$home_copy?:$about;
    $desc_source=$home_copy?'Homepage':($about?$about_title:'');
    $s=settings();
    $business=trim(implode("\n",array_filter([$name,$tagline,$desc])));
    $aud=wiz_scan_text($s['audience']??'',500);
    $suggestions=['business'=>['value'=>clipped($business,800),'source'=>'WordPress site name and tagline'.($desc_source?' · '.$desc_source:'')], 'audience'=>['value'=>$aud,'source'=>'Existing ContentLode audience setting'],'competitors'=>['value'=>'','source'=>'']];
    if(!$aud&&$area) {
        $suggestions['audience']=['value'=>$area,'source'=>'Excerpt from '.$area_title.' — confirm or rewrite'];
    }
    $domain=comp_domain(home_url('/'));
    $domains=[];
    $reports=get_option(COMP_REPORTS,[]);
    foreach(array_slice(is_array($reports)?$reports:[],0,50) as $r) {
        if(!is_array($r)||!$domain||($r['site']??'')!==$domain||!is_string($r['competitor']??null))continue;
        $v=comp_domain($r['competitor']);
        if($v&&$v!==$domain)$domains[$v]=true;
        if(count($domains)>=5)break;
    }
    if($domains)$suggestions['competitors']=['value'=>implode(', ',array_keys($domains)),'source'=>'Previously saved competitor reports (not new research)'];
    $ready=ux_readiness();
    return ['site'=>$name,'sampled'=>count($pages),'titles'=>array_values(array_unique($titles)),'suggestions'=>$suggestions,'readiness'=>['ai'=>!empty($ready['ai'])&&!empty($ready['enabled']),'google'=>!empty($ready['google']),'seo'=>!empty($ready['seo'])]];
}

