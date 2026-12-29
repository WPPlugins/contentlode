<?php
namespace WebSouth\ContentLode;
if (!defined('ABSPATH')) exit;
const IMAGE_OPS='clode_image_operations_v1';
const IMAGE_OPS_SETTINGS='clode_image_operations_settings_v1';
const IMAGE_OPS_CRON='clode_image_operations_tick_v1';
const EDIT_MODEL='fal-ai/flux-kontext/dev';
function edit_model() {
    $m=apply_filters('contentlode_fal_edit_model',EDIT_MODEL);
    return is_string($m)&&preg_match('~^fal-ai/[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*$~D',$m)?$m:EDIT_MODEL;
}
function ops_settings() {
    return wp_parse_args(get_option(IMAGE_OPS_SETTINGS,[]),['auto_alt'=>0,'alt_core_enabled'=>0,'vision_model'=>'gpt-6.1-terra','alt_allowance'=>.03,'edit_allowance'=>.10]);
}
function ops_jobs() {
    return get_option(IMAGE_OPS,[]);
}
function ops_save($key,$job) {
    $jobs=ops_jobs();
    $jobs[$key]=$job;
    update_option(IMAGE_OPS,$jobs,false);
}
function ops_active($j) {
    return in_array($j['state']??'',['waiting','submitting','uncertain','queued','processing','fetching'],true);
}
function ops_pollable($j) {
    return in_array($j['state']??'',['waiting','queued','processing','fetching'],true);
}
function ops_schedule() {
    if(!wp_next_scheduled(IMAGE_OPS_CRON))wp_schedule_single_event(time()+60,IMAGE_OPS_CRON);
}
function ops_permission($actor,$id) {
    return $actor&&user_can($actor,'manage_options')&&user_can($actor,'upload_files')&&user_can($actor,'edit_post',$id);
}
function ops_post($id,$actor) {
    $p=get_post($id);
    return $p&&ops_permission($actor,$id)&&in_array($p->post_type,['post','page'],true)&&in_array($p->post_status,['publish','draft','pending','private'],true)?$p:failure('Post unavailable or permission denied.');
}
function ops_media($id,$actor) {
    $p=get_post($id);
    return $p&&$p->post_type==='attachment'&&ops_permission($actor,$id)&&wp_attachment_is_image($id)?$p:failure('Choose an accessible image attachment.');
}
function ops_image_uri($id,$actor) {
    $p=ops_media($id,$actor);
    if(is_wp_error($p))return $p;
    $path=realpath((string)get_attached_file($id));
    $base=realpath(wp_upload_dir()['basedir']);
    if(!$path||!$base||strpos($path,$base.DIRECTORY_SEPARATOR)!==0||!is_file($path)||!is_readable($path)||filesize($path)>5*1024*1024)return failure('Image must be a local uploads file no larger than 5 MB. Resize or import offloaded media first.');
    $bytes=file_get_contents($path);
    $info=valid_visual_bytes($bytes);
    if(is_wp_error($info))return $info;
    return 'data:'.$info['mime'].';base64,'.base64_encode($bytes);
}
function ops_hash($p) {
    return hash('sha256',$p->post_content);
}
function ops_add($kind,$id,$actor,$prompt='',$model='',$size='',$auto=false,$placement='end') {
    $j=ops_jobs();
    if(count($j)>=250)return failure('Image operations history is full. Dismiss completed jobs first.');
    if(count(array_filter($j,__NAMESPACE__.'\\ops_active'))>=100)return failure('Image operations queue is full.');
    if(!in_array($kind,['alt','edit','inline','replace'],true))return failure('Unsupported operation.');
    $p=in_array($kind,['alt','edit'],true)?ops_media($id,$actor):ops_post($id,$actor);
    if(is_wp_error($p))return $p;
    foreach($j as $x)if($x['kind']===$kind&&(int)$x['target']===$id&&(ops_active($x)||$x['state']==='review'))return failure('A matching operation already awaits processing or review.');
    if($kind==='alt'&&(empty(provider_config('openai')['core_enabled'])||empty(ops_settings()['alt_core_enabled'])))return failure('Confirm the OpenAI WordPress connector in API & Integrations for image-aware ALT generation.');
    if($kind!=='alt'&&!secret('fal'))return failure('Configure fal.ai first.');
    if(in_array($kind,['inline','replace'],true)&&(!isset(fal_models()[$model],visual_sizes()[$size])))return failure('Choose a valid model and size.');
    if($kind==='inline'&&function_exists('has_blocks')&&has_blocks($p->post_content))return failure('Inline insertion is currently for Classic Editor HTML. Generate an edited asset and insert it manually in block content.');
    if($kind==='replace'&&!get_post_thumbnail_id($id))return failure('No existing featured image to replace.');
    if($kind==='edit'&&trim($prompt)==='')return failure('Describe the desired edit.');
    $key=wp_generate_uuid4();
    $j[$key]=['kind'=>$kind,'target'=>$id,'actor'=>$actor,'prompt'=>$prompt,'model'=>$kind==='edit'?edit_model():$model,'size'=>$size,'state'=>'waiting','created'=>time(),'next'=>time(),'errors'=>0,'message'=>'Queued locally; no paid request yet.','alt_core_approved'=>$kind==='alt'?1:0,'alt_model'=>$kind==='alt'?ops_settings()['vision_model']:'','old_alt'=>$kind==='alt'?(string)get_post_meta($id,'_wp_attachment_image_alt',true):'','old_thumb'=>$kind==='replace'?(int)get_post_thumbnail_id($id):0,'body_hash'=>$kind==='inline'?ops_hash($p):'','auto'=>$auto?1:0,'placement'=>in_array($placement,['end','first_h2'],true)?$placement:'end'];
    update_option(IMAGE_OPS,$j,false);
    ops_schedule();
    return $key;
}
function ops_alt_text($response) {
    if(!is_array($response)||($response['status']??'')!=='completed')return failure('Vision response did not complete.');
    $text='';
    foreach($response['output']??[] as $x)if(($x['type']??'')==='message')foreach($x['content']??[] as $c)if(($c['type']??'')==='output_text')$text.=$c['text']??'';
    $v=parse_json($text);
    if(is_wp_error($v)||!is_string($v['alt']??null))return failure('Vision response did not contain valid ALT text.');
    $alt=trim(sanitize_text_field($v['alt']));
    if(!$alt||strlen($alt)>600)return failure('No usable ALT suggestion. Review the image manually.');
    return $alt;
}
function ops_generate_alt($key,$j) {
    $uri=ops_image_uri($j['target'],$j['actor']);
    if(is_wp_error($uri))return $uri;
    $s=ops_settings();
    if(empty($s['alt_core_enabled'])||empty($j['alt_core_approved'])||($j['alt_model']??'')!==$s['vision_model'])return failure('Re-approve and requeue this ALT request after connector/model migration. No request sent.');
    if(retired_model($s['vision_model']))return model_retired_error();
    $prompt='Analyze the visible image for accessible ALT text. Return JSON only with one string field alt. Describe visible subject and relevant details concisely, generally under 125 characters. Do not guess location, names, disability, identity, events, or include SEO keywords unless naturally visible/relevant. Do not infer decorative intent; editor decides whether empty ALT is appropriate.';
    $alt=with_native_timeout(60,static function()use($key,$j,$uri,$s,$prompt) {
        $b=core_named_builder('openai',$s['vision_model'],$prompt);
        if(is_wp_error($b))return $b;
        try {
            $b=$b->with_file($uri)->using_max_tokens(2048);
            if(!core_offline_check(static function()use($b) { return $b->is_supported_for_text_generation(); }))return failure('Selected connector/model lacks vision support. No inference sent.');
        } catch(\Throwable $e) { return failure('Selected connector/model lacks vision support. No inference sent.'); }
        $ticket=begin_paid('openai','image ALT vision',$s['alt_allowance']);
        if(is_wp_error($ticket))return $ticket;
        $j['state']='submitting';
        $j['ticket']=$ticket;
        ops_save($key,$j);
        try { $raw=$b->generate_text(); } catch(\Throwable $e) { $raw=failure('Vision connector failed.'); }
        $v=is_string($raw)?parse_json($raw):failure('Vision connector failed.');
        $alt=!is_wp_error($v)&&is_string($v['alt']??null)?trim(sanitize_text_field($v['alt'])):'';
        $ok=$alt!==''&&strlen($alt)<=600;
        finish_paid($ticket,$ok?'ALT returned; tokens unavailable':'ALT failed; no automatic retry');
        return $ok?$alt:failure('Vision connector returned no usable ALT suggestion. Review manually.');
    });
    if(is_wp_error($alt))return $alt;
    $j['alt']=$alt;
    $j['image_hash']=hash('sha256',$uri);
    $j['state']='review';
    $j['message']='ALT suggestion ready; review before applying.';
    ops_save($key,$j);
    if($j['auto']&&ops_settings()['auto_alt']&&$j['old_alt']===''&&(string)get_post_meta($j['target'],'_wp_attachment_image_alt',true)===''&&get_post_meta($j['target'],'_clode_ai_generated',true)) {
        return ops_apply($key,$j,$j['actor'],false);
    }
    return true;
}
function ops_request_url($model,$request,$edit=false) {
    if($edit||$model===EDIT_MODEL||$model===edit_model()) {
        if(!is_string($model)||!preg_match('~^fal-ai/[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*$~D',$model))return '';
        if(!is_string($request)||!preg_match('/^[A-Za-z0-9_-]{8,128}$/D',$request))return '';
        return 'https://queue.fal.run/'.implode('/',array_slice(explode('/',$model),0,2)).'/requests/'.$request;
    }
    return fal_request_url($model,$request);
}
function ops_submit($key,$j) {
    if(!secret('fal'))return failure('fal.ai key unavailable.');
    $kind=$j['kind'];
    if($kind==='edit') {
        $uri=ops_image_uri($j['target'],$j['actor']);
        if(is_wp_error($uri))return $uri;
        $body=['prompt'=>$j['prompt'],'image_url'=>$uri,'num_images'=>1,'enable_safety_checker'=>true,'output_format'=>'jpeg','resolution_mode'=>'match_input'];
        $allowance=ops_settings()['edit_allowance'];
    } else {
        $p=ops_post($j['target'],$j['actor']);
        if(is_wp_error($p))return $p;
        if($kind==='replace'&&(int)get_post_thumbnail_id($p->ID)!==$j['old_thumb'])return failure('Featured image changed since queueing.');
        if($kind==='inline'&&ops_hash($p)!==$j['body_hash'])return failure('Article changed since queueing.');
        $prompt=clipped('Create an illustrative editorial image for: '.$p->post_title.'. Context: '.clipped(wp_strip_all_tags($p->post_content),1200).'. Style: '.visual_settings()['style'].'. Direction: '.$j['prompt'].'. No logos, watermarks, fabricated documentary depictions or misleading claims.',5000);
        $body=fal_payload($j['model'],$j['size'],$prompt);
        if(is_wp_error($body))return $body;
        $allowance=visual_allowance($j['model']);
    }
    $ticket=begin_paid('fal','image '.$kind.': '.$j['model'],$allowance,'image');
    if(is_wp_error($ticket))return $ticket;
    $j['state']='submitting';
    $j['ticket']=$ticket;
    $j['message']='Paid submission in progress; never automatically repeated.';
    ops_save($key,$j);
    $r=http_json('https://queue.fal.run/'.$j['model'],fal_headers(),$body,25);
    if(is_wp_error($r)||!ops_request_url($j['model'],$r['request_id']??'',$kind==='edit')) {
        $j['state']='uncertain';
        $j['message']='Submission unconfirmed. Check provider dashboard before attempting again.';
        ops_save($key,$j);
        finish_paid($ticket,'Submission unconfirmed');
        return true;
    }
    $j['request']=$r['request_id'];
    $j['state']='queued';
    $j['next']=time()+60;
    $j['message']='Accepted by fal.ai';
    ops_save($key,$j);
    finish_paid($ticket,'Queued; estimated cost');
    return true;
}
function ops_recover_attachment($ids,$actor) {
    if(count($ids)!==1)return failure('Multiple matching attachments found. Review the Media Library manually; no duplicate import attempted.');
    $id=(int)$ids[0];
    $p=ops_media($id,$actor);
    return is_wp_error($p)?$p:$id;
}
function ops_import($key,$j,$url) {
    $target=$j['target'];
    $actor=$j['actor'];
    $p=$j['kind']==='edit'?ops_media($target,$actor):ops_post($target,$actor);
    if(is_wp_error($p))return $p;
    $previous=get_posts(['post_type'=>'attachment','post_status'=>'inherit','numberposts'=>2,'orderby'=>'none','update_post_meta_cache'=>false,'update_post_term_cache'=>false,'meta_key'=>'_clode_ops_job','meta_value'=>$key,'fields'=>'ids']);
    if($previous) {
        $recovered=ops_recover_attachment($previous,$actor);
        return $recovered;
    }
    $file=image_download($url);
    if(is_wp_error($file))return $file;
    [$bytes,$info]=$file;
    $ext=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$info['mime']];
    $upload=wp_upload_bits('contentlode-'.clipped(sanitize_title($p->post_title),70).'-'.wp_generate_password(8,false).'.'.$ext,null,$bytes);
    if(!empty($upload['error']))return failure('Media upload failed.');
    $path=$upload['file'];
    $mime=$info['mime'];
    require_once ABSPATH.'wp-admin/includes/image.php';
    if(visual_settings()['webp']&&$mime!=='image/webp') {
        $editor=wp_get_image_editor($path);
        if(!is_wp_error($editor)) {
            $editor->set_quality(83);
            $saved=$editor->save(substr($path,0,strrpos($path,'.')).'.webp','image/webp');
            if(!is_wp_error($saved)&&!empty($saved['path'])&&($saved['mime-type']??'')==='image/webp') {
                wp_delete_file($path);
                $path=$saved['path'];
                $mime='image/webp';
            }
        }
    }
    $aid=wp_insert_attachment(['post_mime_type'=>$mime,'post_title'=>'AI illustration: '.$p->post_title,'post_status'=>'inherit','post_author'=>(int)$actor,'meta_input'=>['_clode_ops_job'=>$key,'_clode_visual_provider'=>'fal','_clode_visual_details'=>['model'=>$j['model'],'request_id'=>$j['request'],'operation'=>$j['kind'],'source_id'=>$target]]],$path,0,true);
    if(is_wp_error($aid)||!$aid) {
        wp_delete_file($path);
        return failure('Attachment save failed.');
    }
    wp_update_attachment_metadata($aid,wp_generate_attachment_metadata($aid,$path));
    update_post_meta($aid,'_clode_ai_generated',1);
    ops_auto_alt($aid,$actor);
    return $aid;
}
function ops_poll($key,$j) {
    if(time()-$j['created']>86400)return failure('Job expired. Inspect provider dashboard; never automatically resubmitted.');
    if(!secret('fal'))return failure('Restore fal.ai key before polling.');
    $base=ops_request_url($j['model'],$j['request']??'',$j['kind']==='edit');
    if(!$base)return failure('Invalid provider request ID.');
    $r=http_json($base.'/status',fal_headers(),null,15);
    $status=is_wp_error($r)?'ERROR':($r['status']??'UNKNOWN');
    $j['next']=time()+60;
    if($status==='COMPLETED') {
        $r=http_json($base,fal_headers(),null,20);
        if(!is_wp_error($r)) {
            $url=fal_result_image($r);
            if(is_wp_error($url))return $url;
            $j['state']='fetching';
            ops_save($key,$j);
            $aid=ops_import($key,$j,$url);
            if(is_wp_error($aid))return $aid;
            $j['attachment']=$aid;
            $j['state']='review';
            $j['message']='New asset saved. Original content unchanged.';
            ops_save($key,$j);
            finish_paid($j['ticket'],'Image saved; cost estimated');
            return true;
        }
        $status='ERROR';
    }
    if(in_array($status,['IN_QUEUE','IN_PROGRESS'],true)) {
        $j['state']=$status==='IN_QUEUE'?'queued':'processing';
        $j['errors']=0;
        $j['message']=$status;
    } else {
        if(++$j['errors']>=5||in_array($status,['FAILED','CANCELLED'],true))return failure('Provider result unavailable or failed. No new paid request.');
        $j['message']='Polling error; will check existing request only.';
    }
    ops_save($key,$j);
    return true;
}
function ops_step($key) {
    $jobs=ops_jobs();
    $j=$jobs[$key]??null;
    if(!$j||!ops_pollable($j))return failure('No runnable job.');
    $r=$j['state']==='waiting'?($j['kind']==='alt'?ops_generate_alt($key,$j):ops_submit($key,$j)):ops_poll($key,$j);
    if(is_wp_error($r)) {
        $j=ops_jobs()[$key];
        $j['state']='failed';
        $j['message']=$r->get_error_message();
        ops_save($key,$j);
        if(!empty($j['ticket']))finish_paid($j['ticket'],'Image operation failed');
    }
    return $r;
}
function ops_tick() {
    with_lock(function() {
        foreach(ops_jobs() as $key=>$j)if(ops_pollable($j)&&$j['next']<=time()&&($j['state']!=='waiting'||settings()['enabled'])) {
            ops_step($key);
            break;
        }
        return true;
    });
    foreach(ops_jobs() as $j)if(ops_pollable($j)) {
        ops_schedule();
        break;
    }
}
add_action(IMAGE_OPS_CRON,__NAMESPACE__.'\\ops_tick');
function ops_auto_alt($aid,$actor) {
    if(!ops_settings()['auto_alt']||empty(ops_settings()['alt_core_enabled'])||empty(provider_config('openai')['core_enabled'])||get_post_meta($aid,'_wp_attachment_image_alt',true))return;
    ops_add('alt',$aid,$actor,'','','',true);
}
// Direct and native image generation tags new AI attachments while an administrator is running the job.
add_action('added_post_meta',function($mid,$aid,$meta,$value) {
    if($meta==='_clode_ai_generated'&&$value&&get_current_user_id())ops_auto_alt($aid,get_current_user_id());
},10,4);
function ops_inline_html($p,$aid,$decorative=false) {
    if(!get_post_meta($aid,'_wp_attachment_image_alt',true)&&!$decorative)return failure('Add accurate ALT text to the new Media Library image or confirm it is decorative before insertion.');
    if(function_exists('has_blocks')&&has_blocks($p->post_content))return failure('Block content must be edited manually.');
    $img=wp_get_attachment_image($aid,'large',false,['loading'=>'lazy']);
    if(!$img)return failure('Image no longer exists.');
    return '<figure class="wp-block-image clode-inline-image" data-clode-image="'.absint($aid).'">'.$img.'</figure>';
}
function ops_apply($key,$j,$actor,$confirmed) {
    if($j['state']!=='review')return failure('Job is not awaiting review.');
    $kind=$j['kind'];
    $id=$j['target'];
    if($kind==='alt') {
        $p=ops_media($id,$actor);
        if(is_wp_error($p))return $p;
        if(!empty($j['image_hash'])) {
            $uri=ops_image_uri($id,$actor);
            if(is_wp_error($uri)||hash('sha256',$uri)!==$j['image_hash'])return failure('Image file changed; regenerate the ALT suggestion.');
        }
        if((string)get_post_meta($id,'_wp_attachment_image_alt',true)!==$j['old_alt'])return failure('ALT text changed; no overwrite.');
        if(!$confirmed&&!($j['auto']&&$j['old_alt']===''&&get_post_meta($id,'_clode_ai_generated',true)))return failure('Approval required.');
        if(!update_post_meta($id,'_wp_attachment_image_alt',$j['alt'])&&(string)get_post_meta($id,'_wp_attachment_image_alt',true)!==$j['alt'])return failure('ALT update failed.');
    } elseif($kind==='edit') {
        if(!$confirmed)return failure('Approval required.');
        if(is_wp_error(ops_media($j['attachment'],$actor)))return failure('New asset unavailable.');
    } else {
        if(!$confirmed)return failure('Explicit approval is required.');
        $p=ops_post($id,$actor);
        if(is_wp_error($p))return $p;
        $aid=$j['attachment'];
        if(is_wp_error(ops_media($aid,$actor)))return failure('New asset unavailable.');
        if($kind==='replace') {
            if((int)get_post_thumbnail_id($id)!==$j['old_thumb'])return failure('Featured image changed; no overwrite.');
            if(!set_post_thumbnail($id,$aid))return failure('Replacement failed.');
        } else {
            if(ops_hash($p)!==$j['body_hash'])return failure('Article changed; insert the asset manually instead.');
            $figure=ops_inline_html($p,$aid,!empty($j['decorative']));
            if(is_wp_error($figure))return $figure;
            $fragment="\n\n".$figure."\n\n";
            if(($j['placement']??'end')==='first_h2') {
                if(!preg_match('/<h2(?:\s[^>]*)?>/i',$p->post_content,$m,PREG_OFFSET_CAPTURE))return failure('No H2 heading found. Insert manually from Media Library.');
                $offset=$m[0][1];
                $html=substr($p->post_content,0,$offset).$fragment.substr($p->post_content,$offset);
            } else {
                $html=$p->post_content.$fragment;
            }
            $result=wp_update_post(wp_slash(['ID'=>$id,'post_content'=>$html]),true);
            if(is_wp_error($result))return $result;
            $j['inserted']=$fragment;
            $j['after_hash']=ops_hash(get_post($id));
        }
    }
    $j['state']='applied';
    $j['message']=$kind==='edit'?'Asset accepted in Media Library; original preserved.':'Approved change applied.';
    ops_save($key,$j);
    return true;
}
function ops_undo($key,$j,$actor) {
    if($j['state']!=='applied')return failure('Only applied changes can be reversed.');
    $id=$j['target'];
    if($j['kind']==='alt') {
        if(is_wp_error(ops_media($id,$actor))||(string)get_post_meta($id,'_wp_attachment_image_alt',true)!==$j['alt'])return failure('ALT changed; rollback stopped.');
        if(!update_post_meta($id,'_wp_attachment_image_alt',$j['old_alt'])&&(string)get_post_meta($id,'_wp_attachment_image_alt',true)!==$j['old_alt'])return failure('ALT rollback failed.');
    } elseif($j['kind']==='replace') {
        if(is_wp_error(ops_post($id,$actor))||(int)get_post_thumbnail_id($id)!==(int)$j['attachment']||!wp_attachment_is_image($j['old_thumb']))return failure('Featured image changed or original missing; rollback stopped.');
        if(!set_post_thumbnail($id,$j['old_thumb']))return failure('Could not restore original.');
    } elseif($j['kind']==='inline') {
        $p=ops_post($id,$actor);
        if(is_wp_error($p)||ops_hash($p)!==$j['after_hash'])return failure('Content changed; remove the inserted image manually.');
        $fragment=$j['inserted'];
        if(substr_count($p->post_content,$fragment)!==1)return failure('Inserted HTML changed; rollback stopped.');
        $r=wp_update_post(wp_slash(['ID'=>$id,'post_content'=>str_replace($fragment,'',$p->post_content)]),true);
        if(is_wp_error($r))return $r;
    } else return failure('Editing produced a separate asset; original was never changed.');
    $j['state']='undone';
    $j['message']='Original restored. Generated asset retained.';
    ops_save($key,$j);
    return true;
}
function ops_action($op) {
    return with_lock(function()use($op) {
        $actor=get_current_user_id();
        if($op==='ops_settings') {
            $s=ops_settings();
            $model=input('vision_model');
            if(!model_valid($model)||retired_model($model))return failure('Invalid or retired vision model ID.');
            $s['vision_model']=$model;
            $s['alt_core_enabled']=input('alt_core_enabled')==='1'?1:0;
            $s['auto_alt']=input('auto_alt')==='1'?1:0;
            $s['alt_allowance']=max(.001,min(100,(float)input('alt_allowance')));
            $s['edit_allowance']=max(.001,min(100,(float)input('edit_allowance')));
            update_option(IMAGE_OPS_SETTINGS,$s,false);
            return true;
        }
        if($op==='ops_queue') {
            $kind=input('kind');
            if(!in_array($kind,['alt','edit','inline','replace'],true)||input('confirm')!=='1')return failure('Confirm provider processing and budget use.');
            $ids=array_values(array_unique(array_filter(array_map('absint',preg_split('/[\s,]+/',input('ids'))))));
            if(!$ids||count($ids)>20||($kind==='edit'&&count($ids)!==1))return failure('Enter 1–20 IDs, or exactly one attachment ID for editing.');
            $queued=0;
            $errors=[];
            foreach($ids as $id) {
                $r=ops_add($kind,$id,$actor,clipped(sanitize_textarea_field(input('prompt')),3000),input('fal_model'),input('fal_size'),false,input('placement','end'));
                if(is_wp_error($r))$errors[]='#'.$id.': '.$r->get_error_message();
                else ++$queued;
            }
            log_event('Image batch',"Queued $queued; ".implode(' | ',$errors));
            return $errors?failure("Queued $queued; ".implode(' | ',$errors)):true;
        }
        $key=input('job');
        $j=ops_jobs()[$key]??null;
        if(!$j)return failure('Job not found.');
        if($op==='ops_step') {
            if(!settings()['enabled']&&$j['state']==='waiting')return failure('Generation is paused.');
            return ops_step($key);
        }
        if($op==='ops_apply') {
            if(input('confirm')!=='1')return failure('Confirm application.');
            if($j['kind']==='alt'&&$j['state']==='review') {
                $alt=trim(sanitize_text_field(input('review_alt',$j['alt']??'')));
                if($alt===''||strlen($alt)>600)return failure('Enter a usable ALT description. Decorative images can be set to empty manually.');
                $j['alt']=$alt;
            }
            if($j['kind']==='inline')$j['decorative']=input('decorative')==='1';
            return ops_apply($key,$j,$actor,true);
        }
        if($op==='ops_undo')return ops_undo($key,$j,$actor);
        if($op==='ops_dismiss') {
            if(ops_pollable($j)&&$j['state']!=='waiting')return failure('Provider request still active.');
            if(in_array($j['state'],['submitting','uncertain'],true)&&time()-$j['created']<600)return failure('Check the provider dashboard before dismissing a potentially charged job.');
            $jobs=ops_jobs();
            unset($jobs[$key]);
            update_option(IMAGE_OPS,$jobs,false);
            return true;
        }
        return failure('Unknown image operation.');
    });
}
function ops_confirm($label) {
    echo '<p><label><input type="checkbox" name="confirm" value="1" required> '.esc_html($label).'</label></p>';
}
function ops_page() {
    $s=ops_settings();
    $models=[];
    foreach(fal_models() as $k=>$v)$models[$k]=$v[0];
    echo '<section class="clode-card"><h2>Image Operations</h2><p>Batch ALT, in-content illustration, featured-image replacement and image editing. Originals remain intact. Generated images are separate Media Library assets until approved. One queued job is processed per cron tick; no automatic paid retries.</p>';
    form_start('ops_settings','image-ops');
    field('vision_model','OpenAI WordPress connector vision model',$s['vision_model']);
    echo '<p><label><input type="checkbox" name="alt_core_enabled" value="1" '.checked($s['alt_core_enabled'],1,false).'> Authorize selected images to be analyzed with the WordPress OpenAI connector and selected vision model. Previously queued direct ALT requests must be requeued.</label></p>';
    field('alt_allowance','ALT request allowance (USD)',$s['alt_allowance']);
    field('edit_allowance','FLUX Kontext edit allowance (USD)',$s['edit_allowance']);
    echo '<p><label><input type="checkbox" name="auto_alt" value="1" '.checked($s['auto_alt'],1,false).'> Automatically analyze new AI images and fill missing Media Library ALT text (requires explicitly confirmed WordPress OpenAI connector; review for accessibility before publishing).</label></p>';
    submit('Save image operations settings');
    echo '</section><section class="clode-card"><h2>Queue an operation</h2><p>Enter up to 20 comma-separated IDs. ALT and edit require Media Library attachment IDs; inline and replacement require post/page IDs. Inline illustrations can be placed at the end of Classic Editor HTML or before the first H2. Existing inline image replacement and block-editor insertion are not automated.</p>';
    form_start('ops_queue','image-ops');
    select_field('kind','Operation',['alt'=>'Analyze actual images for ALT suggestions','inline'=>'Generate in-content image','replace'=>'Generate new featured images (bulk)','edit'=>'Edit one image (FLUX Kontext)'],'alt');
    field('ids','Attachment or post IDs','','textarea');
    field('prompt','Visual direction or edit instructions','','textarea');
    select_field('fal_model','Generation model (inline / replace)',$models,visual_settings()['model']);
    select_field('fal_size','Aspect ratio (inline / replace)',visual_sizes(),visual_settings()['size']);
    select_field('placement','Inline placement',['end'=>'End of article','first_h2'=>'Before first H2'],'end');
    ops_confirm('I authorize sending the selected image or article context to the chosen AI provider and using the configured budget. I have the rights to process these images.');
    submit('Add to processing queue');
    echo '</section><section class="clode-card"><h2>Recent media and content IDs</h2><div class="clode-two"><div><h3>Media Library</h3>';
    foreach(get_posts(['post_type'=>'attachment','post_status'=>'inherit','post_mime_type'=>'image','numberposts'=>30]) as $p)echo '<p>#'.absint($p->ID).' · '.esc_html($p->post_title).' · '.(get_post_meta($p->ID,'_wp_attachment_image_alt',true)?'ALT present':'ALT empty').'</p>';
    echo '</div><div><h3>Posts and pages</h3>';
    foreach(get_posts(['post_type'=>['post','page'],'post_status'=>['publish','draft','pending','private'],'numberposts'=>30]) as $p)echo '<p>#'.absint($p->ID).' · '.esc_html($p->post_title).' · '.(has_post_thumbnail($p->ID)?'Featured image present':'No featured image').'</p>';
    echo '</div></div></section><section class="clode-card"><h2>Review queue and history</h2><p>Review actual image and ALT before approval. Media Library ALT changes do not rewrite ALT already embedded in existing post HTML. Existing images are never deleted. Dismissing a job removes its rollback record.</p>';
    foreach(array_reverse(ops_jobs(),true) as $key=>$j) {
        echo '<div class="clode-card"><h3>'.esc_html(ucfirst($j['kind']).' · #'.$j['target'].' · '.$j['state']).'</h3><p>'.esc_html($j['message']).'</p>';
        if(!empty($j['attachment']))echo wp_get_attachment_image($j['attachment'],'medium',false,['style'=>'max-width:100%;height:auto']).'<p>New asset #'.absint($j['attachment']).' · <a href="'.esc_url(get_edit_post_link($j['attachment'],'raw')).'">Edit attachment / ALT</a></p>';
        if($j['kind']==='replace'&&$j['old_thumb'])echo '<p>Original:</p>'.wp_get_attachment_image($j['old_thumb'],'thumbnail');
        if(isset($j['alt']))echo '<p><strong>Suggested ALT:</strong> '.esc_html($j['alt']).'</p>'.wp_get_attachment_image($j['target'],'thumbnail');
        if(ops_pollable($j)) {
            form_start('ops_step','image-ops');
            hidden_field('job',$key);
            submit('Process / check now');
        }
        if($j['state']==='review') {
            form_start('ops_apply','image-ops');
            hidden_field('job',$key);
            if($j['kind']==='alt')field('review_alt','Review or edit ALT text',$j['alt']);
            if($j['kind']==='inline')echo '<p><label><input type="checkbox" name="decorative" value="1"> This image is purely decorative; empty ALT is appropriate.</label></p>';
            ops_confirm('Apply this reviewed change. This may update published content or shared Media Library metadata.');
            submit($j['kind']==='edit'?'Accept new asset':'Apply approved change');
        }
        if($j['state']==='applied'&&$j['kind']!=='edit') {
            form_start('ops_undo','image-ops');
            hidden_field('job',$key);
            submit('Restore previous value');
        }
        if(!ops_pollable($j)||$j['state']==='waiting') {
            form_start('ops_dismiss','image-ops');
            hidden_field('job',$key);
            submit('Dismiss (remove history)');
        }
        echo '</div>';
    }
    echo '</section>';
}

