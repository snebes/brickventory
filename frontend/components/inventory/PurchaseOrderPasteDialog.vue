<script setup lang="ts">
import InventoryMoneyInput from './InventoryMoneyInput.vue'
import PurchaseOrderItemSelect from './PurchaseOrderItemSelect.vue'
import type { PurchaseOrderItem } from '~/shared/purchaseOrders'
import {
    parsePurchaseOrderPaste,
    purchaseOrderPasteText,
    type PurchaseOrderPasteRow,
    type PurchaseOrderPasteResult,
    type PurchaseOrderPasteValidation,
} from '~/shared/purchaseOrderPaste'
import { errorMessage } from '~/utils/inventory'
const props = withDefaults(
    defineProps<{ supplierId?: number | string; currency?: string; resource?: 'purchase-orders' | 'orders' }>(),
    { resource: 'purchase-orders' },
)
const salesOrder = computed(() => props.resource === 'orders'),
    rateLabel = computed(() => (salesOrder.value ? 'Unit price' : 'Rate')),
    orderLabel = computed(() => (salesOrder.value ? 'sales order' : 'purchase order'))
const emit = defineEmits<{ close: []; append: [PurchaseOrderPasteResult[]] }>()
const api = useInventoryApi()
const dialog = ref<HTMLDialogElement>(),
    sourceInput = ref<HTMLTextAreaElement>()
const source = ref(''),
    rows = ref<PurchaseOrderPasteRow[]>([]),
    results = ref<PurchaseOrderPasteResult[]>([])
const stage = ref<'paste' | 'review'>('paste'),
    busy = ref(false),
    dirty = ref(true),
    appending = ref(false),
    error = ref('')
let generation = 0
const canAppend = computed(
    () =>
        !busy.value &&
        !appending.value &&
        !dirty.value &&
        rows.value.length > 0 &&
        results.value.length === rows.value.length &&
        results.value.every((row) => row.valid),
)
function invalidate() {
    ++generation
    busy.value = false
    dirty.value = true
    results.value = []
    error.value = ''
}
function change(index: number, changes: Partial<PurchaseOrderPasteRow>) {
    rows.value = rows.value.map((row, i) => (i === index ? { ...row, ...changes } : row))
    invalidate()
}
function select(index: number, item: PurchaseOrderItem) {
    change(index, { item: item.sku, product_id: item.id })
}
function remove(index: number) {
    rows.value = rows.value.filter((_, i) => i !== index)
    invalidate()
}
function back() {
    source.value = purchaseOrderPasteText(rows.value, rateLabel.value)
    invalidate()
    stage.value = 'paste'
    nextTick(() => sourceInput.value?.focus())
}
async function validate() {
    const current = ++generation
    error.value = ''
    dirty.value = true
    results.value = []
    try {
        if (stage.value === 'paste') {
            rows.value = parsePurchaseOrderPaste(source.value, rateLabel.value)
            results.value = []
            dirty.value = true
            stage.value = 'review'
        }
        if (!rows.value.length) throw new Error('Keep at least one row to append.')
        busy.value = true
        const result = await api.request<PurchaseOrderPasteValidation>(`${props.resource}/items/validate`, {
            method: 'POST',
            body: {
                rows: rows.value.map(({ item, quantity, rate, product_id }) => ({
                    item,
                    quantity,
                    rate,
                    ...(product_id ? { product_id } : {}),
                })),
                supplier_id: !salesOrder.value ? props.supplierId || undefined : undefined,
                currency: /^[A-Z]{3}$/.test(props.currency || '') ? props.currency : undefined,
            },
        })
        if (current !== generation) return
        results.value = result.data
        rows.value = rows.value.map((row, index) => ({
            ...row,
            ...(result.data[index]?.item ? { product_id: result.data[index]!.item!.id } : {}),
        }))
        dirty.value = false
        await nextTick()
        if (current !== generation) return
        const first = result.data.findIndex((row) => !row.valid)
        if (first >= 0) {
            const field = result.data[first]!.errors.item
                ? 'item'
                : result.data[first]!.errors.quantity
                  ? 'quantity'
                  : 'rate'
            document.getElementById(`paste-${field}-${first}`)?.focus()
        }
    } catch (cause) {
        if (current === generation) error.value = errorMessage(cause)
    } finally {
        if (current === generation) busy.value = false
    }
}
function append() {
    if (!canAppend.value) return
    appending.value = true
    emit('append', results.value)
}
function close() {
    ++generation
    dialog.value?.close()
    emit('close')
}
watch(() => [props.supplierId, props.currency], invalidate)
onMounted(async () => {
    await nextTick()
    dialog.value?.showModal()
    sourceInput.value?.focus()
})
onBeforeUnmount(() => {
    ++generation
    dialog.value?.close()
})
</script>
<template>
    <ClientOnly
        ><Teleport to="body">
            <dialog
                ref="dialog"
                class="action-dialog po-paste-dialog"
                aria-labelledby="po-paste-title"
                @cancel.prevent="close"
            >
                <form :aria-busy="busy" @submit.prevent="validate">
                    <header class="section-header">
                        <div>
                            <p class="eyebrow">{{ salesOrder ? 'Sales order' : 'Purchase order' }}</p>
                            <h2 id="po-paste-title">{{ stage === 'paste' ? 'Paste items' : 'Review pasted items' }}</h2>
                        </div>
                        <button type="button" aria-label="Close pasted items" @click="close">×</button>
                    </header>
                    <template v-if="stage === 'paste'">
                        <p>
                            Copy three columns from Excel or paste CSV: <strong>Item, Quantity, {{ rateLabel }}</strong
                            >.
                            {{
                                salesOrder
                                    ? 'Item can be the product SKU, LEGO element ID, or exact name.'
                                    : 'Item can be the product SKU, LEGO element ID, or the selected vendor’s SKU.'
                            }}
                            An Item, Quantity, {{ rateLabel }} header is optional.
                        </p>
                        <p class="muted">
                            {{ salesOrder ? 'Unit prices' : 'Rates' }} accept up to 10 decimals, round to 4, and display
                            2. Existing lines stay unchanged.
                        </p>
                        <label for="po-paste-source">Items from Excel or CSV</label>
                        <textarea
                            id="po-paste-source"
                            ref="sourceInput"
                            v-model="source"
                            rows="10"
                            :disabled="busy"
                            :placeholder="`Item\tQuantity\t${rateLabel}\nBRICK-RED\t10\t0.75`"
                            spellcheck="false"
                        />
                    </template>
                    <template v-else>
                        <p>
                            Check the matched items, quantities and rates. Correct or remove any row, then validate
                            again before appending. Each row becomes a separate {{ orderLabel }} line.
                        </p>
                        <p v-if="!salesOrder && !supplierId" class="muted">
                            No vendor is selected. Use product SKUs or LEGO element IDs. Select a vendor to match vendor SKUs.
                        </p>
                        <div class="table-viewport">
                            <table class="po-paste-table">
                                <thead>
                                    <tr>
                                        <th>Source row</th>
                                        <th>Item</th>
                                        <th>Quantity</th>
                                        <th>{{ rateLabel }}</th>
                                        <th>Matched item</th>
                                        <th>Validation</th>
                                        <th><span class="sr-only">Actions</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="(row, index) in rows"
                                        :key="row.sourceRow"
                                        :class="{ 'po-paste-invalid': results[index] && !results[index]!.valid }"
                                    >
                                        <td>{{ row.sourceRow }}</td>
                                        <td>
                                            <label class="sr-only" :for="`paste-item-${index}`"
                                                >Item in pasted row {{ row.sourceRow }}</label
                                            >
                                            <PurchaseOrderItemSelect
                                                :id="`paste-item-${index}`"
                                                :model-value="row.product_id || ''"
                                                :sku="row.item"
                                                :lookup-path="`${resource}/items`"
                                                :supplier-id="supplierId"
                                                :currency="currency"
                                                :disabled="busy"
                                                :popup-target="dialog"
                                                :invalid="!!results[index]?.errors.item"
                                                :describedby="
                                                    results[index]?.errors.item ? `paste-errors-${index}` : undefined
                                                "
                                                @query="change(index, { item: $event, product_id: undefined })"
                                                @select="select(index, $event)"
                                            />
                                        </td>
                                        <td>
                                            <label class="sr-only" :for="`paste-quantity-${index}`"
                                                >Quantity in pasted row {{ row.sourceRow }}</label
                                            >
                                            <input
                                                :id="`paste-quantity-${index}`"
                                                :aria-invalid="!!results[index]?.errors.quantity || undefined"
                                                :aria-describedby="
                                                    results[index]?.errors.quantity
                                                        ? `paste-errors-${index}`
                                                        : undefined
                                                "
                                                :value="row.quantity"
                                                :disabled="busy"
                                                inputmode="numeric"
                                                maxlength="100"
                                                @input="
                                                    change(index, {
                                                        quantity: ($event.target as HTMLInputElement).value,
                                                    })
                                                "
                                            />
                                        </td>
                                        <td>
                                            <label class="sr-only" :for="`paste-rate-${index}`"
                                                >{{ rateLabel }} in pasted row {{ row.sourceRow }}</label
                                            >
                                            <InventoryMoneyInput
                                                :id="`paste-rate-${index}`"
                                                :aria-invalid="!!results[index]?.errors.rate || undefined"
                                                :aria-describedby="
                                                    results[index]?.errors.rate ? `paste-errors-${index}` : undefined
                                                "
                                                :model-value="row.rate"
                                                :disabled="busy"
                                                inputmode="decimal"
                                                maxlength="100"
                                                @update:model-value="change(index, { rate: $event })"
                                            />
                                        </td>
                                        <td>
                                            <template v-if="results[index]?.item"
                                                ><strong>{{ results[index]!.item!.sku }}</strong
                                                ><small>{{ results[index]!.item!.name }}</small
                                                ><small v-if="!salesOrder"
                                                    >Vendor SKU: {{ results[index]!.item!.supplier_sku || '—' }}</small
                                                ></template
                                            ><span v-else>—</span>
                                        </td>
                                        <td>
                                            <span v-if="results[index]?.valid">Ready</span>
                                            <ul
                                                v-else-if="results[index]"
                                                class="po-paste-errors"
                                                :id="`paste-errors-${index}`"
                                            >
                                                <li v-for="(message, field) in results[index]!.errors" :key="field">
                                                    {{ message }}
                                                </li>
                                            </ul>
                                            <span v-else>Needs validation</span>
                                        </td>
                                        <td>
                                            <button
                                                type="button"
                                                :disabled="busy"
                                                :aria-label="`Remove pasted row ${row.sourceRow}`"
                                                @click="remove(index)"
                                            >
                                                ×
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <p v-if="dirty" class="muted" role="status">Validate the current data before appending.</p>
                        <p v-else-if="results.every((row) => row.valid) && rows.length" role="status">
                            All {{ rows.length }} rows are ready to append.
                        </p>
                        <p v-else role="status">
                            Some rows need correction. Nothing has been added to the {{ orderLabel }}.
                        </p>
                    </template>
                    <p v-if="error" class="error" role="alert">{{ error }}</p>
                    <footer class="form-footer">
                        <button type="button" @click="close">Cancel</button>
                        <button v-if="stage === 'review'" type="button" :disabled="busy" @click="back">
                            Back to paste
                        </button>
                        <button
                            type="submit"
                            :disabled="busy || (stage === 'review' && !rows.length)"
                            :class="{ primary: stage === 'paste' }"
                        >
                            {{ busy ? 'Validating…' : stage === 'paste' ? 'Validate items' : 'Validate corrections' }}
                        </button>
                        <button
                            v-if="stage === 'review'"
                            type="button"
                            class="primary"
                            :disabled="!canAppend"
                            @click="append"
                        >
                            Append {{ rows.length }} {{ rows.length === 1 ? 'item' : 'items' }}
                        </button>
                    </footer>
                </form>
            </dialog>
        </Teleport></ClientOnly
    >
</template>
