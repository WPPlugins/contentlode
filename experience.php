<?php
namespace WebSouth\ContentLode;
if (!defined('ABSPATH')) exit;
// Presentation preferences are per administrator and never change permissions or automation.
function ux_modes() {
    return ['starter'=>['Starter','New to SEO. Follow simple steps.'],'guided'=>['Guided','Learn the tools while getting work done.'],'pro'=>['Pro','Run a complete content and SEO workflow.'],'expert'=>['Expert','Every tool, integration and control.']];
}
function ux_mode() {
    $m=get_user_meta(get_current_user_id(),'_clode_experience',true);
    return is_string($m)&&isset(ux_modes()[$m])?$m:'starter';
}
function ux_groups() {
    return ['Start'=>['dashboard','setup','magic','tools','help'],'Create'=>['studio','images','image-ops','queue'],'Grow'=>['research','competitors','gaps','strategy','growth'],'Optimize'=>['seo','native-seo','audit','crawler'],'Measure'=>['performance','usage'],'Configure'=>['integrations','google','routing','settings','agents','logs']];
}
function ux_visible($mode) {
    $all=array_merge(...array_values(ux_groups()));
    if($mode==='expert')return $all;
    if($mode==='pro')return array_values(array_diff($all,['agents']));
    if($mode==='guided')return ['dashboard','setup','magic','tools','help','studio','images','queue','research','gaps','growth','seo','audit','crawler','performance','integrations','google','settings'];
    return ['dashboard','setup','magic','tools','help','studio','seo','performance'];
}
function ux_tabs() {
    return ['dashboard'=>'Home','setup'=>'Getting started','magic'=>'Turnkey Solutions','tools'=>'All tools','help'=>'Help Center','integrations'=>'AI connections','routing'=>'Models & budgets','research'=>'Keyword research','google'=>'Google connections','performance'=>'Search performance','gaps'=>'Content opportunities','competitors'=>'Competitor research','strategy'=>'SEO & GEO strategy','native-seo'=>'SEO settings & migration','crawler'=>'Technical site scan','growth'=>'Growth engine','agents'=>'AI agent gateway','usage'=>'API usage','studio'=>'Content studio','seo'=>'Search titles & descriptions','images'=>'Image studio','image-ops'=>'Image operations','audit'=>'Content audit','queue'=>'Draft queue','settings'=>'Brand & settings','logs'=>'Activity'];
}
function ux_link($tab,$label,$primary=false) {
    echo '<a class="button '.($primary?'button-primary':'').'" href="'.esc_url(page_url($tab)).'">'.esc_html($label).'</a>';
}
function ux_shell($tab,$tabs) {
    $mode=ux_mode();
    $modes=ux_modes();
    $visible=ux_visible($mode);
    echo '<div class="wrap clode clode-app '.($mode==='starter'?'cl-simple':'').'"><header class="clode-top"><div><span class="clode-brand">CONTENT INTELLIGENCE / WORDPRESS</span><div class="clode-wordmark">content<span>lode.</span></div></div><div class="clode-top-right"><span class="clode-ver">Version '.esc_html(VERSION).'</span>';
    form_start('ux_mode',$tab);
    echo '<label class="ux-mode-label" for="clode-mode">Experience</label><select id="clode-mode" name="experience">';
    foreach($modes as $k=>$v)echo '<option value="'.esc_attr($k).'"'.selected($mode,$k,false).'>'.esc_html($v[0]).'</option>';
    echo '</select> <button class="button" type="submit">Switch</button></form></div></header><div class="clode-layout"><aside class="clode-sidebar"><nav aria-label="ContentLode tools" class="clode-nav">';
    if($mode==='starter') {
        foreach(['dashboard','setup','research','tools','integrations','routing','google','help'] as $k) {
            if($k==='integrations')echo '<details class="cl-more"'.(in_array($tab,['integrations','routing','google','help'],true)?' open':'').'><summary>Settings &amp; help</summary>';
            echo '<a'.($tab===$k?' class="active" aria-current="page"':'').' href="'.esc_url(page_url($k)).'">'.esc_html($tabs[$k]).'</a>';
        }
        echo '</details>';
    }
    foreach($mode==='starter'?[]:ux_groups() as $group=>$keys) {
        $shown=array_values(array_filter($keys,function($k)use($visible,$tab) {
            return in_array($k,$visible,true)||$k===$tab;
        }));
        if(!$shown)continue;
        echo '<details'.(in_array($tab,$keys,true)||$group==='Start'||$mode==='expert'?' open':'').'><summary>'.esc_html($group).'</summary>';
        foreach($shown as $k)echo '<a'.($tab===$k?' class="active" aria-current="page"':'').' href="'.esc_url(page_url($k)).'">'.esc_html($tabs[$k]).'</a>';
        echo '</details>';
    }
    echo '</nav><div class="ux-sidebar-note">'.esc_html($modes[$mode][1]).'<br>All tools remain available.</div></aside><main class="clode-main"><div class="ux-page-head"><div><span class="ux-eyebrow">WORKSPACE / '.esc_html(strtoupper($modes[$mode][0])).'</span><h1>'.esc_html($tabs[$tab]).'</h1></div></div>';
}
function ux_readiness() {
    $route=integration_settings()['routes']['draft']??'native';
    return ['route'=>$route,'ai'=>provider_ready($route),'enabled'=>(bool)settings()['enabled'],'seo'=>ns_active(),'conflicts'=>ns_conflicts(),'google'=>!empty(google_reports()),'paused'=>gr_paused()];
}
function ux_dashboard() {
    if(ux_mode()==='starter')return simple_home();
    $r=ux_readiness();
    echo '<section class="ux-welcome"><span class="ux-eyebrow">YOUR NEXT MOVE</span><h2>Make your website work smarter.</h2><p>Start with one clear goal. ContentLode will guide you to the right tool.</p><div class="ux-actions">';
    wiz_button();
    echo '<a class="cl-home-link cl-explore" href="'.esc_url(page_url('magic')).'"><svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>Explore Turnkey Solutions</a>';
    echo '<a class="cl-home-link cl-setup" href="'.esc_url(page_url('setup')).'"><svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M3 7h4m6 0h8M3 17h9m6 0h3"/><circle cx="10" cy="7" r="3"/><circle cx="15" cy="17" r="3"/></svg>Set up my website</a>';
    echo '</div></section><div class="ux-kpis">';
    foreach([['AI writing',$r['ai']?($r['enabled']?'Configured':'Paused'):'Needs setup'],['SEO engine',$r['seo']?'ContentLode active':'Integration mode'],['Google reports',$r['google']?'Saved data':'No reports yet'],['Growth automation',$r['paused']?'Paused':'Enabled']] as $v)echo '<div class="ux-kpi"><small>'.esc_html($v[0]).'</small><strong>'.esc_html($v[1]).'</strong></div>';
    echo '</div>';
    ux_magic_cards(false);
    echo '<section class="clode-card"><h2>More control when you need it</h2><p>Use the experience selector above to reveal more tools. Your settings, permissions and existing jobs do not change when you switch.</p>';
    ux_link('tools','Browse all tools');
    echo '</section>';
}
function ux_magic_cards($launch=true) {
    if($launch)wiz_button();
    echo '<div class="ux-section-title"><h2>Turnkey Solutions</h2><p>Pick an outcome, not a technical setting. Free checks never send a paid request.</p></div>';
    $cards=bean_catalog();
    foreach(['Start here','Find opportunities','Create & improve'] as $group) {
        echo '<h3 class="ux-bean-group">'.esc_html($group).'</h3><div class="ux-beans">';
        foreach($cards as $key=>$c) {
            if($c[4]!==$group)continue;
            echo '<a class="ux-bean" href="'.esc_url(add_query_arg('bean',$key,page_url('magic'))).'"><span class="ux-bean-number">'.esc_html($c[0]).'</span><h3>'.esc_html($c[1]).'</h3><p>'.esc_html($c[2]).'</p><span class="ux-bean-bottom">'.esc_html($c[3]).' <span aria-hidden="true">→</span></span></a>';
        }
        echo '</div>';
    }
}
function ux_setup() {
    if(ux_mode()!=='starter')wiz_button();
    $r=ux_readiness();
    $s=settings();
    echo '<section class="clode-card"><h2>1. Tell us about your website</h2><p>This information helps AI write for your actual business. Saving it does not start any AI requests.</p>';
    form_start('ux_profile','setup');
    field('brand','Business or website name',$s['brand']);
    field('audience','Who do you want to reach?',$s['audience'],'textarea','Example: homeowners in Middle Georgia who need an electrician.');
    field('voice','How should the writing sound?',$s['voice'],'textarea');
    submit('Save website profile');
    echo '</section>';
    if(ux_mode()==='starter') {
        echo '<section class="clode-card"><h2>Ready to do more?</h2><p>Checking your website is free. For writing or search estimates, connect only the service you want to use.</p><div class="ux-actions">';
        ux_link('dashboard','Choose a task');
        ux_link('integrations','Connect services');
        ux_link('routing','Choose a writing service');
        echo '</div></section>';
        return;
    }
    $steps=[['2. Connect your writing assistant',$r['ai']?'A writing route is configured. A live connection test is optional and may cost money.':'Choose a provider, enter your API key or use the WordPress connector, then select the writing route.','integrations','Connect AI'],['3. Choose how SEO is managed',$r['seo']?'ContentLode standalone SEO is active.':'Keep your existing SEO plugin until you are ready to migrate.','native-seo','Review SEO settings'],['4. Set a spending limit','Choose your models and estimated budget allowances before making paid requests.','routing','Review budgets'],['5. Connect Google (optional)',$r['google']?'Saved Google reports are available.':'Connect Search Console and Analytics for real performance data.','google','Connect Google'],['6. Try your first Turnkey Solution','Start with a free site check. No AI or Google connection required.','magic','Open Turnkey Solutions']];
    foreach($steps as $v) {
        echo '<section class="clode-card ux-step"><div><h2>'.esc_html($v[0]).'</h2><p>'.esc_html($v[1]).'</p></div>';
        ux_link($v[2],$v[3]);
        echo '</section>';
    }
    if($r['ai']&&$r['enabled']) {
        echo '<section class="clode-card"><h2>Optional writing connection test</h2><p>This sends a small paid request to your configured writing route.</p>';
        form_start('test','setup');
        submit('Run paid connection test');
        echo '</section>';
    }
}
function ux_health() {
    $posts=get_posts(['post_type'=>['post','page'],'post_status'=>'publish','has_password'=>false,'numberposts'=>51,'orderby'=>'modified','order'=>'DESC']);
    $limited=count($posts)>50;
    $rows=[];
    foreach(array_slice($posts,0,50) as $p) {
        if($p->post_status!=='publish'||!current_user_can('edit_post',$p->ID)||!empty($p->post_password))continue;
        $flags=[];
        if(!ns_get($p->ID,'seo_title'))$flags[]='Check the title your site generates automatically';
        if(!ns_get($p->ID,'seo_description'))$flags[]='Check the automatic search description';
        if(words($p->post_content)<300)$flags[]='Short editor text. Your theme may add more on the live page';
        if($p->post_type==='post'&&!has_post_thumbnail($p->ID))$flags[]='No featured image';
        $rows[]=['id'=>$p->ID,'title'=>$p->post_title,'flags'=>$flags];
    }
    return ['rows'=>$rows,'limited'=>$limited];
}
function ux_magic() {
    $bean=query_key('bean','');
    if(!isset(bean_catalog()[$bean])) {
        ux_magic_cards();
        return;
    }
    echo '<p>';
    if(ux_mode()==='starter')ux_link('dashboard','← Home');else ux_link('magic','← All Turnkey Solutions');
    echo '</p><section class="clode-card ux-task">';
    if(in_array($bean,['improve','architect','spy','decline','connector','answer','local'],true)) {
        bean_advanced($bean);
    }
    elseif($bean==='health') {
        $a=ux_health();
        $flagged=0;
        foreach($a['rows'] as $row)if($row['flags'])$flagged++;
        echo '<h2>Quick website check</h2><p>We checked up to 50 recent posts and pages in WordPress. Your theme or SEO plugin may already fill in these details. Review the live page before editing.</p><div class="ux-kpis"><div class="ux-kpi"><small>Content checked</small><strong>'.count($a['rows']).'</strong></div><div class="ux-kpi"><small>Items to review</small><strong>'.esc_html($flagged).'</strong></div></div>';
        if($a['limited'])echo '<p>Sample only: more content exists.</p>';
        foreach($a['rows'] as $row) {
            if(!$row['flags'])continue;
            echo '<div class="ux-finding"><strong>'.esc_html($row['title']).'</strong><p>'.esc_html(implode(' · ',$row['flags'])).'</p><a href="'.esc_url(get_edit_post_link($row['id'])).'">Open editor</a> · <a target="_blank" rel="noopener noreferrer" href="'.esc_url(get_permalink($row['id'])).'">View live page</a></div>';
        }
        if(!$flagged)echo '<p>No basic review flags in this sample.</p>';
        ux_link('crawler','Run a deeper site scan');
    }
    elseif($bean==='write') {
        $r=ux_readiness();
        echo '<h2>Write a new article or page</h2><p>Tell us what you need. We will use your saved business profile and writing model. You will get a draft, never a live page. No automatic image request from this shortcut.</p>';
        if(!$r['ai']||!$r['enabled']) {
            echo '<p>Writing is not configured or is paused.</p>';
            ux_link($r['enabled']?'routing':'settings',$r['enabled']?'Choose a writing service':'Review writing settings',true);
            ux_link('integrations','Connect services');
        } else {
            form_start('ux_draft','magic');
            field('topic','What do you want to write about?',bean_query('seed'));
            field('keyword','Target search phrase (optional)',bean_query('seed'));
            field('brief','Anything important we should know?','', 'textarea');
            echo '<label class="clode-field"><span>What are you making?</span><select name="kind"><option value="post">Blog article</option><option value="page"'.selected(bean_query('kind'),'page',false).'>Website page</option></select></label><p><label><input type="checkbox" name="ack" value="1" required> I understand this sends information to my AI provider and may incur charges.</label></p>';
            submit('Create my draft');
        }
    }
    elseif($bean==='opportunities') {
        echo '<h2>Find my next move</h2><p>Analyze saved search, competitor and crawl reports. No new provider calls; no tasks are executed. If you have no reports yet, start with a site scan or connect Google.</p>';
        form_start('gr_scan','growth');
        submit('Find opportunities');
        ux_link('performance','Review search data');
        echo ' ';
        ux_link('crawler','Site scan');
    }
    else {
        $map=['improve'=>['Improve an existing page','Choose a published page in the expansion panel. A separate draft is created, and the original stays unchanged.','studio','Open content studio'],'metadata'=>['Improve my search appearance','Choose a page and generate missing metadata. This writes ContentLode fields in standalone mode, or SEOPress fields in integration mode. Leave overwrite off to protect existing values. Other SEO plugins may not display these fields. Published metadata can affect the live site.','seo','Open search appearance'],'picture'=>['Create a featured image','Choose a draft, select a provider and generate an image. Review the result before publishing.','images','Open image studio']];
        $v=$map[$bean];
        echo '<h2>'.esc_html($v[0]).'</h2><p>'.esc_html($v[1]).'</p>';
        ux_link($v[2],$v[3],true);
    }
    echo '</section>';
}
function ux_directory($tabs) {
    echo '<p>Every existing tool is here, regardless of your experience level.</p><div class="ux-beans">';
    foreach(ux_groups() as $g=>$keys) {
        echo '<section class="clode-card"><h2>'.esc_html($g).'</h2>';
        foreach($keys as $k)if($k!=='tools')echo '<p><a href="'.esc_url(page_url($k)).'">'.esc_html($tabs[$k]).' →</a></p>';
        echo '</section>';
    }
    echo '</div>';
}
function ux_save_mode($m) {
    if(!is_string($m)||!isset(ux_modes()[$m]))return failure('Choose a valid experience level.');
    update_user_meta(get_current_user_id(),'_clode_experience',$m);
    return true;
}
function ux_save_profile() {
    $s=get_option(SETTINGS,[]);
    if(!is_array($s))$s=[];
    $s['brand']=clipped(sanitize_text_field(input('brand')),200);
    if($s['brand']==='')return failure('Enter a website or business name.');
    foreach(['audience','voice'] as $k)$s[$k]=clipped(sanitize_textarea_field(input($k)),4000);
    update_option(SETTINGS,$s,false);
    return true;
}
function ux_draft_job() {
    if(input('ack')!=='1')return failure('Confirm the AI request first.');
    $r=ux_readiness();
    if(!$r['ai']||!$r['enabled'])return failure('Writing is not configured or is paused.');
    $job=job_input();
    if(!$job['topic'])return failure('Enter a topic.');
    $job['words']=max(400,min(2500,absint(settings()['words'])));
    $job['skip_auto_image']=true;
    return run_job($job);
}

