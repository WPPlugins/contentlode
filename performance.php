<?php
namespace WebSouth\ContentLode;
if (!defined('ABSPATH')) exit;
const GOOGLE_CONFIG='clode_google_config';
const GOOGLE_REPORTS='clode_google_reports';
const GOOGLE_SITES='clode_google_sites';
const GOOGLE_SCOPES=['https://www.googleapis.com/auth/webmasters.readonly','https://www.googleapis.com/auth/analytics.readonly'];
function google_config() {
    return wp_parse_args(get_option(GOOGLE_CONFIG,[]),['client'=>'','secret'=>'','refresh'=>'','scopes'=>[],'site'=>'','property'=>'','host'=>wp_parse_url(home_url(),PHP_URL_HOST),'days'=>28]);
}
function google_callback_uri() {
    return admin_url('admin-post.php?action=clode_google_callback','https');
}
function google_reports() {
    return get_option(GOOGLE_REPORTS,[]);
}
function google_notice($r) {
    set_transient('clode_notice_'.get_current_user_id(),['ok'=>!is_wp_error($r),'message'=>is_wp_error($r)?$r->get_error_message():'Google connection authorized. Select your properties and refresh reports.'],120);
    wp_safe_redirect(page_url('google'));
    exit;
}
function google_form_request($url,$body) {
    $r=wp_safe_remote_post($url,['body'=>$body,'timeout'=>15,'redirection'=>0,'sslverify'=>true,'limit_response_size'=>65536]);
    if(is_wp_error($r))return failure('Google OAuth connection failed. No secret was logged.');
    $code=(int)wp_remote_retrieve_response_code($r);
    if($code<200||$code>=300)return failure('Google OAuth returned HTTP '.$code.'. Verify OAuth credentials, consent, redirect URI and authorization.');
    $j=json_decode(wp_remote_retrieve_body($r),true);
    return is_array($j)?$j:failure('Invalid Google OAuth response.');
}
function google_token() {
    $c=google_config();
    $s=unseal($c['secret']);
    $r=unseal($c['refresh']);
    if(!$c['client']||!$s||!$r)return failure('Authorize Google first, or reconnect if encryption keys have changed.');
    $j=google_form_request('https://oauth2.googleapis.com/token',['client_id'=>$c['client'],'client_secret'=>$s,'refresh_token'=>$r,'grant_type'=>'refresh_token']);
    if(is_wp_error($j))return $j;
    return is_string($j['access_token']??null)&&$j['access_token']!==''?$j['access_token']:failure('Google returned no access token. Reconnect Google.');
}
function google_scope_list($raw) {
    return array_values(array_intersect(GOOGLE_SCOPES,preg_split('/\s+/',trim((string)$raw))));
}
function google_state_valid($saved,$given,$uid,$client,$now) {
    return is_array($saved)&&is_string($given)&&strlen($given)===64&&isset($saved['state'],$saved['user'],$saved['client'],$saved['expires'])&&hash_equals($saved['state'],$given)&&(int)$saved['user']===(int)$uid&&hash_equals($saved['client'],$client)&&$saved['expires']>=$now;
}
function google_start() {
    $c=google_config();
    if(!is_ssl()||strpos(google_callback_uri(),'https://')!==0)return failure('HTTPS is required for Google authorization.');
    if(!$c['client']||!unseal($c['secret']))return failure('Save your OAuth client ID and secret first.');
    $state=bin2hex(random_bytes(32));
    $verifier=rtrim(strtr(base64_encode(random_bytes(48)),'+/','-_'),'=');
    $challenge=rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=');
    set_transient('clode_google_state_'.get_current_user_id(),['state'=>$state,'user'=>get_current_user_id(),'client'=>$c['client'],'config_stamp'=>hash('sha256',$c['secret'].'|'.$c['refresh']),'verifier'=>$verifier,'expires'=>time()+600],600);
    $url='https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query(['client_id'=>$c['client'],'redirect_uri'=>google_callback_uri(),'response_type'=>'code','scope'=>implode(' ',GOOGLE_SCOPES),'access_type'=>'offline','prompt'=>'consent','state'=>$state,'code_challenge'=>$challenge,'code_challenge_method'=>'S256'],'','&',PHP_QUERY_RFC3986);
    $allow_google=static function($hosts,$host) {
        if($host==='accounts.google.com')$hosts[]='accounts.google.com';
        return $hosts;
    };
    add_filter('allowed_redirect_hosts',$allow_google,10,2);
    wp_safe_redirect($url);
    remove_filter('allowed_redirect_hosts',$allow_google,10);
    exit;
}
add_action('admin_post_clode_google_callback',function() {
    if(!current_user_can('manage_options'))wp_die('Not authorized.',403);
    $key='clode_google_state_'.get_current_user_id();
    $saved=get_transient($key);
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth callback verifies a single-use, user-bound state and PKCE below.
    $state=is_string($_GET['state']??null)?sanitize_text_field(wp_unslash($_GET['state'])):'';
    $c=google_config();
    if(!google_state_valid($saved,$state,get_current_user_id(),$c['client'],time())||!hash_equals($saved['config_stamp']??'',hash('sha256',$c['secret'].'|'.$c['refresh'])))google_notice(failure('Invalid or expired OAuth state. Start authorization again.'));
    delete_transient($key);
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Opaque OAuth code must not be altered; validated as printable ASCII and sent only to Google after state verification.
    $code=is_string($_GET['code']??null)?wp_unslash($_GET['code']):'';
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified OAuth state, read-only error indicator.
    if(!$code||strlen($code)>4096||!preg_match('/^[\x21-\x7e]+$/D',$code)||isset($_GET['error']))google_notice(failure('Google authorization was declined or incomplete.'));
    $r=with_lock(function()use($c,$saved,$code) {
        if(google_config()!==$c)return failure('Google configuration changed during authorization. Reconnect.');
        $j=google_form_request('https://oauth2.googleapis.com/token',['client_id'=>$c['client'],'client_secret'=>unseal($c['secret']),'code'=>$code,'redirect_uri'=>google_callback_uri(),'grant_type'=>'authorization_code','code_verifier'=>$saved['verifier']]);
        if(is_wp_error($j))return $j;
        $scopes=google_scope_list($j['scope']??'');
        if(!$scopes||!is_string($j['refresh_token']??null)||!$j['refresh_token'])return failure('Google did not return offline authorization. Reconnect and approve the requested read-only scopes.');
        $v=seal($j['refresh_token']);
        if(is_wp_error($v))return $v;
        $c['refresh']=$v;
        $c['scopes']=$scopes;
        update_option(GOOGLE_CONFIG,$c,false);
        delete_option(GOOGLE_REPORTS);
        delete_option(GOOGLE_SITES);
        return true;
    });
    google_notice($r);
});
function google_has_scope($key) {
    $c=google_config();
    return !empty($c['refresh'])&&in_array(GOOGLE_SCOPES[$key==='gsc'?0:1],$c['scopes'],true);
}
function google_valid_site($s) {
    if(preg_match('/^sc-domain:[a-z0-9.-]+$/iD',$s))return true;
    $u=wp_parse_url($s);
    return is_array($u)&&in_array($u['scheme']??'',['https','http'],true)&&!empty($u['host'])&&!isset($u['user'],$u['pass'])&&!isset($u['user'])&&!isset($u['pass'])&&!isset($u['query'])&&!isset($u['fragment'])&&strlen($s)<=500;
}
function google_valid_host($s) {
    return preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/iD',$s)&&strlen($s)<=253;
}
function google_periods($days,$now=null) {
    $days=in_array((int)$days,[7,28,90],true)?(int)$days:28;
    $end=new \DateTimeImmutable('@'.($now??time()));
    $end=$end->setTimezone(new \DateTimeZone('America/Los_Angeles'))->setTime(0,0)->modify('-3 days');
    $start=$end->modify('-'.($days-1).' days');
    $prevEnd=$start->modify('-1 day');
    $prevStart=$prevEnd->modify('-'.($days-1).' days');
    return ['start'=>$start->format('Y-m-d'),'end'=>$end->format('Y-m-d'),'prev_start'=>$prevStart->format('Y-m-d'),'prev_end'=>$prevEnd->format('Y-m-d')];
}
function google_get_sites($token) {
    $j=http_json('https://www.googleapis.com/webmasters/v3/sites',['Authorization'=>'Bearer '.$token],null,15);
    if(is_wp_error($j))return $j;
    $rows=[];
    foreach($j['siteEntry']??[] as $v) {
        $site=$v['siteUrl']??'';
        if(is_string($site)&&google_valid_site($site))$rows[]=['site'=>$site,'permission'=>sanitize_text_field($v['permissionLevel']??'')];
    }
    update_option(GOOGLE_SITES,array_slice($rows,0,200),false);
    return true;
}
function google_gsc_rows($j,$keys) {
    $out=[];
    foreach($j['rows']??[] as $r) {
        if(!is_array($r)||count($r['keys']??[])!==count($keys))continue;
        foreach(['clicks','impressions','ctr','position'] as $metric)if(!is_numeric($r[$metric]??null))continue 2;
        $v=[];
        foreach($keys as $i=>$key)$v[$key]=clipped(sanitize_text_field((string)$r['keys'][$i]),2000);
        foreach(['clicks','impressions','ctr','position'] as $key)$v[$key]=is_numeric($r[$key]??null)?max(0,(float)$r[$key]):0;
        $out[]=$v;
    }
    return $out;
}
function google_gsc_fetch($token,$c,$kind) {
    if(!google_valid_site($c['site']))return failure('Select or enter a valid Search Console property.');
    $p=google_periods($c['days']);
    $dims=['pages'=>['page'],'queries'=>['query'],'pairs'=>['query','page'],'previous'=>['page'],'totals'=>[]][$kind]??null;
    if($dims===null)return failure('Unknown report.');
    $prev=$kind==='previous';
    $body=['startDate'=>$prev?$p['prev_start']:$p['start'],'endDate'=>$prev?$p['prev_end']:$p['end'],'dimensions'=>$dims,'type'=>'web','dataState'=>'final','rowLimit'=>$kind==='totals'?1:500];
    $j=http_json('https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($c['site']).'/searchAnalytics/query',['Authorization'=>'Bearer '.$token],$body,25);
    if(is_wp_error($j))return $j;
    return ['property'=>$c['site'],'period'=>$p,'days'=>(int)$c['days'],'time'=>wp_date('Y-m-d H:i:s'),'rows'=>google_gsc_rows($j,$dims),'limit'=>$body['rowLimit']];
}
function google_ga_rows($j) {
    $out=[];
    foreach($j['rows']??[] as $r) {
        $d=$r['dimensionValues']??[];
        $m=$r['metricValues']??[];
        if(count($d)!==1||count($m)!==3||!is_string($d[0]['value']??null)||!is_numeric($m[0]['value']??null)||!is_numeric($m[1]['value']??null)||!is_numeric($m[2]['value']??null))continue;
        $out[]=['path'=>clipped(sanitize_text_field($d[0]['value']??''),2000),'views'=>max(0,(int)($m[0]['value']??0)),'users'=>max(0,(int)($m[1]['value']??0)),'engagement_seconds'=>max(0,(float)($m[2]['value']??0))];
    }
    return $out;
}
function google_ga_fetch($token,$c) {
    if(!preg_match('/^\d{1,20}$/D',$c['property'])||!google_valid_host($c['host']))return failure('Enter a numeric GA4 property ID and valid website hostname.');
    $p=google_periods($c['days']);
    $body=['dateRanges'=>[['startDate'=>$p['start'],'endDate'=>$p['end']]],'dimensions'=>[['name'=>'pagePath']],'metrics'=>[['name'=>'screenPageViews'],['name'=>'activeUsers'],['name'=>'userEngagementDuration']],'dimensionFilter'=>['filter'=>['fieldName'=>'hostName','stringFilter'=>['matchType'=>'EXACT','value'=>$c['host'],'caseSensitive'=>false]]],'orderBys'=>[['metric'=>['metricName'=>'screenPageViews'],'desc'=>true]],'limit'=>'500'];
    $j=http_json('https://analyticsdata.googleapis.com/v1beta/properties/'.$c['property'].':runReport',['Authorization'=>'Bearer '.$token],$body,25);
    if(is_wp_error($j))return $j;
    return ['property'=>$c['property'],'host'=>$c['host'],'period'=>$p,'days'=>(int)$c['days'],'time'=>wp_date('Y-m-d H:i:s'),'rows'=>google_ga_rows($j),'limit'=>500,'row_count'=>(int)($j['rowCount']??0),'thresholded'=>!empty($j['metadata']['subjectToThresholding']),'other_row'=>!empty($j['metadata']['dataLossFromOtherRow'])];
}
function google_action($op) {
    if($op==='google_start')return google_start();
    return with_lock(function()use($op) {
        $c=google_config();
        if($op==='google_save') {
            $client=trim(input('client'));
            $secret=trim(input('secret'));
            $site=trim(input('site'));
            $property=trim(input('property'));
            $host=strtolower(trim(input('host')));
            $days=(int)input('days');
            if($client&&!preg_match('/^[a-zA-Z0-9._-]{1,250}\.apps\.googleusercontent\.com$/D',$client))return failure('Invalid Google OAuth web client ID.');
            if($secret&&(strlen($secret)>1024||preg_match('/[\x00-\x20]/',$secret)))return failure('Invalid client secret.');
            if(($site&&!google_valid_site($site))||($property&&!preg_match('/^\d{1,20}$/D',$property))||!google_valid_host($host)||!in_array($days,[7,28,90],true))return failure('Check property, hostname and date range.');
            $changed=$client!==$c['client']||$secret!=='';
            if($changed) {
                $c['refresh']='';
                $c['scopes']=[];
                if($client!==$c['client'])$c['secret']='';
            }
            if($secret) {
                $v=seal($secret);
                if(is_wp_error($v))return $v;
                $c['secret']=$v;
            }
            if($changed||$site!==$c['site']||$property!==$c['property']||$host!==$c['host']||$days!==$c['days'])delete_option(GOOGLE_REPORTS);
            if($changed)delete_option(GOOGLE_SITES);
            $c=array_merge($c,compact('client','site','property','host','days'));
            update_option(GOOGLE_CONFIG,$c,false);
            return true;
        }
        if($op==='google_disconnect'||$op==='google_revoke') {
            if($op==='google_revoke'&&$c['refresh']) {
                $token=unseal($c['refresh']);
                if(!$token)return failure('Cannot decrypt token; disconnect locally and revoke in your Google account.');
                $r=wp_safe_remote_post('https://oauth2.googleapis.com/revoke',['body'=>['token'=>$token],'timeout'=>15,'redirection'=>0,'sslverify'=>true,'limit_response_size'=>4096]);
                if(is_wp_error($r)||(int)wp_remote_retrieve_response_code($r)!==200)return failure('Google revocation not confirmed. Disconnect locally or revoke from your Google account.');
            }
            $c['refresh']='';
            $c['scopes']=[];
            update_option(GOOGLE_CONFIG,$c,false);
            delete_option(GOOGLE_REPORTS);
            delete_option(GOOGLE_SITES);
            delete_transient('clode_google_state_'.get_current_user_id());
            return true;
        }
        if($op==='google_clear_reports') {
            delete_option(GOOGLE_REPORTS);
            return true;
        }
        if(!google_has_scope($op==='google_ga4'?'ga4':'gsc'))return failure('The required read-only Google permission is missing. Reconnect Google.');
        $token=google_token();
        if(is_wp_error($token))return $token;
        if($op==='google_sites')return google_get_sites($token);
        $kind=$op==='google_ga4'?'ga4':sanitize_key(input('report'));
        if(!in_array($kind,$op==='google_ga4'?['ga4']:['pages','queries','pairs','previous','totals'],true))return failure('Unknown report type.');
        $r=$kind==='ga4'?google_ga_fetch($token,$c):google_gsc_fetch($token,$c,$kind);
        if(is_wp_error($r))return $r;
        $all=google_reports();
        $all[$kind]=$r;
        update_option(GOOGLE_REPORTS,$all,false);
        return true;
    });
}
function google_page() {
    $c=google_config();
    echo '<section class="clode-card"><h2>Google connections</h2><p>Bring your own Google Cloud OAuth web application. Read-only Search Console and GA4 scopes. No analytics data is sent to an AI provider by this module. Refresh tokens and client secrets use the existing encrypted vault. The OAuth consent screen may require test users or verification for commercial distribution.</p><p>Authorized redirect URI: <code>'.esc_html(google_callback_uri()).'</code></p>';
    form_start('google_save','google');
    clode_credential_field('client','Google OAuth web client ID',$c['client'],'text','','https://console.cloud.google.com/auth/clients','Get OAuth credentials');
    field('secret','Client secret (leave blank to keep existing)','','password',!empty($c['secret'])?'Encrypted secret stored.':'No secret stored.');
    field('site','Search Console property',$c['site'],'text','Exact URL-prefix property including trailing slash, or sc-domain:example.com.');
    field('property','GA4 numeric property ID',$c['property'],'text','Not a G- measurement ID.');
    field('host','GA4 website hostname',$c['host']);
    select_field('days','Report window',['7'=>'7 days','28'=>'28 days','90'=>'90 days'],(string)$c['days']);
    submit('Save Google configuration');
    echo '<p>Search Console: '.esc_html(google_has_scope('gsc')?'Authorized (not yet verified by report)':'Not authorized').' · GA4: '.esc_html(google_has_scope('ga4')?'Authorized (not yet verified by report)':'Not authorized').'</p>';
    form_start('google_start','google');
    submit('Authorize / reconnect Google');
    if($c['refresh']) {
        form_start('google_disconnect','google');
        submit('Disconnect locally and clear reports');
        form_start('google_revoke','google');
        submit('Revoke Google grant and clear reports');
    }
    if(google_has_scope('gsc')) {
        form_start('google_sites','google');
        submit('List accessible Search Console properties');
    }
    echo '<p>Changing credentials or property settings clears incompatible cached reports. Disconnect does not revoke the grant at Google; use Revoke or your Google account permissions.</p></section>';
    $sites=get_option(GOOGLE_SITES,[]);
    if($sites) {
        echo '<section class="clode-card"><h2>Accessible Search Console properties</h2>';
        foreach($sites as $s)echo '<p><code>'.esc_html($s['site']).'</code> · '.esc_html($s['permission']).'</p>';
        echo '</section>';
    }
}
function google_report_form($key,$label) {
    form_start($key==='ga4'?'google_ga4':'google_gsc','performance');
    echo '<input type="hidden" name="report" value="'.esc_attr($key).'">';
    submit($label);
}
function google_report_label($r,$prev=false) {
    $p=$r['period'];
    return ($prev?$p['prev_start'].' – '.$p['prev_end']:$p['start'].' – '.$p['end']).' · Retrieved '.$r['time'].' · '.count($r['rows']).' returned rows (cap '.$r['limit'].')';
}
function google_delta($a,$b) {
    return $b>0?100*($a-$b)/$b:null;
}
function google_same_period($a,$b) {
    return isset($a['period'],$b['period'],$a['property'],$b['property'])&&$a['period']===$b['period']&&$a['property']===$b['property'];
}
function google_table($rows,$columns) {
    echo '<div class="clode-scroll"><table class="widefat striped"><thead><tr>';
    foreach($columns as $label)echo '<th>'.esc_html($label).'</th>';
    echo '</tr></thead><tbody>';
    foreach($rows as $row) {
        echo '<tr>';
        foreach($columns as $k=>$label) {
            $v=$row[$k]??'—';
            echo '<td>'.esc_html(is_scalar($v)?(string)$v:'—').'</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}
function performance_page() {
    $c=google_config();
    $all=google_reports();
    echo '<section class="clode-card"><h2>Search performance</h2><p>Refresh individual reports using your read-only Google connection. Each report is stored locally; no paid AI call. Search Console uses final web search data and a three-day buffer. GA4 uses the same date labels in the property timezone. These are capped top-row samples, not complete exports. Google may omit anonymized queries and thresholded data.</p><p><a href="'.esc_url(page_url('google')).'">Configure Google connections</a></p><div class="clode-two">';
    foreach(['totals'=>'Refresh Search Console totals','pages'=>'Refresh top pages','previous'=>'Refresh previous-period pages','queries'=>'Refresh top queries','pairs'=>'Refresh query + page pairs','ga4'=>'Refresh GA4 pages'] as $k=>$label)google_report_form($k,$label);
    echo '</div>';
    form_start('google_clear_reports','performance');
    submit('Clear cached reports');
    echo '</section>';
    if(isset($all['totals'])) {
        $r=$all['totals'];
        $v=$r['rows'][0]??null;
        echo '<section class="clode-card"><h2>Search Console totals</h2><p>'.esc_html(google_report_label($r)).'</p>';
        if($v) {
            echo '<div class="clode-grid">';
            foreach(['Clicks'=>number_format_i18n($v['clicks']),'Impressions'=>number_format_i18n($v['impressions']),'CTR'=>number_format_i18n($v['ctr']*100,2).'%','Average position'=>number_format_i18n($v['position'],1)] as $k=>$n)echo '<section class="clode-card"><small>'.esc_html($k).'</small><h2>'.esc_html($n).'</h2></section>';
            echo '</div>';
        } else echo '<p>No rows returned. Do not infer zero traffic from missing data.</p>';
        echo '</section>';
    }
    foreach(['pages'=>'Top search pages','queries'=>'Top search queries','pairs'=>'Query / landing page','previous'=>'Previous-period pages'] as $k=>$title) {
        if(!isset($all[$k]))continue;
        $r=$all[$k];
        $compare=$k==='pages'&&isset($all['previous'])&&google_same_period($r,$all['previous']);
        $prev=$compare?array_column($all['previous']['rows'],null,'page'):[];
        $rows=[];
        foreach(array_slice($r['rows'],0,100) as $v) {
            $v['ctr']=number_format_i18n($v['ctr']*100,2).'%';
            $v['position']=number_format_i18n($v['position'],1);
            if($compare) {
                $d=isset($prev[$v['page']])?google_delta($v['clicks'],$prev[$v['page']]['clicks']):null;
                $v['change']=$d===null?'—':number_format_i18n($d,1).'%';
            }
            $rows[]=$v;
        }
        $cols=[];
        if($k==='queries'||$k==='pairs')$cols['query']='Query';
        if($k!=='queries')$cols['page']='Page';
        $cols+=['clicks'=>'Clicks','impressions'=>'Impressions','ctr'=>'CTR','position'=>'Avg. position'];
        if($compare)$cols['change']='Clicks vs prior';
        echo '<section class="clode-card"><h2>'.esc_html($title).'</h2><p>'.esc_html(google_report_label($r,$k==='previous')).' · Showing up to 100 rows. Missing comparison is unknown, not zero.</p>';
        google_table($rows,$cols);
        echo '</section>';
    }
    if(isset($all['ga4'])) {
        $r=$all['ga4'];
        echo '<section class="clode-card"><h2>GA4 page performance</h2><p>'.esc_html(google_report_label($r).' · Host '.$r['host']).' · Active users are per page and not additive. Engagement seconds are total per page. '.($r['thresholded']?' Google indicates thresholding.':'').($r['other_row']?' Google indicates aggregation into (other).':'').'</p>';
        google_table(array_slice($r['rows'],0,100),['path'=>'Page path','views'=>'Views','users'=>'Active users','engagement_seconds'=>'Engagement seconds']);
        echo '</section>';
    }
}
function gap_candidates($rows,$minimum=50) {
    $out=[];
    foreach($rows as $r) {
        if($r['impressions']<$minimum||!$r['query']||!$r['page'])continue;
        $signals=[];
        if($r['position']>=4&&$r['position']<=20)$signals[]='Position 4–20: review intent and coverage';
        if($r['position']<=10&&$r['position']>0&&$r['ctr']<.02)$signals[]='CTR below 2%: review search snippet';
        if(!$signals)continue;
        $r['signal']=implode(' · ',$signals);
        $r['priority']=$r['impressions']*(1-min(1,$r['ctr']));
        $out[]=$r;
    }
    usort($out,function($a,$b) {
        return $b['priority']<=>$a['priority'];
    });
    return $out;
}
function gap_overlap($rows,$minimum=50) {
    $groups=[];
    foreach($rows as $v) {
        if($v['impressions']<$minimum||!$v['query']||!$v['page'])continue;
        $groups[$v['query']][$v['page']]=$v['impressions'];
    }
    $out=[];
    foreach($groups as $q=>$pages)if(count($pages)>1)$out[]=['query'=>$q,'pages'=>implode(" | ",array_keys($pages)),'count'=>count($pages),'impressions'=>array_sum($pages)];
    usort($out,function($a,$b) {
        return $b['impressions']<=>$a['impressions'];
    });
    return $out;
}
function gap_local_id($url) {
    $u=wp_parse_url($url);
    $home=wp_parse_url(home_url());
    if(!is_array($u)||strtolower($u['host']??'')!==strtolower($home['host']??'')||!in_array($u['scheme']??'',['https','http'],true))return 0;
    $id=url_to_postid($url);
    return $id&&get_post_status($id)==='publish'&&in_array(get_post_type($id),['page','post'],true)&&current_user_can('edit_post',$id)?$id:0;
}
function gap_seed_brief($seed) {
    $gap=query_text('gap');
    if(!$seed||!preg_match('/^[a-f0-9]{64}$/D',$gap))return '';
    $r=google_reports()['pairs']??null;
    if(!$r)return '';
    foreach(gap_candidates($r['rows']) as $v)if($v['query']===$seed&&hash_equals(hash('sha256',$v['query'].'|'.$v['page']),$gap)) {
        return 'Search Console observed the query "'.$v['query'].'" for '.$v['page'].' during '.$r['period']['start'].' to '.$r['period']['end'].'. Review existing coverage and avoid duplicate content. Use the data for editorial planning only; do not publish analytics figures as claims. Verify facts with primary sources.';
    }
    return '';
}
function gap_page() {
    $r=google_reports()['pairs']??null;
    echo '<section class="clode-card"><h2>Content opportunities</h2><p>First-party search signals only. Rules: at least 50 impressions; average position 4–20 or top-ten position with CTR below 2%. These thresholds are review heuristics, not predicted uplift or Google ranking rules. Multiple pages receiving impressions for a query may be legitimate; review before consolidating. This does not identify competitor-only keywords or prove missing content.</p><p><a href="'.esc_url(page_url('performance')).'">Refresh query + page report</a></p>';
    if(!$r) {
        echo '<p>No query/page report yet.</p></section>';
        return;
    }
    echo '<p>'.esc_html(google_report_label($r)).'</p><table class="widefat striped"><thead><tr><th>Query / landing page</th><th>Impressions</th><th>CTR</th><th>Position</th><th>Review signal</th><th>Action</th></tr></thead><tbody>';
    foreach(array_slice(gap_candidates($r['rows']),0,100) as $v) {
        $id=gap_local_id($v['page']);
        echo '<tr><td><strong>'.esc_html($v['query']).'</strong><br><small>'.esc_html($v['page']).'</small></td><td>'.esc_html($v['impressions']).'</td><td>'.esc_html(number_format_i18n($v['ctr']*100,2)).'%</td><td>'.esc_html(number_format_i18n($v['position'],1)).'</td><td>'.esc_html($v['signal']).'</td><td>';
        if($id)echo '<a href="'.esc_url(get_edit_post_link($id,'raw')).'">Review existing page</a><br>';
        echo '<a href="'.esc_url(add_query_arg(['seed'=>$v['query'],'gap'=>hash('sha256',$v['query'].'|'.$v['page'])],page_url('studio'))).'">Open draft brief</a></td></tr>';
    }
    echo '</tbody></table></section><section class="clode-card"><h2>Possible query overlap</h2><p>Query appears on multiple sampled URLs with at least 50 impressions each. Investigate search intent and internal linking; no automatic changes.</p>';
    google_table(array_slice(gap_overlap($r['rows']),0,50),['query'=>'Query','pages'=>'Observed pages','count'=>'Page count','impressions'=>'Sample impressions']);
    echo '</section>';
}

