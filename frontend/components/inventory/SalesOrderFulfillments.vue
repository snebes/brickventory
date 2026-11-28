<script setup lang="ts">
import type { PageResult } from '~/shared/inventory'
import { display, errorMessage } from '~/utils/inventory'
import InventoryBadge from './InventoryBadge.vue'

const props = defineProps<{ orderId: number }>()
const api = useInventoryApi()
const page = ref(1)
const { data, error, status, refresh } = await useAsyncData(
    `order-fulfillments-${props.orderId}`,
    () => api.request<PageResult>(`orders/${props.orderId}/item-fulfillments`, {
        query: { page: page.value, per_page: 10 },
    }),
    { watch: [page] },
)
</script>

<template>
    <section class="panel detail-section">
        <h2>Fulfillments</h2>
        <p v-if="error" class="error" role="alert">{{ errorMessage(error) }} <button @click="refresh()">Retry</button></p>
        <p v-else-if="status === 'pending'" role="status">Loading fulfillments…</p>
        <div v-else-if="data?.data.length" class="table-viewport">
            <table>
                <thead>
                    <tr>
                        <th>Fulfillment</th>
                        <th>Status</th>
                        <th>Date</th>
                        <th>Quantity</th>
                        <th>Tracking</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in data.data" :key="row.id">
                        <td><NuxtLink :to="`/shipments/${row.id}`">{{ row.number }}</NuxtLink></td>
                        <td><InventoryBadge :value="row.status" /></td>
                        <td>{{ display(row.fulfillment_date, 'fulfillment_date') }}</td>
                        <td>{{ row.total_quantity }}</td>
                        <td>{{ row.tracking_number || '—' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-else class="muted">No active fulfillments.</p>
        <div v-if="page > 1 || (data?.meta.total || 0) > 10" class="pagination">
            <button :disabled="page <= 1 || status === 'pending'" @click="page--">Previous</button>
            <span>Page {{ page }}</span>
            <button :disabled="page * 10 >= (data?.meta.total || 0) || status === 'pending'" @click="page++">Next</button>
        </div>
    </section>
</template>
