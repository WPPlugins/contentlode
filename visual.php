<?php
namespace WebSouth\ContentLode;
if (!defined('ABSPATH')) exit;
const VISUAL='clode_visual_v3';
const VISUAL_JOBS='clode_visual_jobs_v3';
const VISUAL_CRON='clode_visual_poll_v3';
function fal_models() {
    return apply_filters('contentlode_fal_models', [
    'fal-ai/flux/schnell'=>['FLUX.1 Schnell — economy',0.01,'flux'],
    'fal-ai/flux-2/flash'=>['FLUX.2 Flash — high volume',0.015,'flux'],
    'fal-ai/flux-2'=>['FLUX.2 Dev — editorial',0.035,'flux'],
    'fal-ai/flux-2-pro'=>['FLUX.2 Pro — premium',0.08,'flux'],
    'fal-ai/recraft/v4/text-to-image'=>['Recraft V4 — design',0.08,'recraft'],
    'recraft/v4.1/flash/text-to-image'=>['Recraft V4.1 Flash — economy design',0.02,'recraft'],
    'fal-ai/recraft/v4.1/text-to-image'=>['Recraft V4.1 — premium design',0.08,'recraft'],
    'google/nano-banana-2.1'=>['Nano Banana 2.1 — creative / photography',0.12,'nano'],
    ]);
}
function visual_sizes() {
    return ['landscape_16_9'=>'Landscape 16:9','landscape_4_3'=>'Landscape 4:3','square_hd'=>'Square HD','portrait_4_3'=>'Portrait 3:4','portrait_16_9'=>'Portrait 9:16'];
}
function visual_settings() {
    return wp_parse_args(get_option(VISUAL,[]),['model'=>'fal-ai/flux/schnell','size'=>'landscape_16_9','style'=>'Natural editorial photography, believable lighting, restrained colors, no text or logos.','auto'=>0,'webp'=>1,'allowances'=>[]]);
}
function visual_allowance($model) {
    $s=visual_settings();
    return max(.001,(float)($s['allowances'][$model]??fal_models()[$model][1]??.25));
}
function visual_jobs() {
    return get_option(VISUAL_JOBS,[]);
}
function visual_active($job) {
    return in_array($job['state']??'',['submitting','queued','processing','fetching','uncertain'],true);
}
function visual_pending_for($id) {
    foreach(visual_jobs() as $j)if((int)$j['post']===(int)$id&&visual_active($j))return true;
    return false;
}
function visual_target($id,$actor=0) {
    $p=get_post($id);
    if(!$p||!in_array($p->post_type,['post','page'],true)||!in_array($p->post_status,['draft','pending'],true))return failure('Choose a draft or pending post. Published content is protected.');
    if(has_post_thumbnail($id))return failure('A featured image already exists. No replacement made.');
    if($actor&&(!user_can($actor,'manage_options')||!user_can($actor,'edit_post',$id)||!user_can($actor,'upload_files')))return failure('The originating administrator no longer has permission.');
    return $p;
}
function fal_payload($model,$size,$prompt) {
    if(!isset(fal_models()[$model],visual_sizes()[$size]))return failure('Unsupported model or image size.');
    $body=['prompt'=>$prompt,'image_size'=>$size,'enable_safety_checker'=>true];
    if(fal_models()[$model][2]==='nano')return ['prompt'=>$prompt,'aspect_ratio'=>['landscape_16_9'=>'16:9','landscape_4_3'=>'4:3','square_hd'=>'1:1','portrait_4_3'=>'3:4','portrait_16_9'=>'9:16'][$size],'resolution'=>'1K','num_images'=>1,'limit_generations'=>true,'enable_web_search'=>false,'safety_tolerance'=>'4'];
    if(fal_models()[$model][2]==='flux'&&$model!=='fal-ai/flux-2-pro')$body['num_images']=1;
    return $body;
}
function fal_request_url($model,$id) {
    if(!isset(fal_models()[$model])||!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{8,128}$/D',$id))return '';
    return 'https://queue.fal.run/'.implode('/',array_slice(explode('/',$model),0,2)).'/requests/'.$id;
}
function fal_headers() {
    return ['Authorization'=>'Key '.secret('fal')];
}
function visual_schedule() {
    if(!wp_next_scheduled(VISUAL_CRON))wp_schedule_single_event(time()+60,VISUAL_CRON);
}
function fal_submit($id,$direction,$model,$size,$actor) {
    $p=visual_target($id,$actor);
    if(is_wp_error($p))return $p;
    if(visual_pending_for($id))return failure('An image job already exists for this draft. Check its status first.');
    if(!secret('fal'))return failure('Configure your fal.ai key in API & Integrations.');
    $j=visual_jobs();
    if(count($j)>=100)return failure('Image history is full. Dismiss completed jobs first.');
    if(count(array_filter($j,'WebSouth\\ContentLode\\visual_active'))>=20)return failure('At most 20 active image jobs are allowed.');
    $s=visual_settings();
    $prompt=clipped('Create a clearly illustrative editorial image for the article title: '.$p->post_title.'. Visual style: '.$s['style'].'. Direction: '.$direction.'. Do not depict an actual business, real event, identifiable private person or landmark as documentary evidence. No logos, watermarks or misleading claims.',5000);
    $body=fal_payload($model,$size,$prompt);
    if(is_wp_error($body))return $body;
    $ticket=begin_paid('fal','image: '.$model,visual_allowance($model),'image');
    if(is_wp_error($ticket))return $ticket;
    $key=wp_generate_uuid4();
    $j[$key]=['post'=>$id,'actor'=>$actor,'model'=>$model,'size'=>$size,'ticket'=>$ticket,'state'=>'submitting','request'=>'','created'=>time(),'next'=>time()+60,'errors'=>0,'message'=>'Submitting paid request; never automatically resubmitted.'];
    update_option(VISUAL_JOBS,$j,false);
    $r=http_json('https://queue.fal.run/'.$model,fal_headers(),$body,25);
    if(is_wp_error($r)||!fal_request_url($model,$r['request_id']??'')) {
        $j[$key]['state']='uncertain';
        $j[$key]['message']='Submission not confirmed. Check fal dashboard before dismissing; a charge may have occurred.';
        update_option(VISUAL_JOBS,$j,false);
        finish_paid($ticket,'Submission unconfirmed');
        return failure($j[$key]['message']);
    }
    $j[$key]['request']=$r['request_id'];
    $j[$key]['state']='queued';
    $j[$key]['message']='Accepted by fal.ai';
    update_option(VISUAL_JOBS,$j,false);
    finish_paid($ticket,'Queued; image cost estimated');
    visual_schedule();
    return $key;
}
function image_download($url) {
    if(!is_string($url)||strlen($url)>4000||strtolower((string)wp_parse_url($url,PHP_URL_SCHEME))!=='https'||wp_parse_url($url,PHP_URL_USER)!==null||wp_parse_url($url,PHP_URL_PASS)!==null)return failure('Invalid image URL.');
    $r=wp_safe_remote_get($url,['timeout'=>25,'redirection'=>0,'sslverify'=>true,'limit_response_size'=>15*1024*1024+1]);
    if(is_wp_error($r)||(int)wp_remote_retrieve_response_code($r)!==200)return failure('Image download failed.');
    $bytes=wp_remote_retrieve_body($r);
    $info=valid_visual_bytes($bytes);
    return is_wp_error($info)?$info:[$bytes,$info];
}
function valid_visual_bytes($bytes) {
    if(!is_string($bytes)||!$bytes||strlen($bytes)>15*1024*1024||!($info=@getimagesizefromstring($bytes))||!in_array($info['mime'],['image/jpeg','image/png','image/webp'],true)||$info[0]<1||$info[1]<1||$info[0]*$info[1]>20000000)return failure('Invalid or oversized image (15 MB / 20 MP maximum).');
    return $info;
}
function visual_attach($id,$url,$actor,$source,$details=[]) {
    $p=visual_target($id,$actor);
    if(is_wp_error($p))return $p;
    $file=image_download($url);
    if(is_wp_error($file))return $file;
    [$bytes,$info]=$file;
    $ext=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$info['mime']];
    $name='contentlode-'.clipped(sanitize_title($p->post_title),100).'-'.wp_generate_password(8,false).'.'.$ext;
    $upload=wp_upload_bits($name,null,$bytes);
    if(!empty($upload['error']))return failure('Media Library upload failed.');
    $path=$upload['file'];
    $mime=$info['mime'];
    require_once ABSPATH.'wp-admin/includes/image.php';
    if(visual_settings()['webp']&&$mime!=='image/webp') {
        $editor=wp_get_image_editor($path);
        if(!is_wp_error($editor)) {
            $editor->set_quality(83);
            $new=substr($path,0,strrpos($path,'.')).'.webp';
            $saved=$editor->save($new,'image/webp');
            if(!is_wp_error($saved)&&!empty($saved['path'])&&$saved['mime-type']==='image/webp') {
                wp_delete_file($path);
                $path=$saved['path'];
                $mime='image/webp';
            }
        }
    }
    $p=visual_target($id,$actor);
    if(is_wp_error($p)) {
        wp_delete_file($path);
        return $p;
    }
    $credit=$source==='pexels'?'Photo by '.$details['photographer'].' on Pexels':'';
    $aid=wp_insert_attachment(['post_mime_type'=>$mime,'post_title'=>($source==='pexels'?'Editorial photo: ':'AI illustration: ').$p->post_title,'post_excerpt'=>$credit,'post_status'=>'inherit','post_author'=>(int)$actor,'meta_input'=>$source==='pexels'?['_clode_pexels_id'=>(string)$details['photo_id']]:[]],$path,$id,true);
    if(is_wp_error($aid)||!$aid) {
        wp_delete_file($path);
        return failure('Attachment could not be saved.');
    }
    wp_update_attachment_metadata($aid,wp_generate_attachment_metadata($aid,$path));
    update_post_meta($aid,'_clode_visual_provider',$source);
    update_post_meta($aid,'_clode_visual_details',$details);
    if($source==='fal') {
        update_post_meta($aid,'_clode_ai_generated',1);
        ops_auto_alt($aid,$actor);
    }
    if($source==='pexels'&&!empty($details['alt']))update_post_meta($aid,'_wp_attachment_image_alt',sanitize_text_field($details['alt']));
    if(is_wp_error(visual_target($id,$actor))||!set_post_thumbnail($id,$aid)) {
        return failure('Image saved in Media Library (#'.$aid.') but was not attached.');
    }
    return $aid;
}
function fal_result_image($r) {
    if(!is_array($r)||!empty($r['has_nsfw_concepts'][0]))return failure('Provider flagged the result or returned no safe image.');
    $url=$r['images'][0]['url']??'';
    return is_string($url)&&strpos($url,'https://')===0?$url:failure('No supported image URL returned.');
}
function fal_poll_one($key) {
    $j=visual_jobs();
    $job=$j[$key]??null;
    if(!$job||!in_array($job['state'],['queued','processing','fetching'],true))return failure('No pollable image job.');
    if(time()-$job['created']>86400) {
        $job['state']='failed';
        $job['message']='Polling expired; inspect the provider dashboard.';
        $j[$key]=$job;
        update_option(VISUAL_JOBS,$j,false);
        finish_paid($job['ticket'],'Polling expired');
        return true;
    }
    if(!secret('fal'))return failure('Restore the fal.ai key before polling.');
    $base=fal_request_url($job['model'],$job['request']);
    if(!$base)return failure('Invalid stored request.');
    $p=visual_target($job['post'],$job['actor']);
    if(is_wp_error($p)) {
        $job['state']='stopped';
        $job['message']=$p->get_error_message();
        $j[$key]=$job;
        update_option(VISUAL_JOBS,$j,false);
        return $p;
    }
    $r=http_json($base.'/status',fal_headers(),null,15);
    $status=is_wp_error($r)?'ERROR':($r['status']??'UNKNOWN');
    $reported=null;
    $job['next']=time()+60;
    if($status==='COMPLETED') {
        $r=http_json($base,fal_headers(),null,20);
        if(is_wp_error($r)) {
            $status='ERROR';
        } else {
            if($job['model']==='google/nano-banana-2.1'&&is_numeric($r['usage']['cost']??null)&&$r['usage']['cost']>=0)$reported=(float)$r['usage']['cost'];
            $url=fal_result_image($r);
            if(is_wp_error($url)) {
                $job['state']='failed';
                $job['message']=$url->get_error_message();
            } else {
                $job['state']='fetching';
                $j[$key]=$job;
                update_option(VISUAL_JOBS,$j,false);
                $aid=visual_attach($job['post'],$url,$job['actor'],'fal',['model'=>$job['model'],'request_id'=>$job['request'],'size'=>$job['size']]);
                $job['state']=is_wp_error($aid)?'failed':'done';
                $job['message']=is_wp_error($aid)?$aid->get_error_message():'Attached Media Library image #'.$aid.'; review ALT text.';
                if(!is_wp_error($aid))$job['attachment']=$aid;
            }
        }
    }
    if(in_array($status,['IN_QUEUE','IN_PROGRESS'],true)) {
        $job['state']=$status==='IN_QUEUE'?'queued':'processing';
        $job['message']=$status;
        $job['errors']=0;
    } elseif($status!=='COMPLETED') {
        $job['errors']++;
        $job['message']='Status/result unavailable ('.$job['errors'].'/5). No new paid submission.';
        if($job['errors']>=5||in_array($status,['FAILED','CANCELLED'],true))$job['state']='failed';
    }
    if(time()-$job['created']>86400&&visual_active($job)) {
        $job['state']='failed';
        $job['message']='Polling expired; check provider dashboard.';
    }
    $j[$key]=$job;
    update_option(VISUAL_JOBS,$j,false);
    if(!visual_active($job)) {
        finish_paid($job['ticket'],$job['state']==='done'?($reported===null?'Attached; actual image cost unknown':'Attached; provider list-price cost'):'Image '.$job['state'],null,null,$reported);
        log_event('Image queue',$job['message']);
    }
    return true;
}
function visual_tick() {
    with_lock(function() {
        foreach(visual_jobs() as $k=>$j) {
            if(in_array($j['state'],['queued','processing','fetching'],true)&&$j['next']<=time()) {
                fal_poll_one($k);
                break;
            }
        }
        return true;
    });
    foreach(visual_jobs() as $j)if(in_array($j['state'],['queued','processing','fetching'],true)) {
        visual_schedule();
        break;
    }
}
add_action(VISUAL_CRON,__NAMESPACE__.'\\visual_tick');
function visual_after_draft($id,$job) {
    $s=visual_settings();
    if(!$s['auto']||integration_settings()['routes']['image']!=='fal')return;
    try {
        $r=fal_submit($id,'',$s['model'],$s['size'],absint($job['author']??get_current_user_id()));
        log_event('Auto image',is_wp_error($r)?$r->get_error_message():'Queued image for draft #'.$id);
    } catch(\Throwable $e) {
        log_event('Auto image','Draft retained; image submission failed.');
    }
}
function pexels_search($query) {
    if(!secret('pexels'))return failure('Configure Pexels credentials first.');
    $q=trim(clipped(sanitize_text_field($query),150));
    if(!$q)return failure('Enter a stock photo search.');
    $url='https://api.pexels.com/v1/search?'.http_build_query(['query'=>$q,'orientation'=>'landscape','per_page'=>12]);
    $r=http_json($url,['Authorization'=>secret('pexels')],null,20);
    if(is_wp_error($r))return $r;
    $rows=[];
    foreach($r['photos']??[] as $p) {
        $id=absint($p['id']??0);
        $image=$p['src']['large']??'';
        $photo=$p['url']??'';
        $thumb=$p['src']['medium']??'';
        if(!$id||wp_parse_url($image,PHP_URL_HOST)!=='images.pexels.com'||wp_parse_url($thumb,PHP_URL_HOST)!=='images.pexels.com'||wp_parse_url($photo,PHP_URL_HOST)!=='www.pexels.com'||strpos($image,'https://')!==0||strpos($thumb,'https://')!==0||strpos($photo,'https://')!==0)continue;
        $rows[$id]=['image'=>$image,'thumb'=>$thumb,'url'=>$photo,'photographer'=>sanitize_text_field($p['photographer']??'Pexels contributor'),'alt'=>sanitize_text_field($p['alt']??'')];
    }
    set_transient('clode_pexels_'.get_current_user_id(),$rows,15*60);
    return true;
}
function pexels_import($id,$photo) {
    $rows=get_transient('clode_pexels_'.get_current_user_id());
    $r=$rows[$photo]??null;
    if(!$r)return failure('Search expired. Run the photo search again.');
    if(visual_pending_for($id))return failure('An AI image job is still active for this draft.');
    if(get_posts(['post_type'=>'attachment','post_status'=>'inherit','numberposts'=>1,'orderby'=>'none','update_post_meta_cache'=>false,'update_post_term_cache'=>false,'meta_key'=>'_clode_pexels_id','meta_value'=>(string)$photo,'fields'=>'ids']))return failure('This photo is already in the Media Library. Select it manually if reuse is intended.');
    $aid=visual_attach($id,$r['image'],get_current_user_id(),'pexels',['photo_id'=>$photo,'url'=>$r['url'],'photographer'=>$r['photographer'],'alt'=>$r['alt']]);
    if(is_wp_error($aid))return $aid;
    $p=get_post($id);
    if($p&&in_array($p->post_status,['draft','pending'],true)) {
        $credit='<p class="clode-photo-credit">Photo by <a href="'.esc_url($r['url']).'">'.esc_html($r['photographer']).' on Pexels</a>.</p>';
        $result=wp_update_post(wp_slash(['ID'=>$id,'post_content'=>$p->post_content."\n".$credit]),true);
        if(is_wp_error($result))return failure('Photo attached; add the Pexels credit manually before publishing.');
    }
    return $aid;
}
function visual_operation($op) {
    return with_lock(function()use($op) {
        $id=absint(input('id'));
        $s=visual_settings();
        if($op==='visual_credentials') {
            $provider=input('visual_provider');
            if(!in_array($provider,['fal','pexels'],true))return failure('Invalid image provider.');
            $v=trim(input('secret'));
            $settings=integration_settings();
            $p=provider_config($provider);
            if(input('clear')==='1')$p['secret']='';
            elseif($v!=='') {
                if(strlen($v)>4096||preg_match('/[\r\n\x00]/',$v))return failure('Invalid credential format.');
                $enc=seal($v);
                if(is_wp_error($enc))return $enc;
                $p['secret']=$enc;
            }
            $settings['providers'][$provider]=$p;
            update_option(INTEGRATIONS,$settings,false);
            return true;
        }
        if($op==='visual_settings') {
            $model=input('fal_model');
            $size=input('fal_size');
            if(!isset(fal_models()[$model],visual_sizes()[$size]))return failure('Invalid visual defaults.');
            $s['model']=$model;
            $s['size']=$size;
            $s['style']=clipped(sanitize_textarea_field(input('visual_style')),1500);
            $s['auto']=input('auto_image')==='1'?1:0;
            $s['webp']=input('webp')==='1'?1:0;
            foreach(array_keys(fal_models()) as $n=>$m)$s['allowances'][$m]=max(.001,min(100,(float)input('allowance_'.$n)));
            update_option(VISUAL,$s,false);
            return true;
        }
        if($op==='fal_generate')return fal_submit($id,clipped(sanitize_textarea_field(input('prompt')),3000),input('fal_model'),input('fal_size'),get_current_user_id());
        if($op==='fal_poll')return fal_poll_one(input('job'));
        if($op==='fal_dismiss') {
            $j=visual_jobs();
            $k=input('job');
            if(!isset($j[$k]))return failure('Unknown job.');
            if(in_array($j[$k]['state'],['queued','processing','fetching'],true))return failure('Active job cannot be dismissed. Wait for completion or check provider status.');
            if(in_array($j[$k]['state'],['submitting','uncertain'],true)&&time()-$j[$k]['created']<600)return failure('Wait 10 minutes and check the fal dashboard before dismissing.');
            unset($j[$k]);
            update_option(VISUAL_JOBS,$j,false);
            return true;
        }
        if($op==='pexels_search')return pexels_search(input('photo_query'));
        if($op==='pexels_import')return pexels_import($id,absint(input('photo_id')));
        return failure('Unknown visual operation.');
    });
}
function visual_credentials_page() {
    echo '<div class="clode-two">';
    foreach(['fal'=>'fal.ai — generative images','pexels'=>'Pexels — authentic stock photos'] as $id=>$label) {
        echo '<section class="clode-card"><h2>'.esc_html($label).'</h2><p>'.(secret($id)?'Credentials present; not a live connection test.':'Not configured.').'</p>';
        form_start('visual_credentials','integrations');
        hidden_field('visual_provider',$id);
        field('secret','API key','','password','Blank preserves saved key; encrypted using the existing vault.');
        submit('Save image provider');
        form_start('visual_credentials','integrations');
        hidden_field('visual_provider',$id);
        hidden_field('clear','1');
        submit('Remove stored key');
        echo '<p><a href="'.esc_url($id==='fal'?'https://fal.ai/dashboard/keys':'https://www.pexels.com/api/').'">Get API key</a> · <a href="'.esc_url(page_url('images')).'">Test in Image Studio</a></p></section>';
    }
    echo '</div>';
}
function visual_page() {
    $s=visual_settings();
    $models=[];
    foreach(fal_models() as $m=>$v)$models[$m]=$v[0];
    echo '<section class="clode-card"><h2>Visual intelligence defaults</h2><p>Choose a model and style for this site. Allowances are adjustable conservative bookkeeping, not current fal price quotes. A generated image counts toward existing daily/monthly request limits, monthly image count and shared estimated dollar budgets. Auto images are off by default and only run with the fal route.</p>';
    form_start('visual_settings','images');
    select_field('fal_model','Default fal.ai model',$models,$s['model']);
    select_field('fal_size','Aspect ratio',$sizes=visual_sizes(),$s['size']);
    field('visual_style','Site visual style',$s['style'],'textarea');
    foreach(array_keys($models) as $n=>$m)field('allowance_'.$n,$models[$m].' · allowance USD',visual_allowance($m));
    echo '<p><label><input type="checkbox" name="auto_image" value="1" '.checked($s['auto'],1,false).'> Generate a fal.ai image automatically for every new ContentLode draft (requires fal image route)</label></p><p><label><input type="checkbox" name="webp" value="1" '.checked($s['webp'],1,false).'> Convert fal/Pexels images to WebP when supported by WordPress</label></p>';
    submit('Save visual defaults');
    echo '</section><div class="clode-two"><section class="clode-card"><h2>Generate with fal.ai</h2><p>One paid image per request. Select a draft without a featured image. Job status is persisted; use Check now if WP-Cron is delayed.</p>';
    form_start('fal_generate','images');
    posts_select('id',true);
    select_field('fal_model','Model',$models,$s['model']);
    select_field('fal_size','Aspect ratio',$sizes,$s['size']);
    field('prompt','Visual direction','','textarea');
    submit('Submit paid image job');
    echo '</section><section class="clode-card"><h2>Native or OpenAI WordPress connector</h2><p>Current route: '.esc_html(integration_settings()['routes']['image']).'. To use native/OpenAI choose the route in Routing &amp; Budgets. This action uses that route; fal uses the queued form above.</p>';
    if(integration_settings()['routes']['image']!=='fal') {
        form_start('image','images');
        posts_select('id',true);
        field('prompt','Visual direction','','textarea');
        submit('Generate and attach image');
    }
    echo '</section></div><section class="clode-card"><h2>Image jobs</h2><p>Queue checks never initiate another paid generation. Dismissing a job does not cancel a provider request. Review images and supply accurate ALT text before publishing.</p><div class="clode-scroll"><table class="widefat striped"><thead><tr><th>Draft</th><th>Model</th><th>Status</th><th>Action</th></tr></thead><tbody>';
    foreach(array_reverse(visual_jobs(),true) as $k=>$j) {
        echo '<tr><td><a href="'.esc_url(get_edit_post_link($j['post'])).'">#'.absint($j['post']).'</a></td><td>'.esc_html($j['model']).'</td><td>'.esc_html($j['state'].' · '.$j['message']).'</td><td>';
        form_start(in_array($j['state'],['queued','processing','fetching'],true)?'fal_poll':'fal_dismiss','images');
        hidden_field('job',$k);
        submit(in_array($j['state'],['queued','processing','fetching'],true)?'Check now':'Dismiss');
        echo '</td></tr>';
    }
    echo '</tbody></table></div></section><section class="clode-card"><h2>Authentic photography · Pexels</h2><p>Search for editorial photos. Review relevance, rights, and identifiable locations before publication. Photo credits are stored on the attachment and added to the selected draft. Results are temporarily cached for 15 minutes.</p>';
    form_start('pexels_search','images');
    field('photo_query','Photo search phrase');
    submit('Search Pexels');
    echo '<p><a href="https://www.pexels.com/">Photos provided by Pexels</a></p><div class="clode-grid">';
    foreach((array)get_transient('clode_pexels_'.get_current_user_id()) as $photo=>$r) {
        if(!is_array($r))continue;
        echo '<div class="clode-card"><img loading="lazy" style="width:100%;height:130px;object-fit:cover" src="'.esc_url($r['thumb']).'" alt="'.esc_attr($r['alt']).'"><p><a href="'.esc_url($r['url']).'" target="_blank" rel="noopener noreferrer">Photo by '.esc_html($r['photographer']).' on Pexels</a></p>';
        form_start('pexels_import','images');
        hidden_field('photo_id',$photo);
        posts_select('id',true);
        submit('Import and attach');
        echo '</div>';
    }
    echo '</div></section>';
}

