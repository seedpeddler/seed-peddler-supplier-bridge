# Retail Catalog Linking — Supplier Bridge 0.3.0

This optional module is a sidecar to the unchanged 0.2.0 catalog, inventory and fulfillment engines. It never writes core product routing metadata, source settings, reservations or orders. It requires the Modax Retail & Wholesale Bridge companion on a source that will accept retail links.

## Enable and review

Every supplier defaults to disabled. In WooCommerce → Supplier Bridge → Edit the selected supplier, use the separate Retail Catalog Linking setting. Its state is intentionally kept outside `spcb_suppliers`, so enabling this feature cannot rewrite an existing connection, schedule or fulfillment switch.

WooCommerce → Retail Catalog Linking provides supplier selection, search, status filters, paginated records, counts and errors. Run read-only reconciliation and wait for completion. The source endpoint exports identity, name, SKU, attributes, source type, publication status, parent ID and permalink; no prices or customer data are needed.

Matching precedence:

1. Existing `_spcb_peer` + `_spcb_remote_id` relationship.
2. Stored variation/source IDs, or the earlier Exotic importer’s `_sp_eg_source_id` with a verified source URL.
3. Shared WooCommerce global unique identifier.
4. Unique current/source SKU.
5. Normalized name plus attributes, requiring individual manual confirmation.
6. Administrator-selected existing destination, requiring explicit manual confirmation.

A duplicate at a stronger level stops matching; it does not fall through to a weaker guess. Other suppliers’ products cannot be stolen. Core relationships are never rewritten by approval. If an actual core identity is wrong/duplicated, correct it through a separately reviewed migration; this linking screen is not a fulfillment rerouting tool.

The audit reports matched, linked, unmatched, ambiguous, review, conflict, unpublished, invalid_url, missing_destination and discontinued states. Bulk approval accepts verified matched rows only. Unpublished sources/destinations cannot be approved. Approvals require a completed audit less than 24 hours old and re-evaluate current local data.

## Variations and product types

The existing engine imports each source variation as a separate simple product. The sidecar records both source and destination parent/variation identities exactly as they exist. It does not convert retailer products or invent a variable parent. A source variable/grouped parent needs its own explicit valid destination association; child links are never promoted to the parent automatically. Missing parent associations show Currently Unavailable to retail users until reviewed. Authorized native wholesale purchasing is unaffected.

## Synchronization

Approved records are sent by module-specific Action Scheduler jobs, or single WP-Cron events when Action Scheduler is unavailable. No existing recurrence, polling interval or heartbeat is edited. Product saves (including subsequent existing bridge syncs), trash/delete events and the refresh button queue only approved mapping updates. Newly imported products appear in the next read-only audit and need approval before any outbound link is installed.

Transport reuses the existing per-supplier signing credential and source verifier through the separate companion endpoint. Catalog Only's core operation allowlist is unchanged. Public rendering uses cached local metadata and makes no remote requests.

Revisions are persistent and monotonic. A lost acknowledgment retries the same pending revision/content; changed content gets a new revision. Acknowledgments must match the source ID and revision. Up to three delayed retries follow an initial failure (30, 60, 120 seconds). Manual refresh can retry after correcting configuration. Existing valid links survive a transient outage. Unpublishing or deleting a destination queues an inactive mapping; changes are not instantaneous during an outage.

Review errors and last successful sync in the table and WooCommerce logs (`spcb-retail-links`). New source names/permalinks are refreshed by audit and mapping acknowledgments; destination permalinks are read locally during refresh. No URL is guessed from product names or SKUs.

## CSV

Export approved mappings for a round-trip file with exactly `supplier,source_id,destination_id`. Import produces a preview; only the later confirmation writes sidecar associations. Every row must use the selected supplier. Confirmation revalidates against the fresh audit and existing product identities. If a later row fails, earlier successful approvals remain visible; reimporting is safe.

Export reconciliation report produces a separate detailed CSV with source URLs, destination URLs, status, matching method, synchronization status/time and errors. Potential spreadsheet formula prefixes in text are escaped. This report is not the three-column import file.

## Storage and migration

- `spcb_retail_enabled`: non-autoload map of supplier IDs to flags; absence means false. Installation performs no automatic enable/mapping migration.
- `spcb_rl_audit_<supplier>`: non-autoload paginated audit preview/run ID, rows and bounded recent errors.
- `spcb_rl_map_<supplier>_<source>`: non-autoload approved sidecar, source/destination/parent identities, URLs, approval provenance, revision, pending request, state and last successful timestamp.
- `spcb_rl_import_<administrator>`: non-autoload CSV preview, scoped to a supplier and expiring for confirmation after one hour.
- No new database tables, product metadata changes, supplier registry changes, schema switch, stock edits or order changes.
- Audit is administratively bounded to 20,000 local product/variation records and 1,000 source pages. It loads candidates once per page and does no frontend matching. Larger catalogs require a separately reviewed batch/index strategy.

## Rollback and deployment

Develop/test on isolated staging only. Do not publish the 0.3.0 ZIP to the public stable GitHub release channel until approved: doing so would advertise it to installed suppliers. The public updater implementation itself is unchanged.

Disable the selected supplier’s linking setting to stop that module’s jobs without changing core synchronization. Approved links/settings remain recoverable. Source presentation can be disabled independently in its companion settings. Existing clone schedules, reservations, customer handoffs and fulfillment remain intact. A full plugin rollback can reinstall the retained 0.2.0 ZIP; extra sidecar options remain inert. Back up both databases and files first. Do not restore old production order/stock tables over newer transactions.
