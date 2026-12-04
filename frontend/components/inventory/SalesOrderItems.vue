<script setup lang="ts">
import type { InventoryLine } from '~/shared/inventory'
import type { PurchaseOrderItem, PurchaseOrderItemResult } from '~/shared/purchaseOrders'
import { emptyPurchaseOrderLine, purchaseOrderLines } from '~/shared/purchaseOrders'
import { displayDecimal, normalizeDecimal, decimalProduct } from '~/shared/decimal'
import PurchaseOrderItemSelect from './PurchaseOrderItemSelect.vue'
import InventoryMoneyInput from './InventoryMoneyInput.vue'
import PurchaseOrderPasteDialog from './PurchaseOrderPasteDialog.vue'
import { appendPurchaseOrderPaste, type PurchaseOrderPasteResult } from '~/shared/purchaseOrderPaste'
import { errorMessage } from '~/utils/inventory'
const props = defineProps<{ modelValue: InventoryLine[]; locationId?: number; disabled?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [InventoryLine[]] }>()
const api = useInventoryApi(),
    error = ref('')
const availability = ref<Record<number, number>>({})
const selectedIds = computed(() => [...new Set(props.modelValue.map((line) => Number(line.product_id)).filter(Boolean))])
watch(
    () => [props.locationId, selectedIds.value.join(',')] as const,
    async ([locationId], _, onCleanup) => {
        let stale = false
        onCleanup(() => { stale = true })
        availability.value = {}
        if (!locationId || !selectedIds.value.length) return
        const ids = selectedIds.value
        try {
            const results = await Promise.all(Array.from({ length: Math.ceil(ids.length / 500) }, (_, index) =>
                api.request<{ data: { id: number; quantityAvailable: number }[] }>('orders/items', {
                    query: { stock_location_id: locationId, ids: ids.slice(index * 500, (index + 1) * 500).join(',') },
                }),
            ))
            if (!stale) availability.value = Object.fromEntries(results.flatMap(({ data }) =>
                data.map((item) => [item.id, item.quantityAvailable]),
            ))
        } catch (cause) {
            if (!stale) error.value = errorMessage(cause)
        }
    },
    { immediate: true },
)
let nextKey = props.modelValue.reduce((max, line) => Math.max(max, Number(line._entryKey) || 0), 0) + 1
const pasteOpen = ref(false),
    message = ref('')
function closePaste() {
    pasteOpen.value = false
    nextTick(() => document.getElementById('sales-paste-open')?.focus())
}
function appendPasted(results: PurchaseOrderPasteResult[]) {
    try {
        const rows = appendPurchaseOrderPaste(props.modelValue, results, nextKey)
        nextKey += results.length + 1
        emit('update:modelValue', rows)
        message.value = `${results.length} pasted lines appended. Save to persist changes.`
        error.value = ''
        pasteOpen.value = false
        focus(rows.length - 1)
    } catch (e) {
        error.value = errorMessage(e)
        closePaste()
    }
}
const locked = (l: InventoryLine) =>
    Number(l.picked_quantity || 0) > 0 || Number(l.shipped_quantity || 0) > 0 || !!l.closed
function change(index: number, data: Partial<InventoryLine>) {
    emit(
        'update:modelValue',
        props.modelValue.map((l, i) => (i === index ? { ...l, ...data, _entryTouched: true } : l)),
    )
}
function choose(index: number, item: PurchaseOrderItem) {
    change(index, {
        product_id: item.id,
        sku: item.sku,
        name: item.name,
        unit_price: item.default_rate,
    })
}
function ensure(rows: InventoryLine[]) {
    return rows.some((l) => l._entryDraft && !l._entryTouched) ? rows : [...rows, emptyPurchaseOrderLine(nextKey++)]
}
function focus(index: number) {
    nextTick(() => document.getElementById(`sales-item-${index}`)?.focus())
}
function add() {
    const rows = ensure(props.modelValue)
    emit('update:modelValue', rows)
    focus(rows.findIndex((l) => l._entryDraft && !l._entryTouched))
}
function commit(index: number) {
    const l = props.modelValue[index]!
    error.value = ''
    try {
        if (
            !l.product_id ||
            !Number.isInteger(l.quantity) ||
            l.quantity < Math.max(1, l.picked_quantity || 0, l.shipped_quantity || 0)
        )
            throw new Error('Select an item and enter a whole quantity that covers units already in fulfillment.')
        const rate = normalizeDecimal(l.unit_price)
        const rows = ensure(
            props.modelValue.map((row, i) => (i === index ? { ...row, unit_price: rate, _entryDraft: false } : row)),
        )
        emit('update:modelValue', rows)
        focus(rows.findIndex((row) => row._entryDraft && !row._entryTouched))
    } catch (e) {
        error.value = errorMessage(e)
    }
}
function key(event: KeyboardEvent, index: number) {
    if (event.defaultPrevented || event.isComposing || (event.target as HTMLElement).closest('button,select,textarea'))
        return
    event.preventDefault()
    commit(index)
}
function remove(index: number) {
    if (locked(props.modelValue[index]!)) return
    emit('update:modelValue', ensure(props.modelValue.filter((_, i) => i !== index)))
}
function amount(l: InventoryLine) {
    try {
        return displayDecimal(decimalProduct(l.unit_price || '0', l.quantity))
    } catch {
        return '—'
    }
}
onMounted(async () => {
    emit('update:modelValue', ensure(props.modelValue))
    const ids = [...new Set(props.modelValue.map((l) => Number(l.product_id)).filter(Boolean))]
    for (let offset = 0; offset < ids.length; offset += 500) {
        try {
            const result = await api.request<PurchaseOrderItemResult>('orders/items', {
                query: { ids: ids.slice(offset, offset + 500).join(',') },
            })
            const found = new Map(result.data.map((p) => [p.id, p]))
            emit(
                'update:modelValue',
                props.modelValue.map((l) => {
                    const p = found.get(Number(l.product_id))
                    return p ? { ...l, sku: l.sku || p.sku, name: l.name || p.name } : l
                }),
            )
        } catch (e) {
            error.value = errorMessage(e)
        }
    }
})
</script>
<template>
    <section class="po-items">
        <header class="section-header">
            <h2>Items</h2>
            <button id="sales-paste-open" type="button" :disabled="disabled" @click="pasteOpen = true">
                Paste items
            </button>
            <button type="button" :disabled="disabled" @click="add">+ Add line</button>
        </header>
        <p class="muted">
            Tab through Item, Quantity and Rate. Press Enter to finish the line and start the next.
            Lines with fulfillment activity retain their item.
        </p>
        <div class="table-viewport">
            <table>
                <thead>
                    <tr>
                        <th>Item / SKU</th>
                        <th>Name</th>
                        <th>Available at location</th>
                        <th>Quantity</th>
                        <th>Committed</th>
                        <th>Backordered</th>
                        <th>Fulfilled</th>
                        <th>Rate</th>
                        <th>Amount</th>
                        <th>Details</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="(line, index) in modelValue"
                        :key="line._entryKey ?? line.id ?? index"
                        @keydown.enter="key($event, index)"
                    >
                        <td>
                            <label class="sr-only" :for="`sales-item-${index}`">Item for line {{ index + 1 }}</label
                            ><PurchaseOrderItemSelect
                                :id="`sales-item-${index}`"
                                lookup-path="orders/items"
                                :model-value="line.product_id"
                                :sku="line.sku"
                                :required="!line._entryDraft || !!line._entryTouched"
                                :disabled="disabled || locked(line)"
                                @query="change(index, { product_id: '', sku: '', name: '', committed_quantity: 0, backordered_quantity: 0 })"
                                @select="choose(index, $event)"
                            />
                        </td>
                        <td>{{ line.name || '—' }}</td>
                        <td>{{ availability[Number(line.product_id)] ?? '—' }}</td>
                        <td>
                            <label class="sr-only" :for="`sales-quantity-${index}`"
                                >Quantity for line {{ index + 1 }}</label
                            ><input
                                :id="`sales-quantity-${index}`"
                                :value="line.quantity"
                                type="number"
                                step="1"
                                :min="Math.max(1, line.picked_quantity || 0, line.shipped_quantity || 0)"
                                max="1000000000"
                                :required="!line._entryDraft || !!line._entryTouched"
                                :disabled="disabled || !!line.closed"
                                @input="change(index, { quantity: Number(($event.target as HTMLInputElement).value) })"
                            />
                        </td>
                        <td>{{ line.committed_quantity ?? 0 }}</td>
                        <td>{{ line.backordered_quantity ?? 0 }}</td>
                        <td>{{ line.shipped_quantity || 0 }}</td>
                        <td>
                            <label class="sr-only" :for="`sales-rate-${index}`">Rate for line {{ index + 1 }}</label
                            ><InventoryMoneyInput
                                :id="`sales-rate-${index}`"
                                :model-value="line.unit_price"
                                :required="!line._entryDraft || !!line._entryTouched"
                                :disabled="disabled || !!line.closed"
                                @update:model-value="change(index, { unit_price: $event })"
                            />
                        </td>
                        <td>{{ amount(line) }}</td>
                        <td>
                            <details>
                                <summary>Tax and discount</summary>
                                <fieldset :disabled="disabled || locked(line)">
                                    <label
                                        >Line tax<InventoryMoneyInput
                                            :model-value="line.tax || '0'"
                                            @update:model-value="change(index, { tax: $event })" /></label
                                    ><label
                                        >Discount type<select
                                            :value="line.discount_type || 'fixed'"
                                            @change="
                                                change(index, {
                                                    discount_type: ($event.target as HTMLSelectElement).value,
                                                })
                                            "
                                        >
                                            <option value="fixed">Fixed</option>
                                            <option value="percent">Percent</option>
                                        </select></label
                                    ><label
                                        >Discount<InventoryMoneyInput
                                            :model-value="line.discount_value || '0'"
                                            @update:model-value="change(index, { discount_value: $event })" /></label>
                                </fieldset>
                            </details>
                        </td>
                        <td>
                            <button
                                type="button"
                                :disabled="disabled || locked(line)"
                                :aria-label="`Remove order line ${index + 1}`"
                                @click="remove(index)"
                            >
                                Remove
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-if="error" class="error" role="alert">{{ error }}</p>
        <p class="muted">
            {{ purchaseOrderLines(modelValue).length }} item lines. Save the sales order to persist changes.
        </p>
        <p v-if="message" role="status">{{ message }}</p>
        <PurchaseOrderPasteDialog v-if="pasteOpen" resource="orders" @close="closePaste" @append="appendPasted" />
    </section>
</template>
