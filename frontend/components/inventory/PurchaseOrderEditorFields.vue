<script setup lang="ts">
import { displayDecimal } from '~/shared/decimal'
import type { Field, InventoryLine } from '~/shared/inventory'
import { linePayload, errorMessage } from '~/utils/inventory'
import { purchaseOrderLines, purchaseOrderLineError } from '~/shared/purchaseOrders'
const props = defineProps<{
    fields: Field[]
    modelValue: Record<string, any>
    lines: InventoryLine[]
    disabled?: boolean
    hasReceipts?: boolean
    currency?: string
    discountType?: string
}>()
const emit = defineEmits<{ 'update:modelValue': [Record<string, any>]; amounts: [string[]] }>()
const api = useInventoryApi(),
    totals = ref<Record<string, any>>(),
    error = ref('')
let timer: ReturnType<typeof setTimeout> | undefined,
    generation = 0
watch(
    () => [props.lines, props.modelValue.tax, props.modelValue.shipping, props.modelValue.discount_value, props.discountType],
    () => {
        clearTimeout(timer)
        const current = ++generation
        timer = setTimeout(async () => {
            totals.value = undefined
            emit('amounts', [])
            error.value = ''
            const items = purchaseOrderLines(props.lines)
            if (!items.length || items.some((line) => purchaseOrderLineError(line))) return
            try {
                const result = await api.request<{ data: Record<string, any> }>('purchase-orders/preview', {
                    method: 'POST',
                    body: {
                        items: linePayload('purchase-orders', props.lines),
                        tax: props.modelValue.tax || '0',
                        shipping: props.modelValue.shipping || '0',
                        discount_value: props.modelValue.discount_value || '0',
                        discount_type: props.discountType || 'fixed',
                    },
                })
                if (current === generation) {
                    totals.value = result.data
                    emit('amounts', result.data.line_amounts || [])
                }
            } catch (e) {
                if (current === generation) error.value = errorMessage(e)
            }
        }, 350)
    },
    { deep: true, immediate: true },
)
onBeforeUnmount(() => {
    ++generation
    clearTimeout(timer)
})
const primary = computed(() =>
    [
        'supplier_id',
        'vendor_number',
        'order_date',
        'expected_date',
        'stock_location_id',
    ].flatMap((key) => props.fields.filter((f) => f.key === key)),
)
</script>
<template>
    <div class="po-overview">
        <section>
            <h2>Primary information</h2>
            <InventoryFields
                :fields="primary"
                :locked="hasReceipts ? ['supplier_id', 'stock_location_id'] : []"
                :model-value="modelValue"
                :disabled="disabled"
                @update:model-value="emit('update:modelValue', $event)"
            />
        </section>
        <aside class="po-total">
            <h2>Summary</h2>
            <InventoryFields
                :locked="hasReceipts ? ['tax', 'shipping'] : []"
                :fields="fields.filter((f) => ['tax', 'shipping', 'discount_value'].includes(f.key))"
                :model-value="modelValue"
                :disabled="disabled"
                @update:model-value="emit('update:modelValue', $event)"
            />
            <dl v-if="totals">
                <div>
                    <dt>Subtotal</dt>
                    <dd>{{ displayDecimal(totals.subtotal) }}</dd>
                </div>
                <div>
                    <dt>Total</dt>
                    <dd>{{ displayDecimal(totals.total) }} {{ currency }}</dd>
                </div>
            </dl>
            <p v-else class="muted">Totals calculate after valid items are entered.</p>
            <p v-if="error" class="error" role="alert">{{ error }}</p>
        </aside>
    </div>
</template>
