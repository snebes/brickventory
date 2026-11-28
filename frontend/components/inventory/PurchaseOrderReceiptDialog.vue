<script setup lang="ts">
import type { InventoryRecord } from '~/shared/inventory'
import { errorMessage } from '~/utils/inventory'
interface ReceiptLine {
    id: number
    sku: string
    name: string
    ordered_quantity: number
    received_quantity: number
    remaining_quantity: number
    quantity_to_receive: number
}
interface ReceiptDraft {
    purchase_order_number: string
    vendor_number: string
    supplier: string
    edit_token: string
    received_date: string
    warehouse_id: number
    warehouse: string
    items: ReceiptLine[]
}
const props = defineProps<{ purchaseOrderId: number }>()
const emit = defineEmits<{ close: []; saved: [InventoryRecord] }>()
const api = useInventoryApi()
const dialog = ref<HTMLDialogElement>(),
    draft = ref<ReceiptDraft>(),
    busy = ref(false),
    loading = ref(false),
    error = ref('')
const reference = ref(''),
    notes = ref(''),
    confirming = ref(false),
    stale = ref(false)
let requestId = '',
    requestBody = ''
const overReceipts = computed(
    () => draft.value?.items.filter((line) => Number(line.quantity_to_receive) > line.remaining_quantity) || [],
)
async function load() {
    loading.value = true
    error.value = ''
    confirming.value = false
    try {
        draft.value = (
            await api.request<{ data: ReceiptDraft }>(`purchase-orders/${props.purchaseOrderId}/receipt-draft`)
        ).data
        stale.value = false
        requestId = ''
        requestBody = ''
    } catch (cause) {
        error.value = errorMessage(cause)
    } finally {
        loading.value = false
    }
}
function close() {
    if (busy.value) return
    dialog.value?.close()
    emit('close')
}
function submit() {
    if (overReceipts.value.length) {
        confirming.value = true
        nextTick(() => document.getElementById('over-receipt-review')?.focus())
    } else save(false)
}
async function save(confirmOverReceipt: boolean) {
    if (!draft.value || busy.value || stale.value) return
    confirming.value = false
    error.value = ''
    try {
        const selected = draft.value.items.filter((line) => Number(line.quantity_to_receive) > 0)
        if (!selected.length) throw new Error('Enter a quantity greater than zero on at least one line.')
        for (const line of draft.value.items) {
            if (
                !Number.isSafeInteger(Number(line.quantity_to_receive)) ||
                Number(line.quantity_to_receive) < 0 ||
                Number(line.quantity_to_receive) > 1000000000
            )
                throw new Error(`Enter a nonnegative whole quantity for ${line.sku}.`)
        }
        const body = {
            edit_token: draft.value.edit_token,
            received_date: draft.value.received_date,
            reference: reference.value,
            notes: notes.value,
            confirm_over_receipt: confirmOverReceipt,
            items: selected.map((line) => ({
                id: line.id,
                quantity_to_receive: Number(line.quantity_to_receive),
            })),
        }
        // An unchanged retry uses the same ID, so a lost response cannot post stock twice.
        const serialized = JSON.stringify(body)
        if (requestBody !== serialized || !requestId) {
            requestId = crypto.randomUUID()
            requestBody = serialized
        }
        busy.value = true
        const result = await api.request(`purchase-orders/${props.purchaseOrderId}/item-receipts`, {
            method: 'POST',
            body: { ...body, request_id: requestId },
        })
        emit('saved', result.data)
    } catch (cause: any) {
        error.value = errorMessage(cause)
        if ((cause?.statusCode || cause?.status || cause?.response?.status) === 409) stale.value = true
    } finally {
        busy.value = false
    }
}
onMounted(async () => {
    await nextTick()
    dialog.value?.showModal()
    await load()
})
onBeforeUnmount(() => dialog.value?.close())
</script>
<template>
    <ClientOnly
        ><Teleport to="body">
            <dialog
                ref="dialog"
                class="action-dialog po-receipt-dialog"
                aria-labelledby="po-receipt-title"
                @cancel.prevent="close"
            >
                <form @submit.prevent="submit" :aria-busy="loading || busy">
                    <header class="section-header">
                        <div>
                            <p class="eyebrow">Purchase order {{ draft?.purchase_order_number }}</p>
                            <h2 id="po-receipt-title">Receive items</h2>
                        </div>
                        <button type="button" aria-label="Close item receipt" :disabled="busy" @click="close">×</button>
                    </header>
                    <p v-if="loading" role="status">Loading remaining quantities…</p>
                    <template v-if="draft && !loading">
                        <p>{{ draft.supplier }} · Vendor # {{ draft.vendor_number }}</p>
                        <p><strong>Location:</strong> {{ draft.warehouse }}</p>
                        <p class="muted">
                            Saving creates a separate item receipt and adds stock. Enter 0 to skip a line.
                        </p>
                        <fieldset :disabled="busy || stale || confirming">
                            <div class="form-grid">
                                <div>
                                    <label for="receipt-date">Receipt date *</label
                                    ><input id="receipt-date" v-model="draft.received_date" type="date" required />
                                </div>
                                <div>
                                    <label for="receipt-reference">Reference</label
                                    ><input id="receipt-reference" v-model="reference" maxlength="255" />
                                </div>
                            </div>
                            <div class="table-viewport">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>SKU</th>
                                            <th>Product</th>
                                            <th>Ordered</th>
                                            <th>Previously received</th>
                                            <th>Remaining</th>
                                            <th>Quantity to receive</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="line in draft.items" :key="line.id">
                                            <td>{{ line.sku }}</td>
                                            <td>{{ line.name }}</td>
                                            <td>{{ line.ordered_quantity }}</td>
                                            <td>{{ line.received_quantity }}</td>
                                            <td>{{ line.remaining_quantity }}</td>
                                            <td>
                                                <label class="sr-only" :for="`receipt-quantity-${line.id}`"
                                                    >Quantity to receive for line {{ line.id }}</label
                                                ><input
                                                    :id="`receipt-quantity-${line.id}`"
                                                    v-model.number="line.quantity_to_receive"
                                                    type="number"
                                                    min="0"
                                                    max="1000000000"
                                                    step="1"
                                                    required
                                                /><small v-if="line.quantity_to_receive > line.remaining_quantity"
                                                    >Exceeds remaining by
                                                    {{ line.quantity_to_receive - line.remaining_quantity }}</small
                                                >
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <label for="receipt-notes">Notes</label
                            ><textarea id="receipt-notes" v-model="notes" maxlength="4000" rows="2" />
                        </fieldset>
                        <section
                            v-if="confirming"
                            class="error"
                            role="alertdialog"
                            aria-labelledby="over-receipt-title"
                            aria-describedby="over-receipt-description"
                            tabindex="-1"
                        >
                            <h3 id="over-receipt-title">Confirm over-receipt</h3>
                            <p id="over-receipt-description">
                                This receipt includes more units than ordered. Saving will add all entered units to
                                stock and may complete the purchase order.
                            </p>
                            <ul>
                                <li v-for="line in overReceipts" :key="line.id">
                                    {{ line.sku }} (line {{ line.id }}): {{ line.quantity_to_receive }} to receive;
                                    {{ line.remaining_quantity }} remaining;
                                    {{ line.quantity_to_receive - line.remaining_quantity }} extra.
                                </li>
                            </ul>
                            <button type="button" @click="confirming = false">Review quantities</button
                            ><button type="button" class="primary" @click="save(true)">
                                Confirm and save over-receipt
                            </button>
                        </section>
                    </template>
                    <p v-if="error" class="error" role="alert">{{ error }}</p>
                    <footer class="form-footer">
                        <button type="button" :disabled="busy" @click="close">Cancel</button
                        ><button v-if="error || stale" type="button" :disabled="busy || loading" @click="load">
                            Reload remaining quantities</button
                        ><button
                            v-if="!confirming"
                            type="submit"
                            class="primary"
                            :disabled="loading || busy || stale || !draft?.items.length"
                        >
                            {{ busy ? 'Saving…' : 'Save item receipt' }}
                        </button>
                    </footer>
                </form>
            </dialog>
        </Teleport></ClientOnly
    >
</template>
