# Inventoros frontend adaptation

Reviewed upstream `resources/js/Layouts/AppLayout.vue`, the scoped product, customer,
supplier, order, purchase-order and stock-transfer pages, the UI PageHeader/Badge/
EmptyState patterns, the money helpers, and the original design tokens at commit
`acd8b1fc51f3c92de73e048836fc571a0d5691be`.

The frontend uses the existing Nuxt/Vue architecture. Inertia navigation/form submissions,
Laravel route helpers, organization permissions and server-rendered page props are replaced
by Nuxt file routes, the existing Symfony REST contract, and the shared-token session.
Semantic color roles are retained; their values now use the Brickventory palette.
The page shell, tables, empty states, status badges, forms and action dialogs are
adapted into local Vue components and CSS. The theme uses very light gray canvas
and sidebar surfaces, white rounded widgets, neutral high-contrast text, and navy,
turquoise and yellow accents with limited pink highlights.

The authoritative backend contract is documented in
[INVENTOROS-PORT.md](../../backend/docs/INVENTOROS-PORT.md). UI requests use its snake-case
fields and response envelopes. Create/edit forms whitelist writable fields; serialized
record objects, IDs, computed stock, received quantities and UI-only line state are not
posted back as mutations. Purchase receipts send document-local line IDs rather than product
IDs. Count quantities are absolute; adjustments are signed deltas. Tax and discount values
remain decimal strings; totals are displayed from server responses.

Documents expose only relevant workflow actions and keep backend errors visible in the
form/dialog. Backend validation and authorization remain mandatory. In particular, edits,
cancellations, partial receipts, serial returns and approval changes can still be rejected
when a concurrent request changes the record.

The API token is entered at sign-in and sealed by H3 into an HTTP-only cookie. It is never
an application public runtime config value. The server-only proxy strips the browser cookie,
replaces Authorization with the session token, rejects cross-site mutations and backend
redirects, and forwards file bodies/responses without JSON conversion.

See the frontend [README](../README.md) for setup and verification commands. Upstream license
and notices are retained under `upstream/`.

## Dashboard port

The root page now consumes `GET /api/inventory/dashboard`, backed by Symfony's
`GET /api/v1/dashboard`, rather than combining five independent list responses.
The dashboard adapts Inventoros's metric cards, replenishment tickets/stock rulers,
stock review dialog, category-value bars, movement summary, recent order/product
lists, financial summaries, reorder suggestions and quick actions. It adds a
Dashboard navigation entry and explicit loading/error/retry/refresh states.

Customize saves a whitelisted set of display preferences in a non-sensitive browser
cookie; preferences are not authorization and never suppress data server-side.
Reorder actions open an unsaved purchase form with product, quantity, supplier,
unit cost and currency prefilled. No purchase order or email is created by visiting the dashboard or reviewing
stock. Currency and freshness come from the API; monetary calculation stays server-side.

## Supplier purchasing and replenishment continuation

Products now include an editable supplier-catalog panel: supplier SKU,
unit cost/currency, minimum quantity, lead time and primary selection. Supplier detail
screens show the inverse supplied-products list. Products expose reorder-point,
target-stock and fixed-order-quantity fields in their existing forms.

`/replenishment` shows available, reserved, incoming and projected stock alongside
primary supplier terms. Search/readiness filters and pagination work server-side.
Selections can span pages (maximum 100). A confirmation dialog reviews all selected
SKUs and unit costs before creating grouped draft purchase orders. The request carries
the server fingerprints and a stable UUID so stale terms are rejected and retries
cannot duplicate a confirmed operation. Success links to the resulting drafts.
Blocked products link back to supplier configuration. This action creates no
stock movement and sends no email; sending/receiving remain explicit existing actions.

Dashboard suggestions now use this backend calculation rather than purchase-history
supplier inference. The dashboard's manual purchase form remains available separately.

## Operational inventory continuation

Inventory lists support product selections across pages, reviewed bulk price/category
changes and deletion, and selected CSV export. Product detail supports duplication
with a new SKU. Product detail has warehouse stock/threshold panels and serial
registration, availability, notes and movement history. Serial receipt is explicit:
choosing a bin adds one unit; identity-only registration changes no stock.

The shell's warehouse selector defaults to the configured default warehouse on a
fresh browser and scopes inventory, bin and stock-ledger lists. Financial
lists and dashboard remain workspace-wide. Warehouse details can change the default.

Stock count detail records physical counts, reviews each revision and exposes history.
`/cycle-counts` manages recurring scopes, frequencies, UTC due times, pause/resume,
manual runs and deletion; generated drafts link to count review. An hourly backend
console command is required to trigger scheduled runs in deployment.

`/shipments` exposes partial/manual shipments, carrier/tracking edits and packing slips.
Order detail also downloads outstanding pick lists and individual price-free packing
slips; the existing quantity-selection dialog creates shipments. Errors remain visible
and retryable. These pages retain the existing token session and server-only API proxy.

## Background import continuation

`/inventory-import` now queues all CSV uploads through `POST /product-imports` and
shows persistent job history, status, committed rows and byte-based progress. It
polls active jobs every three seconds while the page is visible and stops polling
on unmount. Users can navigate away, return, cancel or resume jobs and download a
failing-row report. The page explains batch-level commits and retained partial work.
The upload proxy streams request bodies; token/session/origin checks remain intact.
A separately supervised Symfony Messenger worker must consume `inventory_imports`.
CSV limits are 100 MiB/250,000 rows, subject to deployed PHP/web-server upload limits.

## Inline, name-only vendors

The purchasing Vendor field is a single debounced, paginated combobox. It supports
arrow-key/Enter selection, Escape dismissal and creating a missing vendor in a
name-only drawer. Saving selects the new vendor without resetting the PO. Cancelling
creates no record. Backend validation errors remain in the drawer for correction.
Standalone vendor lists/forms use names only, backed by the new `/vendors` API.
The `/suppliers` frontend paths and supplier IDs remain stable for existing links,
price history and catalog relationships. Legacy stored contact/default data is
preserved, while the new UI sends only name on vendor create/update. PO lifecycle and layout changes are documented below.

## Purchase-order step 2

PO filters/badges/actions now use Pending receipt, Partially received, Received and
Closed. Receive is available immediately after saving. Close/reopen controls and
per-line closure confirmations retain existing receipts. Receiving shows zero
remaining eligibility for closed lines, with authoritative backend validation.
Lifecycle history is displayed with other document events. Replenishment and
open-order dashboard wording reflect saved pending-receipt orders. Approval removal and the PO editor redesign are implemented below.

## PO-specific transaction pages

PO create/edit uses grouped primary information, inline name-only Vendor selection,
dates, currency, terms and default receiving location, with a summary panel and
collapsible Memo section. The item grid now uses the streamlined keyboard entry described below. Tracking
is captured during receiving.
Totals and line extensions come from the preview API, never floating-point browser
money calculations.

PO detail uses the same item SKU and name display, header information and totals, plus
Summary/Receiving item views, readable receipt records, communication history and
close/reopen controls. Legacy approval flags cannot expose approval actions on a PO;
approvals on other document types remain supported. Tables scroll within their
container on small screens while the header/summary panels stack.


### Purchase-order safe editing (step 5)

Partially received POs expose Edit. The form preserves line IDs and submits the
loaded edit token. Received/closed line item, rate, vendor SKU and tracking controls
are disabled, as is removal; quantities cannot fall below received units. Closed
line quantities are locked. Vendor, currency, tax and shipping lock after receipts.
Dates, payment terms, receiving defaults, memo and outstanding lines remain editable.
A stale save displays the API conflict, retains unsaved form values and links to
the latest PO for review. Fully received and closed POs remain read-only.


## Flat product catalog

Variation pages, navigation, product options, variant attributes and transaction
variant selectors have been removed. Each product is selected directly by its SKU.
Former variants use the ordinary product pages and keep their existing identities.
Warehouse stock, replenishment links, barcode lookup, purchase orders, orders,
transfers, counts and reference links all use `/products/{id}`. The receiving tracking
controls remain available. The proxy rejects retired variation paths. PO safe-edit
and receipt protections continue to apply.


## Purchase-order item entry (item plan steps 1–4)

The five columns are Item, Quantity, Rate, calculated Amount, and read-only Vendor
SKU. SKU is shown in the Item box with the name beneath it. The searchable Item
combobox supports SKU/name/selected-vendor-SKU matching, a 200 ms debounce, paged
results, keyboard selection, retry, and empty states. It has no item-creation action.
Results and batch item details come from `/purchase-orders/items`; the entire catalog
is never downloaded. The popup is positioned outside the table's scrolling container
so it remains visible on narrow screens.

New selections default to matching-currency vendor catalog cost, otherwise product
cost. Vendor changes refresh vendor SKUs and automatic rates; manually edited rates
are preserved. Rates loaded from existing saved POs are protected as existing prices.
Received/closed line identities, pricing and vendor SKUs remain locked. Late lookup
responses cannot overwrite newer selections or manual rate edits. Save waits for
vendor-context item details to finish loading.

Tab/Shift+Tab move through Item, Quantity, Rate. Arrow keys navigate results;
Enter (or Tab) selects a highlighted result. Enter with no highlighted result
validates/commits the row in the form, then focuses the next empty Item box. It does
not submit or persist the PO. PageUp/PageDown navigate result pages; Escape dismisses
the popup. Alt+Delete removes an editable row; mouse removal remains available.
Invalid rows keep their values and focus the invalid field. Composition input does
not commit rows. There is one trailing entry row up to the existing 500-line limit.
Untouched empty rows are omitted from previews and saves; partial rows must be
completed or removed. Save includes a valid active row even if Enter was not pressed.
Amounts continue to come from the backend decimal preview API.
