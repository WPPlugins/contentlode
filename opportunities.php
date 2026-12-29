<?php
namespace WebSouth\ContentLode;
if(!defined('ABSPATH'))exit;
const OPP_JOB='clode_search_job', OPP_EVENT='clode_search_poll', OPP_HISTORY='clode_opportunity_history';
function opp_preview_key(){return 'clode_opp_preview_'.get_current_user_id();}
function opp_normal($s){
    $s=trim(preg_replace('/\s+/u',' ',sanitize_text_field($s)));
    return function_exists('mb_strtolower')?mb_strtolower($s):strtolower($s);
}
function opp_market_label($m){return $m===2840?'United States':(is_int($m)?'Location #'.$m:$m);}
function opp_market($m){
    $m=trim($m);
    if($m===''||in_array(strtolower($m),['us','usa','united states'],true))return 2840;
    if(preg_match('/^[0-9]+$/D',$m))return (int)$m;
    $parts=array_map('trim',explode(',',$m));
    $states=array_combine(explode(' ','AL AK AZ AR CA CO CT DE DC FL GA HI ID IL IN IA KS KY LA ME MD MA MI MN MS MO MT NE NV NH NJ NM NY NC ND OH OK OR PA RI SC SD TN TX UT VT VA WA WV WI WY'),explode('|','Alabama|Alaska|Arizona|Arkansas|California|Colorado|Connecticut|Delaware|District of Columbia|Florida|Georgia|Hawaii|Idaho|Illinois|Indiana|Iowa|Kansas|Kentucky|Louisiana|Maine|Maryland|Massachusetts|Michigan|Minnesota|Mississippi|Missouri|Montana|Nebraska|Nevada|New Hampshire|New Jersey|New Mexico|New York|North Carolina|North Dakota|Ohio|Oklahoma|Oregon|Pennsylvania|Rhode Island|South Carolina|South Dakota|Tennessee|Texas|Utah|Vermont|Virginia|Washington|West Virginia|Wisconsin|Wyoming'));
    if(count($parts)===2){
        $parts[1]=$states[strtoupper($parts[1])]??ucwords(strtolower($parts[1]));
        if(!in_array($parts[1],$states,true))return false;
        $parts[]='United States';
    }
    if(count($parts)!==3||in_array('',$parts,true))return false;
    $parts[0]=ucwords($parts[0]);
    return implode(',',$parts);
}
function opp_history(){
    $h=get_option(OPP_HISTORY,[]);
    $r=get_option(RESEARCH,[]);
    if(!empty($r['time'])&&empty($r['uid'])&&isset($r['location'],$r['language'])){
        $date=date_create_immutable($r['time'],wp_timezone());
        $h['legacy']=$r+['uid'=>'legacy','stamp'=>$date?$date->getTimestamp():0,'mode'=>'volume','source'=>'Previous version'];
    }
    return $h;
}
function opp_shared_key(){
    if(!is_multisite()||!defined('CONTENTLODE_AGENCY_SITES')||!in_array(get_current_blog_id(),(array)CONTENTLODE_AGENCY_SITES,true)||!dfs_login()||!secret('dataforseo'))return '';
    return dfs_signature();
}
function opp_shared(&$q,$write=false){
    $key=opp_shared_key();
    if(!$key||$q['mode']!=='volume')return;
    $cache=get_site_option('clode_shared_metrics',[]);
    foreach($q['terms'] as $term){
        $id=hash_hmac('sha256',wp_json_encode([$q['location'],$q['language'],$term]),$key);
        if($write){
            if(isset($q['hits'][$term])){
                $v=$q['hits'][$term];unset($v['keyword']);
                if($v['stamp']>($cache[$id]['stamp']??0))$cache[$id]=$v;
            }
        }elseif(($cache[$id]['stamp']??0)>max(time()-30*DAY_IN_SECONDS,$q['hits'][$term]['stamp']??0))$q['hits'][$term]=['keyword'=>$term]+$cache[$id];
    }
    if($write)update_site_option('clode_shared_metrics',array_slice($cache,-3000,null,true));
}
function opp_same($r,$q){
    return $r['location']===$q['location']&&$r['language']===$q['language']&&$r['mode']===$q['mode'];
}
function opp_prepare($form){
    [$keywords,$market,$language,$services,$business,$fresh,$mode,$speed]=array_map(static function($key)use($form){return $form[$key]??'';},['keywords','market','language','services','business','fresh','mode','speed']);
    $location=opp_market($market);
    $language=strtolower($language?:'en');
    if(!$location||!preg_match('/^[a-z]{2,5}(-[a-z]{2,5})?$/D',$language))return failure('Use City, ST or a location code and a language such as en.');
    $mode=$mode==='ideas'?'ideas':'volume';
    $speed=$speed==='standard'?'standard':'live';
    $seeds=preg_split('/[,\r\n]+/',$business.','.$services);
    $list=preg_split('/\R/',$keywords);
    $terms=[];$duplicates=$skipped=0;
    $limit=$mode==='ideas'?20:1000;
    $city=is_string($location)?opp_normal(explode(',',$location)[0]):'';
    foreach([[$list,false],[$seeds,true]] as [$items,$generate]){
        foreach($items as $item){
            $base=opp_normal($item);
            if($base==='')continue;
            $variants=[$base];
            if($generate&&$mode==='volume'&&$language==='en'){
                $variants[]=$base.' near me';$variants[]=$base.' cost';$variants[]='best '.$base;
                if($city)$variants[]=$base.' in '.$city;
            }
            foreach($variants as $i=>$v){
                if(count(explode(' ',$v))>10||preg_match('/^.{81}/us',$v)){
                    if(!$i)return failure('Keep each phrase to 10 words and 80 characters.');
                    ++$skipped;continue;
                }
                if(isset($terms[$v]))++$duplicates;
                $terms[$v]=$v;
                if(count($terms)>$limit)return failure("Use up to $limit unique phrases per search. Shorten the list and preview again.");
            }
        }
    }
    if(!$terms)return failure('Enter a business type, service or phrase.');
    $terms=array_values($terms);
    if($mode==='ideas')sort($terms,SORT_STRING);
    $q=compact('location','language','speed','mode','terms','duplicates','skipped','form')+['hits'=>[],'token'=>wp_generate_uuid4(),'account'=>dfs_signature()];
    if(!$fresh){
        $cut=time()-30*DAY_IN_SECONDS;
        foreach(opp_history() as $r){
            if(!opp_same($r,$q)||$r['stamp']<=$cut)continue;
            if($mode==='ideas'&&($r['terms']??[])!==$terms)continue;
            foreach($r['rows'] as $row){
                $k=opp_normal($row['keyword']);
                $stamp=$row['stamp']??$r['stamp'];
                if($stamp>max($cut,$q['hits'][$k]['stamp']??0))$q['hits'][$k]=$row+['stamp'=>$stamp];
            }
            if($mode==='ideas')break;
        }
        if($mode==='volume')$q['hits']=array_intersect_key($q['hits'],array_flip($terms));
        opp_shared($q);
    }
    $q['send']=$mode==='ideas'?($q['hits']?[]:$terms):array_values(array_diff($terms,array_keys($q['hits'])));
    $q['estimate']=$q['send']?($speed==='live'?0.09:0.06):0;
    $q['hold']=$q['send']?max($q['estimate'],integration_settings()['keyword_allowance']):0;
    return $q;
}
function opp_store($q,$items,$cost){
    $now=time();
    foreach(array_slice($items,0,1000) as $i){
        if(empty($i['keyword'])||!is_string($i['keyword']))continue;
        $k=opp_normal($i['keyword']);
        $q['hits'][$k]=['keyword'=>$k,'stamp'=>$now,'volume'=>is_numeric($i['search_volume']??null)?(int)$i['search_volume']:null,'cpc'=>is_numeric($i['cpc']??null)?(float)$i['cpc']:null,'competition'=>is_numeric($i['competition_index']??null)?(int)$i['competition_index']:null];
    }
    $r=array_intersect_key($q,array_flip(['location','language','mode','terms']))+['uid'=>wp_generate_uuid4(),'stamp'=>$now,'time'=>wp_date('Y-m-d H:i:s'),'source'=>$q['send']?ucfirst($q['speed']):'Reused results','cost'=>$cost,'rows'=>array_values($q['hits'])];
    $h=opp_history();
    if($q['send']){
        $h=[$r['uid']=>$r]+$h;
        $q['terms']=$q['send'];
        opp_shared($q,true);
    }
    update_option(OPP_HISTORY,array_slice($h,0,20,true),false);
    update_option(RESEARCH,$r,false);
    return 'Results ready. See the suggestions below.';
}
function opp_schedule(){
    if(!wp_next_scheduled(OPP_EVENT))wp_schedule_single_event(time()+900,OPP_EVENT);
}
function opp_clear(){
    delete_option(OPP_JOB);
    wp_clear_scheduled_hook(OPP_EVENT);
}
function opp_request($q,$job=null){
    $base='https://api.dataforseo.com/v3/keywords_data/google_ads/'.($q['mode']==='ideas'?'keywords_for_keywords':'search_volume').'/';
    if(!$q['send'])return opp_store($q,[],0);
    if(!dfs_login()||!secret('dataforseo')||!hash_equals($q['account'],dfs_signature()))return failure('Check your DataForSEO connection.');
    $async=$q['speed']==='standard';
    if($job){
        $cost=$job['cost'];
        $j=http_json($base.'task_get/'.rawurlencode($job['id']),headers_for('dataforseo'));
    }else{
        $ticket=begin_paid('dataforseo','Keyword research · '.$q['speed'].' · '.count($q['send']).' phrases',$q['hold']);
        if(is_wp_error($ticket))return $ticket;
        $data=['keywords'=>$q['send'],'language_code'=>$q['language']];
        $data[is_int($q['location'])?'location_code':'location_name']=$q['location'];
        $j=http_json($base.($async?'task_post':'live'),headers_for('dataforseo'),[$data]);
        $cost=!is_wp_error($j)&&is_numeric($j['cost']??null)&&$j['cost']>=0?(float)$j['cost']:null;
    }
    $t=is_wp_error($j)?[]:($j['tasks'][0]??[]);
    $code=$t['status_code']??0;
    $post=$async&&!$job;
    $ok=!is_wp_error($j)&&($j['status_code']??0)===20000&&is_array($t)&&($post?($code===20100&&!empty($t['id'])&&is_string($t['id'])):($code===20000&&array_key_exists('result',$t)&&($t['result']===null||is_array($t['result']))));
    if(!$job)finish_paid($ticket,$ok?($post?'Submitted':'Returned'):'Check provider',null,null,$cost);
    if($job&&in_array($code,[40601,40602],true))return 'Still processing. Check again later.';
    if(!$ok){
        if(!$job)dfs_record_result(false);
        return is_wp_error($j)?$j:failure('No results retrieved. Check DataForSEO before retrying. Code '.absint($code));
    }
    dfs_record_result(true);
    if($post){
        update_option(OPP_JOB,['id'=>$t['id'],'q'=>$q,'cost'=>$cost,'created'=>time(),'state'=>'Processing'],false);
        opp_schedule();
        return 'Economy search submitted. You can leave this screen.';
    }
    $message=opp_store($q,$t['result']??[],$cost);
    if($job)opp_clear();
    return $message;
}
function opp_poll(){
    $job=get_option(OPP_JOB);
    if(!$job)return failure('No search is waiting.');
    $result=opp_request($job['q'],$job);
    if(get_option(OPP_JOB)){
        $job['state']=is_wp_error($result)?$result->get_error_message():$result;
        update_option(OPP_JOB,$job,false);
    }
    return $result;
}
add_action(OPP_EVENT,static function(){
    $job=get_option(OPP_JOB);
    if(!$job||time()-$job['created']>7*DAY_IN_SECONDS)return;
    opp_schedule();
    with_lock(__NAMESPACE__.'\opp_poll');
});
function opp_process($op){
    if(!current_user_can('manage_options'))return failure('Administrator access required.');
    $key=opp_preview_key();
    if($op==='opp_cancel'){delete_transient($key);return 'Preview closed.';}
    if($op==='opp_poll')return opp_poll();
    if($op==='opp_dismiss'){
        if(input('pending_id')!==(get_option(OPP_JOB)['id']??null))return failure('Task changed.');
        opp_clear();return 'Stopped checking.';
    }
    if($op==='opp_preview'){
        $form=[];
        foreach(['keywords','market','language','services','business','fresh','mode','speed'] as $field)$form[$field]=sanitize_textarea_field(input($field));
        delete_transient($key);
        $q=opp_prepare($form);
        if(is_wp_error($q))return $q;
        set_transient($key,$q,900);
        return 'Preview ready. No charge.';
    }
    $q=get_transient($key);
    if(!$q||!hash_equals($q['token'],input('preview')))return failure('Create a new preview first.');
    if($q['send']&&(get_option(OPP_JOB)||input('approve')!=='1'))return failure('Finish any pending task and approve the paid search first.');
    $current=opp_prepare($q['form']);
    if(is_wp_error($current)||$current['send']!==$q['send']||$current['hold']!==$q['hold']||$current['account']!==$q['account'])return failure('Results or settings changed. Preview again.');
    delete_transient($key);
    unset($q['form']);
    return opp_request($q);
}

function opp_words($s){
    return array_unique(array_diff(preg_split('/[^\p{L}\p{N}]+/u',opp_normal($s)),['','in','a','the','and','of','near','me','for','best','cost']));
}
function opp_index($pages){
    $idx=[];
    foreach($pages as $p)foreach(['title','slug','keyword'] as $field){
        $words=opp_words($p[$field]);
        foreach($words as $w)$idx[$w][$p['id']][$field]=count($words);
    }
    return $idx;
}
function opp_matches($term,$index){
    $words=opp_words($term);
    $hits=$scores=[];
    foreach($words as $w)foreach($index[$w]??[] as $id=>$fields)foreach($fields as $field=>$n){
        $hits[$id][$field]=($hits[$id][$field]??0)+1;
        $score=$hits[$id][$field]/(count($words)+$n-$hits[$id][$field]);
        if($score>=.5)$scores[$id]=max($score,$scores[$id]??0);
    }
    arsort($scores);
    return array_keys($scores);
}
function opp_score($row,$matches){
    if($row['volume']<=0)return null;
    return (int)round(min(60,15*log10(1+$row['volume']))+(preg_match('/\b(near me|buy|hire|cost|price|quote|estimate|installation|repair|agency|contractor)\b/i',$row['keyword'])?25:0)+(!$matches?15:(count($matches)===1?10:0)));
}
function opp_previous($r,$hist){
    $out=[];
    foreach($hist as $h){
        if(!opp_same($r,$h)||$r['uid']===$h['uid'])continue;
        foreach($h['rows'] as $row)$out[opp_normal($row['keyword'])][]=[$row['stamp']??$h['stamp'],$row['volume']];
    }
    return $out;
}


function opp_widget(){
    $job=get_option(OPP_JOB);
    $preview=get_transient(opp_preview_key());
    $s=integration_settings();
    $ledger=ledger_state();
    if($job){
        echo '<section class="clode-card"><h2>Economy search</h2><p>'.esc_html(opp_market_label($job['q']['location']).' · '.count($job['q']['send']).' phrases · '.$job['state']).'</p>';
        echo '<p>WordPress checks roughly every 15 minutes while scheduled tasks are working. Checking again does not buy another search.</p>';
        if(time()-$job['created']>7*DAY_IN_SECONDS)echo '<p>Automatic checks ended after seven days.</p>';
        if(!hash_equals($job['q']['account'],dfs_signature()))echo '<p>Restore your original connection to retrieve this search.</p>';
        form_start('opp_poll','research');submit('Check for results');
        echo '<details class="cl-extra"><summary>Stop checking this task</summary><p>The provider may still charge for the submitted task. You will lose automatic retrieval.</p>';
        form_start('opp_dismiss','research');hidden_field('pending_id',$job['id']);submit('Stop checking and remove from queue');
        echo '</details></section>';
    }
    if($preview){
        $q=$preview;
        echo '<section class="clode-card cl-plan"><h2>Review your search</h2><p>'.esc_html(opp_market_label($q['location']).' · '.$q['language'].' · '.($q['mode']==='ideas'?'Related ideas':'Monthly search estimates')).'</p>';
        echo '<div class="cl-figures">';
        foreach([['Unique phrases',count($q['terms'])],['Duplicates removed',$q['duplicates']],['Saved results',count($q['hits'])],['Estimated cost',cl_money($q['estimate'])]] as $v)
            echo '<div><strong>'.esc_html($v[1]).'</strong><small>'.esc_html($v[0]).'</small></div>';
        echo '</div>';
        if($q['skipped'])echo '<p>'.esc_html($q['skipped']).' generated variations exceeded the length limit and were left out.</p>';
        if($q['send']){
            echo '<p>'.esc_html(count($q['send']).' phrases in one '.($q['speed']==='live'?'live search':'economy search').' · '.cl_money($q['hold']).' reserved against your budget.').'</p>';
            echo '<p>DataForSEO receives the list below, market and language. The reported cost replaces the reservation when available. Your provider sets the final price.</p>';
            echo '<details class="cl-extra" open><summary>What you will send</summary><div class="cl-terms">'.esc_html(implode(' · ',$q['send'])).'</div></details>';
        } else echo '<p>All results are saved. No provider request or charge.</p>';
        if($q['hits'])echo '<details class="cl-extra"><summary>Reused results</summary><div class="cl-terms">'.esc_html(implode(' · ',array_column($q['hits'],'keyword'))).'</div></details>';
        $issue=$q['send']?budget_problem($s,$ledger,$q['hold']):'';
        if($q['send']&&(!secret('dataforseo')||!dfs_login()||!hash_equals($q['account'],dfs_signature()))){
            echo '<p>Connect DataForSEO, then create a new preview.</p>';ux_link('integrations','Connect DataForSEO');
        } elseif($issue){
            echo '<p>'.esc_html($issue).'</p>';ux_link('routing','Review spending limits');
        } elseif(!$job||!$q['send']){
            form_start('opp_run','research');hidden_field('preview',$q['token']);
            if($q['send'])echo '<p><label><input type="checkbox" name="approve" value="1" required> I approve this paid request to DataForSEO.</label></p>';
            submit(!$q['send']?'Open saved results':($q['speed']==='live'?'Run one paid search':'Submit one paid search'));
        }
        echo '<p>Preview expires in 15 minutes. Edit the form below to change your list.</p>';
        form_start('opp_cancel','research');echo '<button class="button">Close preview</button></form></section>';
    }
    if($preview)echo '<details class="cl-extra"><summary>Edit my search</summary>';
    $form=$preview['form']??[];
    echo '<section class="clode-card cl-plan"><h2>Find my opportunities</h2><p>Tell us what you do, or paste your own list. Previewing phrases is free.</p>';
    form_start('opp_preview','research');
    field('business','What kind of business do you run?',$form['business']??'','text','For example, electrician or roofing contractor.');
    field('market','Where are your customers?',$form['market']??'','text','Try Warner Robins, GA. Leave blank for the United States. You can also use City, Region, Country or a DataForSEO location code.');
    field('services','What services do you offer?',$form['services']??'','textarea','Separate with commas or new lines. For example, panel upgrades, EV charger installation.');
    echo '<details class="cl-extra"'.(!empty($form['keywords'])?' open':'').'><summary>Paste my own phrases or change language</summary>';
    field('keywords','One phrase per line',$form['keywords']??'','textarea','Leave business and services blank to search only this list. Up to 1,000 unique phrases, 80 characters and 10 words each.');
    field('language','Language code',$form['language']??'en','text','en for English, es for Spanish.');
    select_field('mode','What should we look up?',['volume'=>'Search counts for my phrases','ideas'=>'Related ideas (up to 20 starting phrases)'],$form['mode']??'volume');
    echo '<p><label><input type="checkbox" name="fresh" value="1" '.checked($form['fresh']??'','1',false).'> Request fresh results even if saved data is available (may cost money)</label></p></details>';
    select_field('speed','When do you need results?',['live'=>'Now · about $0.09 per request','standard'=>'Economy · about $0.06, usually 1–3 hours'],$form['speed']??'live');
    echo '<p>We reuse matching results for 30 days. Leave out confidential information. <a target="_blank" rel="noopener noreferrer" href="https://dataforseo.com/pricing/keywords-data/google-ads">Check current prices</a></p>';
    if(opp_shared_key())echo '<p>Agency sharing is enabled for matching public search metrics on approved network sites.</p>';
    submit('Preview phrases and cost · Free');
    echo '</section>';
    if($preview)echo '</details>';
}
function opp_reports(){
    $hist=opp_history();
    $uid=query_key('report');
    $r=$hist[$uid]??get_option(RESEARCH,[]);
    if(empty($r['time']))return;
    if(empty($r['uid']))$r=$hist['legacy']??[];
    if(!$r)return;
    echo '<section class="clode-card cl-plan" id="cl-results"><h2>'.($uid&&isset($hist[$uid])?'Saved report':'Latest results').'</h2>';
    echo '<p>'.esc_html(opp_market_label($r['location']).' · '.$r['language'].' · '.$r['time'].' · '.$r['source'].' · '.(isset($r['cost'])?cl_money($r['cost']):'Cost unknown')).'</p>';
    echo '<details class="cl-extra"><summary>Search history · '.count($hist).' of 20 paid reports kept</summary>';
    foreach($hist as $h){
        echo '<p><a href="'.esc_url(add_query_arg('report',$h['uid'],page_url('research')).'#cl-results').'">'.esc_html($h['time'].' · '.opp_market_label($h['location']).' · '.($h['terms'][0]??$h['rows'][0]['keyword']??'No results').' · '.count($h['rows']).' results').'</a></p>';
    }
    echo '</details>';
    $missing=$r['mode']==='volume'?array_diff($r['terms']??[],array_map(__NAMESPACE__.'\opp_normal',array_column($r['rows'],'keyword'))):[];
    if($missing)echo '<details class="cl-extra"><summary>'.esc_html(count($missing)).' phrases without a separate result</summary><p>Google may group similar terms or withhold data. A missing figure does not mean zero searches.</p><div class="cl-terms">'.esc_html(implode(' · ',$missing)).'</div></details>';
    if(!$r['rows']){echo '<p>No matches. Try a broader phrase.</p></section>';return;}
    $inventory=comp_inventory();
    $pages=array_column($inventory['pages'],null,'id');
    $idx=opp_index($pages);
    $previous=opp_previous($r,$hist);
    $counts=['all'=>0,'gap'=>0,'improve'=>0,'overlap'=>0];
    $labels=['all'=>'All','gap'=>'Possible new pages','improve'=>'Pages to improve','overlap'=>'Possible overlap'];
    $filter=query_key('focus','all');
    if(!isset($labels[$filter]))$filter='all';
    $ranked=[];
    foreach($r['rows'] as $row){
        $matches=opp_matches($row['keyword'],$idx);
        $group=!$matches?'gap':(count($matches)>1?'overlap':'improve');
        ++$counts['all'];++$counts[$group];
        if($filter==='all'||$filter===$group)$ranked[]=[$row,$matches,$group,opp_score($row,$matches)];
    }
    usort($ranked,static function($a,$b){return (($b[3]??-1)<=>($a[3]??-1))?:strcmp($a[0]['keyword'],$b[0]['keyword']);});
    echo '<p>Compared with '.esc_html(count($pages)).' published posts and pages you can edit.'.($inventory['capped']?' Only the first 500 were checked.':'').' Review the suggestions before creating another page.</p>';
    echo '<div class="ux-actions">';
    $base=add_query_arg('report',$uid,page_url('research'));
    foreach($labels as $key=>$name)echo '<a class="button '.($key===$filter?'button-primary':'').'" href="'.esc_url(add_query_arg('focus',$key,$base).'#cl-results').'">'.esc_html($name.' ('.$counts[$key].')').'</a>';
    echo '</div><details class="cl-extra"><summary>How we decide what to work on</summary><p>The score gives up to 60 points for monthly searches on a logarithmic scale, 25 for common English buying phrases, and 15 for a possible gap or 10 for one matching page. No positive volume means no score. This is a planning suggestion, not a ranking forecast.</p><p>We compare words in page titles, URLs and target phrases. Similar wording can signal overlap but does not prove pages compete. Check actual search performance before merging pages. Changes compare earlier figures for the same market and language. Avoid adding similar phrases together.</p></details>';
    $page=max(1,min((int)ceil(count($ranked)/20),absint(query_text('opp_page','1'))));
    foreach(array_slice($ranked,20*($page-1),20) as $item){
        list($row,$matches,$group,$score)=$item;
        $stamp=$row['stamp']??$r['stamp'];
        echo '<article class="cl-result"><div><small>'.esc_html($score===null?'Unscored':'Priority '.$score.'/100').'</small><h3>'.esc_html($row['keyword']).'</h3>';
        $v=$row['volume'];
        $change='';
        foreach($previous[opp_normal($row['keyword'])]??[] as $pair){
            if($v!==null&&$pair[1]!==null&&$pair[0]<$stamp){
                $change=' · '.sprintf('%+d',$v-$pair[1]).' vs '.wp_date('M j, Y',$pair[0]);break;
            }
        }
        echo '<p>'.esc_html(($v===null?'Monthly searches unavailable':number_format_i18n($v).' estimated searches per month').$change).'</p>';
        echo '<details><summary>Advertising details</summary><p>'.esc_html('Data from '.wp_date('M j, Y',$stamp).' · Cost per click '.(isset($row['cpc'])?cl_money($row['cpc']):'unknown').' · Advertiser competition '.(isset($row['competition'])?$row['competition'].'/100':'unknown')).'</p></details></div><div>';
        if(!$matches){
            echo '<strong>No close page found</strong><p>Check for an existing service page before starting a draft.</p><a href="'.esc_url(add_query_arg(['bean'=>'write','seed'=>$row['keyword']],page_url('magic'))).'">Plan a draft</a>';
        }else{
            echo '<strong>'.(count($matches)>1?'Possible overlap · compare these pages':'Review this page first').'</strong>';
            foreach(array_slice($matches,0,3) as $id)echo '<p><a href="'.esc_url(get_permalink($id)).'" target="_blank" rel="noopener noreferrer">'.esc_html($pages[$id]['title']).'</a> · <a href="'.esc_url(get_edit_post_link($id)).'">Edit</a></p>';
        }
        echo '</div></article>';
    }
    if(!$ranked)echo '<p>No phrases in this group.</p>';
    foreach([-1=>'Previous',1=>'Next'] as $step=>$text){
        if($page+$step>0&&$page+$step<=ceil(count($ranked)/20))echo '<a class="button" href="'.esc_url(add_query_arg(['focus'=>$filter,'opp_page'=>$page+$step],$base).'#cl-results').'">'.esc_html($text).'</a> ';
    }
    echo '</section>';
}
function research_page(){
    opp_widget();
    opp_reports();
    echo '<details class="cl-extra"><summary>Advanced · Research briefs</summary>';
    research_brief_page();
    echo '</details>';
}

