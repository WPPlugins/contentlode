<?php
namespace WebSouth\ContentLode;
if (!defined('ABSPATH')) exit;
const TC_STATE='clode_crawl_v1';
const TC_HISTORY='clode_crawl_history_v1';
const TC_CRON='clode_crawl_tick';
const TC_LOCK='clode_crawl_lock';
const TC_BYTES=1048576;
function tc_origin($u) {
    $p=wp_parse_url($u);
    if(!is_array($p)||!isset($p['scheme'],$p['host'])||isset($p['user'])||isset($p['pass'])||!in_array(strtolower($p['scheme']),['http','https'],true))return '';
    return strtolower($p['scheme']).'://'.strtolower($p['host']).(isset($p['port'])?':'.$p['port']:'');
}
// Restrict all fetches to the site's exact origin. Never forward credentials, queries or fragments.
function tc_url($href,$base,$home,$kind='page') {
    $href=trim(html_entity_decode((string)$href,ENT_QUOTES|ENT_HTML5,'UTF-8'));
    if(!$href||strlen($href)>600||$href[0]==='#'||preg_match('/[\x00-\x20\\\\]/',$href))return '';
    $origin=tc_origin($home);
    if(!$origin)return '';
    if(strpos($href,'//')===0)$href=wp_parse_url($home,PHP_URL_SCHEME).':'.$href;
    $p=wp_parse_url($href);
    if(!is_array($p)||isset($p['query'])||isset($p['user'])||isset($p['pass']))return '';
    if(isset($p['scheme'])||isset($p['host'])) {
        if(tc_origin($href)!==$origin)return '';
        $path=$p['path']??'/';
    } else {
        $path=$p['path']??'';
        if(!$path)$path=wp_parse_url($base,PHP_URL_PATH)?:'/';
        elseif($path[0]!=='/') {
            $bp=wp_parse_url($base,PHP_URL_PATH)?:'/';
            $path=substr($bp,0,strrpos($bp,'/')+1).$path;
        }
    }
    if(preg_match('/%(?:2f|5c|2e|25|00|0[0-9a-f]|1[0-9a-f]|3f|23)/i',$path))return '';
    $parts=[];
    foreach(explode('/',$path) as $v) {
        if($v===''||$v==='.')continue;
        if($v==='..') {
            array_pop($parts);
            continue;
        }
        $parts[]=$v;
    }
    $path='/'.implode('/',$parts);
    if($path!=='/'&&substr($p['path']??$path,-1)==='/')$path.='/';
    $prefix=rtrim(wp_parse_url($home,PHP_URL_PATH)?:'/','/');
    if($kind==='robots')return $path==='/robots.txt'?$origin.$path:'';
    if($prefix&&$path!==$prefix&&strpos($path,$prefix.'/')!==0)return '';
    if(preg_match('~(?:^|/)(?:wp-admin|wp-json|wp-content|wp-includes|xmlrpc\.php|wp-login\.php|wp-cron\.php|wp-comments-post\.php|logout|log-out|login|signout|sign-out|checkout|cart|my-account|delete|unsubscribe|feed)(?:/|$)~i',rawurldecode($path)))return '';
    if($kind==='sitemap') {
        if(!preg_match('~\.xml$~i',$path))return '';
    } elseif(preg_match('~\.(?:php|xml|json|txt|pdf|zip|gz|jpg|jpeg|png|gif|webp|avif|svg|css|js|mp4|mp3|ico|woff2?)$~i',$path))return '';
    return $origin.$path;
}
function tc_robots($text) {
    $groups=[];
    $agents=[];
    $rules=[];
    $sitemaps=[];
    foreach(preg_split('/\r\n|\r|\n/',$text) as $line) {
        $line=trim(explode('#',$line,2)[0]);
        if(!preg_match('/^([^:]+):\s*(.*)$/',$line,$m))continue;
        $key=strtolower(trim($m[1]));
        $v=trim($m[2]);
        if($key==='sitemap') {
            if(count($sitemaps)<20)$sitemaps[]=$v;
            continue;
        }
        if($key==='user-agent') {
            if($rules) {
                $groups[]=[$agents,$rules];
                $agents=[];
                $rules=[];
            }
            $agents[]=strtolower($v);
        } elseif(in_array($key,['allow','disallow'],true)&&$agents) {
            $rules[]=[$key,$v];
        }
    }
    if($agents)$groups[]=[$agents,$rules];
    $best=-1;
    $selected=[];
    foreach($groups as $g) {
        $score=-1;
        foreach($g[0] as $a) {
            if($a==='*')$score=max($score,0);
            elseif($a!==''&&strpos('contentlodebot',$a)===0)$score=max($score,strlen($a));
        }
        if($score<0||$score<$best)continue;
        if($score>$best) {
            $selected=[];
            $best=$score;
        }
        $selected=array_merge($selected,$g[1]);
    }
    return ['rules'=>$selected,'sitemaps'=>$sitemaps];
}
function tc_allowed($url,$rules) {
    $path=wp_parse_url($url,PHP_URL_PATH)?:'/';
    $best=-1;
    $allow=true;
    foreach($rules as $r) {
        $v=$r[1];
        if($v===''||strlen($v)>1500)continue;
        $end=substr($v,-1)==='$';
        if($end)$v=substr($v,0,-1);
        $regex=str_replace('\\*','.*',preg_quote($v,'~'));
        if(preg_match('~^'.$regex.($end?'$':'').'~D',$path)) {
            $n=strlen(str_replace('*','',$v));
            if($n>$best||($n===$best&&$r[0]==='allow')) {
                $best=$n;
                $allow=$r[0]==='allow';
            }
        }
    }
    return $allow;
}
function tc_sitemap($xml) {
    if(preg_match('/<!DOCTYPE|<!ENTITY/i',$xml))return ['kind'=>'invalid','urls'=>[]];
    if(!preg_match('~<(?:\w+:)?(urlset|sitemapindex)\b~i',$xml,$m))return ['kind'=>'invalid','urls'=>[]];
    preg_match_all('~<(?:\w+:)?(?:url|sitemap)\b[^>]*>\s*<(?:\w+:)?loc\b[^>]*>\s*(.*?)\s*</(?:\w+:)?loc\s*>~is',$xml,$loc);
    $urls=[];
    foreach(array_slice($loc[1]??[],0,5000) as $u) {
        $u=trim($u);
        if(strpos($u,'<![CDATA[')===0&&substr($u,-3)===']]>')$u=substr($u,9,-3);
        $urls[]=html_entity_decode($u,ENT_QUOTES|ENT_XML1,'UTF-8');
    }
    return ['kind'=>strtolower($m[1])==='urlset'?'page':'sitemap','urls'=>$urls];
}
function tc_text($v) {
    return trim(preg_replace('/\s+/u',' ',html_entity_decode(wp_strip_all_tags((string)$v),ENT_QUOTES|ENT_HTML5,'UTF-8'))??'');
}
function tc_html($html,$url,$home) {
    $out=['title'=>'','description'=>'','h1'=>[],'h2'=>0,'canonical'=>[],'robots'=>[],'links'=>[],'external'=>0,'images'=>0,'missing_alt'=>0,'empty_alt'=>0,'schema'=>0,'schema_invalid'=>0,'lang'=>'','og_title'=>'','og_image'=>'','viewport'=>false,'link_cap'=>false];
    preg_match_all('~<script\b([^>]*)>(.*?)</script\s*>~is',$html,$scripts,PREG_SET_ORDER);
    foreach($scripts as $s) {
        if(preg_match('~\btype\s*=\s*(?:"application/ld\+json"|\'application/ld\+json\'|application/ld\+json(?:\s|$))~i',$s[1])) {
            $out['schema']++;
            $j=json_decode(trim($s[2]),true);
            if(!is_array($j)||json_last_error()!==JSON_ERROR_NONE)$out['schema_invalid']++;
        }
    }
    $html=preg_replace('~<!--.*?-->|<(script|style|template)\b[^>]*>.*?</\1\s*>~is',' ',$html)??'';
    preg_match('~<title\b[^>]*>(.*?)</title\s*>~is',$html,$m);
    $out['title']=clipped(tc_text($m[1]??''),350);
    preg_match_all('~<h1\b[^>]*>(.*?)</h1\s*>~is',$html,$h);
    foreach(array_slice($h[1]??[],0,20) as $v)$out['h1'][]=clipped(tc_text($v),200);
    $out['h2']=preg_match_all('~<h2\b~i',$html);
    $tag=new \WP_HTML_Tag_Processor($html);
    $n=0;
    while($tag->next_tag()&&++$n<=30000) {
        $type=$tag->get_tag();
        $a=function($k)use($tag) {
            $v=$tag->get_attribute($k);
            return is_string($v)?$v:'';
        };
        if($type==='META') {
            $name=strtolower($a('name'));
            $prop=strtolower($a('property'));
            $c=clipped($a('content'),500);
            if($name==='description'&&!$out['description'])$out['description']=$c;
            if(in_array($name,['robots','googlebot'],true))$out['robots'][]=$c;
            if($name==='viewport')$out['viewport']=true;
            if($prop==='og:title')$out['og_title']=$c;
            if($prop==='og:image')$out['og_image']=$c;
        } elseif($type==='LINK'&&in_array('canonical',preg_split('/\s+/',strtolower($a('rel'))),true)) {
            $out['canonical'][]=clipped($a('href'),1800);
        } elseif($type==='HTML')$out['lang']=$a('lang');
        elseif($type==='IMG') {
            $out['images']++;
            $alt=$tag->get_attribute('alt');
            if($alt===null||$alt===true)$out['missing_alt']++;
            elseif(trim((string)$alt)==='')$out['empty_alt']++;
        } elseif($type==='A') {
            $href=$a('href');
            $key=tc_url($href,$url,$home);
            if($key) {
                if(count($out['links'])<100||isset($out['links'][$key]))$out['links'][$key]=true;
                else $out['link_cap']=true;
            } elseif(preg_match('~^https?://~i',$href)&&tc_origin($href)!==tc_origin($home))$out['external']++;
        }
    }
    if($n>30000)$out['link_cap']=true;
    $out['links']=array_keys($out['links']);
    return $out;
}
function tc_flags($r,$url,$home) {
    $f=[];
    $code=$r['code']??0;
    $state=$r['state']??'';
    if($state==='blocked')return ['Robots.txt blocked'];
    if($state==='error')return ['Fetch error — verify'];
    if($code>=400)return ['HTTP '.$code];
    if($code>=300&&$code<400)return ['HTTP redirect '.$code];
    if($state!=='html')return ['Not inspected as HTML: '.$state];
    $h=$r['html'];
    if(!$h['title'])$f[]='Missing title';
    elseif(strlen($h['title'])>65)$f[]='Long title — review';
    if(!$h['description'])$f[]='Missing meta description';
    elseif(strlen($h['description'])>165)$f[]='Long description — review';
    if(count($h['h1'])!==1||!trim($h['h1'][0]??''))$f[]='H1 count/text — review';
    if(!$h['canonical'])$f[]='No canonical observed';
    elseif(count($h['canonical'])>1)$f[]='Multiple canonicals';
    else {
        $c=tc_url($h['canonical'][0],$url,$home);
        if(!$c||$c!==$url)$f[]='Non-self or out-of-scope canonical — review';
    }
    if(preg_match('/\b(noindex|none)\b/i',implode(' ',$h['robots']).' '.($r['xrobots']??'')))$f[]='Noindex signal — verify intent';
    if($h['missing_alt'])$f[]=$h['missing_alt'].' image(s) missing ALT';
    if($h['schema_invalid'])$f[]='Invalid JSON-LD syntax';
    if(!$h['viewport'])$f[]='No viewport meta';
    if(!$h['lang'])$f[]='No HTML language';
    if($h['link_cap'])$f[]='Link capture truncated';
    return $f;
}
function tc_add(&$s,$url,$source,$from='') {
    if(!$url)return;
    if(isset($s['urls'][$url])) {
        $s['urls'][$url]['sources'][$source]=true;
        if($from&&$from!==$url&&count($s['urls'][$url]['from'])<20)$s['urls'][$url]['from'][$from]=true;
        return;
    }
    if(count($s['urls'])>=$s['limit']) {
        $s['limited']=true;
        return;
    }
    $s['urls'][$url]=['sources'=>[$source=>true],'from'=>$from&&$from!==$url?[$from=>true]:[],'state'=>'pending'];
}
function tc_schedule() {
    if(!wp_next_scheduled(TC_CRON))wp_schedule_single_event(time()+30,TC_CRON);
}
function tc_get($url) {
    $r=wp_safe_remote_get($url,['timeout'=>8,'redirection'=>0,'limit_response_size'=>TC_BYTES,'user-agent'=>'ContentLodeBot/0.8 (site-owner technical audit)','cookies'=>[],'headers'=>['Accept'=>'text/html,application/xml,text/plain;q=0.9,*/*;q=0.1']]);
    if(is_wp_error($r))return ['state'=>'error','code'=>0,'error'=>clipped($r->get_error_message(),200)];
    $header=function($k)use($r) {
        return implode(', ',(array)wp_remote_retrieve_header($r,$k));
    };
    return ['state'=>'received','code'=>(int)wp_remote_retrieve_response_code($r),'body'=>wp_remote_retrieve_body($r),'type'=>$header('content-type'),'location'=>$header('location'),'xrobots'=>clipped($header('x-robots-tag'),500)];
}
function tc_start($limit) {
    if(!class_exists('WP_HTML_Tag_Processor'))return failure('WordPress HTML Tag Processor unavailable.');
    $home=home_url('/');
    $root=tc_url($home,$home,$home);
    if(!$root)return failure('Site home is outside the supported URL scope.');
    $s=['home'=>$home,'limit'=>max(25,min(300,(int)$limit)),'started'=>time(),'status'=>'running','phase'=>'robots','robots'=>[],'robots_note'=>'Pending','sitemaps'=>[],'urls'=>[],'limited'=>false,'map_limited'=>false,'requests'=>0];
    tc_add($s,$root,'home');
    $posts=get_posts(['post_type'=>['post','page'],'post_status'=>'publish','has_password'=>false,'numberposts'=>$s['limit']+1,'orderby'=>'ID','order'=>'ASC','fields'=>'ids']);
    foreach($posts as $id)tc_add($s,tc_url(get_permalink($id),$home,$home),'inventory');
    update_option(TC_STATE,$s,false);
    tc_schedule();
    return true;
}
function tc_summary($s) {
    $out=['total'=>count($s['urls']),'pending'=>0,'html'=>0,'errors'=>0,'redirects'=>0,'blocked'=>0,'other'=>0,'requests'=>$s['requests']??0];
    foreach($s['urls'] as $r) {
        $state=$r['state'];
        $code=$r['code']??0;
        if($state==='pending')$out['pending']++;
        elseif($state==='html')$out['html']++;
        elseif($state==='blocked')$out['blocked']++;
        elseif($state==='error'||$code>=400)$out['errors']++;
        elseif($code>=300&&$code<400)$out['redirects']++;
        else $out['other']++;
    }
    return $out;
}
function tc_step(&$s) {
    $home=$s['home'];
    if(tc_origin($home)!==tc_origin(home_url('/'))||$home!==home_url('/')) {
        $s['status']='paused';
        $s['robots_note']='Site home changed; restart crawl.';
        return;
    }
    if($s['phase']==='robots') {
        $r=tc_get(tc_origin($home).'/robots.txt');
        $s['requests']++;
        if($r['code']===404||$r['code']===410) {
            $s['robots_note']='No robots.txt (HTTP '.$r['code'].')';
            $maps=[];
        } elseif($r['code']===200&&strlen($r['body'])<TC_BYTES) {
            $parsed=tc_robots($r['body']);
            if(count($parsed['rules'])>2000||stripos($r['type'],'text/html')!==false||preg_match('/^\s*</',$r['body'])) {
                $s['status']='paused';
                $s['robots_note']='Unexpected or oversized robots.txt rules; inspect before resuming.';
                return;
            }
            $s['robots']=$parsed['rules'];
            $maps=$parsed['sitemaps'];
            $s['robots_note']='HTTP 200; ContentLodeBot / wildcard rules applied.';
        } else {
            $s['status']='paused';
            $s['robots_note']='Robots.txt unavailable or redirected; paused conservatively (HTTP '.$r['code'].').';
            return;
        }
        foreach(array_merge($maps,[rtrim($home,'/').'/wp-sitemap.xml',rtrim($home,'/').'/sitemaps.xml',rtrim($home,'/').'/sitemap_index.xml',rtrim($home,'/').'/sitemap.xml']) as $u) {
            $u=tc_url($u,$home,$home,'sitemap');
            if($u&&!isset($s['sitemaps'][$u])) {
                if(count($s['sitemaps'])<15)$s['sitemaps'][$u]='pending';
                else $s['map_limited']=true;
            }
        }
        $s['phase']='sitemaps';
        return;
    }
    if($s['phase']==='sitemaps') {
        foreach($s['sitemaps'] as $u=>$state) {
            if($state!=='pending')continue;
            if(!tc_allowed($u,$s['robots'])) {
                $s['sitemaps'][$u]='blocked';
                return;
            }
            $r=tc_get($u);
            $s['requests']++;
            $s['sitemaps'][$u]='HTTP '.$r['code'];
            if(in_array($r['code'],[429,503],true)) {
                $s['sitemaps'][$u]='pending';
                $s['status']='paused';
                $s['robots_note']='Server rate limit or service unavailable; resume manually.';
                return;
            }
            if($r['code']===200&&strlen($r['body'])<TC_BYTES) {
                $map=tc_sitemap($r['body']);
                $s['sitemaps'][$u]=$map['kind'].' · '.count($map['urls']).' entries';
                foreach($map['urls'] as $v) {
                    if($map['kind']==='page')tc_add($s,tc_url($v,$u,$home),'sitemap');
                    elseif($map['kind']==='sitemap') {
                        $k=tc_url($v,$u,$home,'sitemap');
                        if($k&&!isset($s['sitemaps'][$k])) {
                            if(count($s['sitemaps'])<15)$s['sitemaps'][$k]='pending';
                            else $s['map_limited']=true;
                        }
                    }
                }
            }
            return;
        }
        $s['phase']='pages';
    }
    foreach($s['urls'] as $u=>$row) {
        if($row['state']!=='pending')continue;
        if(!tc_allowed($u,$s['robots'])) {
            $s['urls'][$u]['state']='blocked';
            return;
        }
        $r=tc_get($u);
        $s['requests']++;
        if(in_array($r['code'],[429,503],true)) {
            $s['status']='paused';
            $s['robots_note']='Server rate limit or service unavailable; resume manually.';
            return;
        }
        $rec=['state'=>$r['state'],'code'=>$r['code'],'xrobots'=>$r['xrobots']??''];
        if($r['state']==='error')$rec['error']=$r['error'];
        elseif($r['code']>=300&&$r['code']<400) {
            $rec['state']='redirect';
            $rec['location']=clipped($r['location'],1800);
            $k=tc_url($r['location'],$u,$home);
            $rec['target']=$k;
            if($k)tc_add($s,$k,'redirect');
        } elseif($r['code']===200&&stripos($r['type'],'text/html')!==false&&strlen($r['body'])<TC_BYTES) {
            $rec['state']='html';
            $rec['html']=tc_html($r['body'],$u,$home);
            foreach($rec['html']['links'] as $k)tc_add($s,$k,'link',$u);
        } else $rec['state']=strlen($r['body'])>=TC_BYTES?'size limit':'non-HTML/status';
        $s['urls'][$u]=array_merge($s['urls'][$u],$rec);
        return;
    }
    $s['status']='complete';
    $s['finished']=time();
    $history=get_option(TC_HISTORY,[]);
    array_unshift($history,['date'=>$s['finished'],'summary'=>tc_summary($s),'limited'=>$s['limited']||$s['map_limited']]);
    update_option(TC_HISTORY,array_slice($history,0,10),false);
}
function tc_tick() {
    if(!add_option(TC_LOCK,time(),'','no'))return failure('Crawler is busy.');
    try {
        $s=get_option(TC_STATE,[]);
        if(($s['status']??'')!=='running')return true;
        tc_step($s);
        update_option(TC_STATE,$s,false);
        if($s['status']==='running')tc_schedule();
        return true;
    } catch(\Throwable $e) {
        if(!empty($s)) {
            $s['status']='paused';
            $s['robots_note']='Crawler paused after an exception; check PHP logs.';
            update_option(TC_STATE,$s,false);
        }
        return failure('Crawler paused after an exception.');
    } finally {
        delete_option(TC_LOCK);
    }
}
add_action(TC_CRON,__NAMESPACE__.'\\tc_tick');
function tc_action($op) {
    if($op==='tc_step')return tc_tick();
    if($op==='tc_unlock') {
        if(get_option(TC_LOCK)&&time()-(int)get_option(TC_LOCK)>600) {
            delete_option(TC_LOCK);
            return true;
        }
        return failure('No stale crawler lock (10 minutes).');
    }
    if(!add_option(TC_LOCK,time(),'','no'))return failure('Crawler busy.');
    try {
        $s=get_option(TC_STATE,[]);
        if($op==='tc_start') {
            if(($s['status']??'')==='running')return failure('Pause current crawl first.');
            wp_clear_scheduled_hook(TC_CRON);
            return tc_start(input('limit',100));
        }
        if(!$s)return failure('No crawl exists.');
        if($op==='tc_pause') {
            $s['status']='paused';
            wp_clear_scheduled_hook(TC_CRON);
        } elseif($op==='tc_resume') {
            if($s['status']!=='paused')return failure('Only paused crawls can resume.');
            $s['status']='running';
            tc_schedule();
        } elseif($op==='tc_clear') {
            wp_clear_scheduled_hook(TC_CRON);
            delete_option(TC_STATE);
            return true;
        } else return failure('Unknown crawl operation.');
        update_option(TC_STATE,$s,false);
        return true;
    } finally {
        delete_option(TC_LOCK);
    }
}
function tc_report($s) {
    $rows=[];
    $dupes=['title'=>[],'description'=>[]];
    foreach($s['urls'] as $u=>$r) {
        if($r['state']!=='html')continue;
        foreach($dupes as $k=>$_) {
            $v=strtolower(trim($r['html'][$k]));
            if($v!=='')$dupes[$k][$v][]=$u;
        }
    }
    foreach($s['urls'] as $u=>$r) {
        $f=$r['state']==='pending'?[]:tc_flags($r,$u,$s['home']);
        $h=$r['html']??[];
        if($h) {
            foreach($dupes as $k=>$set) {
                $v=strtolower(trim($h[$k]));
                if($v!==''&&count($set[$v]??[])>1)$f[]='Duplicate '.$k.' in sample';
            }
            if(isset($r['sources']['sitemap'])&&in_array('Noindex signal — verify intent',$f,true))$f[]='Sitemap URL has noindex signal';
            if($s['status']==='complete'&&!isset($r['sources']['sitemap'])&&isset($r['sources']['inventory']))$f[]='Not observed in sampled sitemaps';
            if($s['status']==='complete'&&!$r['from']&&!isset($r['sources']['home']))$f[]='No incoming link observed in sample';
            foreach($h['links'] as $dest) {
                $dr=$s['urls'][$dest]??[];
                if(($dr['code']??0)>=400)$f[]='Links to HTTP '.$dr['code'].': '.$dest;
            }
        }
        if($r['state']==='redirect') {
            $seen=[$u=>true];
            $next=$r['target']??'';
            $hops=1;
            while($next&&isset($s['urls'][$next])) {
                if(isset($seen[$next])) {
                    $f[]='Observed redirect loop';
                    break;
                }
                $seen[$next]=true;
                $nr=$s['urls'][$next];
                if($nr['state']!=='redirect') {
                    if(($nr['code']??0)>=400)$f[]='Redirect target HTTP '.$nr['code'];
                    break;
                }
                $hops++;
                $next=$nr['target']??'';
            }
            if($hops>1)$f[]='Observed redirect chain: '.$hops.' hops';
            if(isset($r['sources']['sitemap']))$f[]='Sitemap lists redirect';
        }
        if(($r['code']??0)>=400&&isset($r['sources']['sitemap']))$f[]='Sitemap lists HTTP error';
        $rows[]=['url'=>$u,'status'=>$r['state'],'code'=>$r['code']??0,'sources'=>implode(', ',array_keys($r['sources'])),'incoming'=>count($r['from']),'title'=>$h['title']??'','description'=>$h['description']??'','h1'=>implode(' | ',$h['h1']??[]),'canonical'=>implode(' | ',$h['canonical']??[]),'robots'=>implode(' | ',$h['robots']??[]).' '.($r['xrobots']??''),'redirect'=>$r['location']??'','issues'=>implode(' ; ',array_unique($f))];
    }
    return $rows;
}
function tc_page() {
    $s=get_option(TC_STATE,[]);
    echo '<section class="clode-card"><h2>Technical SEO crawler</h2><p>Anonymous same-origin HTML audit. One bounded request per step; no external URLs, query strings, assets, JavaScript execution or paid APIs. Robots.txt rules are applied for ContentLodeBot. Sampled findings are not proof of Google indexing.</p>';
    form_start('tc_start','crawler');
    field('limit','Maximum URLs (25–300)',100,'number');
    submit('Start new crawl');
    if($s) {
        echo '<p><strong>'.esc_html($s['status']).'</strong> · '.esc_html($s['phase']).' · '.esc_html($s['robots_note']).'</p>';
        foreach(['tc_step'=>'Process one step now','tc_pause'=>'Pause','tc_resume'=>'Resume','tc_clear'=>'Clear current report','tc_unlock'=>'Reset stale lock (10 minutes)'] as $op=>$label) {
            form_start($op,'crawler');
            submit($label);
        }
        echo '<p>WP-Cron processes one step every 30 seconds when triggered. Refresh this screen to see updated counts. A new crawl replaces the current detailed report.</p>';
    }
    echo '</section>';
    if(!$s)return;
    echo '<div class="clode-grid">';
    foreach(tc_summary($s) as $k=>$v)echo '<section class="clode-card"><small>'.esc_html(ucfirst($k)).'</small><h2>'.esc_html($v).'</h2></section>';
    echo '</div><section class="clode-card"><h2>Sitemap inspection</h2><p>'.esc_html(($s['limited']||$s['map_limited'])?'Coverage limit reached; report is partial.':'Coverage is bounded to this sample.').'</p>';
    foreach($s['sitemaps'] as $u=>$v)echo '<p>'.esc_html($u.' — '.$v).'</p>';
    echo '</section><section class="clode-card"><h2>URL findings</h2><p><a class="button" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=clode_crawl_csv'),'clode_crawl_csv')).'">Export CSV</a></p><div style="overflow:auto"><table class="widefat striped"><thead><tr><th>URL / source</th><th>Status</th><th>Title / H1</th><th>Findings</th></tr></thead><tbody>';
    foreach(tc_report($s) as $r)echo '<tr><td>'.esc_html($r['url']).'<br><small>'.esc_html($r['sources']).'</small></td><td>'.esc_html($r['code'].' '.$r['status']).'</td><td>'.esc_html($r['title']).'<br>'.esc_html($r['h1']).'</td><td>'.esc_html($r['issues']).'</td></tr>';
    echo '</tbody></table></div></section><section class="clode-card"><h2>Completed crawl history</h2>';
    foreach(get_option(TC_HISTORY,[]) as $v)echo '<p>'.esc_html(wp_date('Y-m-d H:i',$v['date']).' · '.wp_json_encode($v['summary'])).'</p>';
    echo '</section>';
}
function tc_csv_cell($v) {
    $v=(string)$v;
    return preg_match('/^\s*[=+\-@\t\r]/',$v)?"'".$v:$v;
}
add_action('admin_post_clode_crawl_csv',function() {
    if(!current_user_can('manage_options'))wp_die('Not authorized.',403);
    check_admin_referer('clode_crawl_csv');
    $s=get_option(TC_STATE,[]);
    if(!$s)wp_die('No crawl report.');
    nocache_headers();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="contentlode-crawl.csv"');
    $f=fopen('php://output','w');
    $rows=tc_report($s);
    if($rows)fputcsv($f,array_keys($rows[0]),',','"','');
    foreach($rows as $row)fputcsv($f,array_map(__NAMESPACE__.'\\tc_csv_cell',$row),',','"','');
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing php://output, not a filesystem path; WP_Filesystem cannot stream HTTP CSV.
    fclose($f);
    exit;
});

