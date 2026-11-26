# Purchase order database schema plan

Status: implemented with additive migrations and a verified local data backfill.
See [normalized purchasing storage](PURCHASE-ORDER-STORAGE.md) for the implementation,
deployment commands, compatibility decisions and rollback/retention notes.
This complements the [purchase order workflow plan](../../frontend/docs/PURCHASE-ORDER-WORKFLOW-PLAN.md).

## Reference and interpretation

The primary reference is the supplied [2026.1 PurchaseOrder schema](https://www.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/record/purchaseorder.html).
The www host did not serve this version to the readers used here; the same version
was reviewed on NetSuite's official
[system host](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/record/purchaseorder.html).
This is a SuiteTalk web-services record definition, not a physical database schema.
The tables below are a proposed local relational design. They do not claim to
reproduce Oracle's internal implementation or impose every API field on this app.

The related 2026.1 definitions were also reviewed directly:

- [PurchaseOrderItem](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/other/purchaseorderitem.html?mode=package)
- [PurchaseOrderItemList](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/other/purchaseorderitemlist.html?mode=package)
- [ItemReceipt](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/record/itemreceipt.html?mode=package)
- [ItemReceiptItem](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/other/itemreceiptitem.html?mode=package)

These replace the earlier 2016.1 header and SuiteScript references as the design
baseline. The transferable concepts remain a transaction header, item sublist,
line identity, calculated values and references to related records. Receipt headers
reference their originating PO. This plan keeps the Symfony/Doctrine architecture
and the application's agreed scope.

### Changes identified in the 2026.1 review

The PO header now includes accountingBookDetailList, incoterm and expanded tax
registration/detail fields absent from the previously reviewed 2016.1 header.
Its required-field markers also differ: entity is explicitly required, while
currency, customForm and orderStatus are marked optional. These are SOAP contract
markers, not automatic instructions for local NOT NULL constraints. Required vendor,
warehouse and currency validation remains an explicit application decision.
Source: [2026.1 header](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/record/purchaseorder.html).

Reviewing the current child definitions makes the plan more precise:

- Distinguish receipt row identity from its source PO line reference.
- Specify list replacement versus append/update behavior, including omitted rows.
- Keep live availability/on-hand/shipment quantities out of historical PO snapshots.
- Separate supported monetary totals from deferred detailed tax/accounting models.
- Verify receipt currency comes from the PO; preserve original receipt cost/location.

This is a scoped update, not an exhaustive ten-year field diff. No new feature is
in scope solely because its field appears in the 2026.1 record browser.

## Current gaps

- inv_document stores shared identity/status plus JSON details and an entire JSON
  items array. Supplier and Vendor # already have columns and a uniqueness key.
- Most PO header values, warehouse ID and dates live in JSON rather than typed columns.
- PO line product references and line identity have no database foreign keys.
- inv_item_receipt is independent, but its lines, correction history and revision
  are JSON. It references a generic Document rather than a typed PO extension.
- Receipt quantities are repeated in PO items and the PO JSON receipt mirror.
- inv_movement references the receipt header but not a receipt line.
- Incoming-stock queries and reporting must load/interpret whole documents.

## Recommended boundary

Retain inv_document as the common transaction identity: id, kind, number, status
and created_at remain there. Add a one-to-one inv_purchase_order extension for
PO-specific fields and relations. This preserves document IDs, URLs, global number
uniqueness and other transaction types without redesigning orders/transfers/counts.
Use a composed PurchaseOrder entity/repository rather than converting the entire
Document hierarchy to Doctrine inheritance in this change.

PO vendor/reference fields move to the extension as the single authoritative
source. Existing parent supplier/vendor-number fields remain for other document
needs or the temporary compatibility projection only; after cutover no PO business
logic may read them. Retiring the old PO columns globally is a separate cleanup
because inv_document is shared. Extend the migration audit to detect wrong-kind
extensions; the service must only create the extension for purchase-orders.

```mermaid
erDiagram
    inv_document ||--o| inv_purchase_order : specializes
    inv_supplier ||--o{ inv_purchase_order : vendor
    inv_warehouse o|--o{ inv_purchase_order : destination
    inv_purchase_order ||--o{ inv_purchase_order_line : items
    inv_product ||--o{ inv_purchase_order_line : product
    inv_purchase_order ||--o{ inv_item_receipt : received_by
    inv_item_receipt ||--o{ inv_item_receipt_line : items
    inv_purchase_order_line ||--o{ inv_item_receipt_line : fulfills
    inv_item_receipt_line o|--o{ inv_movement : posts_and_corrects
    inv_item_receipt ||--o{ inv_item_receipt_revision : corrections
    inv_purchase_order ||--o{ inv_purchase_order_event : history
```

## 1. Typed purchase order header

inv_purchase_order:

| Column | Proposed storage and purpose |
| --- | --- |
| document_id | INT primary key and FK to inv_document; existing PO IDs remain unchanged |
| vendor_id | Required FK to inv_supplier, ON DELETE RESTRICT |
| vendor_number | VARCHAR(255), required nonblank external order reference |
| vendor_number_key | Existing normalized SHA-256 key; UNIQUE(vendor_id, vendor_number_key) |
| warehouse_id | FK to inv_warehouse, RESTRICT; required by manual entry/receiving, nullable for legacy API and reorder drafts |
| order_date | DATE, required on new records; missing legacy values use original creation date with migration provenance |
| expected_receipt_date | Nullable DATE; current expected_date moves here |
| currency_code | CHAR(3), validated existing currency code; legacy unknown values remain explicitly unresolved |
| payment_terms | Nullable VARCHAR(255); retain the current free-text meaning |
| memo | TEXT; migrate current notes |
| tax_amount, shipping_amount | DECIMAL(14,4), nonnegative input amounts |
| discount_type, discount_value | Preserve existing fixed/percent discounts where present, even if not exposed by the current PO form |
| subtotal, discount_total, tax_total, total | DECIMAL(38,4), server-calculated projections |
| next_line_key | BIGINT, monotonically increasing, never reuse removed keys |
| version | BIGINT for optimistic concurrency, advanced on PO changes and receipt mutations |
| updated_at | DATETIME; distinguish system modification time from transaction date |

Keep the existing four lifecycle values in inv_document.status; they are a
server-maintained projection, not a client-editable status input. Keep created_at
as the original immutable timestamp. Do not shorten existing PO numbers to the
reference's length limit or renumber existing records.

Field mapping: entity maps to vendor_id, location to warehouse_id, tranDate to
order_date and tranId to the common document number. Map dueDate to the local
header expected-receipt deadline without confusing it with a vendor bill due date
or shipDate. Line expectedReceiptDate is a distinct nullable override. Keep the
existing expected_date API alias and its current UI meaning during migration.
Memo and a future vendor-facing message must not silently overwrite one another;
retain existing notes/PDF behavior until that separate UI behavior is implemented.
Source: [2026.1 header](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/record/purchaseorder.html).

Vendor # deliberately keeps the user-defined meaning and per-vendor uniqueness,
including current case/whitespace normalization. Do not turn it into an account
number or silently alter the duplicate policy. Vendors remain name-only.

Currency is a transaction denomination, not an implicit FX engine. Do not invent
exchange-rate history or foreign-exchange calculations. Currency and terms lookup
tables, external integration IDs and payment accounting can be separate additions
when functionality needs them; they are not prerequisites for this normalization.

## 2. Normalize the PO item sublist

inv_purchase_order_line:

- id: generated global primary key.
- purchase_order_id: required FK to inv_purchase_order(document_id), RESTRICT.
- line_key: stable existing PO-local line id; UNIQUE(purchase_order_id, line_key).
- position: separate display order; changing display order never changes identity.
- product_id: required FK to inv_product, RESTRICT; migrate effective product IDs
  from historical variant references without introducing variation support again.
- vendor_sku_snapshot: current supplier_sku; preserve transaction text independently
  of future catalog changes. SKU/name snapshots can retain the order's item labels.
- description: optional transaction-specific description, nullable for legacy rows.
- quantity: positive integer, preserving the current maximum of 1,000,000,000 units
  per line; no maximum number of lines on an order.
- rate: nonnegative DECIMAL(14,4).
- tax_amount, discount_type, discount_value: preserve all existing calculation inputs.
- amount: DECIMAL(38,4), server-calculated gross quantity × rate; keep discount/tax
  projections separately to match DocumentTotals without changing formulas.
- received_quantity: nonnegative BIGINT, a transactional aggregate projection of
  current receipt-line quantities; never accepted as an ordinary PO-edit input.
- is_closed: BOOLEAN; closure is separate from having received all units.
- expected_receipt_date: nullable DATE override; otherwise use the header date.
- removed_at: nullable DATETIME; removed rows remain as audit references and are
  excluded from active item lists, totals and lifecycle calculations.
- tracking_details: bounded JSON for existing serial/batch/expiry data only. Product,
  quantities, monetary amounts and ownership must not remain inside this JSON.

Use line_key as the existing API items[].id to avoid breaking receipt references.
Expose a separate internal line identifier only if clients need it. Duplicate
products on separate PO lines remain allowed. Store money as decimals, return
money as JSON strings and retain shared DecimalAmount/DocumentTotals calculations.
The API may canonicalize insignificant trailing zeroes as it does today.

The 2026.1 line mapping uses item, quantity, rate, amount, quantityReceived,
isClosed and expectedReceiptDate. Its line field identifies a source sublist row;
our never-reused line_key and separate position are explicit local stability rules.
Its rate is a string: keep decimal-string API values and fixed-precision database
storage. Do not use binary floating point for money because other API amounts
use double. Source: [2026.1 item definition](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/other/purchaseorderitem.html?mode=package).

Availability, on-hand and inbound-shipment values are live read-model data, not
new writable PO columns. Expose them only through current inventory queries if the
UI needs them. Keep gross/tax amounts conceptually distinct; the existing amount
column still uses the application's current calculation, not an inferred tax formula.
Vendor SKU is the application's existing catalog/snapshot field; do not assume the
reference's vendorName is guaranteed to mean the same thing.

The current list definition is unbounded and exposes replaceAll. Preserve unlimited
item count, but define local API behavior independently: the existing full items
payload replaces the active set under an edit token; omitted editable lines are
removed, and omitted received/closed lines are rejected. Partial/paged updates must
use an explicit operation or endpoint and never treat unsubmitted pages as deleted.
Paste/add-multiple append to the local draft before the full-order save. Do not
expose a new SOAP-style replaceAll flag on the current API without a separate
contract change. Source: [2026.1 item list](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/other/purchaseorderitemlist.html?mode=package).

## 3. Normalize receipt ownership and lines

Keep inv_item_receipt and its existing IDs/numbers/request-id uniqueness. Retarget
purchase_order_id to the PO extension (the referenced numeric IDs stay the same).
Promote warehouse_id, currency snapshot, status (posted/voided), version and updated_at
from JSON to columns. Retain reference/date/notes and header label snapshots.
The warehouse is inherited at posting and historical receipts keep their original
warehouse even if future PO settings change.

Add inv_item_receipt_line:

- id: generated primary key; receipt_id and purchase_order_line_id are required FKs.
- receipt_line_key: stable receipt-local row key, separate from the originating
  PO line_key; UNIQUE(receipt_id, receipt_line_key). Preserve the existing API id
  as the PO-local key for compatibility and expose receipt_line_id separately if
  needed. Never infer a source line from array position or from product ID.
- purchase_order_id: ownership key used to enforce receipt/PO-line agreement.
- UNIQUE(receipt_id, purchase_order_line_id): a PO line occurs once per receipt.
- quantity: BIGINT >= 0. Zero and removed_at mark a row removed from the active receipt.
- product_id and receiving_location_id: restricted FKs to the original stock identity.
- unit_cost: DECIMAL(14,4), nullable only for legacy unknown costs; never overwrite
  it when the PO rate changes. Keep currency, SKU, name, location and vendor SKU
  snapshots and original ordered/previously received quantities where available.
- tracking_details: existing serial/batch/expiry identity; no new user controls.

The 2026.1 receipt line has separate line and orderLine fields. Treat the latter
as the source PO-line reference; local purchase_order_line_id supplies an actual
foreign key. A Receive checkbox is submission selection, not a persisted purchase
quantity: unselected new receipt rows are not posted. quantityRemaining/onHand
are read-model values. Receipt rate/cost remains a posting snapshot, so a later
PO rate edit must not rewrite it. Source:
[2026.1 receipt line](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/other/itemreceiptitem.html?mode=package).

Use composite parent keys/FKs on (receipt_id, purchase_order_id) and
(purchase_order_line_id, purchase_order_id) to prevent linking a receipt row to
another PO. Enforce product agreement in the locked posting/correction service;
never trust a client-supplied product identity for a receipt line.

Add nullable item_receipt_line_id to inv_movement. Each new posting/correction
links to both its receipt and line, with matching ownership validated in the
transaction. Preserve original movements. Backfill links only from unambiguous
stored movement IDs; leave unknown historical links null with a reconciliation
report rather than inferring them from amount/date coincidences.

Receipt rows removed by the UI remain in the database at zero quantity. This keeps
movement and history foreign keys valid. Reversal still posts a new delta movement.
Removed rows are not reactivated through the normal receipt editor; additional
items use a new receipt. Removing all rows voids the header and retains its history.

## 4. Separate audit/retry data from mutable transaction rows

Add inv_item_receipt_revision with receipt_id, revision, created_at, request_id,
request_hash, confirmation flags and before/after snapshots. Enforce unique
(receipt_id, revision) and a unique correction UUID. Keep initial posting retry
fields on inv_item_receipt. Existing UUID/hash values must be migrated verbatim;
changing hash formats requires versioning to keep retry semantics compatible.

Add inv_purchase_order_event with PO FK, event type, timestamp, optional receipt FK,
line keys and bounded JSON change payloads. Migrate existing lifecycle/email events
without inventing missing actors, prices or timestamps. Shared-token auth cannot
identify individual employees; no fictitious user IDs. This is ordinary relational
audit history, not a conversion of the application to event sourcing.

Snapshot JSON is appropriate for immutable audit payloads and trace metadata. The
current transactional header/lines/quantities must be relational. PO details.receipts
stops being a second receipt store. Reconstruct compatibility responses from receipt
tables if a caller still needs that shape. Migrate any existing unsent communication
state before removing old details; do not create print/email queue semantics merely
because fields appear in the reference.

## 5. Invariants, concurrency and queries

Database constraints: valid ownership FKs, unique vendor reference, positive ordered
quantity, nonnegative received/receipt quantities and money, valid header lifecycle/
receipt states, stable line keys and restricted deletion. Cross-row business rules
run inside the existing locked service transaction; do not claim SQL CHECK can
compare arbitrary receipt aggregates.

Important: do not add received_quantity <= quantity as a global CHECK. Confirmed
over-receipts are allowed. The quantity floor applies when editing the PO: the new
ordered quantity must cover received units. A receipt can legitimately put a line
over its ordered quantity until the user changes the PO. Identity/rate changes and
row removal must continue to obey the received/closed-line rules already implemented.
A line whose receipts are fully voided can be removed from the active PO, but its
historical database row remains.

Receive/correct under the same common PO row lock, then receipt, affected lines and
stock locks in a deterministic order. Preserve stock/trace reservations, deadlock
retry behavior and idempotency. Recompute affected received projections, PO status,
totals and version atomically. A stale token still returns 409. Keep the public
edit_token shape, deriving new tokens from versions; force reload at cutover rather
than accepting pre-migration stale tokens. Do not change versions in read paths.

Recommended indexes:

- inv_document(kind, status, id), retaining unique(number).
- PO (vendor_id, order_date, document_id), (warehouse_id, expected_receipt_date,
  document_id), plus the vendor-reference unique key.
- PO lines (purchase_order_id, removed_at, position, id), (product_id,
  is_closed, purchase_order_id), with unique PO/line-key index.
- Receipts (purchase_order_id, received_date, id); receipt lines by PO line and receipt.
- Revision/event (parent_id, created_at, id), plus retry uniqueness.

Update incoming-stock and overdue queues to aggregate active open line rows in SQL.
Keep dashboards bounded and exports streamed. Use repository pagination/bulk reads,
not eager hydration of all lines/receipts/history for every header. No item-count
validation cap is reintroduced. Preserve full-order editing compatibility initially;
paged line reads and targeted line updates can follow if measured payloads require
it. Do not silently drop unseen rows when implementing paginated editing.

### Deferred 2026.1 capabilities

Tax registration/override fields and tax details remain outside the current
flat-amount tax implementation. If detailed tax is later introduced, use separate
header/line tax rows with stable line references, jurisdiction/code, taxable basis,
rate and amount; derive totals from them. Do not populate unsupported tax values
or keep two independently editable tax sources. Preserve existing four-decimal
calculations and all historical tax inputs in this migration.

Accounting books, incoterms, manufacturing/outsourcing inputs and bill matching
are deferred. The current receipt header also contains inbound-shipment and
fulfillment links; those do not require adding procurement shipment/accounting
workflows now. Existing sales fulfillment remains separate. No empty foreign keys
or placeholder entities are required solely for future parity. Sources:
[2026.1 header](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/record/purchaseorder.html),
[2026.1 item definition](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/other/purchaseorderitem.html?mode=package),
[2026.1 receipt](https://system.netsuite.com/help/helpcenter/en_US/srbrowser/Browser2026_1/schema/record/itemreceipt.html?mode=package).

## 6. Staged migration and release

1. **Inspect and reconcile.** Run a read-only report for missing vendors/products/
   warehouses, malformed/duplicate line keys, unknown costs/currencies, orphaned
   receipt lines, receipt-history duplicates and received totals that differ from
   current receipt records. Establish per-PO hashes, money totals, stock quantities
   and movement counts. Missing original prices stay null. Do not invent receipt
   records to make a counter match; resolve ambiguous data before strict cutover.
2. **Expand.** Add Doctrine entities, tables, nullable transition columns, indexes
   and versioning through migrations. Keep old reads/writes operating. Do not add
   strict legacy constraints before reporting the data they would reject.
3. **Backfill.** Use a resumable, keyset-paginated Symfony command with bounded
   per-PO transactions. Preserve parent IDs, line keys, dates, removed receipt rows,
   revision snapshots and UUIDs. Allocate receipt_line_key independently of the
   source PO line key; backfill their relationship from stored IDs, not row order.
   Reconstruct receipt-only historical line tombstones
   only when audit identity is unambiguous. Report any unresolved reference. A
   large JSON PO may still require reading its entire old blob once; stream parsing
   or a dedicated high-memory migration worker is needed if that exceeds the bound.
4. **Adapt consumers and validate.** Introduce PO repositories/services and explicit
   API serializers using the new tables. Update InventoryService, PO editing/lifecycle,
   receipt creation/correction, PDF/email, supplier purchase history, replenishment,
   dashboard queries and tests. Use shadow comparisons while old storage remains
   authoritative. Preserve existing Nuxt response and API field names through adapters.
5. **Cut over with a short write pause.** Stop PO/receipt writers, including workers,
   run the final repeatable backfill, compare versions/checksums, apply ownership/
   required-field constraints that are now valid, and switch the single authoritative
   write path. Resume writers after smoke checks. This avoids unsynchronized dual
   writes; if a zero-pause rollout is later required, design a transactional change
   capture/dual-write strategy as a separate operational task.
6. **Contract later.** Archive legacy PO JSON and stop writing compatibility mirrors.
   Retain the backup through a verification period before dropping obsolete PO data.
   Rollback after new writes requires a tested export/reverse projection and a write
   pause; an old backup alone would lose new transactions. Never silently drop audit
   rows or repost stock in up/down migrations.

Legacy constraints are staged explicitly: manual entry/receiving requires a
warehouse, while compatibility API/reorder drafts and unresolved historical records
may retain nullable warehouse/currency fields. Receiving is blocked until a
warehouse is selected. This is the implementation compatibility decision described
in the storage notes. Do not substitute USD or a random warehouse. The
preflight determines whether eventual NOT NULL is possible without data loss.

## Verification and delivery checkpoints

- Schema/mapping validation and isolated MariaDB migration fixtures for ordinary,
  partially received, over-received, closed, voided and imported legacy receipts.
- Confirm IDs, URLs, line keys, vendor uniqueness, totals and historical costs match.
  Receipt sums must reconcile to received projections after reviewed exceptions.
- Assert no migration changes inventory balances or creates stock movements.
- API tests for received-line identity/removal/quantity/rate rules, partial receipts,
  voiding, re-receiving and money round trips; include catalog edits after posting.
- Test separate PO/receipt line identities with reordered and duplicate-product
  lines; reject cross-PO receipt links. Test complete replacement versus explicit
  partial operations, including omitted received lines and paginated read/edit.
- Concurrency tests for edit versus edit, edit versus receipt, duplicate retries and
  correction versus receipt. All changes remain atomic under failure/rollback.
- Nuxt regressions for entry/paste, receipt editing, navigation and precision.
- Large-order query/memory checks, incoming-stock totals and dashboard performance.
  Other document kinds continue using their existing schema/behavior.

Implement header/line expansion and reconciliation first, receipt-line/revision
normalization second, repository/API cutover third, and legacy cleanup last. These
are schema implementation stages, separate from the UI steps in the workflow plan.

## Explicit scope decisions

Keep approval-free POs and the existing four statuses. No expense sublist, billing/
accounts payable, subsidiaries, employee hierarchy, departments/classes, addresses,
warehouse contact fields, item variations or new tracking controls are introduced.
Keep integer inventory quantities; the reference's float types do not justify a
cross-application stock-unit conversion. Preserve ten-decimal input acceptance,
four-decimal money rounding and two-decimal display. FX, terms catalogs and optional
integration identifiers can be added independently when their behavior is defined.
