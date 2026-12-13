<script setup lang="ts">
import type { PurchaseOrderItem, PurchaseOrderItemResult } from '~/shared/purchaseOrders'
import { errorMessage } from '~/utils/inventory'
const props = defineProps<{
    id: string
    lookupPath?: string
    modelValue: number | ''
    sku?: string
    supplierId?: number | string
    currency?: string
    required?: boolean
    disabled?: boolean
    describedby?: string
    popupTarget?: HTMLElement
    invalid?: boolean
}>()
const emit = defineEmits<{ select: [PurchaseOrderItem]; query: [string] }>()
const api = useInventoryApi()
const input = ref<HTMLInputElement>(),
    popup = ref<HTMLElement>()
const query = ref(props.sku || (props.modelValue ? `#${props.modelValue}` : ''))
const rows = ref<PurchaseOrderItem[]>([]),
    open = ref(false),
    loading = ref(false),
    error = ref('')
const active = ref(-1),
    page = ref(1),
    total = ref(0),
    positionStyle = ref<Record<string, string>>({})
const listId = computed(() => `${props.id}-items`)
let generation = 0,
    timer: ReturnType<typeof setTimeout> | undefined
function validate() {
    input.value?.setCustomValidity(
        props.required && !props.modelValue ? 'Select an existing item from the search results.' : '',
    )
}
function position() {
    if (!input.value) return
    const rect = input.value.getBoundingClientRect()
    const width = Math.min(Math.max(rect.width, 360), window.innerWidth - 24)
    const below = window.innerHeight - rect.bottom - 12
    positionStyle.value = {
        width: `${width}px`,
        left: `${Math.max(12, Math.min(rect.left, window.innerWidth - width - 12))}px`,
        ...(below >= 180 ? { top: `${rect.bottom + 4}px` } : { bottom: `${window.innerHeight - rect.top + 4}px` }),
        maxHeight: `${Math.max(120, Math.min(360, below >= 180 ? below : rect.top - 12))}px`,
    }
}
async function load(search = query.value) {
    const current = ++generation
    loading.value = true
    error.value = ''
    try {
        const result = await api.request<PurchaseOrderItemResult>(props.lookupPath || 'purchase-orders/items', {
            query: {
                search,
                supplier_id: props.supplierId || undefined,
                currency: /^[A-Z]{3}$/.test(props.currency || '') ? props.currency : undefined,
                page: page.value,
                per_page: 20,
            },
        })
        if (current !== generation) return
        rows.value = result.data
        total.value = result.meta.total
        active.value = -1
    } catch (cause) {
        if (current === generation) {
            rows.value = []
            error.value = errorMessage(cause)
        }
    } finally {
        if (current === generation) loading.value = false
    }
}
function changed() {
    emit('query', query.value)
    rows.value = []
    active.value = -1
    page.value = 1
    open.value = true
    loading.value = true
    ++generation
    clearTimeout(timer)
    timer = setTimeout(() => load(), 200)
    nextTick(validate)
}
function choose(row: PurchaseOrderItem) {
    query.value = row.sku
    emit('select', row)
    open.value = false
    nextTick(validate)
}
function focus() {
    if (props.disabled) return
    open.value = true
    page.value = 1
    if (props.modelValue) input.value?.select()
    load(props.modelValue ? '' : query.value)
}
async function paginate(delta: number) {
    if (loading.value || page.value + delta < 1 || (delta > 0 && page.value * 20 >= total.value)) return
    page.value += delta
    await load(props.modelValue ? '' : query.value)
    active.value = rows.value.length ? 0 : -1
}
function key(event: KeyboardEvent) {
    if (event.isComposing) return
    if (event.key === 'Escape' && open.value) {
        event.preventDefault()
        event.stopPropagation()
        open.value = false
        return
    }
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault()
        if (!open.value) {
            open.value = true
            load(props.modelValue ? '' : query.value)
            return
        }
        active.value = rows.value.length
            ? (active.value + (event.key === 'ArrowDown' ? 1 : -1) + rows.value.length) % rows.value.length
            : -1
        nextTick(() => document.getElementById(`${listId.value}-${active.value}`)?.scrollIntoView({ block: 'nearest' }))
    }
    if (open.value && ['PageDown', 'PageUp'].includes(event.key)) {
        event.preventDefault()
        paginate(event.key === 'PageDown' ? 1 : -1)
    }
    if (open.value && active.value >= 0 && ['Enter', 'Tab'].includes(event.key)) {
        const row = rows.value[active.value]
        if (row) {
            if (event.key === 'Enter') {
                event.preventDefault()
                event.stopPropagation()
            }
            choose(row)
        }
    }
    if (event.key === 'Tab') open.value = false
}
watch(
    () => [props.modelValue, props.sku, props.required],
    () => {
        if (props.modelValue) query.value = props.sku || `#${props.modelValue}`
        nextTick(validate)
    },
)
watch(
    () => [props.supplierId, props.currency],
    () => {
        ++generation
        rows.value = []
        if (open.value) {
            page.value = 1
            load(props.modelValue ? '' : query.value)
        }
    },
)
watch(open, (value, _, cleanup) => {
    if (!value) return
    position()
    const outside = (event: PointerEvent) => {
        if (event.target !== input.value && !popup.value?.contains(event.target as Node)) open.value = false
    }
    window.addEventListener('resize', position)
    window.addEventListener('scroll', position, true)
    document.addEventListener('pointerdown', outside)
    cleanup(() => {
        window.removeEventListener('resize', position)
        window.removeEventListener('scroll', position, true)
        document.removeEventListener('pointerdown', outside)
    })
})
onMounted(validate)
onBeforeUnmount(() => {
    ++generation
    clearTimeout(timer)
})
</script>
<template>
    <div class="po-item-lookup">
        <input
            :id="id"
            ref="input"
            v-model="query"
            role="combobox"
            aria-autocomplete="list"
            :aria-controls="listId"
            :aria-expanded="open"
            :aria-activedescendant="open && active >= 0 ? `${listId}-${active}` : undefined"
            :aria-describedby="describedby"
            :aria-invalid="invalid || undefined"
            :required="required"
            :disabled="disabled"
            autocomplete="off"
            :placeholder="lookupPath === 'orders/items' ? 'Search SKU, element ID or name…' : 'Search SKU, element ID, name or vendor SKU…'"
            @input="changed"
            @focus="focus"
            @keydown="key"
            @blur="open = false"
        />
        <Teleport :to="popupTarget || 'body'">
            <div v-if="open && !disabled" ref="popup" class="po-item-options" :style="positionStyle" @mousedown.prevent>
                <div :id="listId" role="listbox" aria-label="Items" :aria-busy="loading">
                    <button
                        v-for="(row, index) in rows"
                        :id="`${listId}-${index}`"
                        :key="row.id"
                        type="button"
                        tabindex="-1"
                        role="option"
                        :aria-selected="modelValue === row.id"
                        :class="{ highlighted: active === index }"
                        @click="choose(row)"
                    >
                        <strong>{{ row.sku }}</strong><span>{{ row.name }}</span
                        ><small v-if="row.supplier_sku">Vendor SKU: {{ row.supplier_sku }}</small>
                    </button>
                </div>
                <p v-if="loading" role="status">Searching items…</p>
                <p v-else-if="!rows.length && !error" role="status">No items found.</p>
                <p v-if="error" class="error" role="alert">
                    {{ error }} <button type="button" tabindex="-1" @click="load()">Retry item search</button>
                </p>
                <div v-if="total > 20" class="lookup-pages">
                    <button type="button" tabindex="-1" :disabled="page <= 1 || loading" @click="paginate(-1)">
                        Previous items
                    </button>
                    <small>Page {{ page }} · {{ total }} items</small>
                    <button type="button" tabindex="-1" :disabled="page * 20 >= total || loading" @click="paginate(1)">
                        Next items
                    </button>
                </div>
            </div>
        </Teleport>
    </div>
</template>
