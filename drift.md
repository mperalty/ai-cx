# Drift Report

Date: `2026-03-29`

## Scope

This file lists the remaining drift items that are still open after review of phases `01` through `10`. Implementation drift items from phases `01` through `09` have been addressed. Phase `10` hardening resolved the critical bugs listed in the Resolved section below.

## Resolved in Phase 10

### Drift #8: Nested Forms (was Critical)

**Fixed.** Archive and delete actions on the edit screen were rendered as nested `<form>` elements inside the main save form, which is invalid HTML. Converted to nonce-protected GET links that route through the existing row action handler. Also removed the dead `process_edit_action()` method which had a nonce field name mismatch bug (`_wpnonce` vs `aicx_archive_nonce`) that would have caused all archive/delete submissions from the edit screen to fail.

### Drift #9: Review-After GMT Handling (was Medium)

**Fixed.** The missing `normalize_review_after_gmt_input()` method (which would have caused a fatal error on save) has been added. The method converts site-local time from the `datetime-local` input to GMT for storage using `get_gmt_from_date()`. Display now converts stored GMT to site-local time using `get_date_from_gmt()`. Label updated from "Review After (GMT)" to "Review After".

### Additional Fixes in Phase 10

- **Unprepared SQL** in `class-context-list-table.php:get_distinct_source_types()` — wrapped in `$wpdb->prepare()`
- **Migrator simplified** — removed `upgrade_to_2()` entirely since no users have run prior versions; schema already defines `source_uid DEFAULT NULL`; `AICX_DB_VERSION` reset to `1`
- **Repository source_uid error checking** — raw `$wpdb->query()` calls for source_uid updates now check for `false` and return `WP_Error`
- **Repository review_after_gmt NULL handling** — `update()` now uses `array_key_exists()` with raw SQL to set NULL when the user clears the review date, matching the source_uid nullable pattern
- **Plugin → Review_Engine constructor** — fixed mismatch where Plugin passed only `$wpdb` but constructor expects `(Repository, $wpdb)`. Would have caused fatal TypeError on every page load

## Remaining Drift

### 1. Verification Environment Missing

The current workspace does not have `php` or `phpunit` available on `PATH`, so the implementation could not be verified by running:

- PHP syntax checks
- PHPUnit unit tests
- PHPUnit integration tests

Impact:

- acceptance criteria that depend on actual execution remain unconfirmed in this environment

### 2. Phases 1-9 Automated Verification Is Still Incomplete

All phase implementations exist and have been reviewed statically. No automated tests have been executed in a live WordPress environment.

Remaining blocker:

- `php` and `phpunit` not available on `PATH` in this workspace
- all runtime verification (activation, CRUD, retrieval, usage logging, review scans, REST routes, admin screens) remains unexecuted

### 3. Admin Upsert Not Available

Items created via the admin UI always use `insert()` or `update()` by ID. The admin form does not use `upsert_by_source()` when `source_type` and `source_ref` are provided.

Assessment:

- This is an acceptable design decision for Milestone 1: admin is for manual entry, upsert is for programmatic ingestion
- The UNIQUE constraint on `source_uid` prevents duplicate source-backed items from being created via admin
- Upsert from admin can be added in a future milestone if needed

## Current Status

- All implementation drift from phases `01` through `09` has been addressed
- Phase `10` hardening fixes are complete (security audit, quality gates, drift fixes, failure mode fixes, release documentation)
- Runtime verification remains blocked by the missing PHP/phpunit environment
