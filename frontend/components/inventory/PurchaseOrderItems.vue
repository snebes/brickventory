<script setup lang="ts">
import InventoryMoneyInput from './InventoryMoneyInput.vue'
import { displayDecimal } from '~/shared/decimal'
import PurchaseOrderItemSelect from './PurchaseOrderItemSelect.vue'
import PurchaseOrderPasteDialog from './PurchaseOrderPasteDialog.vue'
import { appendPurchaseOrderPaste, type PurchaseOrderPasteResult } from '~/shared/purchaseOrderPaste'
import type { InventoryLine } from '~/shared/inventory'
import {
    emptyPurchaseOrderLine,
    normalizePurchaseOrderRate,
    purchaseOrderLineError,
    type PurchaseOrderItem,
    type PurchaseOrderItemResult,
} from '~/shared/purchaseOrders'
import { errorMessage } from '~/utils/inventory'
const props = defineProps<{
    modelValue: InventoryLine[]
    readonly?: boolean
    closed?: boolean
    disabled?: boolean
    amounts?: string[]
    currency?: string
    supplierId?: number | string
}>()
const emit = defineEmits<{ 'update:modelValue': [InventoryLine[]]; closeLine: [number]; resolving: [boolean] }>()
const api = useInventoryApi(),
    view = ref('summary'),
    lookupError = ref(''),
    message = ref(''),
    resolving = ref(false)
const rowError = ref<{ key: number | string; message: string }>()
let nextKey = props.modelValue.reduce((maximum, line) => Math.max(maximum, Number(line._entryKey) || 0), 0) + 1,
    generation = 0,
    refreshRates = false
const pasteOpen = ref(false)
function closePaste() {
    pasteOpen.value = false
    nextTick(() => document.getElementById('po-paste-open')?.focus())
}
function appendPasted(results: PurchaseOrderPasteResult[]) {
    try {
        const rows = appendPurchaseOrderPaste(props.modelValue, results, nextKey)
        nextKey += results.length + 1
        emit('update:modelValue', rows)
        message.value = `${results.length} pasted lines appended. Save to persist changes.`
        rowError.value = undefined
        pasteOpen.value = false
        focus(Math.max(0, rows.length - 1))
    } catch (cause) {
        pasteOpen.value = false
        rowError.value = { key: 'paste', message: errorMessage(cause) }
    }
}
const identityLocked = (line: InventoryLine) => Number(line.received_quantity || 0) > 0 || !!line.closed
const required = (line: InventoryLine) => !line._entryDraft || !!line._entryTouched
const rowKey = (line: InventoryLine, index: number) => line._entryKey ?? line.id ?? index
function change(index: number, values: Partial<InventoryLine>) {
    rowError.value = undefined
    message.value = ''
    emit(
        'update:modelValue',
        props.modelValue.map((line, i) => (i === index ? { ...line, ...values, _entryTouched: true } : line)),
    )
}
function query(index: number, text: string) {
    change(index, { product_id: '', sku: '', name: '', supplier_sku: '', _itemQuery: text })
}
function pick(index: number, item: PurchaseOrderItem) {
    const line = props.modelValue[index]!
    const keepRate = line.product_id === item.id && line._manualRate
    change(index, {
        product_id: item.id,
        sku: item.sku,
        name: item.name,
        supplier_sku: item.supplier_sku,
        unit_price: keepRate ? line.unit_price : item.default_rate,
        _manualRate: !!keepRate,
        _itemQuery: '',
    })
}
function focus(index: number, field = 'product') {
    nextTick(() => document.getElementById(`${field}-${index}`)?.focus())
}
function ensureEntry(rows: InventoryLine[]) {
    return rows.some((l) => l._entryDraft && !l._entryTouched) ? rows : [...rows, emptyPurchaseOrderLine(nextKey++)]
}
function add() {
    const rows = ensureEntry(props.modelValue)
    emit('update:modelValue', rows)
    focus(
        Math.max(
            0,
            rows.findIndex((l) => l._entryDraft && !l._entryTouched),
        ),
    )
}
function remove(index: number) {
    if (identityLocked(props.modelValue[index]!)) return
    rowError.value = undefined
    const rows = ensureEntry(props.modelValue.filter((_, i) => i !== index))
    emit('update:modelValue', rows)
    focus(Math.min(index, rows.length - 1))
}
function normalizeRate(index: number) {
    const line = props.modelValue[index]!
    const normalized = normalizePurchaseOrderRate(line.unit_price)
    if (normalized !== line.unit_price) change(index, { unit_price: normalized })
}
function commit(index: number) {
    const line = props.modelValue[index]!
    const invalid = purchaseOrderLineError(line)
    if (invalid) {
        rowError.value = { key: rowKey(line, index), message: `Line ${index + 1}: ${invalid.message}` }
        focus(index, invalid.field)
        return
    }
    const rows = ensureEntry(
        props.modelValue.map((l, i) =>
            i === index ? { ...l, unit_price: normalizePurchaseOrderRate(l.unit_price), _entryDraft: false } : l,
        ),
    )
    emit('update:modelValue', rows)
    message.value = `Line ${index + 1} added to the purchase order. Save to persist changes.`
    rowError.value = undefined
    const entry = rows.findIndex((l) => l._entryDraft && !l._entryTouched)
    if (entry >= 0) focus(entry)
}
function key(event: KeyboardEvent, index: number) {
    if (event.isComposing || event.defaultPrevented || props.disabled) return
    if ((event.target as HTMLElement).closest('button, a')) return
    if (event.key === 'Enter') {
        event.preventDefault()
        commit(index)
    }
    if (event.altKey && event.key === 'Delete') {
        event.preventDefault()
        remove(index)
    }
}
function setResolving(value: boolean) {
    resolving.value = value
    emit('resolving', value)
}
async function resolve(contextChanged = false) {
    const current = ++generation
    refreshRates ||= contextChanged
    const ids = [...new Set(props.modelValue.map((l) => Number(l.product_id)).filter(Boolean))]
    lookupError.value = ''
    if (!ids.length || props.readonly) {
        setResolving(false)
        return
    }
    setResolving(true)
    try {
        const items = new Map<number, PurchaseOrderItem>()
        for (let start = 0; start < ids.length; start += 500) {
            const batch = ids.slice(start, start + 500)
            const result = await api.request<PurchaseOrderItemResult>('purchase-orders/items', {
                query: {
                    ids: batch.join(','),
                    supplier_id: props.supplierId || undefined,
                    currency: /^[A-Z]{3}$/.test(props.currency || '') ? props.currency : undefined,
                },
            })
            if (current !== generation) return
            for (const item of result.data) items.set(item.id, item)
        }
        const rows = props.modelValue.map((line) => {
            const item = items.get(Number(line.product_id))
            if (!item) return line
            const update: Record<string, any> = {}
            if (!line.sku) update.sku = item.sku
            if (!line.name) update.name = item.name
            if (!props.readonly && !identityLocked(line)) {
                if (refreshRates || (!line.id && line.supplier_sku === undefined))
                    update.supplier_sku = item.supplier_sku
                if (refreshRates && !line._manualRate) update.unit_price = item.default_rate
            }
            return { ...line, ...update }
        })
        refreshRates = false
        if (JSON.stringify(rows) !== JSON.stringify(props.modelValue)) emit('update:modelValue', rows)
    } catch (cause) {
        if (current === generation) lookupError.value = errorMessage(cause)
    } finally {
        if (current === generation) setResolving(false)
    }
}
watch(
    () => [props.supplierId || '', props.currency || '', props.modelValue.map((l) => l.product_id).join(',')],
    (context, before) => {
        resolve(!!before && (context[0] !== before[0] || context[1] !== before[1]))
    },
    { immediate: true },
)
onBeforeUnmount(() => ++generation)
</script>
<template>
    <section class="po-items">
        <header class="section-header">
            <h2>Items</h2>
            <div class="actions">
                <template v-if="readonly">
                    <button type="button" :aria-pressed="view === 'summary'" @click="view = 'summary'">Summary</button>
                    <button type="button" :aria-pressed="view === 'receiving'" @click="view = 'receiving'">
                        Receiving
                    </button>
                </template>
                <template v-else>
                    <button
                        id="po-paste-open"
                        type="button"
                        :disabled="disabled || resolving"
                        @click="pasteOpen = true"
                    >
                        Paste items
                    </button>
                    <button type="button" tabindex="-1" :disabled="disabled" @click="add">+ Add line</button>
                </template>
            </div>
        </header>
        <p v-if="!readonly" id="po-entry-help" class="muted po-entry-help">
            Tab between Item, Quantity and Rate. Enter selects a highlighted item; Enter again commits the line and
            starts the next. Alt+Delete removes an editable line.
        </p>
        <div class="table-viewport po-item-viewport" tabindex="0" role="region" aria-label="Purchase order line items">
            <table class="po-item-table">
                <thead>
                    <tr>
                        <th scope="col">SKU</th>
                        <th scope="col">Product</th>
                        <template v-if="view === 'summary'"
                            ><th scope="col">Quantity</th>
                            <th scope="col">Quantity received</th>
                            <th scope="col">Rate</th>
                            <th scope="col">Amount</th>
                            <th scope="col">Vendor SKU</th></template
                        >
                        <template v-else
                            ><th scope="col">Ordered</th>
                            <th scope="col">Received</th>
                            <th scope="col">Remaining</th>
                            <th scope="col">Status</th></template
                        >
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="(line, index) in modelValue"
                        :key="rowKey(line, index)"
                        :class="{ 'po-entry-row': line._entryDraft }"
                        @keydown="!readonly && key($event, index)"
                    >
                        <td class="po-product">
                            <template v-if="readonly"
                                ><NuxtLink :to="`/products/${line.product_id}`" :title="line.sku">{{
                                    line.sku || `#${line.product_id}`
                                }}</NuxtLink></template
                            >
                            <template v-else>
                                <label class="sr-only" :for="`product-${index}`">Item {{ index + 1 }} *</label>
                                <PurchaseOrderItemSelect
                                    :id="`product-${index}`"
                                    :model-value="line.product_id"
                                    :sku="line.sku"
                                    :supplier-id="supplierId"
                                    :currency="currency"
                                    :required="required(line)"
                                    :disabled="disabled || identityLocked(line)"
                                    describedby="po-entry-help"
                                    @query="query(index, $event)"
                                    @select="pick(index, $event)"
                                />
                                <button
                                    class="po-remove-line"
                                    type="button"
                                    tabindex="-1"
                                    :disabled="disabled || identityLocked(line)"
                                    :aria-label="`Remove line ${index + 1}`"
                                    @click="remove(index)"
                                >
                                    ×
                                </button>
                            </template>
                        </td>
                        <td class="po-item-name">
                            {{ line.name || (line._entryDraft ? 'New line' : '') }}
                            <small v-if="line.product_id" class="po-received-count">
                                {{ line.received_quantity || 0 }} of {{ line.quantity }} received{{
                                    line.closed ? ' · Closed' : ''
                                }}
                            </small>
                        </td>
                        <template v-if="view === 'summary'">
                            <td>
                                <span v-if="readonly">{{ line.quantity }}</span><template v-else>
                                    <label class="sr-only" :for="`quantity-${index}`"
                                        >Quantity for line {{ index + 1 }} *</label
                                    >
                                    <input
                                        :id="`quantity-${index}`"
                                        :value="line.quantity"
                                        type="number"
                                        step="1"
                                        :required="required(line)"
                                        :min="Math.max(1, line.received_quantity || 0)"
                                        max="1000000000"
                                        :disabled="disabled || !!line.closed"
                                        @input="
                                            change(index, {
                                                quantity: Number(($event.target as HTMLInputElement).value),
                                            })
                                        "
                                    />
                                </template>
                            </td>
                            <td>{{ line.product_id ? line.received_quantity || 0 : '—' }}</td>
                            <td>
                                <span v-if="readonly">{{ displayDecimal(line.unit_price) }}</span><template v-else>
                                    <label class="sr-only" :for="`price-${index}`"
                                        >Rate for line {{ index + 1 }} *</label
                                    >
                                    <InventoryMoneyInput
                                        :id="`price-${index}`"
                                        :model-value="line.unit_price"
                                        :required="required(line)"
                                        inputmode="decimal"
                                        @blur="normalizeRate(index)"
                                        :disabled="disabled || !!line.closed"
                                        @update:model-value="
                                            change(index, {
                                                unit_price: $event,
                                                _manualRate: true,
                                            })
                                        "
                                    />
                                </template>
                            </td>
                            <td class="po-line-amount">
                                <output :aria-label="`Amount for line ${index + 1}`">{{
                                    displayDecimal(readonly ? line.line_amount || '—' : amounts?.[index] || '—')
                                }}</output>
                            </td>
                            <td class="po-vendor-sku">
                                <span :aria-label="`Vendor SKU for line ${index + 1}`">{{
                                    line.supplier_sku || '—'
                                }}</span>
                            </td>
                        </template>
                        <template v-else>
                            <td>{{ line.quantity }}</td>
                            <td>{{ line.received_quantity || 0 }}</td>
                            <td>
                                {{
                                    closed || line.closed
                                        ? 0
                                        : Math.max(0, line.quantity - (line.received_quantity || 0))
                                }}
                            </td>
                            <td>
                                <span v-if="closed || line.closed">Closed</span
                                ><span v-else-if="line.quantity <= line.received_quantity">Received</span>
                                <button v-else type="button" @click="emit('closeLine', line.id!)">
                                    Close line {{ line.id }}
                                </button>
                            </td>
                        </template>
                    </tr>
                </tbody>
            </table>
        </div>
        <PurchaseOrderPasteDialog
            v-if="pasteOpen"
            :supplier-id="supplierId"
            :currency="currency"
            @close="closePaste"
            @append="appendPasted"
        />
        <p v-if="rowError" class="error" role="alert">{{ rowError.message }}</p>
        <p v-if="message" class="muted" role="status">{{ message }}</p>
        <p v-if="lookupError" class="error" role="alert">
            {{ lookupError }} <button type="button" @click="resolve()">Retry item details</button>
        </p>
    </section>
</template>
