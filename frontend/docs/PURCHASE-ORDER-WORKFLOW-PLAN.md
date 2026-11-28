# Purchase order workflow plan

Status: proposed; application behavior has not been changed by this plan.

## Reference and review boundaries

Reference: [8QUANTA — How to Create a Purchase Order in NetSuite? — Lesson 20](https://www.youtube.com/watch?v=rWIDpkS1JQ4).
The public video page and all nine storyboard sheets were reviewed, covering
2-second preview frames across the 160-second recording. Captions were unavailable;
this is a visual review, not a transcription or a review of its narration.

The demonstration covers navigation to PO entry, selecting a vendor, completing
header fields, selecting items and entering line values, saving, reviewing the
saved transaction and returning to the purchase order list. It does not demonstrate
the complete receipt correction or accounting lifecycle. Receiving recommendations
below also draw on [Oracle's Advanced Receiving documentation](https://docs.oracle.com/en/cloud/saas/netsuite/ns-online-help/section_N2412119.html).

## Existing behavior to preserve

- Name-only vendors with inline selection/creation; searchable warehouse selection.
- Required Vendor #, unique per vendor, independent of the internal PO number.
- Pending receipt, partially received, received and closed statuses; no approval process.
- Search by SKU, product name and vendor SKU; no item creation in the line selector.
- Separate SKU and Name columns; quantity, received quantity, rate, amount and read-only vendor SKU.
- Tab between Item, Quantity and Rate; Enter commits a line and focuses a new one.
- Validated Excel/CSV paste appends without changing existing rows; no order line limit.
- Up to ten input decimal places, rounded to four for money calculations/storage,
  displayed to two; unchanged values retain their stored precision.
- Independent receipts inheriting the PO warehouse; partial receipts, confirmed
  overages and editable receipts with stock movements and correction history.
- Received lines permit quantity/rate changes, cannot change item or be removed,
  and cannot have ordered quantity below received units. Explicitly closed lines
  require reopening. Existing receipt cost snapshots remain unchanged.

NetSuite's standard Vendor # is a vendor account number, whereas this project's
Vendor # intentionally means the vendor's order reference. Keep the agreed project
meaning and uniqueness rule. Source: [Oracle PO entry documentation](https://docs.oracle.com/en/cloud/saas/netsuite/ns-online-help/section_N2400504.html).

## Step 1 — Shared transaction layout and action bar

Use the same compact layout for new, edit and view screens: transaction type,
internal PO number (or New), vendor and status at the top; grouped primary fields
and a narrow summary alongside; full-width item table underneath. Keep the existing
palette, high-contrast text and responsive layout. Use a sticky action bar that
never hides keyboard focus or error messages.

Add accessible Items, Related Records, Communication and History tabs. Preserve
Summary/Receiving as views inside Items. Keep required order fields visible;
secondary fields should not force excessive scrolling. Related Records should
show compact receipt rows with number, date, quantity, status and navigation.

Architecture: extract PO-specific composition from InventoryDetail/InventoryEditor
into shared PO components while retaining the generic resource routing and forms.
Reuse PurchaseOrderOverview, PurchaseOrderEditorFields, PurchaseOrderItems and
PurchaseOrderRelated. No API or schema changes are expected for layout alone.

Acceptance: identical field order in create/edit/view, keyboard-operable tabs,
responsive layout, no regressions to other document screens.

## Step 2 — Complete the create/save/review loop

Default new order date to today, focus Vendor, then follow a predictable header
sequence: Vendor, Vendor #, Date, Expected receipt, Warehouse, optional currency and
terms. Keep vendor records name-only. Require a warehouse for newly created POs;
existing legacy orders can still be opened and corrected without a data backfill.

Offer Save, Save & New and Save & Print using a split action button. Save opens the
saved transaction with a clear confirmation. Save & New resets only after success.
Save & Print saves once then opens the existing PDF; a print/download failure must
not cause another PO to be created. Retain form input after validation/network
failures and warn before navigation with unsaved changes.

Backend: retain existing PO validation and PDF services. Add request-id protection
for creation using the project's existing receipt idempotency patterns, including
payload conflict detection and database-enforced uniqueness if a persisted key is
introduced. Add any schema changes through Doctrine migrations. Do not retry an
ambiguous create with a new key. Existing edit tokens continue to protect updates.

Acceptance: duplicate clicks and a lost create response cannot duplicate orders;
all save variants preserve rates, vendor references and committed item lines.

## Step 3 — Refine the item sublist

Make the active line visually distinct. Add explicit Add/Update and Cancel line
controls as mouse equivalents to keyboard entry. Add commits a new line locally;
Update confirms an existing line's edits; Cancel restores that line's last local
committed state. Saving the PO persists all local changes together. An untouched
empty line is never submitted. Keep spreadsheet-style Tab/Enter behavior.

Show resolved Name and Vendor SKU immediately after item selection. Rates default
from the existing vendor/product lookup but manual rates must not be replaced by
background lookup refreshes. Preserve received-line restrictions and explain locked
controls inline. Rename the current Product heading to Name for consistency.

Retain validated Paste items. Optionally add a separate Add Multiple chooser backed
by the existing paginated item lookup, with quantities/rates and append-only review;
it must share validation and precision handling with normal entry and paste.
This optional chooser can ship after the essential line editor improvements.

Acceptance: keyboard-only creation/editing, cancel/update behavior, duplicate item
rows with distinct line IDs, paste, partial receipts and large orders all work.

## Step 4 — Consolidate saved-record actions and related transactions

Keep Edit and Receive prominent when valid. Move Print, Email, Make Copy, Close
Remaining and Reopen into a consistent secondary action menu. Expose actual
availability/reasons from the server so clients cannot infer inconsistent rules.
Keep explicit confirmation for close/reopen; these actions never reverse receipts.

Make Copy creates an unsaved PO draft from reusable header values and ordered
items/rates, with a fresh internal number on save and blank Vendor #. Exclude
received counters, line closures, receipt links, stock movements, email/history,
request IDs and edit tokens. Copying must never post inventory.

Reuse DocumentDelivery for print/email and existing lifecycle services for close/
reopen. Add a small, read-only copy-draft service/endpoint and explicit DTO if needed;
reuse the normal create endpoint to save. Hide actions that cannot be performed.

Acceptance: copied orders cannot inherit received stock or violate vendor-number
uniqueness; related receipts remain navigable and show voided records accurately.

## Step 5 — Make receiving feel like a linked transaction

Promote the existing receipt modal into a reusable receipt form with a dedicated
page, reached by Receive on the PO. Opening it is non-posting. Show Created From
with a PO link, Vendor, inherited Warehouse, Date, Reference and Memo. Preserve the
single-row item layout, remaining quantities as defaults, and the existing absence
of line-level location/tracking controls.

Add Receive checkboxes, Select All and Clear All so users can skip lines without
replacing quantities with zero. Retain a row's entered quantity when deselected.
Only selected positive quantities are posted. Save opens the resulting receipt;
Cancel returns to the PO. Reuse the current over-receipt confirmation, request UUIDs,
stale handling and edit screen. PO/receipt navigation must refresh counters/status.

Backend: reuse receipt-draft, creation and correction endpoints and PO locking.
No replacement receipt model or second stock-posting path is required.

Acceptance: multiple partial receipts, deselected lines, overages, cancellation,
receipt corrections and stale conflicts preserve inventory and PO counters.

## Step 6 — Purchasing work queues and useful history

Extend the PO list with All, Pending Receipt, Partially Received, Received and Closed
views; vendor and warehouse filters; order/expected receipt dates; and overdue open
orders. Make filtering and sorting server-side, paginated and reflected in the URL.
Create a Receive Orders view that lists only POs with eligible outstanding lines
and opens the same receipt form. Do not receive multiple orders automatically.

Add a compact ordered/received/remaining summary to the PO. History should record
PO creation, quantity/rate changes, close/reopen, receipt creation/correction/void,
and document sends with timestamps, line IDs and before/after values where relevant.
Use the existing JSON histories first. With shared-token authentication, do not
invent a named user/employee audit trail; real individual attribution would require
separate authentication work. Only introduce a separate indexed event store if
querying/scale requirements justify it.

Acceptance: filters operate over the whole dataset, overdue excludes completed or
closed lines, receipt corrections refresh queues, and ordinary PO saves do not
create stock movements. Review query count and response size with large orders.

## Delivery and validation

Deliver in the numbered order, with the optional multi-item chooser last. Steps
1–3 create the closest match to the entry flow shown in the video; steps 4–6 extend
that consistency to the existing downstream inventory workflow.

At each step, run relevant Nuxt unit/browser tests and typecheck/build. API changes
need authenticated Symfony functional tests; changes to save retries or posting
need MariaDB concurrency tests on an isolated test database. Test focus visibility,
keyboard navigation, unsaved changes, partial/over-receipts and historical receipt
cost preservation. No implementation changes or test runs were made for this plan.

Approvals, billing/accounts payable, vendor record expansion, subsidiaries,
departments/classes, expenses, per-line warehouse selection and serial-entry controls
are outside this plan. These preserve the existing project scope and earlier user
decisions. In particular, do not introduce NetSuite's Pending Billing status: its
accounting workflow is separate from this application's requested receiving statuses.
