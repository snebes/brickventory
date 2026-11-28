<script setup lang="ts">
import type { PageResult } from '~/shared/inventory'
import { errorMessage, display } from '~/utils/inventory'
const api = useInventoryApi(),
    route = useRoute()
const mode = ref(route.query.view === 'orders' ? 'orders' : 'fulfillments'),
    page = ref(1),
    search = ref(''),
    applied = ref(''),
    status = ref('')
const {
    data,
    error,
    refresh,
    status: loading,
} = await useAsyncData(
    'item-fulfillments',
    () =>
        api.request<PageResult>(mode.value === 'orders' ? 'orders/fulfillment-queue' : 'item-fulfillments', {
            query: {
                page: page.value,
                per_page: 25,
                search: applied.value,
                ...(mode.value === 'fulfillments' ? { status: status.value } : {}),
            },
        }),
    { watch: [page, mode, applied, status] },
)
function apply() {
    page.value = 1
    applied.value = search.value
    refresh()
}
function tab(value: string) {
    mode.value = value
    page.value = 1
}
useHead({ title: 'Fulfillment · Brickventory' })
</script>
<template>
    <div>
        <header class="page-header">
            <div>
                <p class="eyebrow">Sales</p>
                <h1>Fulfillment</h1>
                <p>Pick, pack and ship linked order records, or review shipment corrections and tracking.</p>
            </div>
            <NuxtLink class="button" to="/orders">Sales orders</NuxtLink>
        </header>
        <div class="actions">
            <button :aria-pressed="mode === 'fulfillments'" @click="tab('fulfillments')">Item fulfillments</button
            ><button :aria-pressed="mode === 'orders'" @click="tab('orders')">Orders to fulfill</button>
        </div>
        <form class="filters" @submit.prevent="apply">
            <label
                >Search<input
                    v-model="search"
                    type="search"
                    placeholder="Order, customer, fulfillment or tracking…" /></label
            ><label v-if="mode === 'fulfillments'"
                >Status<select v-model="status">
                    <option value="">All</option>
                    <option value="picked">Picked</option>
                    <option value="packed">Packed</option>
                    <option value="shipped">Shipped</option>
                    <option value="voided">Voided</option>
                </select></label
            ><button>Find</button>
        </form>
        <p v-if="error" class="error" role="alert">
            {{ errorMessage(error) }} <button @click="refresh()">Retry</button>
        </p>
        <p v-if="loading === 'pending'" role="status">Loading fulfillment records…</p>
        <div class="panel table-viewport">
            <table>
                <thead>
                    <tr>
                        <th>{{ mode === 'orders' ? 'Sales order' : 'Fulfillment' }}</th>
                        <th>Status</th>
                        <th>Customer</th>
                        <th v-if="mode === 'fulfillments'">Created from</th>
                        <th>{{ mode === 'orders' ? 'Remaining quantity' : 'Quantity' }}</th>
                        <th>{{ mode === 'orders' ? 'Expected ship' : 'Date' }}</th>
                        <th v-if="mode === 'fulfillments'">Tracking</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in data?.data" :key="row.id">
                        <td>
                            <NuxtLink :to="mode === 'orders' ? `/orders/${row.id}` : `/shipments/${row.id}`">{{
                                row.number
                            }}</NuxtLink>
                        </td>
                        <td>{{ row.status?.replaceAll('_', ' ') }}</td>
                        <td>{{ row.customer }}</td>
                        <td v-if="mode === 'fulfillments'">
                            <NuxtLink :to="`/orders/${row.order_id}`">{{ row.order_number }}</NuxtLink>
                        </td>
                        <td>{{ mode === 'orders' ? row.remaining_quantity : row.total_quantity }}</td>
                        <td>
                            {{
                                display(
                                    mode === 'orders' ? row.expected_ship_date : row.fulfillment_date,
                                    'fulfillment_date',
                                )
                            }}
                        </td>
                        <td v-if="mode === 'fulfillments'">{{ row.carrier }} {{ row.tracking_number }}</td>
                        <td>
                            <NuxtLink
                                class="button"
                                :to="mode === 'orders' ? `/orders/${row.id}/fulfill` : `/shipments/${row.id}`"
                                >{{ mode === 'orders' ? 'Fulfill order' : 'View fulfillment' }}</NuxtLink
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-if="data && !data.data.length" class="empty-state">
            {{ mode === 'orders' ? 'No orders have outstanding unallocated lines.' : 'No item fulfillments found.' }}
        </p>
        <footer class="pagination">
            <button :disabled="page <= 1" @click="page--">Previous</button
            ><span>{{ data?.meta.total || 0 }} records · Page {{ page }}</span
            ><button :disabled="page * 25 >= (data?.meta.total || 0)" @click="page++">Next</button>
        </footer>
    </div>
</template>
