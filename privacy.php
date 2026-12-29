<?php
namespace WebSouth\ContentLode;
if (!defined('ABSPATH')) exit;
/** Suggested privacy-policy text, not automatically published. No network requests. */
function clode_privacy_policy() {
    if(!function_exists('wp_add_privacy_policy_content'))return;
    $sections=[
    __('ContentLode stores business settings, usage estimates, editorial queues, saved research and audit reports, optional encrypted non-core service credentials and retained legacy credentials, and activity records in this WordPress installation. Generated drafts and media are saved through WordPress. Deactivation stops scheduled hooks but retains stored settings and content.','contentlode'),
    __('Standard AI generation and image analysis use WordPress-managed connectors. Existing direct AI credentials remain stored but are not transferred to WordPress or used for generation; administrators may remove them. Separate Perplexity source research is opt-in and sends only the public topic explicitly submitted. Optional queued fal.ai image operations, search, stock photo and analytics services receive data needed for the selected workflow. Depending on your configuration, this may include prompts, existing content, site URLs, keywords, images, search queries and OAuth credentials or tokens. Requests can also be made by previously enabled scheduled workflows. Provider retention and usage policies vary. Do not send confidential or personal data without appropriate authorization.','contentlode'),
    __('The optional HTTPS Agent Gateway exposes selected site data and editorial brief operations to authorized applications. Access is scoped, can be revoked and is disabled by default. Site administrators should review their provider settings, saved data, scheduled jobs, and gateway keys when responding to privacy requests.','contentlode'),
    ];
    $html='';
    foreach($sections as $section)$html.='<p>'.esc_html($section).'</p>';
    wp_add_privacy_policy_content('ContentLode',$html);
}
add_action('admin_init',__NAMESPACE__.'\\clode_privacy_policy');
function clode_external_notice() {
    echo '<section class="clode-card"><h3>'.esc_html__('External services and data','contentlode').'</h3><p>'.esc_html__('Optional connected providers can receive the prompts, website information, media, credentials or report requests required by your selected workflow. Providers may charge for usage. Configure only services you authorize and review their terms and privacy policies before using them. Scheduled workflows may send later requests when enabled.','contentlode').' <a href="'.esc_url(help_link('security')).'">'.esc_html__('Security and privacy guide','contentlode').'</a></p></section>';
}

