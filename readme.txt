=== AI Context Registry ===
Contributors: malcolmperalty
Tags: ai, context, knowledge-base, llm, infrastructure
Requires at least: 7.0
Tested up to: 7.0
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A shared context store for AI-enabled WordPress plugins. Stores, normalizes, ranks, and serves context items so consuming plugins can retrieve the smallest useful set of knowledge for a task.

== Description ==

AI Context Registry is a WordPress service plugin that provides a shared, deterministic context store for AI-enabled plugins. It stores, normalizes, ranks, and serves context items so consuming plugins can retrieve the best knowledge for a task within a token budget, without each plugin building its own memory layer.

This is infrastructure, not a chat product. It does not ship a model provider, chat UI, or prompt builder.

**Key features:**

* Centralized context storage with structured metadata
* Token-aware retrieval pipeline with budget fitting
* Deterministic scoring based on usage feedback
* Hygiene engine with automated stale, unused, and duplicate detection
* Sensitivity-based access control (public, internal, restricted)
* REST API for programmatic integration
* Admin UI for manual context management
* WP-Cron powered nightly and weekly hygiene scans
* Idempotent source-backed ingestion via upsert

**For plugin developers:**

Register, retrieve, and record feedback on context items using the public PHP API:

    if ( function_exists( 'aicx_upsert_context' ) ) {
        aicx_upsert_context( [
            'source_type'  => 'my-plugin',
            'source_ref'   => 'policy-123',
            'title'        => 'Return Policy',
            'content_raw'  => 'Full return policy text...',
            'task_types'   => [ 'support' ],
            'domains'      => [ 'billing' ],
        ] );
    }

    $results = aicx_find_context( [
        'task_type'     => 'support',
        'domains'       => [ 'billing' ],
        'token_budget'  => 2000,
        'content_depth' => 'adaptive',
    ] );

== Installation ==

1. Upload the `ai-context-registry` folder to `wp-content/plugins/`.
2. Activate the plugin through the Plugins menu in WordPress.
3. Navigate to AI Context > Context Library in wp-admin to begin adding context items.

The plugin creates four custom database tables on activation and registers capabilities on the Administrator role.

== Frequently Asked Questions ==

= What WordPress version is required? =

AI Context Registry targets WordPress 7.0+. It builds on APIs that are stable in WordPress 6.9+.

= Does this plugin require an AI provider? =

No. AI Context Registry is infrastructure only. It stores and serves context but does not call any AI model. Consuming plugins bring their own AI provider.

= How do I integrate my plugin? =

Use the public PHP API functions (`aicx_register_context`, `aicx_upsert_context`, `aicx_find_context`, `aicx_record_usage`) or the REST API endpoints. All functions are guarded with `function_exists()` for safe optional integration.

= What capabilities does the plugin register? =

* `manage_ai_context` - Full library management
* `edit_ai_context` - Create and edit items
* `review_ai_context` - Process review queue
* `read_ai_context_internal` - Read internal-sensitivity items
* `read_ai_context_restricted` - Read restricted-sensitivity items

All capabilities are granted to the Administrator role on activation.

= Can I use this on a multisite network? =

Milestone 1 uses per-site tables via `$wpdb->prefix`. Network-wide mode is planned for a future milestone.

== Changelog ==

= 0.1.0 =
* Initial Milestone 1 release.
* Schema with four custom tables (items, facets, usage, reviews).
* Repository with full CRUD, facet persistence, and source-backed upsert.
* Token-aware retrieval pipeline with hard filters, deterministic scoring, and budget fitting.
* Usage feedback logging with score deltas and aggregate updates.
* Review engine with stale, unused, and duplicate detection scans.
* REST API with context creation, retrieval, and usage recording endpoints.
* Admin UI with context library list table and add/edit screens.
* WP-Cron hygiene scans (nightly stale/unused, weekly duplicate).
* Capability-based access control with sensitivity filtering.

== Upgrade Notice ==

= 0.1.0 =
Initial release. No upgrade path required.

== Known Follow-On Work ==

The following features are planned for future milestones and are not included in Milestone 1:

* **Source adapters** - Automated ingestion from posts, products, and other content types
* **Review queue UI** - Admin screen for processing review queue items
* **Context profiles** - Predefined retrieval configurations for common use cases
* **Abilities API integration** - Conditional integration with WordPress 7.0 Abilities API
* **AI Client SDK enhancements** - AI-powered summarization and compression via the WordPress AI Client SDK
* **MCP adapter validation** - Model Context Protocol bridge for external AI assistant integration
