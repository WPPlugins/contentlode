<?php
namespace WebSouth\ContentLode;
if (!defined('ABSPATH')) exit;
const COMP_REPORTS='clode_competitor_reports';
function comp_domain($value) {
    $v=strtolower(trim($value));
    if(strpos($v,'://')!==false) {
        $p=wp_parse_url($v);
        if(!is_array($p)||!in_array($p['scheme']??'',['https','http'],true)||isset($p['user'])||isset($p['pass'])||isset($p['port'])||!empty($p['query'])||!empty($p['fragment'])||!in_array($p['path']??'',['','/'],true))return '';
        $v=$p['host']??'';
    }
    $v=preg_replace('/^www\./','',rtrim($v,'.'));
    return strlen($v)<=253&&preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/D',$v)?$v:'';
}
function comp_number($v,$integer=false) {
    return is_numeric($v)&&is_finite((float)$v)&&(float)$v>=0?($integer?(int)$v:(float)$v):null;
}
function comp_rank($element) {
    if(!is_array($element)||($element['type']??'')!=='organic')return ['rank'=>null,'url'=>''];
    $rank=comp_number($element['rank_group']??null,true);
    $url=is_string($element['url']??null)?esc_url_raw($element['url'],['http','https']):'';
    return ['rank'=>$rank&&$rank<=1000?$rank:null,'url'=>$url];
}
function comp_parse($j,$mode,$limit) {
    $t=$j['tasks'][0]??[];
    if((int)($j['status_code']??0)!==20000||(int)($t['status_code']??0)!==20000)return failure('DataForSEO Labs task failed (code '.absint($t['status_code']??$j['status_code']??0).').');
    $result=$t['result'][0]??null;
    if(!is_array($result)||(!isset($result['items'])&&!array_key_exists('items',$result)))return failure('Unexpected Labs response. Existing report retained.');
    $items=$result['items']??[];
    if(!is_array($items))return failure('Unexpected Labs items.');
    $rows=[];
    foreach(array_slice($items,0,$limit) as $item) {
        if(!is_array($item))continue;
        $kd=$item['keyword_data']??[];
        if(!is_array($kd)||!is_string($kd['keyword']??null))continue;
        $keyword=clipped(sanitize_text_field($kd['keyword']),255);
        if(!$keyword)continue;
        $info=$kd['keyword_info']??[];
        $props=$kd['keyword_properties']??[];
        $intent=$kd['search_intent_info']['main_intent']??null;
        $a=comp_rank($mode==='ranked'?($item['ranked_serp_element']['serp_item']??[]):($item['first_domain_serp_element']??[]));
        $b=comp_rank($item['second_domain_serp_element']??[]);
        if(!$a['rank']||($mode==='shared'&&!$b['rank'])||($mode==='missing'&&$b['rank']))continue;
        $key=strtolower($keyword);
        $row=['keyword'=>$keyword,'volume'=>comp_number($info['search_volume']??null,true),'cpc'=>comp_number($info['cpc']??null),'difficulty'=>comp_number($props['keyword_difficulty']??null,true),'intent'=>is_string($intent)?sanitize_text_field($intent):'','competitor_rank'=>$a['rank'],'competitor_url'=>$a['url'],'site_rank'=>$b['rank'],'site_url'=>$b['url']];
        if(!isset($rows[$key])||$a['rank']<$rows[$key]['competitor_rank'])$rows[$key]=$row;
    }
    return ['total'=>comp_number($result['total_count']??null,true),'rows'=>array_values($rows),'received'=>count($items)];
}
function comp_fetch($mode,$site,$competitor,$location,$language,$limit) {
    if(!in_array($mode,['missing','shared','ranked'],true)||!$site||!$competitor||$site===$competitor||!$location||!preg_match('/^[a-z]{2,3}$/D',$language)||!in_array($limit,[50,100,200],true))return failure('Choose distinct valid domains, a location, language and result limit.');
    if(!secret('dataforseo')||!dfs_login())return failure('Configure DataForSEO login and API password in API & Integrations.');
    $ticket=begin_paid('dataforseo','Labs '.$mode,integration_settings()['keyword_allowance']);
    if(is_wp_error($ticket))return $ticket;
    $payload=['location_code'=>$location,'language_code'=>$language,'limit'=>$limit,'item_types'=>['organic'],'order_by'=>['keyword_data.keyword_info.search_volume,desc']];
    if($mode==='ranked') {
        $path='ranked_keywords';
        $payload['target']=$competitor;
    } else {
        $path='domain_intersection';
        $payload['target1']=$competitor;
        $payload['target2']=$site;
        $payload['intersections']=$mode==='shared';
    }
    $j=http_json('https://api.dataforseo.com/v3/dataforseo_labs/google/'.$path.'/live',headers_for('dataforseo'),[$payload],75);
    if(is_wp_error($j)) {
        finish_paid($ticket,'Failed');
        return $j;
    }
    $cost=comp_number($j['cost']??null);
    $parsed=comp_parse($j,$mode,$limit);
    finish_paid($ticket,is_wp_error($parsed)?'API task failed':'Returned',null,null,$cost);
    if(is_wp_error($parsed))return $parsed;
    $reports=get_option(COMP_REPORTS,[]);
    $id=wp_generate_uuid4();
    $reports=[$id=>array_merge($parsed,compact('mode','site','competitor','location','language','limit','cost'),['time'=>wp_date('Y-m-d H:i:s')])]+$reports;
    update_option(COMP_REPORTS,array_slice($reports,0,15,true),false);
    return true;
}
function comp_tokens($s) {
    $s=strtolower(remove_accents($s));
    $words=preg_split('/[^a-z0-9]+/',$s,-1,PREG_SPLIT_NO_EMPTY);
    $stop=['a','an','the','and','or','of','for','to','in','on','at','by','with','is','are','how','what','why','when','where','your','my','near','me','best','top','from','as'];
    return array_values(array_unique(array_diff($words,$stop)));
}
function comp_similarity($a,$b) {
    $a=comp_tokens($a);
    $b=comp_tokens($b);
    if(!$a||!$b)return 0;
    return count(array_intersect($a,$b))/count(array_unique(array_merge($a,$b)));
}
function comp_inventory() {
    $q=new \WP_Query(['post_type'=>['post','page'],'post_status'=>'publish','posts_per_page'=>501,'orderby'=>'ID','order'=>'ASC','no_found_rows'=>true]);
    $out=[];
    foreach(array_slice($q->posts,0,500) as $p) {
        if(!current_user_can('edit_post',$p->ID))continue;
        $kw=ns_get($p->ID,'keyword');
        $out[]=['id'=>$p->ID,'title'=>$p->post_title,'slug'=>$p->post_name,'keyword'=>is_string($kw)?$kw:''];
    }
    return ['pages'=>$out,'capped'=>count($q->posts)>500];
}
function comp_match($keyword,$inventory) {
    $best=null;
    $score=0;
    foreach($inventory as $p) {
        $s=max(comp_similarity($keyword,$p['title']),comp_similarity($keyword,$p['slug']),comp_similarity($keyword,$p['keyword']));
        if($s>$score) {
            $score=$s;
            $best=$p;
        }
    }
    return ['match'=>$score>=.5?$best:null,'similarity'=>$score];
}
function comp_priority($r) {
    $volume=$r['volume'];
    if($volume===null)return null;
    $d=$r['difficulty'];
    $ease=$d===null?.5:1-min(100,$d)/100;
    return round(min(60,log10(1+$volume)*15)+25*$ease+15*(1-min(100,$r['competitor_rank'])/100),1);
}
function comp_topic($keyword) {
    $s=strtolower($keyword);
    foreach(['Pricing / costs'=>'/\b(cost|costs|price|prices|pricing|fee|fees|cheap|affordable)\b/','Comparison'=>'/\b(vs|versus|alternative|alternatives|compare|comparison|best|top)\b/','Eligibility / requirements'=>'/\b(eligibility|eligible|requirements|qualify|qualification|certification|certified|license)\b/','Guides / questions'=>'/^(how|what|why|when|where|who)\b|\b(guide|tutorial|checklist)\b/','Local / geographic'=>'/\b(near me|nearby|local|county|city|state)\b/'] as $label=>$pattern)if(preg_match($pattern,$s))return $label;
    return 'Core topic / other';
}
function comp_consensus($reports,$base) {
    $seen=[];
    $out=[];
    foreach($reports as $id=>$r) {
        if($r['mode']!=='missing'||$r['site']!==$base['site']||$r['location']!==$base['location']||$r['language']!==$base['language']||isset($seen[$r['competitor']]))continue;
        $seen[$r['competitor']]=true;
        foreach($r['rows'] as $v) {
            $k=strtolower($v['keyword']);
            if(!isset($out[$k]))$out[$k]=['keyword'=>$v['keyword'],'domains'=>[],'volume'=>$v['volume'],'best_rank'=>$v['competitor_rank'],'report'=>$id];
            $out[$k]['domains'][]=$r['competitor'];
            $out[$k]['best_rank']=min($out[$k]['best_rank'],$v['competitor_rank']);
        }
    }
    $out=array_values(array_filter($out,function($v) {
        return count($v['domains'])>=2;
    }));
    usort($out,function($a,$b) {
        return (count($b['domains'])<=>count($a['domains']))?: (($b['volume']??-1)<=>($a['volume']??-1));
    });
    return $out;
}
function comp_seed_brief($seed) {
    $id=query_key('comp','');
    if(!$id||!$seed)return '';
    $r=get_option(COMP_REPORTS,[])[$id]??null;
    if(!$r)return '';
    foreach($r['rows'] as $v)if($v['keyword']===$seed) {
        return 'Editorial planning signal from DataForSEO Labs, retrieved '.$r['time'].'; competitor '.$r['competitor'].'; compared site '.$r['site'].'; report type '.$r['mode'].'; location '.$r['location'].'; language '.$r['language'].'. Competitor ranking '.$v['competitor_rank'].'; estimated monthly search volume '.($v['volume']??'unknown').'; organic keyword difficulty '.($v['difficulty']??'unknown').'. Review existing site coverage first; do not copy competitor content or publish these estimates as verified facts. Confirm search intent and factual claims independently.';
    }
    return '';
}
function comp_action($op) {
    return with_lock(function()use($op) {
        if($op==='comp_delete') {
            $id=sanitize_key(input('report'));
            $r=get_option(COMP_REPORTS,[]);
            unset($r[$id]);
            update_option(COMP_REPORTS,$r,false);
            return true;
        }
        if(input('confirm')!=='1')return failure('Confirm this may incur DataForSEO charges.');
        return comp_fetch(input('mode'),comp_domain(input('site')),comp_domain(input('competitor')),absint(input('location')),strtolower(trim(input('language'))),absint(input('limit')));
    });
}
function comp_csv_cell($v) {
    $s=is_scalar($v)?(string)$v:'';
    return preg_match('/^[\x00-\x20]*[=+\-@]/',$s)?"'".$s:$s;
}
add_action('admin_post_clode_comp_export',function() {
    if(!current_user_can('manage_options'))wp_die('Not authorized.',403);
    check_admin_referer('clode_comp_export');
    $id=query_key('report','');
    $r=get_option(COMP_REPORTS,[])[$id]??null;
    if(!$r)wp_die('Report not found.');
    nocache_headers();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="contentlode-competitor-'.$id.'.csv"');
    $f=fopen('php://output','w');
    fputcsv($f,['keyword','volume_estimate','cpc_usd','organic_difficulty','intent','competitor_rank','competitor_url','site_rank','site_url','priority_heuristic','topic_bucket','site','competitor','mode','location','language','retrieved'],',','"','');
    foreach($r['rows'] as $v)fputcsv($f,array_map(__NAMESPACE__.'\\comp_csv_cell',array_merge(array_values($v),[comp_priority($v),comp_topic($v['keyword']),$r['site'],$r['competitor'],$r['mode'],$r['location'],$r['language'],$r['time']])),',','"','');
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing php://output, not a filesystem path; WP_Filesystem cannot stream HTTP CSV.
    fclose($f);
    exit;
});
function comp_page() {
    $reports=get_option(COMP_REPORTS,[]);
    $id=query_key('report','');
    if(!isset($reports[$id]))$id=array_key_first($reports);
    $r=$reports[$id]??null;
    echo '<section class="clode-card"><h2>Competitor Intelligence</h2><p>DataForSEO Labs organic Google rankings. Missing keywords are absent from the compared domain in the provider dataset, not proof of missing site content. Rankings and search volume are estimates; reports are capped and not real-time.</p>';
    form_start('comp_fetch','competitors');
    field('site','Your domain',comp_domain(home_url()));
    field('competitor','Competitor domain');
    select_field('mode','Report type',['missing'=>'Competitor-only keywords (gap)','shared'=>'Shared organic keywords','ranked'=>'Competitor ranked keywords'],'missing');
    field('location','DataForSEO location code',2840,'number');
    field('language','Language code','en');
    select_field('limit','Maximum results',['50'=>'50','100'=>'100','200'=>'200'],'100');
    echo '<p>One paid Labs request per submission. Uses the DataForSEO budget allowance in Routing &amp; Budgets; actual reported costs can exceed the allowance.</p><label><input required type="checkbox" name="confirm" value="1"> I authorize this paid research request.</label>';
    submit('Run competitor report');
    echo '</section>';
    if(!$reports) {
        echo '<section class="clode-card"><p>No saved reports. Connect DataForSEO to begin.</p></section>';
        return;
    }
    echo '<section class="clode-card"><h2>Saved reports</h2><p>Latest 15 successful reports. Reopening or exporting does not call the API.</p>';
    foreach($reports as $k=>$v)echo '<p><a href="'.esc_url(add_query_arg('report',$k,page_url('competitors'))).'">'.esc_html($v['competitor'].' · '.$v['mode'].' · '.$v['time'].' · '.count($v['rows']).' rows').'</a></p>';
    echo '</section>';
    if(!$r)return;
    $local=comp_domain(home_url())===$r['site'];
    $inventory=$local?comp_inventory():['pages'=>[],'capped'=>false];
    $rows=$r['rows'];
    usort($rows,function($a,$b) {
        return (comp_priority($b)??-1)<=>(comp_priority($a)??-1);
    });
    $buckets=[];
    foreach($rows as $v) {
        $k=comp_topic($v['keyword']);
        $buckets[$k]=($buckets[$k]??0)+1;
    }
    echo '<section class="clode-card"><h2>'.esc_html($r['competitor'].' / '.$r['mode']).'</h2><p>'.esc_html('Compared site: '.$r['site'].' · Location: '.$r['location'].' · Language: '.$r['language'].' · Retrieved: '.$r['time'].' · Returned: '.$r['received'].' · Usable unique organic rows: '.count($rows).' · Provider total: '.($r['total']??'unknown').' · Reported cost: '.($r['cost']===null?'unknown':'$'.number_format($r['cost'],4))).'</p><p>Local inventory: '.count($inventory['pages']).' editable published posts/pages'.($inventory['capped']?' (first 500; incomplete)':'').($local?'':' (skipped: report site differs from this WordPress host)').'. Similarity uses title, slug and SEOPress keywords, not full text or semantic intent. Priority uses volume, difficulty and competitor position; it is not a forecast. Missing difficulty is neutral. Review all candidates for relevance.</p><p><a class="button" href="'.esc_url(wp_nonce_url(add_query_arg(['action'=>'clode_comp_export','report'=>$id],admin_url('admin-post.php')),'clode_comp_export')).'">Export CSV</a></p>';
    form_start('comp_delete','competitors');
    hidden_field('report',$id);
    submit('Delete this saved report');
    echo '</section><section class="clode-card"><h2>Editorial topic buckets</h2><p>Rule-based labels, not semantic clusters or validated search intent.</p>';
    foreach($buckets as $k=>$v)echo '<p>'.esc_html($k).' · '.absint($v).' keywords</p>';
    echo '</section><section class="clode-card"><h2>Cross-competitor opportunities</h2><p>Keywords missing from the compared domain and observed for at least two competitors in the latest saved gap report per competitor, within this same market. No additional API calls. Different retrieval times and result caps affect coverage.</p><table class="widefat striped"><thead><tr><th>Keyword</th><th>Competitors</th><th>Volume estimate</th><th>Best observed rank</th></tr></thead><tbody>';
    foreach(array_slice(comp_consensus($reports,$r),0,50) as $v)echo '<tr><td><a href="'.esc_url(add_query_arg(['seed'=>$v['keyword'],'comp'=>$v['report']],page_url('studio'))).'">'.esc_html($v['keyword']).'</a></td><td>'.esc_html(implode(', ',$v['domains'])).'</td><td>'.esc_html($v['volume']??'—').'</td><td>'.esc_html($v['best_rank']).'</td></tr>';
    echo '</tbody></table></section><section class="clode-card"><h2>Prioritized keyword opportunities</h2><div class="clode-scroll"><table class="widefat striped"><thead><tr><th>Keyword / intent</th><th>Volume</th><th>Difficulty</th><th>Competitor / site rank</th><th>Priority</th><th>Local coverage check</th><th>Action</th></tr></thead><tbody>';
    foreach($rows as $v) {
        $m=comp_match($v['keyword'],$inventory['pages']);
        echo '<tr><td><strong>'.esc_html($v['keyword']).'</strong><br><small>'.esc_html($v['intent']?:comp_topic($v['keyword'])).'</small></td><td>'.esc_html($v['volume']??'—').'</td><td>'.esc_html($v['difficulty']??'—').'</td><td>'.esc_html($v['competitor_rank'].' / '.($v['site_rank']??'—'));
        if($v['competitor_url'])echo '<br><a target="_blank" rel="noopener noreferrer" href="'.esc_url($v['competitor_url']).'">Competitor page</a>';
        echo '</td><td>'.esc_html(comp_priority($v)??'—').'</td><td>';
        if($m['match'])echo '<a href="'.esc_url(get_edit_post_link($m['match']['id'],'raw')).'">'.esc_html($m['match']['title']).'</a><br>Review existing content';
        else echo $local?'No strong title/keyword match; verify before creating':'Local check not applicable';
        echo '</td><td><a href="'.esc_url(add_query_arg(['seed'=>$v['keyword'],'comp'=>$id],page_url('studio'))).'">Open editorial brief</a></td></tr>';
    }
    echo '</tbody></table></div></section>';
}

