<?php
namespace WebSouth\ContentLode;
if (!defined('ABSPATH')) exit;
const GR_CONFIG='clode_growth_config';
const GR_STATE='clode_growth_state';
const GR_PAUSE='clode_growth_pause';
const GR_CRON='clode_growth_hourly';
const GR_CAP=250;
function gr_config() {
    return wp_parse_args(get_option(GR_CONFIG,[]),['owner'=>0,'monitor'=>0,'execute'=>0,'refresh'=>0,'crawl'=>0,'crawl_limit'=>100,'daily_drafts'=>1]);
}
function gr_state() {
    return wp_parse_args(get_option(GR_STATE,[]),['tasks'=>[],'archived'=>[],'last_scan'=>0,'refresh_due'=>0,'refresh_index'=>0,'last_crawl'=>0,'day'=>'','attempts'=>0,'notes'=>[]]);
}
function gr_paused() {
    return (bool)get_option(GR_PAUSE,1);
}
function gr_save($s) {
    update_option(GR_STATE,$s,false);
}
function gr_note(&$s,$msg) {
    array_unshift($s['notes'],['time'=>wp_date('Y-m-d H:i:s'),'note'=>clipped(sanitize_text_field($msg),500)]);
    $s['notes']=array_slice($s['notes'],0,40);
}
function gr_schedule() {
    if(!wp_next_scheduled(GR_CRON))wp_schedule_event(time()+300,'hourly',GR_CRON);
}
function gr_fresh($time,$days=30) {
    if(!is_string($time)||!$time)return false;
    try {
        $t=(new \DateTimeImmutable($time,wp_timezone()))->getTimestamp();
    } catch(\Throwable $e) {
        return false;
    }
    return $t<=time()+3600&&$t>=time()-86400*$days;
}
function gr_post($id) {
    $p=get_post($id);
    return $p&&in_array($p->post_type,['post','page'],true)&&$p->post_status==='publish'&&empty($p->post_password)&&current_user_can('edit_post',$id)?$p:null;
}
function gr_fingerprint($p) {
    return hash('sha256',serialize([$p->ID,$p->post_title,$p->post_content,$p->post_name,$p->post_status,$p->post_modified_gmt]));
}
function gr_key($kind,$identity) {
    return hash('sha256',$kind.'|'.strtolower(trim($identity)));
}
function gr_candidate($kind,$identity,$title,$reason,$source,$priority,$post=0,$keyword='',$evidence=[]) {
    return ['id'=>gr_key($kind,$identity),'kind'=>$kind,'title'=>clipped(sanitize_text_field($title),250),'reason'=>clipped(sanitize_text_field($reason),1000),'source'=>clipped(sanitize_text_field($source),350),'priority'=>max(0,min(100,(int)$priority)),'post'=>(int)$post,'keyword'=>clipped(sanitize_text_field($keyword),255),'evidence'=>$evidence,'seen'=>time()];
}
function gr_is_draft($t) {
    return in_array($t['kind'],['new','refresh'],true);
}
function gr_merge($old,$candidates,$archived=[]) {
    $unique=[];
    foreach($candidates as $t) {
        $id=$t['id'];
        if(isset($archived[$id]))continue;
        if(!isset($unique[$id])||$unique[$id]['priority']<$t['priority'])$unique[$id]=$t;
    }
    uasort($unique,function($a,$b) {
        return $b['priority']<=>$a['priority']?:strcmp($a['id'],$b['id']);
    });
    foreach($old as $id=>&$t) {
        if($t['status']==='suggested'&&!isset($unique[$id]))$t['status']='stale';
    }
    unset($t);
    foreach($unique as $id=>$t) {
        if(isset($old[$id])) {
            if(in_array($old[$id]['status'],['suggested','stale'],true))$old[$id]=array_merge($old[$id],$t,['status'=>'suggested']);
            continue;
        }
        if(count($old)>=GR_CAP)continue;
        $old[$id]=$t+['status'=>'suggested','created'=>time()];
    }
    return $old;
}
function gr_collect() {
    $out=[];
    $all=google_reports();
    $c=google_config();
    $pairs=$all['pairs']??[];
    if(($pairs['property']??null)===$c['site']&&gr_fresh($pairs['time']??''))foreach(array_slice(gap_candidates($pairs['rows']??[]),0,100) as $v) {
        $id=gap_local_id($v['page']);
        if(!$id||!($p=gr_post($id)))continue;
        $out[]=gr_candidate('refresh',(string)$id,$p->post_title,$v['signal'].'; query '.$v['query'].'; '.(int)$v['impressions'].' impressions, position '.round($v['position'],1),'Search Console · '.$pairs['period']['start'].' to '.$pairs['period']['end'],55+min(30,log10(1+$v['impressions'])*8),$id,$v['query'],['url'=>$v['page'],'impressions'=>$v['impressions'],'position'=>$v['position'],'ctr'=>$v['ctr']]);
    }
    $cur=$all['pages']??[];
    $prev=$all['previous']??[];
    if(($cur['property']??null)===$c['site']&&gr_fresh($cur['time']??'')&&gr_fresh($prev['time']??''))foreach(array_slice(st_decay($cur,$prev),0,80) as $v) {
        $id=gap_local_id($v['page']);
        if(!$id||!($p=gr_post($id)))continue;
        $out[]=gr_candidate('refresh',(string)$id,$p->post_title,'Organic clicks declined '.$v['change'].'% ('.$v['prior'].' → '.$v['current'].'); investigate cause before rewriting.','Search Console page comparison · '.$cur['period']['start'].' to '.$cur['period']['end'],75+min(20,log10(1+$v['lost'])*7),$id,ns_get($id,'keyword'),$v);
    }
    $site=comp_domain(wp_parse_url(home_url('/'),PHP_URL_HOST));
    $inv=comp_inventory();
    $reports=get_option(COMP_REPORTS,[]);
    $seen=[];
    foreach($reports as $r) {
        if(($r['mode']??'')!=='missing'||($r['site']??'')!==$site||!gr_fresh($r['time']??'',60))continue;
        $rk=$r['competitor'].'|'.$r['location'].'|'.$r['language'];
        if(isset($seen[$rk]))continue;
        if(count($seen)>=5)break;
        $seen[$rk]=1;
        foreach(array_slice($r['rows'],0,50) as $v) {
            $kw=$v['keyword'];
            $priority=comp_priority($v);
            if($priority===null||$priority<35||comp_match($kw,$inv['pages'])['match'])continue;
            $out[]=gr_candidate('new',$kw,$kw,'Competitor ranks for this phrase; sampled gap only. Verify business fit and search intent. Volume '.($v['volume']??'unknown').'; competitor rank '.$v['competitor_rank'].'.','DataForSEO · '.$r['competitor'].' · '.$r['time'].' · '.$r['location'].' / '.$r['language'],$priority,0,$kw,['competitor'=>$r['competitor'],'volume'=>$v['volume'],'rank'=>$v['competitor_rank'],'inventory_capped'=>$inv['capped']]);
        }
    }
    $crawl=get_option(TC_STATE,[]);
    if(($crawl['status']??'')==='complete'&&($crawl['home']??'')===home_url('/')&&($crawl['started']??0)>=time()-30*86400)foreach(tc_report($crawl) as $r) {
        if(!$r['issues'])continue;
        $high=$r['code']>=400||preg_match('/redirect loop|Links to HTTP [45]|Sitemap URL has noindex/i',$r['issues']);
        $out[]=gr_candidate('technical',$r['url'],$r['url'],$r['issues'],'Completed technical crawl · '.wp_date('Y-m-d',$crawl['started']),$high?95:45,0,'',['code'=>$r['code'],'url'=>$r['url']]);
    }
    $audit=get_option(STRAT_AUDIT,[]);
    if(gr_fresh($audit['time']??''))foreach($audit['pages']??[] as $p) {
        if(!gr_post($p['id']))continue;
        $notes=array_column(array_filter($p['flags'],function($f) {
            return in_array($f['type'],['Metadata','Accessibility','Internal links','Indexing','Schema'],true);
        }), 'note');
        if(!$notes)continue;
        $out[]=gr_candidate('review',(string)$p['id'],$p['title'],implode(' · ',array_slice($notes,0,5)),'Stored content audit · '.$audit['time'],40+min(15,count($notes)*3),$p['id']);
    }
    return $out;
}
function gr_scan(&$s) {
    $s['tasks']=gr_merge($s['tasks'],gr_collect(),$s['archived']);
    $s['last_scan']=time();
    gr_note($s,'Scanned saved reports. No paid research or writing requested.');
}
function gr_duplicate($t) {
    $q=new \WP_Query(['post_type'=>['post','page'],'post_status'=>['publish','draft','pending','future','private'],'posts_per_page'=>501,'orderby'=>'ID','order'=>'ASC','no_found_rows'=>true]);
    if(count($q->posts)>500)return 'Inventory exceeds 500 items; review manually in Content Studio.';
    foreach($q->posts as $p) {
        if($t['post']&&$p->ID===$t['post'])continue;
        if($t['post']&&(int)get_post_meta($p->ID,'_clode_expansion_source',true)===$t['post']&&in_array($p->post_status,['draft','pending','future'],true))return 'An expansion draft already exists.';
        if($t['kind']==='new'&&max(comp_similarity($t['keyword'],$p->post_title),comp_similarity($t['keyword'],$p->post_name),comp_similarity($t['keyword'],ns_get($p->ID,'keyword')))>=.5)return 'Similar existing content found (#'.$p->ID.'). Review instead of creating another page.';
    }
    foreach(get_option(QUEUE,[]) as $j) {
        if(!in_array($j['status']??'',['queued','running'],true))continue;
        if(($t['post']&&(int)($j['source']??0)===$t['post'])||($t['kind']==='new'&&max(comp_similarity($t['keyword'],$j['topic']??''),comp_similarity($t['keyword'],$j['keyword']??''))>=.5))return 'Similar work is already in the publishing queue.';
    }
    return '';
}
function gr_approve(&$t,$author,$brief,$images) {
    if($t['status']!=='suggested'||!gr_is_draft($t))return failure('Only suggested content tasks can be approved.');
    if($t['seen']<time()-7*86400)return failure('Refresh opportunities before approving older evidence.');
    if(trim(sanitize_textarea_field($brief))==='')return failure('Add editorial direction and confirm relevance before approval.');
    $p=$t['post']?gr_post($t['post']):null;
    if($t['post']&&!$p)return failure('Source unavailable or not permitted.');
    $dupe=gr_duplicate($t);
    if($dupe)return failure($dupe);
    $t['status']='approved';
    $t['author']=$author;
    $t['approved']=time();
    $t['brief']=clipped(sanitize_textarea_field($brief),6000);
    $t['fingerprint']=$p?gr_fingerprint($p):'';
    $t['images']=$images?1:0;
    $t['route_signature']=gr_route_signature();
    return true;
}
function gr_route_signature() {
    $i=integration_settings();
    $s=settings();
    $route=$i['routes']['draft']??'native';
    $p=provider_config($route);
    $v=visual_settings();
    return hash('sha256',serialize([VERSION,$route,$p['model'],$p['core_enabled'],provider_config('openai')['core_enabled'],$s['model'],$i['fallback']['draft']??'none',$i['routes']['image']??'',$v['auto'],$v['model'],$v['size'],$v['style'],$s['brand'],$s['voice'],$s['audience'],$s['rules'],$s['words']]));
}
function gr_next($tasks) {
    $a=array_filter($tasks,function($t) {
        return $t['status']==='approved';
    });
    uasort($a,function($a,$b) {
        return $b['priority']<=>$a['priority']?:$a['approved']<=>$b['approved'];
    });
    return array_key_first($a);
}
function gr_daily(&$s) {
    $day=wp_date('Y-m-d');
    if($s['day']!==$day) {
        $s['day']=$day;
        $s['attempts']=0;
    }
}
function gr_quality($id) {
    $p=get_post($id);
    if(!$p)return ['Draft not found'];
    $f=[];
    if($p->post_status!=='draft')$f[]='Unexpected post status — inspect immediately';
    if(words($p->post_content)<400)$f[]='Body below 400 words; verify intent';
    if(preg_match('/<h1\b/i',$p->post_content))$f[]='H1 found in stored body';
    if(!ns_get($id,'seo_title')||!ns_get($id,'seo_description'))$f[]='SEO metadata incomplete';
    $f[]='Human fact, source, search-intent and visual review required before publication.';
    return $f;
}
function gr_measure($id) {
    $p=get_post($id);
    if(!$p||$p->post_status!=='publish'||!current_user_can('edit_post',$id))return null;
    $url=get_permalink($id);
    $all=google_reports();
    $cur=$all['pages']??[];
    if(($cur['property']??null)!==google_config()['site']||!gr_fresh($cur['time']??''))return null;
    foreach($cur['rows']??[] as $r) {
        if($r['page']!==$url)continue;
        $out=['period'=>$cur['period']['start'].' to '.$cur['period']['end'],'clicks'=>$r['clicks'],'impressions'=>$r['impressions'],'prior'=>null];
        $prev=$all['previous']??[];
        if(google_same_period($cur,$prev))foreach($prev['rows']??[] as $v) {
            if($v['page']===$url) {
                $out['prior']=$v['clicks'];
                break;
            }
        }
        return $out;
    }
    return null;
}
function gr_execute(&$s,$id,$cfg) {
    if(gr_paused()||!settings()['enabled'])return failure('Growth or generation is paused.');
    gr_daily($s);
    if($s['attempts']>=$cfg['daily_drafts'])return failure('Growth daily attempt limit reached.');
    $t=$s['tasks'][$id]??null;
    if(!$t||$t['status']!=='approved')return failure('Task is not approved.');
    $u=get_user_by('id',$t['author']);
    if(!$u||!user_can($u,'manage_options')) {
        $s['tasks'][$id]['status']='blocked';
        $s['tasks'][$id]['result']='Approving user no longer authorized.';
        gr_save($s);
        return failure('Approving user no longer authorized.');
    }
    $old=get_current_user_id();
    wp_set_current_user($u->ID);
    try {
        $p=$t['post']?gr_post($t['post']):null;
        $why='';
        if($t['approved']<time()-7*86400)$why='Approval expired.';
        elseif($t['route_signature']!==gr_route_signature())$why='Writing or visual configuration changed; review again.';
        elseif($t['post']&&(!$p||gr_fingerprint($p)!==$t['fingerprint']))$why='Source changed since approval.';
        else $why=gr_duplicate($t);
        if($why) {
            $s['tasks'][$id]['status']='blocked';
            $s['tasks'][$id]['result']=$why;
            gr_save($s);
            return failure($why);
        }
        if(gr_paused())return failure('Growth is paused.');
        $s['tasks'][$id]['status']='running';
        $s['tasks'][$id]['started']=time();
        $s['attempts']++;
        gr_save($s);
        if(gr_paused()) {
            $s['tasks'][$id]['status']='approved';
            gr_save($s);
            return failure('Growth paused before generation.');
        }
        $job=['topic'=>$t['title'],'keyword'=>$t['keyword'],'source'=>$t['post'],'kind'=>$p?$p->post_type:'post','words'=>settings()['words'],'author'=>$u->ID,'skip_auto_image'=>!$t['images'],'growth_id'=>$id,'brief'=>'Editorial direction: '.$t['brief']."\nPlanning evidence (not publishable claims): ".$t['source'].'; '.$t['reason'].'. Verify facts independently; do not publish metrics or invent sources.'];
        try {
            $r=create_draft($job);
        } catch(\Throwable $e) {
            $r=failure('Generation interrupted. Check drafts and provider usage before another attempt.');
        }
        if(is_wp_error($r)) {
            $s['tasks'][$id]['status']='failed';
            $s['tasks'][$id]['result']=$r->get_error_message();
        } else {
            $s['tasks'][$id]['status']='draft';
            $s['tasks'][$id]['draft']=(int)$r;
            $s['tasks'][$id]['result']='Draft #'.$r;
            $s['tasks'][$id]['quality']=gr_quality($r);
        }
        gr_note($s,$s['tasks'][$id]['result']);
        gr_save($s);
        return $r;
    } finally {
        wp_set_current_user($old);
    }
}
function gr_refresh(&$s) {
    $kinds=['pairs','pages','previous','ga4'];
    $i=(int)$s['refresh_index']%count($kinds);
    $k=$kinds[$i];
    $s['refresh_index']=($i+1)%count($kinds);
    $s['refresh_due']=time()+($s['refresh_index']===0?7*86400:3600);
    gr_save($s);
    if(!google_has_scope($k==='ga4'?'ga4':'gsc')) {
        gr_note($s,'Skipped '.$k.' refresh: required Google scope missing.');
        return;
    }
    $c=google_config();
    if(($k==='ga4'&&!$c['property'])||($k!=='ga4'&&!$c['site'])) {
        gr_note($s,'Skipped '.$k.' refresh: property not selected.');
        return;
    }
    $token=google_token();
    if(is_wp_error($token)) {
        gr_note($s,'Google authorization refresh failed; reconnect manually.');
        return;
    }
    if(gr_paused())return;
    $r=$k==='ga4'?google_ga_fetch($token,$c):google_gsc_fetch($token,$c,$k);
    if(is_wp_error($r)) {
        gr_note($s,'Google '.$k.' refresh failed; inspect connection. No immediate retry.');
        return;
    }
    $all=google_reports();
    $all[$k]=$r;
    update_option(GOOGLE_REPORTS,$all,false);
    gr_note($s,'Refreshed Google '.$k.' report.');
}
function gr_tick() {
    if(gr_paused())return;
    return with_lock(function() {
        if(gr_paused())return true;
        $cfg=gr_config();
        $u=get_user_by('id',$cfg['owner']);
        if(!$u||!user_can($u,'manage_options'))return failure('Growth owner no longer authorized.');
        $old=get_current_user_id();
        wp_set_current_user($u->ID);
        try {
            $s=gr_state();
            if($cfg['refresh']&&time()>=$s['refresh_due']) {
                gr_refresh($s);
                gr_save($s);
                return true;
            }
            if($cfg['crawl']&&time()-$s['last_crawl']>=7*86400) {
                $s['last_crawl']=time();
                if(!add_option(TC_LOCK,time(),'','no'))gr_note($s,'Weekly crawl skipped: crawler busy.');
                else try {
                    $c=get_option(TC_STATE,[]);
                    if(in_array($c['status']??'',['running','paused'],true))gr_note($s,'Weekly crawl skipped: existing running or paused crawl.');
                    elseif(!gr_paused()) {
                        $r=tc_start($cfg['crawl_limit']);
                        gr_note($s,is_wp_error($r)?$r->get_error_message():'Started weekly same-origin crawl.');
                    }
                } finally {
                    delete_option(TC_LOCK);
                }
                gr_save($s);
                return true;
            }
            if($cfg['monitor']&&time()-$s['last_scan']>=86400) {
                gr_scan($s);
                gr_save($s);
                return true;
            }
            if($cfg['execute']&&($id=gr_next($s['tasks']))!==null)return gr_execute($s,$id,$cfg);
            return true;
        } finally {
            wp_set_current_user($old);
        }
    });
}
add_action(GR_CRON,__NAMESPACE__.'\\gr_tick');
function gr_recover_draft($ids) {
    if(count($ids)!==1)return 0;
    $id=(int)$ids[0];
    $p=get_post($id);
    return $p&&in_array($p->post_type,['post','page'],true)&&$p->post_status==='draft'&&current_user_can('edit_post',$id)?$id:0;
}
function gr_action($op) {
    if($op==='gr_pause') {
        update_option(GR_PAUSE,1,false);
        return true;
    }
    return with_lock(function()use($op) {
        $s=gr_state();
        $cfg=gr_config();
        $id=input('task');
        if($op==='gr_settings') {
            if(input('ack')!=='1')return failure('Confirm scheduling and provider data handling.');
            $cfg=['owner'=>get_current_user_id(),'monitor'=>input('monitor')==='1'?1:0,'execute'=>input('execute')==='1'?1:0,'refresh'=>input('refresh')==='1'?1:0,'crawl'=>input('crawl')==='1'?1:0,'crawl_limit'=>max(25,min(300,absint(input('crawl_limit',100)))),'daily_drafts'=>max(1,min(3,absint(input('daily_drafts',1))))];
            update_option(GR_CONFIG,$cfg,false);
            gr_schedule();
            return true;
        }
        if($op==='gr_resume') {
            if(!$cfg['owner'])return failure('Save growth settings first.');
            update_option(GR_PAUSE,0,false);
            gr_schedule();
            return true;
        }
        if($op==='gr_scan') {
            gr_scan($s);
            gr_save($s);
            return true;
        }
        if(!isset($s['tasks'][$id]))return failure('Unknown task.');
        $t=&$s['tasks'][$id];
        if($op==='gr_approve') {
            $r=gr_approve($t,get_current_user_id(),input('brief'),input('images')==='1');
            if(is_wp_error($r))return $r;
        } elseif($op==='gr_run') {
            return gr_execute($s,$id,$cfg);
        } elseif($op==='gr_dismiss') {
            if(!in_array($t['status'],['suggested','approved','blocked','stale'],true))return failure('This task cannot be dismissed.');
            $t['status']='dismissed';
        } elseif($op==='gr_reopen') {
            if(!in_array($t['status'],['blocked','dismissed'],true)||$t['seen']<time()-7*86400)return failure('Only recently observed blocked or dismissed tasks may be reopened.');
            $t['status']='suggested';
        } elseif($op==='gr_reviewed') {
            if(!in_array($t['status'],['draft','suggested'],true)||($t['status']==='suggested'&&gr_is_draft($t)))return failure('Only completed drafts or manual review tasks can be marked reviewed.');
            $t['status']='reviewed';
        } elseif($op==='gr_archive') {
            if(!in_array($t['status'],['reviewed','dismissed','failed'],true))return failure('Archive only reviewed, dismissed or failed tasks.');
            if(count($s['archived'])>=1000)return failure('Archive limit reached; contact support before resetting.');
            $s['archived'][$id]=['title'=>$t['title'],'status'=>$t['status'],'time'=>time(),'draft'=>$t['draft']??0];
            unset($s['tasks'][$id]);
        } elseif($op==='gr_reconcile') {
            if($t['status']!=='running'||time()-($t['started']??0)<1200||input('ack')!=='1')return failure('Reconcile only interrupted runs after 20 minutes and inspect drafts/billing first.');
            $q=get_posts(['post_type'=>['post','page'],'post_status'=>'any','numberposts'=>2,'orderby'=>'none','fields'=>'ids','update_post_meta_cache'=>false,'update_post_term_cache'=>false,'meta_key'=>'_clode_growth_id','meta_value'=>$id]);
            if($recovered=gr_recover_draft($q)) {
                $t['draft']=$recovered;
                $t['status']='draft';
                $t['quality']=gr_quality($t['draft']);
                $t['result']='Recovered existing draft; no retry.';
            } else {
                $t['status']='failed';
                $t['result']='Reconciled without a unique accessible matching draft. Inspect posts manually. No retry.';
            }
        } else return failure('Unknown growth operation.');
        gr_note($s,$op.' · '.($t['title']??$s['archived'][$id]['title']??'Task'));
        gr_save($s);
        return true;
    });
}
function gr_form($op,$id,$label) {
    form_start($op,'growth');
    hidden_field('task',$id);
    submit($label);
}
function gr_page() {
    $s=gr_state();
    $cfg=gr_config();
    $counts=array_count_values(array_column($s['tasks'],'status'));
    echo '<section class="clode-card"><h2>Autonomous Growth Engine</h2><p><strong>'.esc_html(gr_paused()?'PAUSED':'ENABLED').'</strong> · Evidence → review → approved draft → editorial review. No automatic publishing or live-content updates. Pause stops new growth work, not requests already sent, existing independent queues or crawls.</p><p>Last opportunity scan: '.esc_html($s['last_scan']?wp_date('Y-m-d H:i:s',$s['last_scan']):'Never').' · '.count($s['tasks']).' / '.esc_html(GR_CAP).' retained tasks · '.(int)($counts['approved']??0).' approved · '.(int)($counts['draft']??0).' drafts.</p>';
    form_start(gr_paused()?'gr_resume':'gr_pause','growth');
    submit(gr_paused()?'Resume growth engine':'Pause growth engine');
    form_start('gr_scan','growth');
    submit('Scan saved evidence now (no paid calls)');
    echo '</section><section class="clode-card"><h2>Schedule &amp; operating limits</h2>';
    form_start('gr_settings','growth');
    foreach(['monitor'=>'Daily scan of saved evidence','refresh'=>'Weekly Google report rotation (read-only, one report per hourly tick)','crawl'=>'Weekly same-origin crawl (skip running or paused crawl)','execute'=>'Hourly execution of individually approved draft tasks'] as $k=>$label)echo '<label><input type="checkbox" name="'.esc_attr($k).'" value="1" '.checked($cfg[$k],1,false).'> '.esc_html($label).'</label><br>';
    field('crawl_limit','Maximum URLs per scheduled crawl',$cfg['crawl_limit'],'number');
    field('daily_drafts','Daily growth draft attempts (1–3)',$cfg['daily_drafts'],'number');
    echo '<p>Existing account request and estimated dollar limits also apply. Google and crawl schedules are optional; competitor refresh is manual. WP-Cron needs traffic or a server cron. Saving does not resume the engine.</p><label><input type="checkbox" name="ack" value="1" required> I authorize the selected schedules and provider data handling.</label>';
    submit('Save growth settings');
    echo '</section>';
    $tasks=$s['tasks'];
    uasort($tasks,function($a,$b) {
        return $b['priority']<=>$a['priority'];
    });
    $filter=query_key('state','active');
    $choices=['active','suggested','approved','draft','reviewed','blocked','failed','running','dismissed','stale','all'];
    if(!in_array($filter,$choices,true))$filter='active';
    echo '<section class="clode-card"><h2>Prioritized work queue</h2><p>Priority is a heuristic. Tasks are deduplicated by page or topic; completed and dismissed records are retained. Archive reviewed, failed or dismissed tasks to free queue slots. Up to 1,000 archived topic/page keys suppress duplicate work; no automatic deletion.</p><p>';
    foreach($choices as $choice)echo '<a href="'.esc_url(page_url('growth').'&state='.$choice).'">'.esc_html($choice).'</a> &nbsp;';
    echo '</p>';
    $shown=0;
    foreach($tasks as $id=>$t) {
        if($filter==='active'&&!in_array($t['status'],['suggested','approved','running','blocked'],true)||$filter!=='active'&&$filter!=='all'&&$filter!==$t['status'])continue;
        if($shown++>=50) {
            echo '<p>Showing first 50 matching tasks; use status filters.</p>';
            break;
        }
        echo '<hr><h3>'.esc_html($t['title']).' · '.(int)$t['priority'].'/100</h3><p><strong>'.esc_html($t['kind'].' / '.$t['status']).'</strong> · '.esc_html($t['source']).'</p><p>'.esc_html($t['reason']).'</p>';
        if(!empty($t['post']))echo '<p><a href="'.esc_url(get_edit_post_link($t['post'],'raw')).'">Inspect source page</a></p>';
        if(!empty($t['result']))echo '<p>'.esc_html($t['result']).'</p>';
        if(!empty($t['draft'])) {
            echo '<p><a href="'.esc_url(get_edit_post_link($t['draft'],'raw')).'">Open generated content</a></p>';
            $m=gr_measure($t['draft']);
            if($m)echo '<p>Observed Search Console performance: '.esc_html($m['period'].' · '.$m['clicks'].' clicks · '.$m['impressions'].' impressions'.($m['prior']===null?' · No comparable prior row':' · Prior clicks: '.$m['prior'])).'. Not an attribution measure.</p>';
        }
        if(!empty($t['quality']))echo '<p>'.esc_html(implode(' · ',$t['quality'])).'</p>';
        if($t['status']==='suggested'&&gr_is_draft($t)) {
            form_start('gr_approve','growth');
            hidden_field('task',$id);
            field('brief','Required editorial direction / confirm business relevance','','textarea');
            echo '<label><input type="checkbox" name="images" value="1"> Allow configured automatic fal.ai featured image (extra paid request)</label><p>Approval permits a paid draft attempt on the selected route only. If the connector or model changes, review and reapprove.</p>';
            submit('Approve paid draft attempt');
        }
        if($t['status']==='approved')gr_form('gr_run',$id,'Run approved draft now');
        if(in_array($t['status'],['suggested','approved','blocked','stale'],true))gr_form('gr_dismiss',$id,'Dismiss / cancel approval');
        if(in_array($t['status'],['blocked','dismissed'],true))gr_form('gr_reopen',$id,'Reopen for review');
        if($t['status']==='draft'||($t['status']==='suggested'&&!gr_is_draft($t)))gr_form('gr_reviewed',$id,'Mark reviewed');
        if(in_array($t['status'],['reviewed','dismissed','failed'],true))gr_form('gr_archive',$id,'Archive task (retain deduplication key)');
        if($t['status']==='running') {
            form_start('gr_reconcile','growth');
            hidden_field('task',$id);
            echo '<label><input type="checkbox" name="ack" value="1" required> I checked drafts and provider billing; do not retry.</label>';
            submit('Reconcile interrupted attempt');
        }
    }
    echo '<p>Archived keys: '.count($s['archived']).' / 1000.</p>';
    if(!$shown)echo '<p>No matching tasks. Refresh source reports and scan saved evidence.</p>';
    echo '</section><section class="clode-card"><h2>Decision history</h2>';
    foreach($s['notes'] as $n)echo '<p>'.esc_html($n['time'].' · '.$n['note']).'</p>';
    echo '</section>';
}

