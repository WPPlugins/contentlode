<?php
namespace WebSouth\ContentLode;
if (!defined('ABSPATH')) exit;
const AG_NS='contentlode/v1';
const AG_CONFIG='clode_agent_config';
const AG_KEYS='clode_agent_keys';
const AG_INBOX='clode_agent_inbox';
const AG_EVENTS='clode_agent_events';
function ag_scopes() {
    return ['status'=>'Site status and estimated budget','inventory'=>'Public post/page inventory','reports'=>'Saved keyword, search and crawl reports (may contain business-sensitive data)','growth'=>'Growth task summaries','briefs'=>'Submit and read own editorial briefs'];
}
function ag_error($code,$message,$status) {
    return new \WP_Error('clode_agent_'.$code,$message,['status'=>$status]);
}
function ag_enabled() {
    return (bool)get_option(AG_CONFIG,0);
}
function ag_keys() {
    return get_option(AG_KEYS,[]);
}
function ag_inbox() {
    return get_option(AG_INBOX,[]);
}
function ag_log($id,$action,$ref='') {
    $a=get_option(AG_EVENTS,[]);
    array_unshift($a,['time'=>time(),'agent'=>$id,'action'=>$action,'ref'=>$ref]);
    update_option(AG_EVENTS,array_slice($a,0,200),false);
}
function ag_token_parts($token) {
    if(!is_string($token)||!preg_match('/^clg_([a-f0-9]{16})\.([a-f0-9]{64})$/D',$token,$m))return null;
    return [$m[1],$m[2]];
}
function ag_key_valid($key,$secret,$scope,$now) {
    return is_array($key)&&empty($key['revoked'])&&($key['expires']??0)>$now&&is_string($key['hash']??null)&&hash_equals($key['hash'],hash('sha256',$secret))&&in_array($scope,$key['scopes']??[],true);
}
function ag_auth($r,$scope) {
    if(!ag_enabled())return ag_error('disabled','Agent gateway is disabled.',403);
    if(!is_ssl())return ag_error('https','HTTPS is required.',403);
    $parts=ag_token_parts($r->get_header('x-contentlode-key'));
    if(!$parts)return ag_error('auth','Valid scoped agent key required.',401);
    $key=ag_keys()[$parts[0]]??null;
    if(!ag_key_valid($key,$parts[1],$scope,time()))return ag_error('auth','Valid scoped agent key required.',403);
    return $parts[0];
}
function ag_permission($r,$scope) {
    $a=ag_auth($r,$scope);
    return is_wp_error($a)?$a:true;
}
function ag_response($data,$code=200) {
    $r=new \WP_REST_Response($data,$code);
    $r->header('Cache-Control','private, no-store, max-age=0');
    $r->header('Vary','X-ContentLode-Key');
    return $r;
}
function ag_page_args($r) {
    $p=$r->get_param('page');
    $n=$r->get_param('limit');
    return [is_scalar($p)?max(1,min(100,(int)$p)):1,is_scalar($n)?max(1,min(50,(int)$n)):25];
}
function ag_slice($rows,$r) {
    [$page,$limit]=ag_page_args($r);
    $rows=array_values($rows);
    return ['page'=>$page,'limit'=>$limit,'total'=>count($rows),'rows'=>array_slice($rows,($page-1)*$limit,$limit)];
}
function ag_fields($row,$fields) {
    return array_intersect_key($row,array_fill_keys($fields,true));
}
function ag_status() {
    $s=settings();
    $i=integration_settings();
    $l=ledger_state();
    $g=gr_state();
    return ['version'=>VERSION,'site'=>home_url('/'),'generation_enabled'=>(bool)$s['enabled'],'growth_paused'=>gr_paused(),'task_counts'=>array_count_values(array_column($g['tasks'],'status')),'budget'=>['daily_allowance_used'=>(float)$l['daily'],'monthly_allowance_used'=>(float)$l['monthly'],'daily_limit'=>(float)$i['daily_budget'],'monthly_limit'=>(float)$i['monthly_budget'],'currency'=>'USD','estimated'=>true],'publishing'=>'human approval only'];
}
function ag_inventory($r) {
    [$page,$limit]=ag_page_args($r);
    $q=new \WP_Query(['post_type'=>['post','page'],'post_status'=>'publish','has_password'=>false,'posts_per_page'=>$limit,'paged'=>$page,'orderby'=>'ID','order'=>'ASC','ignore_sticky_posts'=>true]);
    $rows=[];
    foreach($q->posts as $p) {
        if($p->post_status!=='publish'||!empty($p->post_password)||!in_array($p->post_type,['post','page'],true))continue;
        $rows[]=['id'=>$p->ID,'title'=>$p->post_title,'type'=>$p->post_type,'url'=>get_permalink($p),'modified_gmt'=>$p->post_modified_gmt];
    }
    return ['page'=>$page,'limit'=>$limit,'total'=>(int)$q->found_posts,'rows'=>$rows];
}
function ag_report($r) {
    $kind=$r->get_param('kind');
    if(in_array($kind,['totals','pages','previous','queries','pairs','ga4'],true)) {
        $v=google_reports()[$kind]??null;
        if(!$v)return ag_error('missing','No saved report.',404);
        return ['kind'=>$kind,'source'=>'cached Google report','meta'=>ag_fields($v,['time','period','property','host','truncated'])]+ag_slice($v['rows']??[],$r);
    }
    if($kind==='competitors') {
        $all=get_option(COMP_REPORTS,[]);
        $rows=[];
        foreach($all as $id=>$v)$rows[]=['id'=>$id]+ag_fields($v,['time','site','competitor','mode','location','language'])+['row_count'=>count($v['rows']??[])];
        return ['kind'=>$kind]+ag_slice($rows,$r);
    }
    if($kind==='competitor') {
        $id=$r->get_param('report_id');
        if(!is_string($id))return ag_error('invalid','Provide report_id.',400);
        $v=get_option(COMP_REPORTS,[])[$id]??null;
        if(!$v)return ag_error('missing','No saved report.',404);
        return ['kind'=>$kind,'meta'=>ag_fields($v,['time','site','competitor','mode','location','language'])]+ag_slice($v['rows']??[],$r);
    }
    if($kind==='crawl') {
        $v=get_option(TC_STATE,[]);
        if(($v['status']??'')!=='complete')return ag_error('missing','No completed crawl.',404);
        return ['kind'=>$kind,'meta'=>ag_fields($v,['started','status','home','limited'])]+ag_slice(tc_report($v),$r);
    }
    return ag_error('invalid','Unknown report.',400);
}
function ag_growth($r) {
    $g=gr_state();
    $rows=[];
    foreach($g['tasks'] as $t)$rows[]=ag_fields($t,['id','kind','title','reason','source','priority','post','keyword','seen','status','draft']);
    return ['last_scan'=>$g['last_scan'],'paused'=>gr_paused()]+ag_slice($rows,$r);
}
function ag_brief_payload($body) {
    if(!is_array($body))return ag_error('invalid','JSON object required.',400);
    $limits=['request_id'=>80,'topic'=>250,'keyword'=>255,'brief'=>6000];
    foreach($limits as $k=>$n) {
        if(!is_string($body[$k]??null)||strlen($body[$k])>$n||trim($body[$k])==='')return ag_error('invalid','Missing or invalid '.$k.'.',400);
    }
    if(!preg_match('/^[A-Za-z0-9_-]{8,80}$/D',$body['request_id']))return ag_error('invalid','Invalid request_id.',400);
    $kind=$body['kind']??'post';
    if(!in_array($kind,['post','page'],true))return ag_error('invalid','kind must be post or page.',400);
    $words=$body['words']??1200;
    if(!is_int($words)||$words<400||$words>2500)return ag_error('invalid','words must be an integer from 400 to 2500.',400);
    $source=$body['source_post']??0;
    if(!is_int($source)||$source<0)return ag_error('invalid','source_post must be a nonnegative integer.',400);
    $v=['request_id'=>$body['request_id'],'topic'=>sanitize_text_field($body['topic']),'keyword'=>sanitize_text_field($body['keyword']),'brief'=>sanitize_textarea_field($body['brief']),'kind'=>$kind,'words'=>$words,'source_post'=>$source];
    foreach(['topic','keyword','brief'] as $k)if(trim($v[$k])==='')return ag_error('invalid','Empty '.$k.'.',400);
    return $v;
}
function ag_submit($r) {
    if(strlen($r->get_body())>16000)return ag_error('size','Request too large.',413);
    $v=ag_brief_payload($r->get_json_params());
    if(is_wp_error($v))return $v;
    $result=with_lock(function()use($r,$v) {
        $agent=ag_auth($r,'briefs');
        if(is_wp_error($agent))return $agent;
        $in=ag_inbox();
        $id=hash('sha256',$agent.'|'.$v['request_id']);
        $finger=hash('sha256',serialize($v));
        if(isset($in[$id]))return hash_equals($in[$id]['fingerprint'],$finger)?ag_response(ag_public_brief($in[$id]),200):ag_error('conflict','request_id was already used with different content.',409);
        if(count($in)>=250)return ag_error('full','Inbox full; ask an administrator to archive/export externally.',429);
        $count=0;
        foreach($in as $b)if($b['agent']===$agent&&$b['created']>=time()-86400)++$count;
        if($count>=10)return ag_error('limit','Ten submissions per agent per rolling day.',429);
        if($v['source_post']) {
            $p=get_post($v['source_post']);
            if(!$p||$p->post_status!=='publish'||!empty($p->post_password)||!in_array($p->post_type,['post','page'],true))return ag_error('source','Source must be a public post or page.',400);
        }
        $in[$id]=$v+['id'=>$id,'agent'=>$agent,'fingerprint'=>$finger,'created'=>time(),'status'=>'pending'];
        if(!update_option(AG_INBOX,$in,false))return ag_error('storage','Could not save brief.',500);
        ag_log($agent,'submit',$id);
        return ag_response(ag_public_brief($in[$id]),201);
    });
    return is_wp_error($result)&&method_exists($result,'get_error_code')&&$result->get_error_code()==='clode_busy'?ag_error('busy','Another operation is running. Retry with the same request_id.',409):$result;
}
function ag_public_brief($b) {
    return ag_fields($b,['id','request_id','topic','keyword','brief','kind','words','source_post','created','status']);
}
function ag_own_briefs($r) {
    $agent=ag_auth($r,'briefs');
    if(is_wp_error($agent))return $agent;
    $rows=[];
    foreach(array_reverse(ag_inbox(),true) as $b)if($b['agent']===$agent)$rows[]=ag_public_brief($b);
    return ag_slice($rows,$r);
}
function ag_register() {
    foreach([['/status','GET','status','ag_status'],['/inventory','GET','inventory','ag_inventory'],['/reports/(?P<kind>[a-z]+)','GET','reports','ag_report'],['/growth','GET','growth','ag_growth'],['/briefs','GET','briefs','ag_own_briefs'],['/briefs','POST','briefs','ag_submit']] as $spec) {
        [$path,$method,$scope,$fn]=$spec;
        register_rest_route(AG_NS,$path,['methods'=>$method,'permission_callback'=>function($r)use($scope) {
            return ag_permission($r,$scope);
        },'callback'=>function($r)use($scope,$fn) {
            $a=ag_auth($r,$scope);
            if(is_wp_error($a))return $a;
            $result=call_user_func(__NAMESPACE__.'\\'.$fn,$r);
            return is_wp_error($result)||$result instanceof \WP_REST_Response?$result:ag_response($result);
        }]);
    }
}
add_action('rest_api_init',__NAMESPACE__.'\\ag_register');
add_filter('rest_post_dispatch',function($response,$server,$request) {
    if(strpos($request->get_route(),'/'.AG_NS.'/')===0&&$response instanceof \WP_REST_Response) {
        $response->header('Cache-Control','private, no-store, max-age=0');
        $response->header('Vary','X-ContentLode-Key');
    }
    return $response;
},10,3);
function ag_create_key($label,$scopes,$days) {
    if(!is_ssl())return failure('HTTPS is required to issue a key.');
    $keys=ag_keys();
    if(count($keys)>=50)return failure('Key inventory full (50 retained keys).');
    $scopes=array_values(array_intersect(array_keys(ag_scopes()),$scopes));
    if(!$label||!$scopes)return failure('Supply a label and at least one scope.');
    $id=bin2hex(random_bytes(8));
    $secret=bin2hex(random_bytes(32));
    $keys[$id]=['label'=>$label,'hash'=>hash('sha256',$secret),'scopes'=>$scopes,'created'=>time(),'expires'=>time()+86400*max(1,min(90,$days)),'revoked'=>false];
    if(!update_option(AG_KEYS,$keys,false))return failure('Could not save key.');
    ag_log($id,'create');
    return 'clg_'.$id.'.'.$secret;
}
function ag_action($op) {
    if($op==='ag_disable') {
        update_option(AG_CONFIG,0,false);
        return ag_enabled()?failure('Could not disable gateway. Verify database access.'):true;
    }
    return with_lock(function()use($op) {
        if($op==='ag_enable') {
            if(input('ack')!=='1')return failure('Confirm HTTPS and data access before enabling.');
            update_option(AG_CONFIG,1,false);
            return ag_enabled()?true:failure('Could not enable gateway.');
        }
        if($op==='ag_create') {
            $scopes=[];
            foreach(ag_scopes() as $k=>$label)if(input('scope_'.$k)==='1')$scopes[]=$k;
            return ag_create_key(clipped(sanitize_text_field(input('label')),80),$scopes,absint(input('days',30)));
        }
        if($op==='ag_revoke') {
            $id=input('agent');
            $keys=ag_keys();
            if(!isset($keys[$id]))return failure('Unknown key.');
            $keys[$id]['revoked']=true;
            update_option(AG_KEYS,$keys,false);
            if(empty(ag_keys()[$id]['revoked']))return failure('Could not revoke key. Disable the gateway and verify database access.');
            ag_log($id,'revoke');
            return true;
        }
        if($op==='ag_review') {
            $id=input('brief_id');
            $in=ag_inbox();
            $status=input('decision');
            if(!isset($in[$id])||!in_array($status,['reviewed','dismissed'],true)||$in[$id]['status']!=='pending')return failure('Invalid brief or decision.');
            $in[$id]['status']=$status;
            update_option(AG_INBOX,$in,false);
            ag_log($in[$id]['agent'],$status,$id);
            return true;
        }
        return failure('Unknown agent operation.');
    });
}
function ag_page() {
    echo '<section class="clode-card"><h2>Agent Gateway</h2><p><strong>'.esc_html(ag_enabled()?'ENABLED':'DISABLED').'</strong> · HTTPS only · scoped, expiring keys · no paid calls or publication via agents.</p><p>REST base: <code>'.esc_html(rest_url(AG_NS.'/')).'</code></p><p>Exclude this namespace from CDN and host caching. Never share provider credentials, private content or personal information with agents. Reports may contain sensitive search queries and analytics.</p>';
    if(ag_enabled()) {
        form_start('ag_disable','agents');
        submit('Disable gateway');
    } else {
        form_start('ag_enable','agents');
        echo '<label><input type="checkbox" name="ack" value="1" required> I authorize scoped access over HTTPS and have configured cache exclusion.</label>';
        submit('Enable gateway');
    }
    echo '</section><section class="clode-card"><h2>Issue an agent key</h2><p>Copy once; only its SHA-256 hash is stored. Use separate keys for each bot.</p>';
    form_start('ag_create','agents');
    field('label','Agent name (e.g. Ruth)');
    field('days','Expires in days (1–90)',30,'number');
    foreach(ag_scopes() as $k=>$label)echo '<label><input type="checkbox" name="scope_'.esc_attr($k).'" value="1"> '.esc_html($label).'</label>';
    submit('Create scoped key');
    echo '<h3>Issued keys</h3>';
    foreach(ag_keys() as $id=>$k) {
        echo '<p><strong>'.esc_html($k['label']).'</strong> · '.esc_html($id).' · '.esc_html(implode(', ',$k['scopes'])).' · '.esc_html($k['revoked']?'revoked':($k['expires']<=time()?'expired':'expires '.wp_date('Y-m-d',$k['expires']))).'</p>';
        if(!$k['revoked']) {
            form_start('ag_revoke','agents');
            hidden_field('agent',$id);
            submit('Revoke key');
        }
    }
    echo '</section><section class="clode-card"><h2>Agent editorial inbox</h2><p>Untrusted agent submissions. Review evidence and authorization before copying into Content Studio. No task automatically executes.</p>';
    foreach(array_reverse(ag_inbox(),true) as $id=>$b) {
        echo '<details><summary>'.esc_html($b['topic'].' · '.$b['status'].' · '.$b['agent']).'</summary><p>Keyword: '.esc_html($b['keyword']).' · '.esc_html($b['kind']).' · '.absint($b['words']).' words · source #'.absint($b['source_post']).'</p><pre style="white-space:pre-wrap">'.esc_html($b['brief']).'</pre>';
        if($b['status']==='pending') {
            echo '<p><a href="'.esc_url(add_query_arg(['seed'=>$b['topic'],'agent_brief'=>$id],page_url('studio'))).'">Open reviewed brief in Content Studio</a> (verify target and edit before paid generation)</p>';
            foreach(['reviewed'=>'Mark reviewed','dismissed'=>'Dismiss'] as $k=>$label) {
                form_start('ag_review','agents');
                hidden_field('brief_id',$id);
                hidden_field('decision',$k);
                submit($label);
            }
        }
        echo '</details>';
    }
    echo '</section><section class="clode-card"><h2>Recent agent write and key events</h2>';
    foreach(get_option(AG_EVENTS,[]) as $e)echo '<p>'.esc_html(wp_date('Y-m-d H:i',$e['time']).' · '.$e['agent'].' · '.$e['action'].' · '.$e['ref']).'</p>';
    echo '</section>';
}
function ag_seed_record() {
    if(!current_user_can('manage_options'))return null;
    $id=query_text('agent_brief');
    if(!is_string($id)||!preg_match('/^[a-f0-9]{64}$/D',$id))return null;
    $b=ag_inbox()[$id]??null;
    if(!$b||$b['status']!=='pending')return null;
    return $b;
}
function ag_seed_brief($source=false) {
    $b=ag_seed_record();
    if(!$b||((bool)$b['source_post'])!==$source)return '';
    return 'UNVERIFIED AGENT BRIEF — review and correct before generating. Target keyword: '.$b['keyword'].'. Requested type: '.$b['kind'].', words: '.$b['words'].', source post: '.$b['source_post'].'. Confirm correct form and fields before generation. Editorial directions: '.$b['brief'];
}

