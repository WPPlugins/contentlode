<?php
/** Remove ContentLode private configuration on explicit plugin deletion. Content remains. */
if (!defined('WP_UNINSTALL_PLUGIN')) exit;
function contentlode_uninstall_site() {
    $options=['clode_opportunity_history','clode_search_job',
    'clode_settings','clode_usage','clode_log','clode_queue','clode_generation_lock',
    'clode_integrations_v2','clode_cost_ledger_v2','clode_keyword_research_v2','clode_research_brief_v2',
    'clode_visual_v3','clode_visual_jobs_v3','clode_image_operations_v1','clode_image_operations_settings_v1',
    'clode_google_config','clode_google_reports','clode_google_sites','clode_competitor_reports',
    'clode_strategy_audit_v1','clode_strategy_plan_v1','clode_native_seo','clode_native_redirects','clode_native_import_report',
    'clode_crawl_v1','clode_crawl_history_v1','clode_crawl_lock','clode_growth_config','clode_growth_state','clode_growth_pause',
    'clode_agent_config','clode_agent_keys','clode_agent_inbox','clode_agent_events','clode_wizard_profile_v1'
    ];
    foreach($options as $option)delete_option($option);
    foreach(['clode_search_poll','clode_run_queue','clode_visual_poll_v3','clode_image_operations_tick_v1','clode_crawl_tick','clode_growth_hourly'] as $hook)wp_clear_scheduled_hook($hook);
    // Remove user-scoped temporary records, including OAuth state. Do not delete posts, images or post metadata.
    $offset=0;
    do {
        $ids=get_users(['fields'=>'ID','number'=>200,'offset'=>$offset,'orderby'=>'ID','order'=>'ASC']);
        foreach($ids as $id) {
            foreach(['clode_opp_preview_','clode_notice_','clode_wiz_','clode_concierge_','clode_google_state_','clode_pexels_'] as $prefix)delete_transient($prefix.$id);
        }
        $offset+=count($ids);
    }
    while(count($ids)===200);
}
if(is_multisite()) {
    $contentlode_offset=0;
    do {
        $contentlode_sites=get_sites(['fields'=>'ids','number'=>100,'offset'=>$contentlode_offset,'orderby'=>'id','order'=>'ASC']);
        foreach($contentlode_sites as $contentlode_id) {
            switch_to_blog($contentlode_id);
            try {
                contentlode_uninstall_site();
            } finally {
                restore_current_blog();
            }
        }
        $contentlode_offset+=count($contentlode_sites);
    }
    while(count($contentlode_sites)===100);
} else contentlode_uninstall_site();
delete_metadata('user',0,'_clode_experience','',true);


if(is_multisite())delete_site_option('clode_shared_metrics');
