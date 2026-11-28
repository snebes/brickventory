# Sales orders, item fulfillments and warehouse inventory

Implemented against the NetSuite 2026.1 record model. This maps the application's inventory scope; the record browser describes API records, not Oracle's physical database.

References:
- [Sales order](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/record/salesorder.html?mode=package)
- [Sales order item](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/other/salesorderitem.html?mode=package)
- [Item fulfillment](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/record/itemfulfillment.html?mode=package)
- [Fulfillment item](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/other/itemfulfillmentitem.html?mode=package)
- [2026.1 item quantity fields](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/script/record/item.html)
- [Oracle inventory calculations](https://docs.oracle.com/en/cloud/saas/netsuite/ns-online-help/section_N2402825.html)
- [Oracle item locations](https://docs.oracle.com/en/cloud/saas/netsuite/ns-online-help/section_1504284372.html)

The supplied 2026.1 `schema/record/inventoryitem.html` URL returned NetSuite's Page Not Found page during implementation. The published item search fields and inventory documentation above supply the quantity definitions.

## Storage mapping

| Local storage | NetSuite correspondence / purpose |
| --- | --- |
| `inv_document` | Shared transaction ID, number, dates and derived order status |
| `inv_sales_order` | Sales channel, Channel Order # (plus normalized key), customer name/email/address snapshots, legacy customer link, location, customer PO/reference (`otherRefNum`), order/expected ship dates, currency, terms, memo, exact totals and version |
| `inv_sales_channel` | Configurable sales channels (name, active flag). No channel names are built in |
| `inv_sales_order_line` | Stable line keys, item FK and SKU/name snapshots, quantity, rate, amount, picked/packed/fulfilled counters, closed flag and tracking detail |
| `inv_item_fulfillment` | Separate record with created-from order, inherited source location, fulfillment date, picked/packed/shipped stages and tracking |
| `inv_item_fulfillment_line` | FK to the actual source line, product/location, quantity and trace details |
| `inv_item_fulfillment_package` | Multiple packages with tracking, description and weight |
| `inv_item_fulfillment_revision` / `inv_sales_order_event` | Corrections, request identities and lifecycle audit history |
| `inv_sales_order_payment` | Existing local payment/refund journal, separate from the legacy JSON archive |
| `inv_product_warehouse_inventory` | Live SQL view of five inventory quantity buckets per product and warehouse |

Fulfillment unit-rate snapshots are a local audit extension; NetSuite fulfillment item records do not have a sales rate field. Migrated fulfillments retain NULL when the original rate is unknown. New snapshots use the order rate at fulfillment creation. Changing an order rate never rewrites earlier fulfillment rates.

The original `inv_document.items/details` values remain migration archives. They are not the authority for normalized orders. `SalesOrderStorage` maintains the existing API's working-array representation from relational rows; fresh sales orders leave the archive columns empty. Line keys do not change after removal. Deleted fulfillment lines remain zero-quantity audit rows.

## Sales channels and customer snapshots

Sales orders belong to a sales channel and do not require a customer record. Customer name, email and address are transaction snapshots on the order. Saving an order never creates, updates or looks up a customer record. Pick lists, packing slips, order PDFs/emails and new fulfillment snapshots use the saved order fields only.

- New orders require an active `sales_channel_id`. An edit may keep a now-inactive channel, but changing to an inactive channel is rejected. An unknown channel ID returns 404.
- Customer name is required on new orders, and cannot be blanked on edit. Name, email and Channel Order # are limited to 255 characters.
- Channel Order # (`channel_order_number`) is optional and separate from the internal order `number`. It is trimmed; blank values are stored as NULL. A Channel Order # requires a channel.
- Uniqueness: one order per channel and Channel Order #, compared trimmed and case-insensitively, across every order on that channel including cancelled ones. Different channels may reuse a number. Blank numbers never conflict. Duplicates return 409. The database index `inv_so_channel_order_unique (sales_channel_id, channel_order_key)` backs the application check, where the key is SHA-256 of the lowercased value.
- Channel and Channel Order # remain editable whenever the order is editable, including after fulfillment. Customer details and currency are fixed once fulfillment records exist.
- Channels can be deactivated. A channel used by orders cannot be deleted. Channel names are unique case-insensitively.


1. Save a sales order: `pending_fulfillment`, with no inventory movement. Stock shortages do not prevent order entry.
2. Fulfill order: eligible unallocated lines are prefilled with their remaining quantities. Select a subset for a partial fulfillment. Multiple fulfillment records may reference the same order.
3. Picked / packed stages hold physical units without changing on-hand. A direct shipped fulfillment combines these stages.
4. Shipping posts linked sale movements and derives `partially_fulfilled` or `fulfilled`. Ordinary untracked items may ship into negative on-hand; serial/batch items require valid, available trace identities. Picking still requires unreserved physical stock.
5. Close remaining unallocated lines or the order to stop future fulfillment. Reopen closed lines before editing them. Cancel is allowed before shipped units exist; void picked/packed records first.
6. Correct quantities or remove lines on the fulfillment record. Stock changes by the posted difference and order counters/status are recalculated in the same transaction. A correction cannot reduce shipped quantities below completed customer returns. Removing all lines voids the record.

Picked/shipped order lines retain item, location and trace identity; only quantity and rate can change, and quantity must cover allocated/fulfilled units. Customer details, currency and source location are fixed once fulfillment history exists. Closed lines must reopen first. New UI orders do not request approvals; previously approval-controlled records retain their gate. Billing, invoices, GL, subsidiaries, exchange-rate accounting, kits and advanced allocation policies are outside this inventory port. The existing payment/refund feature remains available. The legacy invoice PDF route is an alias for a sales-order document.

On the sales-order editor, **Paste items** accepts Excel tabs or CSV in Item, Quantity, Unit price order, with an optional header. Review matches, correct or remove invalid rows, and validate again before appending. Appending preserves existing saved and in-progress lines, including fulfilled quantities, and adds separate new lines without merging items. The order is only changed in the database when saved; cancelling the popup leaves it untouched. Unit prices retain the shared ten-input/four-storage/two-display decimal policy.

## Warehouse quantity buckets

Warehouses correspond to NetSuite inventory locations; application locations remain bins within warehouses. A NULL warehouse in the API represents inventory in unassigned bins, never an invented warehouse. Empty warehouses show zero buckets in the warehouse-level UI.

The database view aggregates bin balances, open SO demand and open PO supply. It is calculated on read, so posting, correcting, closing, cancelling or transferring stock cannot leave a stale copy of a quantity counter.

- `quantityOnHand`: physical bin balances, including committed stock; may be negative after an ordinary shipment.
- `quantityOnOrder`: positive unreceived quantities on open PO lines assigned to this warehouse. Incoming stock does not commit before receipt.
- `quantityCommitted`: outstanding sales demand covered by positive on-hand after prepared transfers and manually unavailable serials. Picked/packed units already belong to that demand and are not deducted twice.
- `quantityAvailable`: remaining uncommitted usable stock, displayed with a floor of zero.
- `quantityBackOrdered`: uncovered open demand, plus an existing negative on-hand deficit. Including the deficit is a local extension that retains the requested backorder visibility after a negative shipment.

`net_available_quantity` retains signed supply less demand and other holds for shortage/replenishment calculations. Existing stock-balance availability continues to describe physical reservations in a bin. Warehouse commitment is pooled demand coverage, not a per-order priority or a promise that a particular bin can fulfill it. Historical preissued credits are excluded from new demand because their stock was already deducted. Quantities remain whole units under the existing application convention.

## API and concurrency

All endpoints use the existing shared-token authentication. Nuxt's proxy keeps this token server-side.

- `GET /api/v1/orders`: defaults to `sort_by=order_date&sort_dir=desc`. The list projects `order_date`, the customer-name snapshot, `sales_channel` and `channel_order_number`. Search covers order number, Channel Order # and customer name; `sales_channel_id` filters by channel. Header sorting supports `number`, `status`, `sales_channel`, `channel_order_number`, `customer_name`, `total` (numeric) and `order_date`, with a stable ID tie-breaker before pagination. Date-range filters use order dates.
- `GET|POST /api/v1/sales-channels`, `GET|PATCH|DELETE /api/v1/sales-channels/{id}`: channel configuration (`name`, `is_active`). `selectable=1` lists active channels.
- `GET /api/v1/orders/items`: active SKU/name lookup, default sales rates, paged search and ID batches.
- `POST /api/v1/orders/items/validate`: read-only pasted-row validation using `{rows: [{item, quantity, rate, product_id?}]}`. Item matches an active SKU or exact name, with explicit selection required for ambiguous matches. Quantity/rate inputs are strings so the review can return field errors without discarding pasted values. Lookups batch internally without limiting the total number of rows.
- `GET /api/v1/orders/fulfillment-queue`: paged orders with unallocated open lines.
- `GET /api/v1/orders/{id}/fulfillment-draft`: remaining quantities and order edit token.
- `GET /api/v1/orders/{id}/item-fulfillments`, `GET /api/v1/item-fulfillments` and `GET /api/v1/item-fulfillments/{id}`.
- `POST /api/v1/orders/{id}/item-fulfillments`: edit token, UUID request ID, selected `{id, quantity, serials?}` rows and optional status/date/tracking/packages.
- `PATCH /api/v1/item-fulfillments/{id}`: fulfillment edit token, new UUID and optional full replacement quantity list. Omitted/zero rows are removed; new source lines require a new fulfillment.
- Order PATCH requires its current `edit_token`; close/reopen/cancel remain workflow actions.
- `GET /api/v1/products/{id}/inventory`: warehouse buckets using the exact camelCase names above. Existing `warehouse-levels`, product detail and paginated product lists also include the buckets. Product detail includes `warehouse_inventory`; list summaries respect the selected warehouse, and all-warehouse summaries sum warehouse buckets without using another warehouse to erase a shortage.

Root order locks serialize edits and related fulfillments; product locks serialize physical reservations. Stale versions return 409 and preserve client input. Retrying the same request UUID/payload is idempotent; reusing it for different data conflicts. Fulfillment ownership has composite database FKs; nonnegative quantities and return floors are enforced. Money accepts up to ten input decimals, rounds to four, and displays two. No sales-order item-count cap; lookups use bounded internal batches.

## Migration and validation

`Version20261120145155` runs a read-only preflight, expands typed tables, backfills historical records and installs ownership/check constraints. DDL can resume after interruption. `Version20261120160000` adds the warehouse projection view. Use Doctrine migrations, never schema update.

Old orders deducted stock at creation. Their unshipped units migrate as explicit `legacy_unshipped_quantity` credits. Shipping consumes those credits without deducting again; closing/cancelling releases remaining preissued stock exactly once. A correction restoring previously shipped units posts a real return and does not create a new credit. Historical reverted shipment entries remain voided. Ambiguous counters block migration for reconciliation rather than inventing stock. Backfill never changes existing balances, movement quantities or legacy JSON.

`Version20261128000000` adds `inv_sales_channel` and the order channel columns. Existing orders keep their customer link and receive no channel and no Channel Order #; assign a channel when editing them if needed. Only blank name/email/address snapshot fields on customer-linked orders are filled once from the linked customer; non-blank snapshots and customer records are never changed. Downgrade is blocked once any order has channel data.

Inspect/reconcile using `bin/console inventory:sales-orders:backfill` (read-only by default; `--apply` resumes backfill). Take a database backup before deployment. Downgrade is intentionally blocked once sales/audit data exists.

Checks: HTTP functional tests in `InventoryApiTest`; opt-in MariaDB scripts `check-sales-order-schema-migration.php before|after`, `check-sales-order-concurrency.php`, and `check-dashboard-memory.php`. Integration scripts require an isolated database whose effective name ends `_test`; never use production data for fixture tests. Browser coverage includes order entry, partial fulfillment, pick/pack/ship, corrections, package tracking, and existing purchasing workflows.
