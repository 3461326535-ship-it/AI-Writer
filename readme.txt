=== LISUN AI Writer ===
Contributors: lisungroup
Tags: ai, content, article, product, seo, deepseek, openai, claude, gemini, openrouter, auto generate
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 2.8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatically generate academic-paper-style industry articles from product data using AI (DeepSeek, OpenAI, Claude, Gemini, OpenRouter).

== Description ==

LISUN AI Writer reads product data from your WordPress site and uses AI to generate high-quality, academic-paper-style technical articles. Designed specifically for testing & measurement instruments industry, but flexible enough for any product-based content.

**Key Features:**

* **5 AI Providers** — DeepSeek, OpenAI, Claude, Google Gemini, OpenRouter (300+ models)
* **Academic Paper Format** — Articles follow strict academic structure: Abstract → Keywords → Introduction → Body (H2/H3) → Conclusion
* **Product Group Scheduling** — Each product group can have independent cron schedules, AI models, and parameters
* **Multi-Key Rotation** — Support for multiple API keys with automatic failover
* **SEO Metadata** — Auto-generate Meta Title/Description/Focus Keyword, compatible with Yoast SEO, Rank Math, and AIOSEO
* **Internal Linking** — Auto-insert product links on keyword matches
* **Image & Video Embedding** — YouTube/Bilibili lazy-load video support
* **4-Level Logging** — DEBUG/INFO/WARNING/ERROR with token tracking and cost estimation
* **Bilingual** — Full Chinese and English support with separate system prompts
* **External Cron** — REST API endpoint for real Linux crontab integration
* **Dashboard** — Stats overview with recent activity, group status, and cost tracking

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/lisun-ai-writer/`
2. Activate the plugin through the 'Plugins' screen in WordPress
3. Go to AI Writer → Settings to configure your API keys
4. Go to AI Writer → Product Groups to create groups and add products
5. Use the Dashboard to monitor activity and costs

== Frequently Asked Questions ==

= Which AI provider should I use? =

DeepSeek is the default and most cost-effective (~¥0.14/million tokens). GPT-4o and Claude produce higher quality but cost significantly more.

= How does the product data source work? =

Two modes are available: CPT mode reads from a "products" custom post type, and Category mode treats posts in a specific category as products.

= Can I use my own cron schedule? =

Yes, each product group can have its own schedule. You can also use the external cron REST API endpoint for precise Linux crontab timing.

== Changelog ==

= 2.8.0 =
* Security: dedicated plugin capabilities, object-level checks on product data, strict schedule/model validation; automatic publishing removed (all generated posts are review drafts).
* Scheduling: fixed the group array/object mismatch; added durable jobs, unique active jobs, atomic DB leases, bounded retries and cycle completion.
* Provider fixes: per-group provider+model pair, correct first-key handling, 429 key rotation, Retry-After, Gemini header auth, DeepSeek top_p.
* Reliability: truncated or structurally invalid model responses are rejected; generation retries are bounded and visible on a Jobs screen.
* Content: structured evidence-mapped JSON drafts, server-side HTML validation/sanitization, safe server-rendered media shortcode, deterministic keyword assignment, DOM-based internal links.
* Observability: append-only API call ledger with input/output tokens and optional per-model pricing; Dashboard KPIs no longer count log lines.
* Operations: daily/monthly budget and job limits, worker kill switch, masked API key fields, hashed external Cron token with POST + Authorization header.

= 2.7.0 =
* Added Dashboard page with stats overview, group status, and recent activity
* Renamed internal `$deepseek_api` property to `$ai_api` (backward compatible)
* Fixed API key rotation retry count bug — key switches no longer consume retry quota
* Added postmeta cleanup on uninstall
* Moved global helper functions to static methods on Settings/ProductFetcher classes
* Dynamic model dropdown in group settings — now pulls models from all providers
* Added readme.txt and i18n .pot file

= 2.6.0 =
* Product data source modes (CPT / Category)
* Model source options (postmeta / post_tag)
* Internal/external link modes
* Fallback video support
* Placeholder system refactored
* Prompt optimization

= 2.5.0 =
* Product data source mode configuration
* Internal link mode (local / external)
* Model source configuration

= 2.4.0 =
* Post type support (post + news)
* Abstract/conclusion mandatory keyword enforcement

= 2.3.0 =
* Added Claude, Gemini, OpenRouter providers
* Multi-Key support
* External Cron Token
* Cost pricing configuration

= 2.2.0 =
* Multi-Key rotation with fault tolerance
* New provider registration system

= 2.1.0 =
* Group-based scheduling
* Independent AI parameters per group

= 2.0.0 =
* Initial release with DeepSeek API
* Academic paper format generation

== Upgrade Notice ==

= 2.7.0 =
Dashboard added as new main page. Menu structure updated — article generation moved to submenu "生成文章". All existing functionality preserved.
