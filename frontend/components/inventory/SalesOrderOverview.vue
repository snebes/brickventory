<script setup lang="ts">
import { inventoryResources, type InventoryRecord } from '~/shared/inventory'
import { display, label } from '~/utils/inventory'
import InventoryBadge from './InventoryBadge.vue'

const props = defineProps<{ record: InventoryRecord }>()
const primaryFields = inventoryResources.orders!.fields.filter((field) => field.type !== 'money')
const amounts = ['subtotal', 'tax', 'shipping', 'discount', 'total', 'amount_paid', 'balance_due']

function fieldValue(key: string) {
    if (key === 'sales_channel_id') return props.record.sales_channel
    if (key === 'stock_location_id') return props.record.stock_location
    return props.record[key] ?? props.record.details?.[key]
}
</script>

<template>
    <section class="po-overview">
        <div class="panel detail-section">
            <h2>Primary information</h2>
            <dl class="details-grid sales-order-fields">
                <div v-for="field in primaryFields" :key="field.key" :class="{ wide: field.type === 'textarea' }">
                    <dt>{{ field.label }}</dt>
                    <dd>
                        <NuxtLink v-if="field.key === 'sales_channel_id' && record.sales_channel_id"
                            :to="`/sales-channels/${record.sales_channel_id}`">
                            {{ record.sales_channel || `#${record.sales_channel_id}` }}
                        </NuxtLink>
                        <NuxtLink v-else-if="field.key === 'stock_location_id' && record.stock_location_id"
                            :to="`/locations/${record.stock_location_id}`">
                            {{ record.stock_location || `#${record.stock_location_id}` }}
                        </NuxtLink>
                        <template v-else>{{ display(fieldValue(field.key), field.key) }}</template>
                    </dd>
                </div>
            </dl>
        </div>
        <aside class="panel detail-section po-total">
            <h2>Summary</h2>
            <dl>
                <div v-if="record.payment_status">
                    <dt>Payment status</dt>
                    <dd><InventoryBadge :value="record.payment_status" /></dd>
                </div>
                <div v-for="key in amounts.filter((key) => record[key] != null)" :key="key">
                    <dt>{{ label(key) }}</dt>
                    <dd>{{ display(record[key], key) }} {{ record.details?.currency }}</dd>
                </div>
            </dl>
        </aside>
    </section>
</template>
