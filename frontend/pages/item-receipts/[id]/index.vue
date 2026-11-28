<script setup lang="ts">
import { displayDecimal } from '~/shared/decimal'
import type { InventoryRecord } from '~/shared/inventory'
import { display, errorMessage } from '~/utils/inventory'
const route = useRoute(),
    api = useInventoryApi()
if (!/^\d+$/.test(String(route.params.id))) throw createError({ statusCode: 404, statusMessage: 'Receipt not found.' })
const {
    data: receipt,
    error,
    refresh,
} = await useAsyncData(
    `item-receipt-${route.params.id}`,
    async () => (await api.get('item-receipts', String(route.params.id))).data,
)
const editing = ref(false),
    busy = ref(false),
    saveError = ref(''),
    needsReload = ref(false)
const rows = ref<InventoryRecord[]>([]),
    confirmation = ref<HTMLDialogElement>()
const over = computed(() =>
    rows.value.filter(
        (line) => Number(line.quantity_to_receive) > Number(line.po_quantity) - Number(line.other_received_quantity),
    ),
)
let requestId = '',
    requestBody = ''
function edit() {
    rows.value = (receipt.value?.items || []).map((line) => ({ ...line, id: Number(line.id) }))
    editing.value = true
    saveError.value = ''
    needsReload.value = false
    requestId = ''
    requestBody = ''
}
function cancel() {
    confirmation.value?.close()
    editing.value = false
    saveError.value = ''
}
async function reload() {
    await refresh()
    if (!error.value && receipt.value) edit()
}
async function save(confirmed = false) {
    if (busy.value || needsReload.value || !receipt.value) return
    saveError.value = ''
    const items = rows.value.map((line) => ({ id: line.id, quantity_to_receive: Number(line.quantity_to_receive) }))
    if (
        items.some(
            (line) =>
                !Number.isSafeInteger(line.quantity_to_receive) ||
                line.quantity_to_receive < 0 ||
                line.quantity_to_receive > 1000000000,
        )
    ) {
        saveError.value = 'Enter nonnegative whole quantities.'
        return
    }
    if (!confirmed && (over.value.length || !items.some((line) => line.quantity_to_receive > 0))) {
        confirmation.value?.showModal()
        return
    }
    confirmation.value?.close()
    const body = {
        items,
        edit_token: receipt.value.edit_token,
        confirm_over_receipt: confirmed && over.value.length > 0,
    }
    const serialized = JSON.stringify(body)
    if (serialized !== requestBody || !requestId) {
        requestId = crypto.randomUUID()
        requestBody = serialized
    }
    busy.value = true
    try {
        const result = await api.request(`item-receipts/${receipt.value.id}`, {
            method: 'PATCH',
            body: { ...body, request_id: requestId },
        })
        receipt.value = result.data
        editing.value = false
        await refreshNuxtData([`detail-purchase-orders-${receipt.value.purchase_order_id}`, 'list-purchase-orders'])
    } catch (cause: any) {
        saveError.value = errorMessage(cause)
        needsReload.value = (cause?.statusCode || cause?.status || cause?.response?.status) === 409
    } finally {
        busy.value = false
    }
}
onBeforeUnmount(() => confirmation.value?.close())
useHead({ title: computed(() => `${receipt.value?.number || 'Item receipt'} · Brickventory`) })
</script>
<template>
    <div>
        <NuxtLink class="back-link" to="/item-receipts">← Back to item receipts</NuxtLink>
        <p v-if="error" class="error" role="alert">
            {{ errorMessage(error) }} <button @click="refresh()">Retry</button>
        </p>
        <template v-if="receipt">
            <header class="page-header">
                <div>
                    <p class="eyebrow">Item receipt · {{ receipt.status === 'voided' ? 'Voided' : 'Posted' }}</p>
                    <h1>{{ receipt.number }}</h1>
                </div>
                <div class="actions">
                    <button v-if="!editing && receipt.can_edit" @click="edit">Edit item receipt</button>
                    <NuxtLink class="button" :to="`/purchase-orders/${receipt.purchase_order_id}`"
                        >View purchase order</NuxtLink
                    >
                </div>
            </header>
            <section class="panel detail-section">
                <dl class="details-grid">
                    <div>
                        <dt>Purchase order</dt>
                        <dd>
                            <NuxtLink :to="`/purchase-orders/${receipt.purchase_order_id}`">{{
                                receipt.purchase_order_number
                            }}</NuxtLink>
                        </dd>
                    </div>
                    <div>
                        <dt>Vendor</dt>
                        <dd>{{ receipt.supplier }}</dd>
                    </div>
                    <div>
                        <dt>Vendor #</dt>
                        <dd>{{ receipt.vendor_number }}</dd>
                    </div>
                    <div>
                        <dt>Location</dt>
                        <dd>{{ receipt.warehouse || '—' }}</dd>
                    </div>
                    <div>
                        <dt>Receipt date</dt>
                        <dd>{{ display(receipt.received_date, 'received_date') }}</dd>
                    </div>
                    <div>
                        <dt>Reference</dt>
                        <dd>{{ receipt.reference || '—' }}</dd>
                    </div>
                    <div>
                        <dt>Total received</dt>
                        <dd>{{ receipt.total_quantity }}</dd>
                    </div>
                </dl>
                <p v-if="receipt.notes">{{ receipt.notes }}</p>
                <p v-if="receipt.legacy" class="muted">
                    Imported from existing receipt history. Item identities reflect the purchase order at migration;
                    historical costs may be unavailable.
                </p>
                <p v-if="receipt.over_receipt_confirmed">Over-receipt explicitly confirmed when posted.</p>
            </section>
            <section class="panel detail-section">
                <h2>{{ editing ? 'Edit received items' : 'Received items' }}</h2>
                <p v-if="editing" class="muted">
                    Change quantities or remove rows. Saving adjusts location stock and the PO received quantities.
                    Enter 0 to remove a row.
                </p>
                <form @submit.prevent="save(false)">
                    <fieldset :disabled="busy || needsReload" style="border: 0; padding: 0; min-width: 0">
                        <div class="table-viewport">
                            <table>
                                <thead>
                                    <tr>
                                        <th>PO line</th>
                                        <th>SKU</th>
                                        <th>Product</th>
                                        <th>Quantity received</th>
                                        <th>Unit cost</th>
                                        <th v-if="editing"><span class="sr-only">Remove row</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="(line, index) in editing ? rows : receipt.items" :key="index">
                                        <td>{{ line.id }}</td>
                                        <td>{{ line.sku || '—' }}</td>
                                        <td>{{ line.name || '—' }}</td>
                                        <td>
                                            <template v-if="editing"
                                                ><label class="sr-only" :for="`receipt-edit-quantity-${line.id}`"
                                                    >Received quantity for line {{ line.id }}</label
                                                ><input
                                                    :id="`receipt-edit-quantity-${line.id}`"
                                                    v-model.number="line.quantity_to_receive"
                                                    type="number"
                                                    min="0"
                                                    max="1000000000"
                                                    step="1"
                                                    required /></template
                                            ><span v-else>{{ line.quantity_to_receive }}</span>
                                        </td>
                                        <td>{{ displayDecimal(line.unit_cost ?? '—') }} {{ receipt.currency }}</td>
                                        <td v-if="editing">
                                            <button
                                                type="button"
                                                :aria-label="`Remove receipt line ${line.id}`"
                                                @click="rows = rows.filter((row) => row.id !== line.id)"
                                            >
                                                Remove
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </fieldset>
                    <p v-if="editing && !rows.length">No items remain. Saving will void this receipt.</p>
                    <p v-if="saveError" class="error" role="alert">{{ saveError }}</p>
                    <footer v-if="editing" class="form-footer">
                        <button type="button" :disabled="busy" @click="cancel">Cancel</button
                        ><button v-if="needsReload" type="button" :disabled="busy" @click="reload">
                            Reload latest receipt</button
                        ><button type="submit" class="primary" :disabled="busy || needsReload">
                            {{ busy ? 'Saving…' : 'Save receipt changes' }}
                        </button>
                    </footer>
                </form>
            </section>
            <details v-if="receipt.history?.length" class="panel detail-section">
                <summary>Correction history ({{ receipt.history.length }})</summary>
                <p v-for="(entry, index) in receipt.history" :key="index">
                    {{ display(entry.created_at, 'created_at') }} ·
                    {{ entry.before.reduce((sum: number, line: any) => sum + line.quantity_to_receive, 0) }} →
                    {{ entry.after.reduce((sum: number, line: any) => sum + line.quantity_to_receive, 0) }} units ·
                    {{ entry.movement_ids.length }} stock adjustments
                </p>
            </details>
            <ClientOnly
                ><Teleport to="body"
                    ><dialog
                        ref="confirmation"
                        class="action-dialog"
                        aria-labelledby="receipt-correction-title"
                        @cancel.prevent="confirmation?.close()"
                    >
                        <h2 id="receipt-correction-title">Confirm receipt correction</h2>
                        <template v-if="over.length"
                            ><p>These quantities exceed the purchase order. Saving adds the excess units to stock.</p>
                            <ul>
                                <li v-for="line in over" :key="line.id">
                                    {{ line.sku }} · {{ line.quantity_to_receive }} on this receipt;
                                    {{ Math.max(0, line.po_quantity - line.other_received_quantity) }} remaining for
                                    this receipt.
                                </li>
                            </ul></template
                        >
                        <p v-else>
                            All receipt rows will be removed. This will void the receipt, reverse its available stock,
                            and reopen the PO quantities.
                        </p>
                        <footer class="form-footer">
                            <button type="button" @click="confirmation?.close()">Review quantities</button
                            ><button type="button" class="primary" @click="save(true)">
                                Confirm and save correction
                            </button>
                        </footer>
                    </dialog></Teleport
                ></ClientOnly
            >
        </template>
    </div>
</template>
