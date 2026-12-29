=== ContentLode – AI Content & SEO Automation ===
Contributors: web-south
Tags: seo, technical seo, local seo, content audit, internal linking
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Improve existing WordPress service sites: audit SEO, prioritize fixes from saved reports, and review content updates.

== Description ==

ContentLode helps local service businesses and the small agencies that maintain their websites decide what to improve before creating another page. Start with Check my website to review existing pages, then use your saved findings to build a prioritized list of work. You can run local audits and review saved reports without connecting an AI provider or purchasing a ContentLode account.

The workflow is designed around the site you already have: inspect published pages and technical signals, review coverage for a service and location, and use optional read-only Search Console data to find existing pages worth revisiting. The Growth workspace combines eligible saved reports into a list of suggested technical, editorial and research tasks. Review, dismiss or approve individual tasks. If you choose to use AI to improve an existing page, ContentLode creates a separate draft for review instead of replacing the published original.

Keep your current SEO plugin in integration mode, or choose the optional native SEO tools after reviewing a staging migration. The local workflow is useful by itself; writing, keyword data and image services are optional extensions to that work.

= Features =

* Local website checks and a same-site technical crawler flag missing metadata, heading structure, canonical and indexing signals, HTTP issues, missing image alternative text and malformed JSON-LD for review.
* Local service and location coverage checks, topic planning and internal linking recommendations help avoid creating pages that duplicate existing coverage.
* Saved technical and content audits, optional Search Console reports and optional competitor research feed a reviewable Growth task list with reasons and source information.
* Review and approve individual tasks; create a separate improvement draft using configured AI, without overwriting the published source page.
* Optional native SEO metadata, canonical URLs, redirects and schema, with integration mode for existing SEO plugins.
* Optional read-only Google Search Console and Google Analytics reporting; optional keyword and competitor research.
* Optional new-content drafts, image generation, stock photo search and alternative text workflows.
* Guided onboarding, searchable Help Center, estimated spending allowances and draft scheduling controls.
* Optional scoped gateway for authorized external applications.

All functionality bundled in this plugin is available without a ContentLode license or purchase. The optional external services may have their own usage charges or limits. ContentLode does not require a paid Cloud account or an activation key for the included features. No premium feature is unlocked by a payment or license inside this package. External providers may require accounts and charge for usage. You are responsible for reviewing generated content, permissions and provider invoices. Estimated allowances do not guarantee a provider-level spending cap. Search visibility or ranking improvements are not guaranteed.

== Installation ==

1. Install the plugin and activate it in WordPress.
2. Open ContentLode in the administration menu. Choose Check my website on the Starter dashboard or open guided onboarding.
3. Review your site profile. For AI workflows, configure a compatible provider in WordPress Settings > Connectors and review ContentLode’s AI routing. Connect only the external services you intend to use.
4. Set conservative usage allowances and review the provider's own billing controls before running AI or research requests.
5. Keep existing SEO tools active in integration mode until a reviewed migration and staging test have been completed.
6. Review generated drafts and recommendations before publishing. Leave recurring jobs and external gateway access disabled unless needed.

== Other Notes ==

= Support =

Use the in-dashboard Help Center for configuration and troubleshooting. After the plugin is listed, use its WordPress.org support forum for reproducible plugin issues. Include WordPress, PHP and ContentLode versions, the relevant workflow and sanitized error messages. Never post API credentials, license keys, personal information or confidential site content. External provider billing and account support are handled by the respective provider.


= External services =

ContentLode runs local workflows without AI credentials or a ContentLode account. Connecting a service is optional. Configured requests may send credentials, prompts, site or page information, keywords, media and research inputs necessary for the chosen feature. Review your provider’s terms, permissions and billing before enabling a connection or scheduled job.

* WordPress AI Client: standard text generation, model selection and supported image and vision workflows use site-level connectors configured in WordPress Settings > Connectors. The site owner configures the connectors. A named ContentLode route uses the chosen provider and model; the native site-level route lets WordPress select an available supported model. ContentLode checks the selected route's capabilities before generation and does not automatically retry through another ContentLode route. Prompts, page text and image inputs are sent to the configured provider only when a relevant authorized workflow runs. Billing, model support and privacy depend on that provider. See https://make.wordpress.org/core/2026/03/24/introducing-the-ai-client-in-wordpress-7-0/ and https://make.wordpress.org/ai/handbook/projects/ai-providers/. For example, see OpenAI https://openai.com/policies/business-terms/ and https://openai.com/policies/privacy-policy/; Anthropic https://www.anthropic.com/legal/commercial-terms and https://www.anthropic.com/legal/privacy; Google Gemini https://ai.google.dev/gemini-api/terms and https://policies.google.com/privacy; xAI https://x.ai/legal and https://x.ai/legal/privacy-policy.
* Perplexity: optional source research via the Agent API, which returns cited sources for editorial briefs. This is a separate explicitly authorized integration; use only when you want that research, not as a fallback for ordinary AI requests. https://www.perplexity.ai/hub/legal/terms-of-service and https://www.perplexity.ai/hub/legal/privacy-policy.
* DataForSEO: keyword, domain and competitor research; https://dataforseo.com/terms-of-service and https://dataforseo.com/privacy-policy.
* fal.ai: separately configured, optional queued image generation and editing via its asynchronous API; prompts, selected image inputs, and job identifiers are sent as necessary to submit or retrieve the requested work. It is not substituted automatically for a WordPress connector; https://fal.ai/terms and https://fal.ai/privacy.
* Pexels: stock photo searches and image retrieval; https://www.pexels.com/terms-of-service/ and https://www.pexels.com/privacy-policy/.
* Google Search Console and Analytics: optional OAuth authorization, selected property identifiers and report queries; https://developers.google.com/terms and https://policies.google.com/privacy.

The optional same-site crawler requests public URLs on your own site. The optional Agent Gateway can expose selected site reports, inventory and editorial brief operations to applications holding authorized scoped keys. It does not provide automatic publishing or access to provider secrets. Only enable this interface for applications you trust.

== Frequently Asked Questions ==

= Do I need to purchase an AI subscription? =

No. Local website checks, audits and saved-report review work without AI. Standard AI requests use a compatible WordPress AI connector. Optional source research, images, stock, analytics and keyword features may require separate configured services. API usage is separate from consumer chat subscriptions and may be billed by providers. ContentLode does not automatically transfer legacy AI keys to WordPress. Named routes must be confirmed again, and a failed ContentLode route does not automatically retry through a different route.

= Will ContentLode replace my existing SEO plugin? =

Integration mode allows you to retain your existing SEO plugin. Native mode is optional. Back up and test any migration on staging before changing live metadata or disabling an existing SEO plugin.

= Does it automatically publish AI content? =

The content creation workflow prepares drafts for review. Review facts, claims, images, links and editorial quality before publishing.

= Can I connect external AI agents? =

An optional REST gateway and scoped credentials can expose supported reports and brief submission. Compatibility depends on the client and its available connection methods. Hosted multi-tenant Cloud access and remote MCP are not advertised as available by this listing.

== Uninstalling ==

Deactivation retains settings and stops scheduled jobs. Deleting the plugin removes stored credentials, settings, reports, queues and license-independent gateway keys. Generated posts, images and post metadata remain. Back up your site and migrate any native SEO metadata before deletion. External provider tokens must be revoked separately if desired.

== Search planning ==

Preview for free. Enter your business, market and services or paste up to 1,000 phrases for search volume. Related ideas accepts 20 starting phrases. Check the list, estimated cost and temporary reserve before approving. Matching results are reused for 30 days from the most recent 20 paid reports. Economy uses WP-Cron for up to seven days or you can check manually. A preview expires in 15 minutes. Search history and the latest results remain on this site until replaced or the plugin is deleted.

DataForSEO reports the task cost when available. That amount replaces the initial reservation. Unknown costs keep their reservation. The usage screen includes estimates. Check your provider for actual charges. Each site has its own limits.

Optional sharing is off by default. On a trusted WordPress Multisite network only, define CONTENTLODE_AGENCY_SITES as an array of integer blog IDs in wp-config.php. Listed sites with the same DataForSEO login and password can reuse volume metrics for matching phrases, markets and languages. Network storage holds up to 3,000 hashed lookups with metrics and dates. Only enable for authorized sites under your provider terms. Removing a site stops future sharing. Local reports remain. Standalone sites use local history.

== Screenshots ==

1. Choose a goal on the Starter dashboard.
2. Preview keyword research and its estimated cost.
3. Review how much of your budget each request uses.

== Source code ==

The archive includes readable PHP, JavaScript and CSS. WordPress loads the included assets directly. No build tools are needed.

== Changelog ==

= 1.0.1 =
* Focused the listing on auditing and maintaining existing service-business websites and the reviewable Growth task list.
* Routed supported standard AI features through the WordPress AI Client with explicit connection checks; documented the separate optional research and media services.

= 1.0.0 =
* First directory release candidate. Includes guided setup, draft review, site audits, saved research and optional service integrations.
* Updated the Cloud connection guide and formatted the shipped scripts and styles for review.

= 0.13.21 =
* Preview, batch and reuse searches. Compare earlier results, spot possible page gaps and review overlapping pages.
* Count reported DataForSEO costs and release unused reserves for retained records.

= 0.13.20 =
* Align the three dashboard actions and stack them in narrow windows.

= 0.13.19 =
* Simplify Starter tasks and connections. Track DataForSEO results and explain spending limits.

= 0.13.18 =
* Add provider links beside API key, DataForSEO login and Google OAuth client ID fields.

= 0.13.17 =
* Improve PHP source layout for human review without changing workflows.
* Add publisher contributor information and clarify support and free-plugin boundaries.

= 0.13.16 =
* Validate direct image bytes and MIME type, improve model-specific HTTP errors, scale text timeouts for long requests, and attempt safe lease release on PHP shutdown.
* Preserve previous SEO routing, uninstall cleanup and retired-model protections.

= 0.13.15 =
* Prefix multisite uninstall variables to comply with WordPress naming conventions.

= 0.13.14 =
* Provider lifecycle safeguards, editable image model, scoped AI timeout, expiring generation lock, SEO integration routing and PHP 8.4 CSV compatibility.
* WordPress 7.2 remains a staging compatibility target pending live acceptance tests.

= 0.13.13 =
* Update the compatibility target to WordPress 7.2 for staging validation. Live compatibility verification is pending.

= 0.13.12 =
* Add WordPress 7.0 compatibility header for staging validation.

= 0.13.11 =
* Preserve stock-image identity at media creation even if featured-image attachment fails.
* Reject ambiguous or unauthorized image and draft recovery matches; avoid unnecessary sort operations in exact-match queries.

= 0.13.10 =
* Reuse a bounded recent-content query for internal link suggestions.
* Reduce unnecessary cache priming for duplicate-media and interrupted-draft lookups.
* Preserve noindex sitemap filtering and direct provider integrations.

= 0.13.9 =
* Harden admin output, read-only filters, form input, redirect handling and OAuth callback validation.
* Use WordPress URL parsing and tag removal helpers.

= 0.13.8 =
* Staging candidate: directory readme, GPL license, suggested privacy-policy content and external-service notice.
* Restrict public expansion sources to editable, non-password-protected pages and posts.

= 0.13.7 =
* Turnkey Solutions and ContentLode Copilot branding.
