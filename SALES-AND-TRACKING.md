# Inventory sales and shipment tracking (0.4.0)

## Full Integration: supplier fulfills the order

Keep the existing connection settings. A verified paid order commits the supplier reservation and WooCommerce reduces supplier stock once. Do not also enable inventory-only deductions for this connection. Repeat-order review, address allowlisting, reservations, backorders and mixed-cart routing are preserved.

With Shipment tracking synchronization enabled, retailer cron polls the paired supplier order and emails its tracking when the supplier marks it Completed. The bridge recognizes WooCommerce Shipment Tracking / Advanced Shipment Tracking `_wc_shipment_tracking_items`, or the bridge's existing **Supplier tracking / carrier** order field. Carrier, number and an optional HTTP(S) tracking link are supported. Other tracking plugins need an adapter.

The supplier status request remains compatible with older bridge versions that return the free-text tracking field. Structured tracking requires the supplier update. Order status and tracking polling use the existing bridge heartbeat (normally every five minutes plus queue processing); this is not instant push. The retailer does not mark an entire mixed order Completed when one supplier finishes.

Completed supplier orders are polled for another 30 days so tracking entered after completion is still found. A new tracking number generates a new notification; editing only a URL does not resend. Failed mail-system acceptance stays pending for retry. Acceptance does not guarantee inbox delivery. Like other email systems, an interruption after transport acceptance but before saving the receipt can result in a duplicate email; stock receipts do not have this limitation.

Existing historical tracking is recorded as a baseline on first observation after upgrade without sending a retroactive email blast. New additions after that baseline can notify. Tracking also appears under the customer's own My Account order details. No other customer's tracking is exposed.

## Catalog Only: retailer fulfills the order

Update both stores. On the supplier, enable **Allow inventory-only sales**. On the retailer's individual Catalog Only connection, enable **Catalog Only: deduct supplier stock for new paid orders**. Neither setting changes credentials, import filters, category assignments, pricing or fulfillment mode. Leave Full Integration order forwarding disabled for this connection.

Only new orders placed after retailer activation are eligible. Gateway `payment_complete`, or an explicit manager transition to Processing for an offline payment, queues the sale. Pending or On Hold unpaid orders are not sent. No historical order scan is performed. The payload includes only a random-looking sale identity and supplier product IDs/quantities, never a customer name, address, email, payment detail or retailer order number.

The supplier atomically writes the inventory change and durable receipt to `{prefix}spcb_stock_receipts` using InnoDB. Duplicate callbacks, queued retries and lost responses reuse that receipt. All lines must validate before stock changes; variations use their real stock owner, existing supplier holds reduce available stock, and native permitted backorders remain allowed.

**Numeric stock tracking is required on the supplier.** An In Stock availability flag without a count cannot be deducted. Such requests fail visibly for review rather than inventing an inventory count. Export eligibility and existing product stock restrictions still apply. Availability imports remain supported independently.

This is a paid-sale deduction, not a pre-payment reservation. Simultaneous cross-store checkouts can sell through stock before a deduction reaches the supplier; failed deductions require review. Full Integration remains the reservation-based workflow.

The order's inventory-only panel shows Queued, Retry, Deducted or Attention. A scoped Order action retries the original immutable payload after an operator resolves a stock/permission/connection problem. Automatic attempts stop after six failed attempts. Do not create a new sale identity to retry an already debited sale.

Refunding, cancelling or editing a paid order does not automatically change the supplier's stock or payment records. Reconcile those cases with the supplier and restore inventory manually where appropriate. Disabling the connection pauses pending attempts; reenabling inventory-only sales applies a new cutoff for newly captured orders while already captured receipts remain idempotent.

## Upgrade / rollback

Back up plugin files and bridge settings first. Install this same package on either role. Existing secrets and supplier IDs remain unchanged; inventory-only sales default off. Enable only the specific Catalog Only connection with an agreed shared-stock arrangement. Existing clone integrations do not need their settings changed.

To roll back, turn off inventory-only sales, preserve the receipt table and recorded order metadata, and restore the prior plugin files/settings. Never erase the receipt journal or replay historical paid orders. Rollback cannot reverse real stock changes or emails already sent.
