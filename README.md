# Supplier Bridge 0.4.1 - paid sales and shipment tracking

See [SALES-AND-TRACKING.md](SALES-AND-TRACKING.md) for setup, behavior, compatibility, safeguards and rollback. Full Integration keeps its native supplier stock reduction. Catalog Only has a separate, disabled-by-default inventory-only sale workflow. Tracking notifications do not automatically complete mixed orders. Version 0.4.0 adds an InnoDB stock receipt table.

The older release notes below describe historical versions.

# Supplier Bridge 0.3.0 — Retail Catalog Linking



See [RETAIL-LINKING.md](RETAIL-LINKING.md) for the new optional module, staging setup, reconciliation, data migration and rollback. Existing catalog, inventory and fulfillment engines are unchanged from 0.2.0. All existing/new suppliers default to linking disabled. Retail Catalog Linking remains disabled until separately configured for an individual supplier.



# Seed Peddler Supplier Bridge 0.2.0







Incremental multi-supplier upgrade to the existing paired WooCommerce bridge. Requires WordPress 6.6+, PHP 8.2+, WooCommerce, native stock reservation tables, and MySQL/MariaDB advisory locks. No external dependencies or new database tables are introduced.







**Release status:** built for isolated staging acceptance. Not deployed to production. The operating 0.1.7 connection has not been changed by this development work. Install only after a current database/files backup and the multi-site checks below.







## What changes







The retailer manages independent suppliers under WooCommerce Ã¢â€ â€™ Supplier Bridge. Each has a permanent generated ID, website, independent secret, name, enable switch, integration mode, catalog settings, category mappings, freshness/interval settings, connection activity and errors. Dashboard actions: Add, Edit, Test, Sync Now, Sync All Active, View Products, View Orders and Enable/Disable. IDs never depend on names. Websites are immutable source identities: add another supplier rather than changing an existing URL.







Supplier mode keeps its existing interface and stock/fulfillment implementation. Authentication remains the existing signed `spcb/v1/message` protocol in `protocol.php`, with HTTPS, safe requests, timestamp checks and replay protection. No standard WooCommerce REST keys are introduced. Incoming notifications are bound to exactly one successfully verified credential; body supplier IDs are ignored. Duplicate credentials are rejected by the settings interface and ambiguous authentication is refused.







### Full Integration







Catalog, inventory, pricing, backorders, category mappings, images, freshness restrictions, stock reservations, order forwarding, status/tracking synchronization, manual backend preparation and repeat-order review remain supported. Inventory, pricing, backorder and automatic/import switches are independent. Reservations and forwarding must be enabled together to enable checkout. New connections always start with order integration disabled.







A single customer order may contain several Full Integration supplier groups plus Catalog Only or ordinary local products. Each full supplier receives only its assigned lines and allowlisted shipping address; no billing information, customer email, phone or payment credentials are sent. Shipping name, company, street, apartment/unit, city, state, postcode and country are included with reservations and paid commits.







Each fulfillment group has separately stored keys, expiry, fingerprint, remote order ID, payment verification, duplicate review, retry/commit state, error and tracking information. Persisted local line IDs and remote identities prevent product reassignment from rerouting an existing order. Original local customer order and single payment remain primary.







Reservations are obtained before payment. If one fails, earlier attempted holds are released where possible; identities remain available for reconciliation. A failed release needs attention and the native hold still expires. This is not an atomic transaction across stores. A cancelled identity is not silently replaced on a checkout retry; contact the store to reconcile or start a new unpaid checkout. Never copy an old key to another order.







After payment, each supplier group retries independently. A lost commit response is checked against its existing remote reservation before further action. Paid expired holds require manual review; they do not automatically acquire replacement stock. No supplier settlement, customer charge or financial transaction is performed by this plugin.







### Catalog Only







Imports, category mapping, optional subsequent price synchronization and scheduled/manual catalog reads are supported. These products are sold, stocked and fulfilled locally. They do not participate in remote reservations, orders, paid commits, duplicate review, shipment tracking or supplier order status synchronization. The connection layer rejects order operations before sending HTTP.







**Locally managed inventory is the supported safe mode.** Supplier synchronization preserves existing local quantities, stock status and backorders. New catalog-only listings import published with an initial supplier price but zero local stock/out-of-stock. Set your actual local inventory before offering them for sale. Disabling subsequent price synchronization preserves retailer prices. The latest supplier quote is stored separately from the retail price so Full Integration reservations can still validate source prices; existing quantity-pricing quote hooks are preserved. Manual names, descriptions, attributes, photography and publication choices are preserved as before.







Supplier-managed Catalog Only inventory is explicitly **blocked** in the settings interface. There is no remote reservation or local-sales ledger to reconcile sales safely; repeatedly mirroring supplier quantities could restore locally sold stock. The selector explains this limitation. Backorder synchronization is consequently disabled in Catalog Only mode. Local WooCommerce stock/backorders remain editable independently.







Catalog Only products ignore supplier freshness and order-handoff switches. Disabling their supplier connection stops synchronization without stopping ordinary local fulfillment. Removing a product remotely cannot zero its local inventory.







## Adding a Full Integration supplier







1. Install the companion plugin on the supplier's WooCommerce site. Select Supplier mode, retailer HTTPS URL, export categories and an independent shared secret. Keep handoff disabled initially.



2. On the retailer choose Add Supplier, enter its name, HTTPS base URL and matching independent secret, select Full Integration, select local categories, then save. Never reuse another supplier's secret.



3. Test Connection, Sync Now and wait for the complete reconciliation. Edit the supplier to map its remote categories to local category names using checkboxes. Existing manually assigned categories are retained.



4. Inspect imported prices, units, variation-as-simple listings and shipping settings. Configure native supplier managed stock and approved backorders.



5. Complete two-site checkout, expiration, manual-payment and concurrency acceptance in staging. Then explicitly enable reservations, forwarding and order integration on both stores.



6. Configure status/tracking polling and monitor Scheduled Actions (`spcb`) and WooCommerce logs (`sp-supplier-bridge`). The existing server cron can continue running WordPress scheduled work; no separate supplier-specific cron command is necessary.







Renaming a supplier does not change identity. Disabling a connection blocks new full-integration purchases and catalog work; existing reserved/paid fulfillment can still be recovered. Do not disable cron while supplier orders are outstanding.







## Adding a Catalog Only supplier (for example Exotic Genetix)







1. Supplier installs the companion plugin in Supplier mode and selects approved export categories. Catalog access works with supplier order handoff disabled.



2. Retailer chooses Add Supplier, independent name/URL/secret, Catalog Only and Locally managed inventory. Order controls are disabled. Choose your Seeds categories; new suppliers never receive the legacy Clones fallback.



3. Save, test and synchronize. Reload and map remote category names to local categories. Enable or disable subsequent price updates as desired.



4. Enter the inventory you actually own in local WooCommerce. New products start at zero stock. Local sales are never forwarded to the catalog supplier.



5. Keep supplier-managed inventory unselected; that unsafe combination is blocked.







## Order statuses and manual payments







- Pending Payment / On Hold: remote reservation remains unpaid/pending. No fulfillment commit. Native holds remain at most 15 minutes; this update does not extend unpaid stock guarantees.



- Processing: a recorded `woocommerce_payment_complete` event or a verified manager action in admin/authenticated REST records approval. A Processing status alone from automation does not prove payment and cannot release supplier fulfillment.



- When a manager verifies payment and moves an order from On Hold to Processing, each eligible group queues its paid handoff. Supplier verifies its existing reservation, deducts stock and moves that same order to Processing. No second customer charge occurs.



- Paid manual admin orders can use the supplier-specific **Prepare paid manual handoff** action. It records manager verification and obtains the first eligible reservation. Repeat preparation retains its identity.



- Repeat orders are matched locally by account or normalized billing email within the supplier's 1Ã¢â‚¬â€œ24-hour window. Matching is supplier-specific; another supplier or Catalog Only purchase cannot trigger it. Holds stay sticky until manager approval. Move the intended paid order to Processing or use that supplier's **Approve repeat** action. Newly deferred approved orders obtain their first reservation at current availability/price.



- Failed / Cancelled: release unpaid holds. Committed or uncertain fulfillment is flagged for manual review; shipments are not recalled.



- Refunded: flag groups for manual review. Never automatically refund the supplier, restock, or cancel shipments.



- Completed: does not force supplier fulfillment to Completed. Supplier completion/tracking updates its group only. The retailer order is never automatically completed, including all-supplier orders, because local/mixed fulfillment needs review.







The order edit screen shows independent supplier panels, saved product/remote identities and quantities, remote order, state, expiry, supplier status, tracking, last contact and errors. Order actions are scoped to supplier. **Refresh / retry** queries/retries the existing identity, not a replacement reservation. **Mark manually reconciled** is an administrative acknowledgement after independent supplier review; it changes only local bridge state and does not cancel, refund, ship or restock anything remotely. Do not mark unresolved work reconciled simply to bypass mode-change protection.







Mode or credential changes are blocked while reservations, duplicate holds, uncertain commits or outstanding fulfillment exist. Finish or manually reconcile those groups first. Switching Full Integration to Catalog Only does not copy or release outstanding work.







## Migration from 0.1.7







Migration uses schema marker `spcb_schema=108`, runs under a database advisory lock, stages the supplier registry and verifies its legacy connection before enabling multi-supplier routing. Failure leaves the original `spcb_settings` intact and the legacy path available; no import or order submission is started by migration.







- Creates a generated permanent supplier ID for the existing peer, Full Integration mode, active, with existing sales, pricing/inventory behavior, buffer, timing, duplicate review and category settings.



- Retains `spcb_settings` and legacy source/order metadata. Existing `SPCB_SHARED_SECRET` applies only to this migrated connection; additional suppliers always use their own credentials.



- Copies reconciliation run, category cache, completion timestamp and polling/activity options into per-supplier options. Existing queued legacy callbacks route only to the migrated supplier. New callbacks carry supplier ID, method and original arguments explicitly.



- Product association is available immediately through unique legacy peer matching. Batched background adoption adds `_spcb_supplier` without changing local IDs, SKUs, photography or publication. Later imports stamp the ID too.



- Historical single-supplier order metadata is adopted lazily on access and in batches of 50. Reservation/commit/order IDs, duplicate holds and approval states are copied intact into scoped fields. Original metadata remains. Migration does not submit historical orders, acquire stock, or schedule a new paid handoff; existing queued recovery and polling retain their meaning.



- New groups store immutable routed line snapshots. Existing legacy lines are captured during adoption where source products still exist. Missing/deleted source lines need manual review; original remote IDs/committed order identity remain available for recovery.







### Storage summary







No custom tables or destructive data migrations. Registry: `spcb_suppliers`, keyed by permanent ID; legacy supplier ID: `spcb_legacy_supplier`; schema/adoption progress: `spcb_schema`, `spcb_migration_*`.







Per supplier options use `<old-option-name>_<supplier-id>` for run, category cache, completion, polling and events; connection state uses `spcb_connection_<id>`. Product metadata retains `_spcb_peer`, `_spcb_remote_id`, source SKU/URL, seen-run/time, and adds `_spcb_supplier`, optional remote parent/variation IDs and the separately stored `_spcb_supplier_price` quote. Older suppliers retain variation identity through the original remote product ID. Source variations continue importing as separate simple products.







Orders retain legacy `_spcb_*` and add `_spcb_routing_recorded`, `_spcb_groups` plus individually queryable `_spcb_g_<supplier-id>_<field>` keys. Fields include `lines`, `key`, `expires`, `fingerprint`, `state`, `supplier_order`, `commit_attempted`, `payment_verified`, duplicate/approval fields, manual preparation, last contact, supplier status, tracking, retry attempt and error. This avoids a shared serialized fulfillment-state array being overwritten by independent workers. Native WooCommerce APIs cover HPOS and legacy storage.







## Supplier-side compatibility







Existing 0.1.7 suppliers remain compatible with the signed endpoint, catalog and reservation/commit/status protocol. They do **not** need multi-supplier retailer management themselves. Version 0.1.8 adds optional parent/variation identifiers to exported catalog rows. Older suppliers omit them without breaking variation-as-simple imports. Shipping on pending reservations requires supplier 0.1.7 or newer (older versions receive shipping at paid commit only).







The supplier still has one retailer connection. This release adds many suppliers to one retailer, not many retailers to one supplier. Every additional supplier installs the same ZIP in Supplier mode and uses a different shared secret.







## Upgrade and rollback







1. Back up the entire retailer database and plugin directory and retain 0.1.7 ZIP. Pause new full-integration sales during the upgrade; keep payment callbacks/fulfillment under staff observation. Inventory and active orders must be captured in the backup.



2. Install this ZIP in an isolated current staging clone. Verify migrated registry/settings, same product IDs/SKUs, original order keys/remote IDs, category mappings and scheduled actions. Inspect migration completion and errors. Never run real supplier checkout tests against production endpoints.



3. Complete real multi-site acceptance below using staging suppliers and test payment gateways. Only after explicit deployment approval replace the live plugin, check migration, then reopen new supplier sales. Existing suppliers are not reconnected or reimported.



4. New Full Integration suppliers require explicit order enablement after tests. Migrated supplier retains its current switch.







**Rollback is data-aware.** Restoring plugin files alone is safe only before new multi-supplier groups/sales are created. Version 0.1.7 cannot understand new `_spcb_g_*` fulfillment state. It retains old legacy metadata, which can become stale after 0.1.8 processes orders. After any 0.1.8 fulfillment activity, pause new sales and reconcile all affected retailer and supplier identities before rollback. Restore the coordinated pre-upgrade database/files only when no newer paid orders would be lost; otherwise perform a reviewed forward repair. Never automatically copy a group into legacy metadata or delete new state to force retries. Deactivation removes scheduled bridge work but keeps data; it is not a rollback strategy for active orders.







## Verification and remaining acceptance







Automated evidence is documented in the release report. Contract/state tests run without networking. Native integration tests run only against disposable localhost WooCommerce, block real HTTP/mail, create/delete their own fixture products/orders, and restore connection options. The transport simulates independent supplier responses; these are **not real multi-site WooCommerce acceptance tests**.







Before production rollout verify:







- Three actual staging sites with independent credentials, category IDs and identical remote IDs/SKUs; both current 0.1.7 and 0.1.8 supplier peers.



- Actual classic and Blocks checkout/payment flows with two full suppliers, Catalog Only products and local products; all configured gateways, manually confirmed payments and order-pay links.



- Simultaneous last-stock checkout on supplier and retailer in separate processes; native InnoDB stock reservation enforcement, backorders, timeout after commit, partial failures and expiration.



- Real cron/Action Scheduler retries, live change notification authentication, full reconciliation, pagination under changes, offline supplier isolation, image downloads and freshness.



- Production-like migration volume, HPOS compatibility mode, custom order statuses and existing plugin/theme interactions; admin save/nonces, filters and capability behavior in the actual browser.



- Shipping addresses including apartments/international formats where permitted, taxes/shipping charges, manual cancellations/refunds, tracking and mixed fulfillment visibility.







Limits: signed push notifications trigger authoritative catalog reads, not instant distributed transactions. Intervals are checked by the shared five-minute heartbeat (WP-Cron fallback hourly), so displayed next due is an estimate, not an exact execution promise. Full reconciliation retains the existing final scan of linked product IDs; very large catalogs need memory/load testing. There is no sales ledger for safe Catalog Only inventory mirroring, no remote shipping quote or settlement API, no customer tracking email integration, and no automatic whole-order completion. Offsite/manual payment after hold expiry always needs manual resolution.







## 0.1.9 connection diagnostics



Connection failures now display only HTTP/allowlisted WordPress error codes or cURL error numbers, never remote response bodies, raw remote messages, signatures or credentials. Supplier admin shows whether a wp-config constant overrides the saved secret and whether a usable credential is configured, plus server UTC for clock checks. Authentication remains unchanged. HTTP 401 / spcb_auth means signature verification failed; verify shared credentials, constant overrides, clock alignment and intact signing headers. Do not disable authentication to resolve it.







## 0.1.13 catalog export isolation



The authenticated supplier export uses a prepared, category-scoped published-product ID query rather than the visitor-facing WooCommerce product query. Storefront query restrictions remain active elsewhere. Direct category membership, supported product types, stable ID ordering, pagination, variation-as-simple export and the existing per-product allowlist are retained. Draft/private/password-protected products are excluded. Export counters and per-page import logs help diagnose truncation. Signed requests use unique public request URLs and no-cache headers, and the REST response is marked no-store. Signature and replay validation remain unchanged. Supplier admin offers a read-only export inspection.







## 0.1.14 product pictures



The retailer image worker now accepts both the corrected import_image job name and older queued image jobs. It downloads missing primary product images from the authenticated supplierâ€™s own HTTPS hostname or Cloudflare Images at imagedelivery.net. Other hosts remain blocked, safe HTTP validation/zero redirects and the 8 MB download cap remain active, and file contents must be a recognized raster image before native WordPress Media Library validation. CDN variant URLs need no filename extension: the uploaded extension is derived from verified MIME. Per-product locks and existing-image checks prevent repeated downloads and preserve existing photos. Source image URLs are retained for diagnostics. Images are imported into WordPress Media Library, allowing the existing offload plugin to handle them normally. Supplier update is not required when already exporting image URLs. Resync the selected catalog to backfill older missing images; local inventory, pricing and publication choices remain governed by the existing settings.







## 0.1.15 catalog synchronization

New imports are Published; existing draft/private/trash choices are retained. Generated SPCB SKUs migrate to stable company/strain initials plus a three-digit sequence (Exotic Genetix / Donkey Max: EGDM001). Manual SKUs and immutable supplier/remote routing identifiers are preserved.



Catalog Only offers opt-in Mirror supplier availability (no quantities). This mirrors In Stock, Out of Stock and Back Order even without a count. Local sales do not reserve/decrement remote inventory. Full Integration retains quantity reservations; other Catalog Only connections default to locally managed stock.



Supplier 0.1.15 exports UTC publication dates. The retailer applies source dates to existing and new products. Variations inherit parent publication dates; missing dates from older companions preserve local dates. Existing photography is preserved; missing primary pictures are queued into the Media Library with MIME validation.





## 0.1.16 retailer collection dates

WooCommerce > Collection publish dates provides three prioritized category/date rules. Dates are fixed calendar dates using the application time in the retailer timezone, include category descendants, and take precedence over source dates during sync. The first matching rule wins. Applying rules updates matching products, preserving their publication status, stock, images and SKUs. Rules and original product dates/statuses are backed up in spcb_editorial_dates_backup before application. Source dates remain in _spcb_source_published_at. No supplier site data or settings are changed. The interface is available only to manage_woocommerce users on a configured retailer and submission requires a nonce.



0.1.17 retains both the original and latest pre-application date backups and uses the current time of day when applying dates so todayâ€™s featured collection precedes products published earlier today.



0.1.18 adds an optional All other products date, earlier than all three featured collections. It applies to all non-trashed top-level products and future bridge imports. Collection dates and times are preserved when unchanged; original per-product backups expand to include newly affected products without replacing earlier originals.





## 0.2.0 automatic updates and reliable refresh

Both supplier and retailer use the official public releases at https://github.com/seedpeddler/seed-peddler-supplier-bridge/releases. Install this updater-enabled build once. Future stable releases with the seed-peddler-supplier-bridge.zip asset appear in the native Plugins update row; existing connection settings are retained. No GitHub token or new shared secret is required. WordPress controls its normal update-check schedule and optional automatic installation. Prereleases, unversioned tags and packages outside the official repository are rejected.



Available supplier products in Draft/Pending now publish automatically by default. The per-supplier checkbox can disable this for editorial control. Private, scheduled and trashed choices remain intact. Imported identities use immutable source IDs through a filter-independent lookup; ambiguous existing identities stop safely instead of adding copies.



Notifications received during a running export are recorded and followed by another pass. Newly created supplier products trigger change notifications. Supplier-selected categories include descendants, while unrelated and Uncategorized categories remain excluded unless the supplier explicitly selects them. Composite/custom bundles are not imported as simple clones.



Inspect Export is read-only and shows source quantities/statuses. Updated suppliers also report raw stock, active holds and their configured safety buffer. Exported sellable quantity can intentionally be below physical stock. The updater does not change supplier safety settings. Retailer sync intervals can be 5â€“240 minutes; the heartbeat runs every five minutes, so polling may take the selected interval plus up to five minutes. Change notifications can refresh sooner. A server cron must continue servicing WordPress/Action Scheduler.



### Publishing future updates

Build the installable ZIP with the canonical seed-peddler-supplier-bridge folder. Commit only plugin source/documentation to the public repository. Create a stable vX.Y.Z release and attach seed-peddler-supplier-bridge.zip. Do not publish store data, credentials or backups. WordPress discovers the latest stable release automatically.

