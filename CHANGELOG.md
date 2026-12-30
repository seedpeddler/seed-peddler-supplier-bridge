# Changelog

## 0.4.1
- Correct UTF-8 punctuation in supplier administration labels. Inventory, fulfillment and tracking behavior is unchanged from 0.4.0.

## 0.4.0
- Add separately enabled Catalog Only inventory deductions for new verified paid sales. No supplier order or customer information is sent.
- Add an InnoDB receipt journal so retries and lost responses cannot debit the same sale twice. Respect stock owners, native holds, backorders and export scope; reject products without numeric inventory.
- Preserve Full Integration's existing native stock deduction and fulfillment workflow.
- Return structured shipment tracking from WooCommerce Shipment Tracking / AST and the existing supplier tracking field.
- Notify customers with WooCommerce HTML email after supplier completion; retry failed mail acceptance and deduplicate shipments per supplier/order.
- Continue polling completed supplier shipments for 30 days to discover late tracking. Add tracking to customer order details and delivery errors to admin order details.
- Do not backfill old inventory sales or automatically email historical shipment snapshots. Refunds/restocking remain subject to manager reconciliation.


## 0.3.0
- Add disabled-by-default, supplier-specific Retail Catalog Linking sidecar and configuration section.
- Add read-only catalog reconciliation, persistent ID-based approved associations, manual/bulk review, CSV reports and previewed imports.
- Synchronize approved metadata through the independent Modax companion endpoint with bounded retries and idempotent revisions.
- Refresh approved permalinks on product saves and revoke links on local unpublication/deletion.
- Preserve the existing catalog/inventory/reservation/order/status engines and existing supplier schedules/settings unchanged.

## 0.2.0
- Add native WordPress update notifications and details from official GitHub stable releases; existing settings retained.
- Record refresh requests during active synchronization and queue a follow-up pass.
- Match source identities independently of storefront query filters; stop on ambiguous identities.
- Automatically publish available Draft/Pending imports, with a per-supplier opt-out.
- Notify on newly created supplier products; include descendants of selected source categories.
- Add read-only export diagnostics, remote plugin version and raw stock/hold/buffer information.
- Allow shorter five-minute retailer polling intervals.

## 0.1.18
- Add retailer-only fallback date for all other products and future imports.
- Preserve existing featured timestamps and expand original rollback snapshots safely.

## 0.1.17
- Apply the current local time of day so today’s collection sorts before earlier publications today.
- Retain the original rollback backup as well as the latest pre-application backup.

## 0.1.16
- Add retailer-only collection publication date overrides, including child categories and priority matching.
- Preserve fixed editorial dates during future supplier syncs; retain source dates for reference.
- Save previous dates/statuses/rules before applying an authorized collection update.

## 0.1.15
- Stable short company/strain SKUs for bridge-generated SKUs; routing unchanged.
- Optional Catalog Only availability mirroring independent of quantities.
- Export and synchronize UTC publication dates, including parent dates for variations.
- Preserve existing photography/publication choices; new imports remain Published.

## 0.1.14
- Repair image worker routing and accept previously queued image actions.
- Support supplier photos delivered by Cloudflare Images, including extensionless variants, with safe HTTP, raster MIME and native media validation.
- Serialize image jobs by product and preserve existing photography.
- Store the source image URL for imported catalog records.

## 0.1.13
- Isolate authenticated catalog export from storefront query filters, retaining published/category/type constraints and pagination.
- Exclude password-protected products and report safe export/page counters.
- Add no-store headers and request-specific URLs to avoid stale API responses.
- Add a read-only supplier export inspection action.

## 0.1.9
- Add safe HTTP/REST error diagnostics and cURL error numbers; never display remote bodies or messages.
- Preserve precise connection failures and last successful contact in retailer status.
- Show supplier credential source/configuration readiness and server UTC without revealing a secret.

## 0.1.8
- Add permanent, independently configured retailer supplier records and dashboard.
- Preserve supplier-mode protocol and UI; keep signed endpoint and existing reservation engine.
- Add supplier-scoped connection workers, sync/cache/locks, credentials and authenticated notification routing.
- Add Full Integration and Catalog Only modes. Catalog Only uses local stock; unsafe mirroring is blocked.
- Add independent import, price, inventory, backorder, category and scheduling controls.
- Add grouped multi-supplier checkout, rollback of partial reservations, immutable routed line identity, independent paid handoffs/retries and status/tracking records.
- Require recorded payment completion or verified manager Processing/approval for new supplier commits.
- Scope repeat review and admin recovery actions by supplier. Preserve existing shipping, backorders and native stock/expiry protection.
- Add product/order admin association displays and filters, plus safe legacy migration without historical submission.
- Add native localhost integration fixtures and release/rollback documentation. Production rollout and real multi-site acceptance remain pending.

## 0.1.7
- Include allowlisted shipping details and retailer reference in initial reservations as well as paid commits.

## 0.1.6
- Hold repeat supplier orders for manager payment review within a configurable 1–24-hour window.

## 0.1.5
- Publish new imported products automatically while preserving existing publication choices.

## 0.1.4 and earlier
- Manual backend order preparation, backorders, quantity-pricing hooks, multi-category mapping and original paired stock/fulfillment bridge.
