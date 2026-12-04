<script setup lang="ts">
import { display, errorMessage } from '~/utils/inventory'
import InventoryBadge from './InventoryBadge.vue'

const props = defineProps<{ productId: number }>()
const resources = {
    orders: { label: 'Sales order', path: 'orders' },
    'purchase-orders': { label: 'Purchase order', path: 'purchase-orders' },
    'stock-adjustments': { label: 'Adjustment', path: 'stock-adjustments' },
    'stock-movements': { label: 'Stock movement', path: 'stock-movements' },
    'stock-audits': { label: 'Stock count', path: 'stock-audits' },
    'stock-transfers': { label: 'Transfer', path: 'stock-transfers' },
    'item-fulfillments': { label: 'Item fulfillment', path: 'shipments' },
    'item-receipts': { label: 'Item receipt', path: 'item-receipts' },
}
type RelatedRecord = {
    resource: keyof typeof resources
    id: number
    number: string | null
    date: string | null
    status: string | null
    quantity: number
}
type RecordsPage = {
    data: RelatedRecord[]
    meta: { total: number; current_page: number; per_page: number }
}

const api = useInventoryApi()
const page = ref(1)
const pageSize = 25
const { data, error, status, refresh } = useLazyAsyncData(
    `product-related-records-${props.productId}`,
    (_app, { signal }) => api.request<RecordsPage>(`products/${props.productId}/related-records`, {
        query: { page: page.value, per_page: pageSize },
        signal,
    }),
    { watch: [page], getCachedData: () => undefined },
)
const totalPages = computed(() => Math.ceil((data.value?.meta.total ?? 0) / pageSize))
function signedQuantity(row: RelatedRecord): string {
    if (row.resource === 'stock-transfers' && row.quantity > 0) {
        return `-${row.quantity} / +${row.quantity}`
    }
    return row.quantity > 0 ? `+${row.quantity}` : String(row.quantity)
}
</script>

<template>
    <section class="panel detail-section">
        <p v-if="status === 'pending' || status === 'idle'" role="status">Loading related records…</p>
        <p v-else-if="error" class="error" role="alert">
            {{ errorMessage(error) }}
            <button type="button" @click="refresh()">Retry</button>
        </p>
        <p v-else-if="!data?.data.length" class="muted">No related records for this item.</p>
        <div v-else class="table-viewport">
            <table aria-label="Related records">
                <thead>
                    <tr><th scope="col">Type</th><th scope="col">Record</th><th scope="col">Date</th><th scope="col">Status</th><th scope="col">Quantity</th></tr>
                </thead>
                <tbody>
                    <tr v-for="row in data.data" :key="`${row.resource}-${row.id}`">
                        <td>{{ resources[row.resource].label }}</td>
                        <td>
                            <NuxtLink :to="`/${resources[row.resource].path}/${row.id}`">
                                {{ row.number || `#${row.id}` }}
                            </NuxtLink>
                        </td>
                        <td>{{ display(row.date, 'record_date') }}</td>
                        <td><InventoryBadge v-if="row.status" :value="row.status" /><span v-else>—</span></td>
                        <td>{{ signedQuantity(row) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div v-if="page > 1 || totalPages > 1" class="pagination">
            <button type="button" :disabled="page <= 1 || status === 'pending'" @click="page--">Previous</button>
            <span>Page {{ page }}<template v-if="totalPages"> of {{ totalPages }}</template></span>
            <button type="button" :disabled="page >= totalPages || status === 'pending'" @click="page++">Next</button>
        </div>
    </section>
</template>
