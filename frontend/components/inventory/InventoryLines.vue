<script setup lang="ts">
import InventoryMoneyInput from './InventoryMoneyInput.vue'
import type { InventoryLine } from '~/shared/inventory'
import InventorySelect from './InventorySelect.vue'
const props = defineProps<{ modelValue: InventoryLine[]; resource: string; disabled?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [InventoryLine[]] }>()
const api = useInventoryApi()
const priced = computed(() => ['orders', 'purchase-orders'].includes(props.resource))
function change(index: number, key: string, value: any) {
    emit(
        'update:modelValue',
        props.modelValue.map((line, i) => (i === index ? { ...line, [key]: value } : line)),
    )
}
async function pick(index: number, key: string, value: number | '') {
    change(index, key, value)
    if (!value || !priced.value) return
    const previousPrice = props.modelValue[index]?.unit_price
    try {
        const row = (await api.get('products', value)).data
        if (props.modelValue[index]?.[key] === value && props.modelValue[index]?.unit_price === previousPrice)
            change(index, 'unit_price', String(props.resource === 'purchase-orders' ? row.cost : row.price))
    } catch {
        /* The user can enter a price while the service is unavailable. */
    }
}
function add() {
    emit('update:modelValue', [
        ...props.modelValue,
        {
            product_id: '',
            quantity: 1,
            unit_price: '0.00',
            tax: '0.00',
            discount_type: 'fixed',
            discount_value: '0.00',
        },
    ])
}
</script>
<template>
    <section class="line-editor">
        <header class="section-header">
            <div>
                <h2>Line items</h2>
                <p>
                    {{
                        resource === 'stock-audits'
                            ? 'Enter absolute counted quantities, including zero.'
                            : 'Select products and quantities for this document.'
                    }}
                </p>
            </div>
            <button
                type="button"
                :disabled="disabled || (resource !== 'purchase-orders' && modelValue.length >= 500)"
                @click="add"
            >
                + Add line
            </button>
        </header>
        <p v-if="!modelValue.length" class="empty-state">No items yet. Add a line to get started.</p>
        <fieldset v-for="(line, index) in modelValue" :key="index" class="line-card" :disabled="disabled">
            <legend>Item {{ index + 1 }}</legend>
            <div class="form-grid">
                <div class="field">
                    <label :for="`product-${index}`">Product *</label
                    ><InventorySelect
                        :id="`product-${index}`"
                        resource="products"
                        :model-value="line.product_id"
                        required
                        @update:model-value="pick(index, 'product_id', $event)"
                    />
                </div>
                <div class="field">
                    <label :for="`quantity-${index}`">Quantity *</label
                    ><input
                        :id="`quantity-${index}`"
                        :value="line.quantity"
                        type="number"
                        :min="resource === 'stock-audits' ? 0 : 1"
                        step="1"
                        max="1000000000"
                        required
                        @input="change(index, 'quantity', Number(($event.target as HTMLInputElement).value))"
                    />
                </div>
                <div v-if="priced" class="field">
                    <label :for="`price-${index}`"
                        >{{ resource === 'purchase-orders' ? 'Unit cost' : 'Unit price' }} *</label
                    ><InventoryMoneyInput
                        :id="`price-${index}`"
                        :model-value="line.unit_price"
                        inputmode="decimal"
                        required
                        @update:model-value="change(index, 'unit_price', $event)"
                    />
                </div>
                <template v-if="resource === 'orders'"
                    ><div class="field">
                        <label :for="`tax-${index}`">Line tax</label
                        ><InventoryMoneyInput
                            :id="`tax-${index}`"
                            :model-value="line.tax"
                            inputmode="decimal"
                            @update:model-value="change(index, 'tax', $event)"
                        />
                    </div>
                    <div class="field">
                        <label :for="`discount-type-${index}`">Line discount</label
                        ><select
                            :id="`discount-type-${index}`"
                            :value="line.discount_type"
                            @change="change(index, 'discount_type', ($event.target as HTMLSelectElement).value)"
                        >
                            <option value="fixed">Fixed amount</option>
                            <option value="percent">Percentage</option>
                        </select>
                    </div>
                    <div class="field">
                        <label :for="`discount-${index}`">Discount value</label
                        ><InventoryMoneyInput
                            :id="`discount-${index}`"
                            :model-value="line.discount_value"
                            inputmode="decimal"
                            @update:model-value="change(index, 'discount_value', $event)"
                        /></div
                ></template>
                <div v-if="resource === 'purchase-orders'" class="field">
                    <label :for="`supplier-sku-${index}`">Supplier SKU</label
                    ><input
                        :id="`supplier-sku-${index}`"
                        :value="line.supplier_sku"
                        @input="change(index, 'supplier_sku', ($event.target as HTMLInputElement).value)"
                    />
                </div>
            </div>
            <button
                type="button"
                class="danger subtle"
                @click="
                    emit(
                        'update:modelValue',
                        modelValue.filter((_, i) => i !== index),
                    )
                "
            >
                Remove item {{ index + 1 }}
            </button>
        </fieldset>
    </section>
</template>
