<?php
namespace WebSouth\ContentLode;
if (!defined('ABSPATH')) exit;
// Read-only outcome screens. A report is never interpreted as live data.
function bean_catalog() {
    return [
    'health'=>['Website Health & Optimization','Check my website','Find common content and SEO issues.','Free local check','Start here'],
    'write'=>['AI Content Studio','Write something new','Create a reviewable draft from your idea.','AI request · charges possible','Start here'],
    'opportunities'=>['Growth Intelligence','Find my next move','Turn saved reports into growth tasks.','Free local analysis','Start here'],
    'improve'=>['Content Refresh & Optimization','Improve an existing page','Make a separate revised draft.','AI request · charges possible','Create & improve'],
    'metadata'=>['Search Performance Optimization','Improve my Google appearance','Review titles and descriptions.','Guided tool · charges possible','Create & improve'],
    'picture'=>['Visual Content Studio','Create a featured image','Create a visual for an unpublished draft.','Guided tool · charges possible','Create & improve'],
    'architect'=>['Content Strategy & Architecture','Plan my content','Review pillars and supporting topics from a saved plan.','Free saved-report view','Find opportunities'],
    'spy'=>['Competitive Intelligence','See competitor opportunities','Review missing topics from saved competitor reports.','Free saved-report view','Find opportunities'],
    'decline'=>['Traffic Recovery','Find pages losing traffic','Compare aligned Search Console reports.','Free saved-report view','Find opportunities'],
    'connector'=>['Internal Linking Intelligence','Connect related pages','Find possible contextual links from your saved audit.','Free saved-report view','Create & improve'],
    'answer'=>['AI Search & Visibility','Make my content clearer','Review answer structure and source signals.','Free saved-report view','Create & improve'],
    'local'=>['Local Search Accelerator','Plan a local service page','Check existing coverage for a service and city.','Free local check','Find opportunities'],
    ];
}
function bean_fresh($report,$days=30) {
    return is_array($report)&&gr_fresh($report['time']??'', $days);
}
function bean_declines($all,$property) {
    $a=$all['pages']??[];
    $b=$all['previous']??[];
    if(!$property||($a['property']??'')!==$property||($b['property']??'')!==$property||!bean_fresh($a)||!bean_fresh($b)||!google_same_period($a,$b))return null;
    return st_decay($a,$b);
}
function bean_spy_rows($reports,$site,$inventory) {
    $out=[];
    if(!$site)return $out;
    foreach($reports as $r) {
        if(($r['site']??'')!==$site||($r['mode']??'')!=='missing'||!bean_fresh($r,60))continue;
        foreach(array_slice($r['rows']??[],0,200) as $v) {
            $kw=$v['keyword']??'';
            if(!$kw||comp_match($kw,$inventory)['match'])continue;
            $score=comp_priority($v);
            if($score===null)continue;
            $k=strtolower($kw).'|'.$r['location'].'|'.$r['language'];
            $row=['keyword'=>$kw,'score'=>$score,'source'=>$r['competitor'].' · '.$r['time'].' · '.$r['location'].' / '.$r['language'],'volume'=>$v['volume']];
            if(!isset($out[$k])||$out[$k]['score']<$score)$out[$k]=$row;
        }
    }
    $out=array_values($out);
    usort($out,function($a,$b) {
        return $b['score']<=>$a['score'];
    });
    return array_slice($out,0,20);
}
function bean_query($k) {
    return clipped(query_text($k),100);
}
function bean_item($title,$detail,$id=0) {
    echo '<div class="ux-finding"><strong>'.esc_html($title).'</strong><p>'.esc_html($detail).'</p>';
    if($id&&gr_post($id))echo '<a href="'.esc_url(get_edit_post_link($id,'raw')).'">Open page editor</a>';
    echo '</div>';
}
function bean_empty($text,$tab,$label) {
    echo '<p>'.esc_html($text).'</p>';
    ux_link($tab,$label,true);
}
function bean_get_form($bean) {
    echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'" class="clode-form"><input type="hidden" name="page" value="contentlode"><input type="hidden" name="tab" value="magic"><input type="hidden" name="bean" value="'.esc_attr($bean).'">';
}
function bean_refresh_job() {
    if(input('ack')!=='1')return failure('Confirm the AI request first.');
    $id=absint(input('source'));
    $p=gr_post($id);
    if(!$p)return failure('Choose an editable public page.');
    if(!hash_equals(gr_fingerprint($p),input('fingerprint')))return failure('Page changed since review. Select it again.');
    $r=ux_readiness();
    if(!$r['ai']||!$r['enabled'])return failure('Writing is not configured or is paused.');
    return run_job(['source'=>$id,'topic'=>$p->post_title,'keyword'=>ns_get($id,'keyword'),'brief'=>clipped(sanitize_textarea_field(input('brief')),6000),'kind'=>$p->post_type,'words'=>max(400,min(2500,absint(settings()['words']))),'author'=>get_current_user_id(),'skip_auto_image'=>true]);
}
function bean_refresh_screen() {
    echo '<h2>Improve an existing page</h2><p>Step 1: choose a public page. Step 2: explain what should improve. Step 3: create a separate draft. The original remains unchanged.</p>';
    $id=absint(bean_query('source'));
    $p=$id?gr_post($id):null;
    if(!$p) {
        bean_get_form('improve');
        echo '<label class="clode-field"><span>Select a page</span><select name="source" required><option value="">Choose a page</option>';
        foreach(get_posts(['post_type'=>['post','page'],'post_status'=>'publish','has_password'=>false,'numberposts'=>200,'orderby'=>'modified']) as $v)if(gr_post($v->ID))echo '<option value="'.absint($v->ID).'">'.esc_html($v->post_title).'</option>';
        echo '</select><small>Up to 200 recently modified public pages.</small></label>';
        submit('Continue');
        return;
    }
    $r=ux_readiness();
    bean_item($p->post_title,'Selected original page',$id);
    if(!$r['ai']||!$r['enabled']) {
        bean_empty('Finish the AI setup before writing.','setup','Finish setup');
        return;
    }
    form_start('bean_refresh','magic');
    hidden_field('source',$id);
    hidden_field('fingerprint',gr_fingerprint($p));
    field('brief','What should improve?','','textarea','Example: clarify services, update outdated details, answer common customer questions.');
    echo '<p><label><input type="checkbox" name="ack" value="1" required> I understand this sends the page to my configured AI provider and may cost money.</label></p>';
    submit('Create a separate improved draft');
}
function bean_advanced($bean) {
    if($bean==='improve') {
        bean_refresh_screen();
        return;
    }
    if($bean==='architect') {
        $p=get_option(STRAT_PLAN,[]);
        echo '<h2>Plan my content</h2><p>Review your saved keyword clusters. Confirm intent and business fit before creating anything.</p>';
        if(!bean_fresh($p)||empty($p['clusters'])) {
            bean_empty('No recent saved plan. Create a plan using your keyword report or your own topic list.','strategy','Build a topic plan');
            return;
        }
        echo '<p>'.esc_html('Saved '.$p['time'].' · '.$p['source']).'</p>';
        foreach(array_slice($p['clusters'],0,20) as $c) {
            $m=array_slice(array_column($c['members'],'keyword'),0,8);
            bean_item($c['pillar'],$c['action'].' · Related searches: '.implode(', ',$m),(int)($c['existing']['id']??0));
        }
        ux_link('strategy','Open complete plan');
        return;
    }
    if($bean==='spy') {
        echo '<h2>See competitor opportunities</h2><p>Uses reports from the last 60 days, matched to this domain. This is a sample, not a complete ranking inventory.</p>';
        $inv=comp_inventory();
        $rows=bean_spy_rows(get_option(COMP_REPORTS,[]),comp_domain(wp_parse_url(home_url('/'),PHP_URL_HOST)),$inv['pages']);
        if(!$rows) {
            bean_empty('No eligible saved gaps. Run competitor research or review existing coverage. Research may incur charges.','competitors','Open competitor research');
            return;
        }
        if($inv['capped'])echo '<p>Only 500 published posts/pages checked; additional coverage may exist.</p>';
        foreach($rows as $r)bean_item($r['keyword'],'Planning score '.$r['score'].' / 100 · Estimated search volume '.$r['volume'].' · '.$r['source']);
        ux_link('competitors','Review full reports');
        return;
    }
    if($bean==='decline') {
        echo '<h2>Find pages losing traffic</h2><p>Shows losses in comparable saved Search Console periods. A decline does not necessarily mean the page needs rewriting.</p>';
        $rows=bean_declines(google_reports(),google_config()['site']);
        if($rows===null) {
            bean_empty('Refresh current and previous page reports for the selected property.','performance','Open search performance');
            return;
        }
        if(!$rows)echo '<p>No qualifying decline in the sampled reports.</p>';
        foreach(array_slice($rows,0,20) as $r) {
            $id=gap_local_id($r['page']);
            bean_item($r['page'],$r['prior'].' → '.$r['current'].' clicks ('.$r['change'].'%)',$id);
            if($id&&gr_post($id))echo '<p><a class="button" href="'.esc_url(add_query_arg(['bean'=>'improve','source'=>$id],page_url('magic'))).'">Review an improvement draft</a></p>';
        }
        ux_link('performance','Review report dates');
        return;
    }
    if($bean==='connector'||$bean==='answer') {
        $a=get_option(STRAT_AUDIT,[]);
        echo '<h2>'.($bean==='connector'?'Connect related pages':'Make my content clearer').'</h2><p>Uses stored WordPress article bodies, not navigation or fully rendered HTML. Recommendations only.</p>';
        if(!bean_fresh($a)||empty($a['pages'])) {
            bean_empty('Run a fresh content strategy audit first. No AI charges.','strategy','Open strategy audit');
            return;
        }
        echo '<p>'.esc_html('Audit saved '.$a['time'].(!empty($a['capped'])?' · Inventory capped':'')).'</p>';
        $pages=array_filter($a['pages'],function($v) {
            return gr_post($v['id']);
        });
        if($bean==='connector') {
            $id=absint(bean_query('source'));
            if(!isset($pages[$id])) {
                bean_get_form('connector');
                echo '<label class="clode-field"><span>Page to link from</span><select name="source" required><option value="">Select page</option>';
                foreach($pages as $p)echo '<option value="'.absint($p['id']).'">'.esc_html($p['title']).'</option>';
                echo '</select></label>';
                submit('Find related pages');
                return;
            }
            $rows=st_link_suggestions($pages,$id);
            if(!$rows)echo '<p>No strong lexical suggestions in this sample.</p>';
            foreach($rows as $r)bean_item($pages[$r['id']]['title'],$r['reason'].' Review the context before adding a link.',$r['id']);
            ux_link('strategy','Full link audit');
        } else {
            $n=0;
            foreach($pages as $p) {
                $f=array_column(array_filter($p['flags'],function($v) {
                    return in_array($v['type'],['AIO / GEO','Structure'],true);
                }), 'note');
                if(!$f)continue;
                bean_item($p['title'],implode(' · ',$f),$p['id']);
                if(++$n>=20)break;
            }
            if(!$n)echo '<p>No matching review signals in this sample. This is not an AI ranking or citation score.</p>';
            ux_link('strategy','Full content audit');
        }
        return;
    }
    if($bean==='local') {
        echo '<h2>Plan a local service page</h2><p>Enter a real service and a city you actually serve. Check existing coverage before creating a new page. No search volume or ranking claims.</p>';
        $service=bean_query('service');
        $city=bean_query('city');
        bean_get_form('local');
        field('service','Service',$service);
        field('city','City and state',$city);
        submit('Check my coverage');
        if(!$service||!$city)return;
        $topic=$service.' in '.$city;
        $inv=comp_inventory();
        $m=comp_match($topic,$inv['pages']);
        if($m['match'])bean_item($m['match']['title'],'Possible existing coverage. Review it before creating another page.',$m['match']['id']);
        else echo '<p>No close title, slug or keyword match in the sampled inventory. Verify existing coverage and actual service area.</p>';
        if($inv['capped'])echo '<p>Inventory capped at 500 published pages/posts.</p>';
        bean_item($topic,'Suggested outline: service offered and eligibility; local service coverage; process and timing; verified customer questions; contact and next step. Use genuine local facts and never invent addresses or reviews.');
        if(!$m['match'])echo '<p><a class="button button-primary" href="'.esc_url(add_query_arg(['bean'=>'write','seed'=>$topic,'kind'=>'page'],page_url('magic'))).'">Review writing form</a></p>';
        return;
    }
}

