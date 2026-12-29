<?php
namespace WebSouth\ContentLode;
if (!defined('ABSPATH')) exit;

function dfs_signature() {
    return hash_hmac('sha256',wp_json_encode([dfs_login(),secret('dataforseo')]),wp_salt('auth'));
}
function dfs_record_result($ok) {
    $s=integration_settings();
    $s['providers']['dataforseo']['last_lookup']=[
        'ok'=>$ok, 'time'=>wp_date('Y-m-d H:i:s'), 'signature'=>dfs_signature()
    ];
    update_option(INTEGRATIONS,$s,false);
}
function connection_summary($id) {
    $p=provider_config($id);
    if($id!=='dataforseo') {
        if(!empty($p['core_enabled'])&&provider_ready($id))return ['WordPress connector ready','Capability checked; no inference sent.',true];
        return ['Connector setup required','Enable the exact provider/model in WordPress and confirm here. Old direct keys are not used for generation.',false];
    }
    if(!secret($id)||($id==='dataforseo'&&!dfs_login()))return ['Not set up','',false];
    if($id==='dataforseo') {
        $last=$p['last_lookup']??[];
        if(isset($last['signature'])&&hash_equals($last['signature'],dfs_signature())) {
            return $last['ok']?['Connected','Last successful search · '.$last['time'],true]:
                ['Search failed','Last attempt · '.$last['time'].'. Check the error before trying again.',false];
        }
        $old=get_option(RESEARCH,[]);
        if(!empty($old['time'])&&!empty($old['rows'])) {
            return ['Past search found','Last successful search · '.$old['time'].'. Current login unverified.',false];
        }
        return ['Details saved','Your first search will check this connection.',false];
    }
    if(strpos($p['tested'],'Response received')!==false)return ['Connected',$p['tested'],true];
    if(strpos($p['tested'],'Failed')!==false)return ['Test failed',$p['tested'],false];
    return ['Key saved','No recent test for this setup.',false];
}
function simple_home() {
    $status=connection_summary('dataforseo');
    $r=ux_readiness();
    $writer=$r['ai']&&$r['enabled'];
    $cards=[
        [add_query_arg('bean','health',page_url('magic')),'Check my website','See which pages could use attention. Nothing gets changed.','Free'],
        [page_url('research'),'Find my opportunities','See how often people search for a service you offer.','Free preview · Paid search requires approval'],
        [add_query_arg('bean','write',page_url('magic')),'Write a blog post','Tell us what to write about. You review the draft before publishing.',$writer?'Writing may cost money':'Set up writing first']
    ];
    echo '<section class="clode-card cl-start"><h2>What would you like to do?</h2><p>Choose a task. Opening a tool is free.</p>';
    foreach($cards as $c) {
        echo '<a class="cl-choice" href="'.esc_url($c[0]).'"><div><strong>'.esc_html($c[1]).'</strong><small>'.esc_html($c[2]).'</small></div><span>'.esc_html($c[3]).' →</span></a>';
    }
    echo '</section><section class="clode-card"><h2>Your setup</h2><p>Keyword searches · '.esc_html($status[0]).'</p>';
    if($status[1])echo '<p>'.esc_html($status[1]).'</p>';
    echo '<div class="ux-actions">';
    ux_link('setup','My business');
    ux_link('integrations','Connect services');
    ux_link('routing','Spending limits');
    echo '</div></section>';
}
function cl_money($n) {
    return '$'.number_format((float)$n,abs($n-round($n,2))>0.000001?4:2,'.',',');
}
function budget_problem($s,$l,$amount) {
    $issues=[];
    foreach(['daily'=>'Daily','monthly'=>'Monthly'] as $key=>$label) {
        $limit=$s[$key.'_budget'];
        if($l[$key]+$amount>$limit+1e-8)$issues[]=$label.' limit '.cl_money($limit).' ('.cl_money($l[$key]).' used or reserved).';
    }
    return $issues?'Request stopped before sending. '.implode(' ',$issues).' This request needs '.cl_money($amount).' of available budget.':'';
}
