<?php
namespace WebSouth\ContentLode;
if (!defined('ABSPATH')) exit;
const STRAT_AUDIT='clode_strategy_audit_v1';
const STRAT_PLAN='clode_strategy_plan_v1';
const STRAT_CAP=500;
function st_text($s) {
    return trim(preg_replace('/\s+/u',' ',html_entity_decode(wp_strip_all_tags((string)$s),ENT_QUOTES|ENT_HTML5,'UTF-8'))??'');
}
function st_len($s) {
    return function_exists('mb_strlen')?mb_strlen($s):strlen($s);
}
function st_keywords($s) {
    return array_values(array_unique(array_filter(array_map('trim',preg_split('/[,\r\n]+/',(string)$s)))));
}
function st_tokens($s) {
    return comp_tokens($s);
}
function st_jaccard($a,$b) {
    if(!$a||!$b)return 0;
    return count(array_intersect($a,$b))/count(array_unique(array_merge($a,$b)));
}
// Resolve only HTTP(S) links on the same host/port as the site. Preserve queries for plain permalinks.
function st_url_key($href,$base,$home) {
    $href=trim(html_entity_decode((string)$href,ENT_QUOTES|ENT_HTML5,'UTF-8'));
    if($href===''||$href[0]==='#'||preg_match('/[\x00-\x20\\\\]/',$href))return '';
    $b=wp_parse_url($base);
    $h=wp_parse_url($home);
    if(!is_array($b)||!is_array($h))return '';
    if(strpos($href,'//')===0)$href=($b['scheme']??'https').':'.$href;
    $p=wp_parse_url($href);
    if(!is_array($p)||isset($p['user'])||isset($p['pass']))return '';
    if(isset($p['scheme'])&&!in_array(strtolower($p['scheme']),['https','http'],true))return '';
    if(isset($p['host'])) {
        if(strtolower($p['host'])!==strtolower($h['host']??'')||($p['port']??null)!==($h['port']??null))return '';
        $path=$p['path']??'/';
    }
    else {
        if(isset($p['scheme']))return '';
        $path=$p['path']??'';
        if($path==='')$path=$b['path']??'/';
        elseif($path[0]!=='/') {
            $bp=$b['path']??'/';
            $path=substr($bp,0,strrpos($bp,'/')+1).$path;
        }
    }
    $parts=[];
    foreach(explode('/',$path) as $v) {
        if($v===''||$v==='.')continue;
        if($v==='..') {
            array_pop($parts);
            continue;
        }
        $parts[]=$v;
    }
    $key='/'.implode('/',$parts);
    $query=$p['query']??'';
    if($query!=='') {
        $args=[];
        parse_str($query,$args);
        foreach(array_keys($args) as $k)if(strpos($k,'utm_')===0||in_array($k,['gclid','fbclid'],true))unset($args[$k]);
        ksort($args);
        if($args)$key.='?'.http_build_query($args);
    }
    return $key;
}
function st_schema($html) {
    $out=['count'=>0,'invalid'=>0,'types'=>[]];
    preg_match_all('~<script\b[^>]*\btype\s*=\s*(["\'])application/ld\+json\1[^>]*>(.*?)</script\s*>~is',$html,$m);
    foreach($m[2]??[] as $json) {
        $out['count']++;
        $v=json_decode(trim($json),true);
        if(!is_array($v)||json_last_error()!==JSON_ERROR_NONE) {
            $out['invalid']++;
            continue;
        }
        $stack=[$v];
        $seen=0;
        while($stack&&++$seen<=200) {
            $node=array_pop($stack);
            foreach($node as $k=>$item) {
                if($k==='@type') {
                    foreach((array)$item as $t)if(is_string($t))$out['types'][]=clipped($t,100);
                } elseif(is_array($item))$stack[]=$item;
            }
        }
    }
    $out['types']=array_values(array_unique($out['types']));
    return $out;
}
function st_html($html) {
    $schema=st_schema($html);
    $html=preg_replace('~<(script|style|template)\b[^>]*>.*?</\1\s*>~is',' ',$html)??'';
    $headings=[];
    preg_match_all('~<h([1-6])\b[^>]*>(.*?)</h\1\s*>~is',$html,$m,PREG_SET_ORDER);
    foreach(array_slice($m,0,200) as $h)$headings[]=['level'=>(int)$h[1],'text'=>clipped(st_text($h[2]),180)];
    preg_match('~<p\b[^>]*>(.*?)</p\s*>~is',$html,$p);
    $intro=st_text($p[1]??'');
    $links=[];
    $images=0;
    $missing=0;
    $empty=0;
    $external=0;
    $source_links=0;
    if(class_exists('WP_HTML_Tag_Processor')) {
        $tag=new \WP_HTML_Tag_Processor($html);
        $n=0;
        while($tag->next_tag()&&++$n<=15000) {
            $name=$tag->get_tag();
            if($name==='A') {
                $href=$tag->get_attribute('href');
                if(is_string($href)&&count($links)<300)$links[]=clipped($href,2000);
            } elseif($name==='IMG') {
                $images++;
                $alt=$tag->get_attribute('alt');
                if(!is_string($alt))$missing++;
                elseif(trim($alt)==='')$empty++;
            }
        }
    }
    return ['words'=>words($html),'headings'=>$headings,'intro_words'=>words($intro),'links'=>$links,'images'=>$images,'missing_alt'=>$missing,'empty_alt'=>$empty,'schema'=>$schema,'body_tokens'=>array_slice(st_tokens(clipped(st_text($html),14000)),0,200)];
}
function st_page_flags($p,$minimum) {
    $flags=[];
    $add=function($type,$note)use(&$flags) {
        $flags[]=['type'=>$type,'note'=>$note];
    };
    if($p['words']<$minimum)$add('Content','Short stored body; verify page purpose and rendered content.');
    if(!$p['seo_title'])$add('Metadata','No custom title in supported SEO fields; inspect effective title.');
    elseif(st_len($p['seo_title'])>65)$add('Metadata','Custom title exceeds 65 characters; review snippet display.');
    if(!$p['description'])$add('Metadata','No custom description in supported SEO fields.');
    elseif(st_len($p['description'])>165)$add('Metadata','Custom description exceeds 165 characters; review snippet display.');
    if(!$p['keyword'])$add('Targeting','No saved primary target keyword.');
    else {
        $kw=st_tokens(st_keywords($p['keyword'])[0]??'');
        if($kw) {
            foreach(['title'=>'Post title','slug'=>'URL slug'] as $key=>$label) {
                if($key==='slug'&&$p['front'])continue;
                $coverage=count(array_intersect($kw,st_tokens($p[$key])))/count($kw);
                if($coverage<.6)$add('Targeting',$label.' has limited lexical overlap with primary target; review search intent.');
            }
            if($p['seo_title']&&count(array_intersect($kw,st_tokens($p['seo_title'])))/count($kw)<.6)$add('Targeting','Custom SEO title has limited lexical overlap with primary target.');
        }
    }
    $h1=0;
    $prev=0;
    $skips=0;
    foreach($p['headings'] as $h) {
        $l=$h['level'];
        if($l===1)$h1++;
        if($l>$prev+1&&$prev>0)$skips++;
        $prev=$l;
    }
    if($h1>0)$add('Structure','Stored body contains '.$h1.' H1 heading(s); check theme-generated heading before editing.');
    if($h1>0&&!empty($kw)) {
        foreach($p['headings'] as $h)if($h['level']===1&&count(array_intersect($kw,st_tokens($h['text'])))/count($kw)<.6) {
            $add('Targeting','Stored H1 has limited lexical overlap with primary target.');
            break;
        }
    }
    if($skips)$add('Structure','Stored heading levels skip a level; review hierarchy.');
    if(!$p['headings']&&$p['words']>=400)$add('Structure','Long stored body without section headings.');
    if($p['words']>=400&&($p['intro_words']<12||$p['intro_words']>120))$add('AIO / GEO','Review opening answer or summary for clarity; first paragraph is missing, very short or long.');
    if($p['missing_alt'])$add('Accessibility',$p['missing_alt'].' stored image tag(s) missing ALT attribute.');
    if($p['empty_alt'])$add('Accessibility',$p['empty_alt'].' empty ALT attribute(s); decorative images may be correct.');
    if($p['words']>=600&&!$p['external'])$add('AIO / GEO','No external HTTP(S) link observed; where factual claims need support, add relevant primary sources.');
    if($p['schema']['invalid'])$add('Schema','Invalid JSON in stored JSON-LD; inspect source.');
    if($p['canonical'])$add('Indexing','Custom canonical exists; verify intended target.');
    if($p['noindex'])$add('Indexing','Stored noindex flag; verify intent.');
    if(!$p['inbound']&&!$p['front'])$add('Internal links','No incoming body link observed in scanned inventory; menu and rendered links not measured.');
    return $flags;
}
function st_audit($minimum) {
    $q=new \WP_Query(['post_type'=>['post','page'],'post_status'=>'publish','posts_per_page'=>STRAT_CAP+1,'orderby'=>'ID','order'=>'ASC','no_found_rows'=>true,'ignore_sticky_posts'=>true]);
    $home=home_url('/');
    $pages=[];
    $keys=[];
    $truncated=0;
    foreach(array_slice($q->posts,0,STRAT_CAP) as $p) {
        if(!current_user_can('edit_post',$p->ID)||!empty($p->post_password))continue;
        $url=get_permalink($p);
        if(!$url)continue;
        $html=$p->post_content;
        if(strlen($html)>120000) {
            $html=substr($html,0,120000);
            $truncated++;
        }
        $v=st_html($html);
        $id=(int)$p->ID;
        $meta=function($key)use($id) {
            $v=get_post_meta($id,$key,true);
            return is_scalar($v)?clipped((string)$v,1000):'';
        };
        $key=st_url_key($url,$url,$home);
        if($key!=='')$keys[$key]=$id;
        $pages[$id]=array_merge($v,['id'=>$id,'title'=>clipped(st_text($p->post_title),250),'slug'=>$p->post_name,'url'=>$url,'type'=>$p->post_type,'front'=>$id===(int)get_option('page_on_front'),'keyword'=>ns_get($id,'keyword'),'seo_title'=>ns_get($id,'seo_title'),'description'=>ns_get($id,'seo_description'),'canonical'=>ns_get($id,'canonical'),'noindex'=>ns_noindex($id),'modified'=>$p->post_modified_gmt,'inbound'=>0,'outbound'=>[],'external'=>0]);
    }
    foreach($pages as $id=>&$p) {
        foreach($p['links'] as $href) {
            $key=st_url_key($href,$p['url'],$home);
            if($key!==''&&isset($keys[$key])&&$keys[$key]!==$id)$p['outbound'][]=$keys[$key];
            elseif($key===''&&preg_match('~^https?://~i',$href))$p['external']++;
        }
        $p['outbound']=array_values(array_unique($p['outbound']));
        unset($p['links']);
    }
    unset($p);
    foreach($pages as $p)foreach($p['outbound'] as $id)$pages[$id]['inbound']++;
    $overlap=[];
    $groups=[];
    foreach($pages as $id=>&$p) {
        $p['flags']=st_page_flags($p,$minimum);
        foreach(st_keywords($p['keyword']) as $kw) {
            $k=implode(' ',st_tokens($kw));
            if($k!=='')$groups[$k][]=$id;
        }
    }
    unset($p);
    foreach($groups as $k=>$ids) {
        $ids=array_values(array_unique($ids));
        if(count($ids)>1)$overlap[]=['keyword'=>$k,'ids'=>$ids];
    }
    $dupes=[];
    $ids=array_keys($pages);
    $sets=[];
    foreach($pages as $id=>$p)$sets[$id]=array_fill_keys($p['body_tokens'],true);
    for($i=0;$i<count($ids);$i++) {
        for($j=$i+1;$j<count($ids);$j++) {
            if(count($dupes)>=200)break 2;
            $a=$pages[$ids[$i]];
            $b=$pages[$ids[$j]];
            if($a['words']<100||$b['words']<100)continue;
            $ta=$sets[$a['id']];
            $tb=$sets[$b['id']];
            if(count($ta)<35||count($tb)<35||min(count($ta),count($tb))/max(count($ta),count($tb))<.8)continue;
            $n=count(array_intersect_key($ta,$tb));
            $sim=$n/(count($ta)+count($tb)-$n);
            if($sim>=.85)$dupes[]=[$a['id'],$b['id'],round($sim*100)];
        }
    }
    // Save only a bounded vocabulary for link suggestions, not source article bodies.
    foreach($pages as &$p)$p['body_tokens']=array_slice($p['body_tokens'],0,200);
    unset($p);
    return ['time'=>wp_date('Y-m-d H:i:s'),'minimum'=>$minimum,'capped'=>count($q->posts)>STRAT_CAP,'truncated'=>$truncated,'pages'=>$pages,'overlap'=>$overlap,'dupes'=>$dupes];
}
function st_link_suggestions($pages,$id) {
    $p=$pages[$id]??null;
    if(!$p)return [];
    $out=[];
    $source=st_tokens($p['title'].' '.$p['keyword'].' '.$p['slug']);
    foreach($pages as $other) {
        if($other['id']===$id||in_array($other['id'],$p['outbound'],true)||$other['noindex'])continue;
        $target=st_tokens($other['title'].' '.$other['keyword']);
        if(!$target)continue;
        $topic=st_jaccard($source,$target);
        $body=count(array_intersect($p['body_tokens'],$target))/count($target);
        $score=round(100*(.65*$topic+.35*$body));
        if($topic>=.20&&$score>=25)$out[]=['id'=>$other['id'],'score'=>$score,'reason'=>'Shared title/keyword vocabulary and terms found in source body.'];
    }
    usort($out,function($a,$b) {
        return $b['score']<=>$a['score'];
    });
    return array_slice($out,0,12);
}
function st_intent($row) {
    $v=strtolower($row['intent']??'');
    return in_array($v,['informational','commercial','transactional','navigational'],true)?$v:comp_topic($row['keyword']);
}
function st_cluster($rows,$inventory) {
    $unique=[];
    foreach($rows as $r) {
        $kw=trim($r['keyword']??'');
        if(!$kw)continue;
        $key=strtolower($kw);
        if(!isset($unique[$key]))$unique[$key]=['keyword'=>clipped($kw,255),'volume'=>is_numeric($r['volume']??null)?max(0,(int)$r['volume']):null,'intent'=>st_intent($r)];
    }
    $rows=array_slice(array_values($unique),0,250);
    usort($rows,function($a,$b) {
        return ($b['volume']??-1)<=>($a['volume']??-1);
    });
    $clusters=[];
    foreach($rows as $r) {
        $best=-1;
        $score=0;
        $tokens=st_tokens($r['keyword']);
        foreach($clusters as $i=>$c) {
            if($r['intent']!==$c['intent'])continue;
            $s=st_jaccard($tokens,st_tokens($c['pillar']));
            if($s>=.67&&$s>$score) {
                $best=$i;
                $score=$s;
            }
        }
        if($best<0) {
            $clusters[]=['pillar'=>$r['keyword'],'intent'=>$r['intent'],'volume'=>$r['volume'],'members'=>[$r]];
        } else $clusters[$best]['members'][]=$r;
    }
    foreach($clusters as &$c) {
        $match=comp_match($c['pillar'],$inventory);
        $c['existing']=$match['match'];
        $c['similarity']=$match['similarity'];
        $c['action']=$c['existing']?'Review / expand existing page':'Investigate a new pillar or supporting page';
    }
    unset($c);
    return $clusters;
}
function st_decay($current,$previous) {
    if(!is_array($current)||!is_array($previous)||!google_same_period($current,$previous))return [];
    $old=array_column($previous['rows'],null,'page');
    $out=[];
    foreach($current['rows'] as $v) {
        $p=$old[$v['page']]??null;
        if(!$p||$p['clicks']<10||$p['clicks']-$v['clicks']<5)continue;
        $change=100*($v['clicks']-$p['clicks'])/$p['clicks'];
        if($change<=-20)$out[]=['page'=>$v['page'],'prior'=>$p['clicks'],'current'=>$v['clicks'],'change'=>round($change,1),'lost'=>$p['clicks']-$v['clicks']];
    }
    usort($out,function($a,$b) {
        return $b['lost']<=>$a['lost'];
    });
    return $out;
}
function st_action($op) {
    return with_lock(function()use($op) {
        if($op==='st_scan') {
            $r=st_audit(max(100,min(3000,absint(input('minimum',500)))));
            update_option(STRAT_AUDIT,$r,false);
            return true;
        }
        if($op==='st_clear') {
            delete_option(STRAT_AUDIT);
            delete_option(STRAT_PLAN);
            return true;
        }
        $source=sanitize_key(input('source'));
        $rows=[];
        $label='Manual keyword list';
        if($source==='manual') {
            $raw=clipped(sanitize_textarea_field(input('keywords')),20000);
            foreach(preg_split('/[\r\n]+/',$raw) as $kw)if(trim($kw)!=='')$rows[]=['keyword'=>trim($kw)];
        } elseif($source==='research') {
            $r=get_option(RESEARCH,[]);
            if(empty($r['rows']))return failure('Run keyword research before creating a plan.');
            $label='Saved keyword research · '.$r['time'].' · location '.$r['location'].' · '.$r['language'];
            foreach($r['rows']??[] as $v)$rows[]=['keyword'=>$v['keyword'],'volume'=>$v['volume']??$v['search_volume']??null];
        } else {
            $r=get_option(COMP_REPORTS,[])[$source]??null;
            if(!$r)return failure('Choose an available keyword report.');
            $rows=$r['rows'];
            $label='Competitor '.$r['competitor'].' · '.$r['mode'].' · location '.$r['location'].' · '.$r['language'].' · '.$r['time'];
        }
        if(!$rows)return failure('Enter keywords or select a populated saved report.');
        $inv=comp_inventory();
        $clusters=st_cluster($rows,$inv['pages']);
        update_option(STRAT_PLAN,['time'=>wp_date('Y-m-d H:i:s'),'source'=>$label,'capped'=>count($rows)>250||$inv['capped'],'clusters'=>$clusters],false);
        return true;
    });
}
function st_seed_brief($seed) {
    if(query_text('strategy')===''||query_text('strategy')==='0'||!$seed)return '';
    $p=get_option(STRAT_PLAN,[]);
    foreach($p['clusters']??[] as $c)if($c['pillar']===$seed) {
        return 'Editorial planning cluster (lexical heuristic, not verified SERP intent). Source: '.$p['source'].'. Candidate supporting searches: '.implode('; ',array_column($c['members'],'keyword')).'. Review intent and existing coverage; use supporting terms only where relevant. Do not publish search estimates as factual claims. '.($c['existing']?'Potential existing content: '.$c['existing']['title'].'. Review or expand it rather than create a duplicate.':'No close lexical match in sampled inventory; confirm before creating a page.');
    }
    return '';
}
function st_edit($p) {
    return '<a href="'.esc_url(get_edit_post_link($p['id'],'raw')).'">'.esc_html($p['title']).'</a>';
}
function st_table($headers,$rows) {
    echo '<div class="clode-scroll"><table class="widefat striped"><thead><tr>';
    foreach($headers as $h)echo '<th>'.esc_html($h).'</th>';
    echo '</tr></thead><tbody>';
    foreach($rows as $r) {
        echo '<tr>';
        foreach($r as $v)echo '<td>'.wp_kses_post($v).'</td>';
        echo '</tr>';
    }
    if(!$rows)echo '<tr><td colspan="'.count($headers).'">No matching signals in this sample.</td></tr>';
    echo '</tbody></table></div>';
}
function st_page() {
    $a=get_option(STRAT_AUDIT,[]);
    $plan=get_option(STRAT_PLAN,[]);
    $pages=$a['pages']??[];
    echo '<section class="clode-card"><div class="clode-provider-head"><div><small>LOCAL INTELLIGENCE · NO PAID API CALLS</small><h2>SEO, AIO &amp; GEO strategy</h2></div><span class="clode-status">Review first</span></div><p>Build a stored-body inventory, identify editorial and linking signals, group saved keywords into candidate topic clusters, and turn them into a reviewable plan. This is not a rendered site crawler or an AI visibility measurement.</p><div class="clode-two"><div>';
    form_start('st_scan','strategy');
    field('minimum','Short-content review threshold',$a['minimum']??500,'number','Not a ranking factor. Maximum 500 published posts/pages.');
    submit('Run local strategy audit');
    echo '</div><div>';
    form_start('st_plan','strategy');
    echo '<label class="clode-field"><span>Keyword source (one market/report at a time)</span><select name="source"><option value="manual">Manual keyword list</option><option value="research">Latest saved keyword research</option>';
    foreach(get_option(COMP_REPORTS,[]) as $id=>$r)echo '<option value="'.esc_attr($id).'">'.esc_html($r['competitor'].' · '.$r['mode'].' · '.$r['location'].' · '.$r['language'].' · '.$r['time']).'</option>';
    echo '</select></label>';
    field('keywords','Manual keywords (one per line)','','textarea','Up to 250 distinct keywords. Not used when a saved report is selected.');
    submit('Build candidate topic clusters');
    echo '</div></div>';
    form_start('st_clear','strategy');
    submit('Clear saved strategy reports');
    echo '</section>';
    if($a) {
        $flags=0;
        $orphans=0;
        $links=0;
        foreach($pages as $p) {
            $flags+=count($p['flags']);
            $orphans+=(!$p['front']&&!$p['inbound'])?1:0;
            $links+=count($p['outbound']);
        }
        echo '<section class="clode-card"><h2>Local inventory snapshot</h2><p>'.esc_html($a['time']).' · '.count($pages).' published pages/posts. '.($a['capped']?'Inventory capped at 500. ':'').($a['truncated']?absint($a['truncated']).' large bodies truncated. ':'').'Body links only; menus, dynamic fields, blocks rendered by plugins and theme HTML are not measured. Missing flags are not proof of a healthy page.</p><div class="clode-grid">';
        foreach(['Scanned'=>count($pages),'Review signals'=>$flags,'No incoming body links'=>$orphans,'Unique body link edges'=>$links,'Shared target groups'=>count($a['overlap']),'Similar body pairs'=>count($a['dupes'])] as $k=>$v)echo '<div class="clode-card"><small>'.esc_html($k).'</small><h2>'.absint($v).'</h2></div>';
        echo '</div><p><a class="button" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=clode_strategy_export&kind=audit'),'clode_strategy_export')).'">Export full audit CSV</a></p>';
        $pg=max(1,absint(query_text('stpg','1')));
        $filter=query_key('stfilter','all');
        $subset=array_values(array_filter($pages,function($p)use($filter) {
            return $filter==='orphans'?(!$p['front']&&!$p['inbound']):($filter==='flags'?!!$p['flags']:true);
        }));
        $max=max(1,(int)ceil(count($subset)/40));
        $pg=min($max,$pg);
        echo '<p>';
        foreach(['all'=>'All pages','flags'=>'Flagged pages','orphans'=>'No incoming body links'] as $k=>$v)echo '<a class="button" href="'.esc_url(add_query_arg('stfilter',$k,page_url('strategy'))).'">'.esc_html($v).'</a> ';
        echo '</p>';
        $rows=[];
        foreach(array_slice($subset,($pg-1)*40,40) as $p) {
            $notes=[];
            foreach($p['flags'] as $f)$notes[]=$f['type'].': '.$f['note'];
            $rows[]=[st_edit($p).'<br><small>'.esc_html($p['slug']).'</small>',esc_html($p['keyword']?:'—'),(string)$p['words'],$p['inbound'].' / '.count($p['outbound']),esc_html(implode(' · ',$notes)?:'No local review signals'),'<a href="'.esc_url(add_query_arg('stpost',$p['id'],page_url('strategy'))).'">Inspect</a>'];
        }
        st_table(['Page','Target','Words','In / out','Signals','Details'],$rows);
        echo '<p>Page '.esc_html($pg).' of '.esc_html($max).' ';
        foreach(['Previous'=>$pg-1,'Next'=>$pg+1] as $label=>$n)if($n>=1&&$n<=$max)echo '<a class="button" href="'.esc_url(add_query_arg(['stpg'=>$n,'stfilter'=>$filter],page_url('strategy'))).'">'.esc_html($label).'</a> ';
        echo '</p></section>';
        $id=absint(query_text('stpost','0'));
        if(isset($pages[$id])) {
            $p=$pages[$id];
            echo '<section class="clode-card"><h2>Page inspection: '.esc_html($p['title']).'</h2><p>Snapshot of stored content. Review the effective front-end H1 and canonical separately. A candidate slug is a planning suggestion, not a redirect or collision check. Do not change established URLs without an approved migration and redirects.</p>';
            $rows=[];
            foreach(['URL'=>$p['url'],'SEO title'=>$p['seo_title'],'Description'=>$p['description'],'Primary keyword'=>st_keywords($p['keyword'])[0]??'','Candidate slug (review only)'=>$p['front']?'Home page – retain root URL':sanitize_title(st_keywords($p['keyword'])[0]??$p['title']),'Stored headings'=>implode(' | ',array_map(function($h) {
                return 'H'.$h['level'].': '.$h['text'];
            },$p['headings'])),'External HTTP(S) links observed'=>$p['external'],'Inline JSON-LD types'=>implode(', ',$p['schema']['types']),'Modified (UTC)'=>$p['modified']] as $k=>$v)$rows[]=[esc_html($k),esc_html((string)$v?:'—')];
            st_table(['Check','Observed'],$rows);
            echo '<p><strong>Structured data review:</strong> '.esc_html($p['type']==='post'?'Article or BlogPosting if appropriate; check rendered markup and required properties.':'WebPage or a more specific type only if it accurately describes the visible content.').'</p><h3>Potential internal link destinations</h3><p>Review context and choose a natural anchor. No links are inserted automatically.</p>';
            $rows=[];
            foreach(st_link_suggestions($pages,$id) as $r)$rows[]=[st_edit($pages[$r['id']]),$r['score'].' / 100',esc_html($r['reason'])];
            st_table(['Destination','Relevance heuristic','Why'],$rows);
            echo '</section>';
        }
        echo '<div class="clode-two"><section class="clode-card"><h2>Shared target keyword groups</h2><p>Possible intent overlap, not proven cannibalization.</p>';
        $rows=[];
        foreach(array_slice($a['overlap'],0,100) as $g) {
            $titles=[];
            foreach($g['ids'] as $id)$titles[]=st_edit($pages[$id]);
            $rows[]=[esc_html($g['keyword']),implode('<br>',$titles)];
        }
        st_table(['Target','Pages'],$rows);
        echo '</section><section class="clode-card"><h2>Similar stored bodies</h2><p>Vocabulary overlap ≥85% in the first 200 distinct terms of the sampled body; at most 200 pairs. Review before consolidating. Not plagiarism detection.</p>';
        $rows=[];
        foreach($a['dupes'] as $v)$rows[]=[st_edit($pages[$v[0]]),st_edit($pages[$v[1]]),$v[2].'%'];
        st_table(['Page A','Page B','Similarity'],$rows);
        echo '</section></div>';
    }
    if($plan) {
        echo '<section class="clode-card"><h2>Topic clusters and editorial roadmap</h2><p>'.esc_html($plan['source'].' · '.$plan['time']).' · '.count($plan['clusters']).' clusters. '.($plan['capped']?'Input or inventory capped. ':'').'Lexical clustering, not SERP-verified intent. A cluster can represent one page, multiple pages or a subtopic; review before creating. Search volumes are estimates for the primary term, not additive traffic forecasts.</p><p><a class="button" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=clode_strategy_export&kind=plan'),'clode_strategy_export')).'">Export topic plan CSV</a></p>';
        $rows=[];
        foreach($plan['clusters'] as $i=>$c) {
            $phase=$i<10?'Days 1–30':($i<25?'Days 31–60':($i<45?'Days 61–90':'Backlog'));
            $link=$c['existing']?st_edit($c['existing']):'<a href="'.esc_url(add_query_arg(['seed'=>$c['pillar'],'strategy'=>1],page_url('studio'))).'">Open draft brief</a>';
            $rows[]=[esc_html($phase),esc_html($c['pillar']).'<br><small>'.esc_html($c['intent']).'</small>',esc_html(implode(' · ',array_column($c['members'],'keyword'))),esc_html((string)($c['volume']??'Unknown')),esc_html($c['action']).'<br>'.$link];
        }
        st_table(['Planning window','Candidate pillar','Related queries','Primary volume','Next action'],$rows);
        echo '</section>';
    }
    $g=google_reports();
    echo '<section class="clode-card"><h2>Content performance decline</h2><p>Uses cached, aligned Search Console current and previous page reports. Prior clicks ≥10, decline ≥20% and at least five lost clicks. Missing rows are unknown, not zero. Declines may reflect seasonality or SERP changes, not content decay.</p><p><a href="'.esc_url(page_url('performance')).'">Refresh search reports</a></p>';
    $rows=[];
    foreach(st_decay($g['pages']??null,$g['previous']??null) as $r)$rows[]=[esc_html($r['page']),(string)$r['prior'],(string)$r['current'],$r['change'].'%',(string)$r['lost']];
    st_table(['URL','Prior clicks','Current clicks','Change','Lost clicks'],$rows);
    echo '</section>';
}
add_action('admin_post_clode_strategy_export',function() {
    if(!current_user_can('manage_options'))wp_die('Not authorized.',403);
    check_admin_referer('clode_strategy_export');
    $kind=query_key('kind','');
    if(!in_array($kind,['audit','plan'],true))wp_die('Unknown export.');
    $r=get_option($kind==='audit'?STRAT_AUDIT:STRAT_PLAN,[]);
    if(!$r)wp_die('Run a report first.');
    nocache_headers();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="contentlode-strategy-'.$kind.'.csv"');
    $f=fopen('php://output','w');
    $write=function($row)use($f) {
        fputcsv($f,array_map(__NAMESPACE__.'\\comp_csv_cell',$row),',','"','');
    };
    if($kind==='audit') {
        $write(['snapshot','id','url','title','slug','keyword','seo_title','description','words','incoming_body_links','outgoing_body_links','missing_alt','empty_alt','jsonld_invalid','signals']);
        foreach($r['pages'] as $p)$write([$r['time'],$p['id'],$p['url'],$p['title'],$p['slug'],$p['keyword'],$p['seo_title'],$p['description'],$p['words'],$p['inbound'],count($p['outbound']),$p['missing_alt'],$p['empty_alt'],$p['schema']['invalid'],implode(' | ',array_column($p['flags'],'note'))]);
    } else {
        $write(['source','snapshot','pillar','intent','related_keywords','primary_volume','existing_id','recommended_action']);
        foreach($r['clusters'] as $c)$write([$r['source'],$r['time'],$c['pillar'],$c['intent'],implode(' | ',array_column($c['members'],'keyword')),$c['volume'],$c['existing']['id']??'',$c['action']]);
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing php://output, not a filesystem path; WP_Filesystem cannot stream HTTP CSV.
    fclose($f);
    exit;
});

