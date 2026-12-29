<?php
namespace WebSouth\ContentLode;
if (!defined('ABSPATH')) exit;
const NS_OPT='clode_native_seo';
const NS_REDIRECTS='clode_native_redirects';
function ns_settings() {
    return wp_parse_args(get_option(NS_OPT,[]),['mode'=>'integration','home_title'=>'','home_desc'=>'','organization'=>'','logo'=>'','schema'=>0,'social'=>1,'no_author'=>0,'no_date'=>0,'no_tags'=>0,'rules'=>'']);
}
function ns_conflicts() {
    static $cached=[];
    $blog=get_current_blog_id();
    if(isset($cached[$blog]))return $cached[$blog];
    $active=(array)get_option('active_plugins',[]);
    if(is_multisite())$active=array_merge($active,array_keys((array)get_site_option('active_sitewide_plugins',[])));
    $out=[];
    foreach($active as $p) {
        if(preg_match('~^(wp-seopress(?:-pro)?|wordpress-seo(?:-premium)?|seo-by-rank-math(?:-pro)?|all-in-one-seo-pack(?:-pro)?|autodescription|squirrly-seo|slim-seo|smartcrawl-seo|wp-meta-seo|the-seo-framework)/~i',$p))$out[]=$p;
    }
    foreach(['SEOPRESS_VERSION'=>'SEOPress','WPSEO_VERSION'=>'Yoast','RANK_MATH_VERSION'=>'Rank Math','AIOSEO_VERSION'=>'AIOSEO'] as $constant=>$name)if(defined($constant))$out[]=$name;
    return $cached[$blog]=array_values(array_unique($out));
}
function ns_active() {
    return ns_settings()['mode']==='standalone'&&!ns_conflicts();
}
function ns_keys() {
    return ['seo_title'=>'_clode_seo_title','seo_description'=>'_clode_seo_description','keyword'=>'_clode_seo_keyword','canonical'=>'_clode_seo_canonical','noindex'=>'_clode_seo_noindex','nofollow'=>'_clode_seo_nofollow','og_title'=>'_clode_seo_og_title','og_desc'=>'_clode_seo_og_desc','og_image'=>'_clode_seo_og_image'];
}
function ns_legacy_keys() {
    return ['seo_title'=>'_seopress_titles_title','seo_description'=>'_seopress_titles_desc','keyword'=>'_seopress_analysis_target_kw','canonical'=>'_seopress_robots_canonical','noindex'=>'_seopress_robots_index'];
}
function ns_meta_key($key) {
    if(ns_active())return ns_keys()[$key]??'';
    $plugins=implode(' ',ns_conflicts());
    $matches=[];
    foreach(['seopress'=>'~seopress~i','yoast'=>'~yoast|wordpress-seo~i','rankmath'=>'~rank math|seo-by-rank-math~i'] as $source=>$pattern) {
        if(preg_match($pattern,$plugins))$matches[]=$source;
    }
    if(count($matches)===1)return ns_import_map($matches[0])[$key]??ns_keys()[$key]??'';
    return ns_keys()[$key]??'';
}
function ns_get($id,$key) {
    $v=get_post_meta($id,ns_meta_key($key),true);
    return is_string($v)?$v:'';
}
function ns_noindex($id) {
    if(!ns_active()&&ns_meta_key('seo_title')==='rank_math_title')return in_array('noindex',(array)get_post_meta($id,'rank_math_robots',true),true);
    return in_array(ns_get($id,'noindex'),['1','yes'],true);
}
function ns_url($value) {
    $value=trim((string)$value);
    if(!$value)return '';
    if(!preg_match('~^https?://~i',$value)||preg_match('/[\x00-\x20]/',$value))return '';
    $p=wp_parse_url($value);
    if(!$p||empty($p['host'])||isset($p['user'])||isset($p['pass'])||isset($p['fragment']))return '';
    return esc_url_raw($value,['http','https']);
}
function ns_clean($key,$value) {
    if(!is_scalar($value))return '';
    if(in_array($key,['canonical','og_image'],true))return ns_url($value);
    if(in_array($key,['noindex','nofollow'],true))return in_array((string)$value,['1','yes','true','on'],true)?'1':'';
    return clipped(sanitize_text_field((string)$value),in_array($key,['seo_description','og_desc'],true)?320:180);
}
function ns_post_id() {
    return is_singular(['post','page'])?(int)get_queried_object_id():0;
}
function ns_title($title) {
    if(!ns_active()||is_paged())return $title;
    $id=ns_post_id();
    $custom=$id?ns_get($id,'seo_title'):'';
    if(!$custom&&is_front_page())$custom=ns_settings()['home_title'];
    return $custom?esc_html($custom):$title;
}
function ns_canonical($url,$post) {
    if(!ns_active()||!$post||!in_array($post->post_type,['post','page'],true)||is_paged()||get_query_var('page')>1||get_query_var('cpage')>0)return $url;
    return ns_url(ns_get($post->ID,'canonical'))?:$url;
}
function ns_robots($robots) {
    if(!ns_active())return $robots;
    $s=ns_settings();
    $id=ns_post_id();
    if(($id&&ns_noindex($id))||($s['no_author']&&is_author())||($s['no_date']&&is_date())||($s['no_tags']&&is_tag())) {
        unset($robots['index']);
        $robots['noindex']=true;
    }
    if($id&&ns_get($id,'nofollow')==='1') {
        unset($robots['follow']);
        $robots['nofollow']=true;
    }
    return $robots;
}
function ns_description($id) {
    if($id) {
        $d=ns_get($id,'seo_description');
        if($d)return $d;
    }
    if(is_front_page()&&ns_settings()['home_desc'])return ns_settings()['home_desc'];
    if(!$id)return '';
    $p=get_post($id);
    if(!$p||post_password_required($p))return '';
    return wp_trim_words(wp_strip_all_tags(strip_shortcodes($p->post_excerpt?:$p->post_content)),26,'…');
}
function ns_tag($name,$value,$property=false) {
    if($value!=='')echo '<meta '.($property?'property':'name').'="'.esc_attr($name).'" content="'.esc_attr($value).'" />' . "\n";
}
function ns_head() {
    if(!ns_active()||is_feed()||is_404()||is_search()||is_paged()||is_preview()||get_query_var('page')>1||get_query_var('cpage')>0)return;
    $id=ns_post_id();
    if(!$id&&!is_front_page())return;
    if($id&&post_password_required($id))return;
    $s=ns_settings();
    $title=html_entity_decode(wp_get_document_title(),ENT_QUOTES,'UTF-8');
    $desc=ns_description($id);
    $url=$id?wp_get_canonical_url($id):home_url('/');
    if(!$url)return;
    ns_tag('description',$desc);
    if(!$id)echo '<link rel="canonical" href="'.esc_url($url).'" />' . "\n";
    if($s['social']) {
        $ogtitle=$id?ns_get($id,'og_title'):'';
        $ogdesc=$id?ns_get($id,'og_desc'):'';
        $image=$id?(ns_url(ns_get($id,'og_image'))?:get_the_post_thumbnail_url($id,'large')):'';
        $image=ns_url($image?:$s['logo']);
        ns_tag('og:title',$ogtitle?:$title,true);
        ns_tag('og:description',$ogdesc?:$desc,true);
        ns_tag('og:url',$url,true);
        ns_tag('og:site_name',get_bloginfo('name'),true);
        ns_tag('og:type',$id&&get_post_type($id)==='post'?'article':'website',true);
        ns_tag('og:image',$image,true);
        ns_tag('twitter:card',$image?'summary_large_image':'summary');
        ns_tag('twitter:title',$ogtitle?:$title);
        ns_tag('twitter:description',$ogdesc?:$desc);
        ns_tag('twitter:image',$image);
    }
    if($s['schema']&&get_option('blog_public')&&(!$id||!ns_noindex($id))) {
        $base=home_url('/');
        $graph=[];
        $website=['@type'=>'WebSite','@id'=>$base.'#website','url'=>$base,'name'=>get_bloginfo('name')];
        if($s['organization']) {
            $org=['@type'=>'Organization','@id'=>$base.'#organization','name'=>$s['organization'],'url'=>$base];
            if(ns_url($s['logo']))$org['logo']=$s['logo'];
            $graph[]=$org;
            $website['publisher']=['@id'=>$org['@id']];
        }
        $graph[]=$website;
        $page=['@type'=>'WebPage','@id'=>$url.'#webpage','url'=>$url,'name'=>$title,'isPartOf'=>['@id'=>$website['@id']]];
        if($desc)$page['description']=$desc;
        $graph[]=$page;
        echo '<script type="application/ld+json">'.wp_json_encode(['@context'=>'https://schema.org','@graph'=>$graph],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES).'</script>' . "\n";
    }
}
function ns_sitemap_args($args,$type) {
    if(!ns_active()||!in_array($type,['post','page'],true))return $args;
    $query=['relation'=>'OR',['key'=>'_clode_seo_noindex','compare'=>'NOT EXISTS'],['key'=>'_clode_seo_noindex','value'=>'1','compare'=>'!=']];
    $args['meta_query']=empty($args['meta_query'])?$query:['relation'=>'AND',$args['meta_query'],$query];
    return $args;
}
function ns_sitemap_provider($provider,$name) {
    return ns_active()&&$name==='users'&&ns_settings()['no_author']?false:$provider;
}
function ns_sitemap_tax($tax) {
    if(ns_active()&&ns_settings()['no_tags'])unset($tax['post_tag']);
    return $tax;
}
function ns_rule_lines($text) {
    $out=[];
    foreach(preg_split('/\r?\n/',(string)$text) as $line) {
        $line=trim($line);
        if(!$line)continue;
        if(!preg_match('~^(Allow|Disallow):\s+(/[^\s#]*)$~i',$line,$m)||$m[2]==='/'||strpos($m[2],'*')!==false||strpos($m[2],'$')!==false)return false;
        $out[]=ucfirst(strtolower($m[1])).': '.$m[2];
    }
    return implode("\n",array_unique($out));
}
function ns_robots_txt($output,$public) {
    if(!ns_active()||!$public)return $output;
    $rules=ns_rule_lines(ns_settings()['rules']);
    return $rules? rtrim($output)."\n\nUser-agent: *\n".$rules."\n":$output;
}
function ns_path($path) {
    $path=trim((string)$path);
    if(!preg_match('~^/[a-zA-Z0-9/_\-.%]+$~D',$path)||preg_match('~(?:^|/)\.{1,2}(?:/|$)|//|%~',$path))return '';
    $p=rtrim($path,'/');
    if(preg_match('~^/(wp-admin|wp-login\.php|wp-json|wp-content|wp-includes|wp-sitemap[^/]*|robots\.txt|xmlrpc\.php|feed)(/|$)~i',$p))return '';
    return $p;
}
function ns_redirect_valid($from,$to,$rules) {
    if(!$from||!$to||$from===$to)return false;
    unset($rules[$from]);
    $seen=[$from=>true];
    while($to) {
        if(isset($seen[$to]))return false;
        $seen[$to]=true;
        $to=$rules[$to]['to']??'';
    }
    return true;
}
function ns_redirect() {
    if(!ns_active()||is_admin()||is_feed()||is_preview()||is_user_logged_in()&&is_customize_preview()||!in_array($_SERVER['REQUEST_METHOD']??'', ['GET','HEAD'],true)||!empty($_SERVER['QUERY_STRING']))return;
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact request URI is parsed and validated by ns_path before redirect lookup.
    $uri=is_string($_SERVER['REQUEST_URI']??null)?wp_unslash($_SERVER['REQUEST_URI']):'';
    if($uri===''||!preg_match('~^/[a-zA-Z0-9/_\-.]+$~D',$uri))return;
    $raw=wp_parse_url($uri,PHP_URL_PATH);
    if(!is_string($raw))return;
    $root=rtrim((string)wp_parse_url(home_url('/'),PHP_URL_PATH),'/');
    if($root&&strpos($raw,$root.'/')!==0)return;
    $from=ns_path(substr((string)$raw,strlen($root)));
    $rules=get_option(NS_REDIRECTS,[]);
    if(!$from||!isset($rules[$from]))return;
    $r=$rules[$from];
    if(!ns_redirect_valid($from,$r['to'],$rules))return;
    wp_safe_redirect(home_url($r['to'].($r['slash']??'')),(int)$r['status'],'ContentLode');
    exit;
}
add_filter('pre_get_document_title',__NAMESPACE__.'\\ns_title',30);
add_filter('get_canonical_url',__NAMESPACE__.'\\ns_canonical',20,2);
add_filter('wp_robots',__NAMESPACE__.'\\ns_robots',20);
add_action('wp_head',__NAMESPACE__.'\\ns_head',5);
add_filter('wp_sitemaps_posts_query_args',__NAMESPACE__.'\\ns_sitemap_args',20,2);
add_filter('wp_sitemaps_add_provider',__NAMESPACE__.'\\ns_sitemap_provider',20,2);
add_filter('wp_sitemaps_taxonomies',__NAMESPACE__.'\\ns_sitemap_tax');
add_filter('robots_txt',__NAMESPACE__.'\\ns_robots_txt',20,2);
add_action('template_redirect',__NAMESPACE__.'\\ns_redirect',1);
function ns_box($post) {
    wp_nonce_field('clode_native_edit','clode_native_nonce');
    echo '<p>Native fields are emitted only in standalone mode. Integration mode retains the existing SEO provider.</p>';
    foreach(ns_keys() as $k=>$key) {
        $v=get_post_meta($post->ID,$key,true);
        $label=ucwords(str_replace('_',' ',$k));
        if(in_array($k,['noindex','nofollow'],true))echo '<p><label><input type="checkbox" name="clode_native['.esc_attr($k).']" value="1" '.checked($v,'1',false).'> '.esc_html($label).'</label></p>';
        else echo '<p><label>'.esc_html($label).'<br><input class="widefat" name="clode_native['.esc_attr($k).']" value="'.esc_attr($v).'"></label></p>';
    }
}
add_action('add_meta_boxes',function() {
    foreach(['post','page'] as $type)add_meta_box('clode_native','ContentLode Native SEO',__NAMESPACE__.'\\ns_box',$type,'normal');
});
add_action('save_post',function($id) {
    if(defined('DOING_AUTOSAVE')&&DOING_AUTOSAVE||wp_is_post_revision($id)||!current_user_can('edit_post',$id)||!isset($_POST['clode_native_nonce'])||!is_string($_POST['clode_native_nonce'])||!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['clode_native_nonce'])),'clode_native_edit')||!is_array($_POST['clode_native']??null))return;
    foreach(ns_keys() as $k=>$key) {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Field-specific ns_clean below validates URLs, flags and text; nonce and capability already verified.
        $raw=wp_unslash($_POST['clode_native'][$k]??'');
        if(!is_string($raw))continue;
        $v=ns_clean($k,$raw);
        if(in_array($k,['canonical','og_image'],true)&&trim($raw)!==''&&$v==='')continue;
        update_post_meta($id,$key,$v);
    }
});
function ns_import_map($source) {
    $maps=['seopress'=>array_merge(ns_legacy_keys(),['nofollow'=>'_seopress_robots_follow','og_title'=>'_seopress_social_fb_title','og_desc'=>'_seopress_social_fb_desc','og_image'=>'_seopress_social_fb_img']),'yoast'=>['seo_title'=>'_yoast_wpseo_title','seo_description'=>'_yoast_wpseo_metadesc','keyword'=>'_yoast_wpseo_focuskw','canonical'=>'_yoast_wpseo_canonical','noindex'=>'_yoast_wpseo_meta-robots-noindex','nofollow'=>'_yoast_wpseo_meta-robots-nofollow','og_title'=>'_yoast_wpseo_opengraph-title','og_desc'=>'_yoast_wpseo_opengraph-description','og_image'=>'_yoast_wpseo_opengraph-image'],'rankmath'=>['seo_title'=>'rank_math_title','seo_description'=>'rank_math_description','keyword'=>'rank_math_focus_keyword','canonical'=>'rank_math_canonical_url','og_title'=>'rank_math_facebook_title','og_desc'=>'rank_math_facebook_description','og_image'=>'rank_math_facebook_image']];
    return $maps[$source]??[];
}
function ns_import_values($id,$source) {
    $out=[];
    foreach(ns_import_map($source) as $k=>$key) {
        $raw=get_post_meta($id,$key,true);
        if(!is_string($raw)||$raw===''||preg_match('/%%[^%]+%%|%[a-zA-Z_]+%/',$raw))continue;
        $v=ns_clean($k,$raw);
        if($v!=='')$out[$k]=$v;
    }
    if($source==='rankmath') {
        $r=get_post_meta($id,'rank_math_robots',true);
        if(is_array($r)) {
            foreach(['noindex','nofollow'] as $k)if(in_array($k,$r,true))$out[$k]='1';
        }
    }
    return $out;
}
function ns_import($source,$page,$apply) {
    if(!ns_import_map($source))return failure('Choose a supported source.');
    $q=new \WP_Query(['post_type'=>['post','page'],'post_status'=>['publish','draft','pending','private','future'],'posts_per_page'=>100,'paged'=>max(1,$page),'orderby'=>'ID','order'=>'ASC','fields'=>'ids']);
    $n=0;
    $rows=0;
    foreach($q->posts as $id) {
        if(!current_user_can('edit_post',$id))continue;
        $changed=0;
        foreach(ns_import_values($id,$source) as $k=>$v) {
            $key=ns_keys()[$k];
            if(get_post_meta($id,$key,true)!=='')continue;
            if($apply) {
                if(!add_post_meta($id,$key,$v,true)&&get_post_meta($id,$key,true)==='')update_post_meta($id,$key,$v);
                if(get_post_meta($id,$key,true)!==$v)continue;
            }
            $changed++;
        }
        $n+=$changed;
        if($changed)$rows++;
    }
    return ['source'=>$source,'page'=>$page,'pages'=>(int)$q->max_num_pages,'fields'=>$n,'posts'=>$rows,'applied'=>$apply];
}
function ns_page() {
    $s=ns_settings();
    $conflicts=ns_conflicts();
    echo '<section class="clode-card"><h2>Native SEO Engine</h2><p><strong>'.esc_html(ns_active()?'Standalone output active':($s['mode']==='standalone'?'Standalone output blocked':'Integration mode — no native frontend output')).'</strong></p><p>Detected SEO plugins: '.esc_html($conflicts?implode(', ',$conflicts):'None from the known list').'. Unknown SEO plugins and themes may still emit competing tags. Verify on staging.</p><p>WordPress search visibility: '.esc_html(get_option('blog_public')?'Public':'Discouraged — ContentLode will not override').'.</p>';
    form_start('ns_settings','native-seo');
    echo '<label class="clode-field"><span>SEO operating mode</span><select name="mode"><option value="integration" '.selected($s['mode'],'integration',false).'>Integration / native output off</option><option value="standalone" '.selected($s['mode'],'standalone',false).'>Standalone / native output on</option></select></label>';
    foreach(['home_title'=>'Fallback homepage title','home_desc'=>'Fallback homepage description','organization'=>'Verified organization name','logo'=>'Logo / fallback social image (absolute URL)'] as $k=>$label)field($k,$label,$s[$k]);
    foreach(['schema'=>'Emit basic Organization, WebSite and WebPage JSON-LD','social'=>'Emit Open Graph and Twitter card tags','no_author'=>'Noindex author archives and exclude author sitemap','no_date'=>'Noindex date archives','no_tags'=>'Noindex tag archives and exclude tag sitemap'] as $k=>$label)echo '<p><label><input type="checkbox" name="'.esc_attr($k).'" value="1" '.checked($s[$k],1,false).'> '.esc_html($label).'</label></p>';
    field('rules','Additional virtual robots.txt rules',$s['rules'],'textarea','One Allow: /path or Disallow: /path per line. Root-wide and wildcard rules not supported. Physical robots.txt takes precedence.');
    echo '<p><label><input type="checkbox" name="ack" value="1"> I reviewed metadata, robots rules, migration and duplicate-output risk before enabling standalone mode.</label></p>';
    submit('Save native SEO settings');
    echo '</section><section class="clode-card"><h2>Metadata migration</h2><p>Preview then import explicit per-post values in batches of 100. Existing nonempty native fields and all source metadata remain untouched. Global templates, archive rules, redirections, sitemap settings and unresolved title variables are not imported. Do not deactivate your existing SEO plugin until you verify migration.</p>';
    form_start('ns_import','native-seo');
    echo '<label class="clode-field"><span>Source</span><select name="source"><option value="seopress">SEOPress</option><option value="yoast">Yoast</option><option value="rankmath">Rank Math</option></select></label>';
    field('batch','Batch number',1,'number');
    echo '<label><input type="checkbox" name="apply" value="1"> Apply import (unchecked = preview only)</label>';
    submit('Run migration batch');
    $report=get_option('clode_native_import_report',[]);
    if($report)echo '<p>Last batch: '.esc_html($report['source'].' · '.$report['page'].' of '.$report['pages'].' · '.$report['posts'].' posts · '.$report['fields'].' fields · '.($report['applied']?'Imported / verified':'Preview')).'</p>';
    echo '</section><section class="clode-card"><h2>Exact-path redirects</h2><p>Same-site paths only; query-string requests, reserved paths and redirects with cycles are excluded. Rules become active only in standalone mode. Test with 302 before switching to 301.</p>';
    form_start('ns_redirect_save','native-seo');
    field('from','Old path','','text','Example: /old-page/');
    field('to','Destination path','','text','Example: /new-page/');
    echo '<label class="clode-field"><span>Status</span><select name="status"><option>302</option><option>301</option></select></label>';
    submit('Save redirect');
    $rules=get_option(NS_REDIRECTS,[]);
    echo '<table class="widefat striped"><thead><tr><th>Old path</th><th>New path</th><th>Status</th><th>Action</th></tr></thead><tbody>';
    foreach($rules as $from=>$r) {
        echo '<tr><td>'.esc_html($from).'</td><td>'.esc_html($r['to'].($r['slash']??'')).'</td><td>'.esc_html($r['status']).'</td><td>';
        form_start('ns_redirect_delete','native-seo');
        echo '<input type="hidden" name="from" value="'.esc_attr($from).'">';
        submit('Delete');
        echo '</td></tr>';
    }
    echo '</tbody></table></section><section class="clode-card"><h2>Editor and sitemap</h2><p>Use the ContentLode Native SEO meta box on posts and pages. In standalone mode the WordPress core XML sitemap excludes native noindex posts and pages. Sitemap endpoint: <a href="'.esc_url(home_url('/wp-sitemap.xml')).'" target="_blank" rel="noopener">Open sitemap</a>. Breadcrumb shortcode: <code>[contentlode_breadcrumbs]</code> (standalone only).</p></section>';
}
function ns_action($op) {
    if($op==='ns_settings') {
        $s=ns_settings();
        $mode=input('mode')==='standalone'?'standalone':'integration';
        if($mode==='standalone'&&input('ack')!=='1')return failure('Confirm the standalone checklist first.');
        if($mode==='standalone'&&ns_conflicts())return failure('Deactivate conflicting SEO plugins only after migration and staging review. Native output remains unchanged.');
        $rules=ns_rule_lines(input('rules'));
        if($rules===false)return failure('Invalid robots rule. Use specific Allow or Disallow paths only.');
        $s['mode']=$mode;
        $s['rules']=$rules;
        foreach(['home_title','home_desc','organization'] as $k)$s[$k]=clipped(sanitize_text_field(input($k)),$k==='home_desc'?320:180);
        $s['logo']=ns_url(input('logo'));
        if(input('logo')!==''&&!$s['logo'])return failure('Enter a valid absolute logo URL.');
        foreach(['schema','social','no_author','no_date','no_tags'] as $k)$s[$k]=input($k)==='1'?1:0;
        update_option(NS_OPT,$s,true);
        return true;
    }
    if($op==='ns_import') {
        $r=ns_import(input('source'),max(1,min(10000,absint(input('batch')))),input('apply')==='1');
        if(is_wp_error($r))return $r;
        update_option('clode_native_import_report',$r,false);
        return true;
    }
    if($op==='ns_redirect_save'||$op==='ns_redirect_delete') {
        $rules=get_option(NS_REDIRECTS,[]);
        $from=ns_path(input('from'));
        if(!$from)return failure('Invalid source path.');
        if($op==='ns_redirect_delete') {
            unset($rules[$from]);
            update_option(NS_REDIRECTS,$rules,false);
            return true;
        }
        $to=ns_path(input('to'));
        if(!ns_redirect_valid($from,$to,$rules))return failure('Invalid destination or redirect cycle.');
        if(count($rules)>=500&&!isset($rules[$from]))return failure('Redirect limit reached.');
        $rules[$from]=['to'=>$to,'slash'=>substr(input('to'),-1)==='/'?'/':'','status'=>input('status')==='301'?301:302];
        update_option(NS_REDIRECTS,$rules,false);
        return true;
    }
    return failure('Unknown SEO operation.');
}
add_shortcode('contentlode_breadcrumbs',function() {
    if(!ns_active()||!is_singular(['post','page'])||is_front_page())return '';
    $id=get_queried_object_id();
    $parts=['<a href="'.esc_url(home_url('/')).'">Home</a>'];
    foreach(array_reverse(get_post_ancestors($id)) as $parent) {
        if(get_post_status($parent)==='publish')$parts[]='<a href="'.esc_url(get_permalink($parent)).'">'.esc_html(get_the_title($parent)).'</a>';
    }
    $parts[]='<span aria-current="page">'.esc_html(get_the_title($id)).'</span>';
    return '<nav class="clode-breadcrumbs" aria-label="Breadcrumb">'.implode(' <span aria-hidden="true">/</span> ',$parts).'</nav>';
});

