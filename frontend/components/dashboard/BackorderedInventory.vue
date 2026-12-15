<script setup lang="ts">
import type { BackorderedInventoryPage, BackorderSort } from '~/shared/dashboard'

import BackorderExports from './BackorderExports.vue'
import WantedListDialog from './WantedListDialog.vue'

const showWantedList = ref(false)
const props = defineProps<{
    result: BackorderedInventoryPage
    sort?: BackorderSort
    direction?: 'asc' | 'desc'
    busy?: boolean
}>()
const emit = defineEmits<{ sort: [column: BackorderSort]; page: [page: number] }>()
const columns = {
    available_quantity: 'Available',
    on_order_quantity: 'On order',
    quantity_needed: 'Quantity needed',
}
const first = computed(() => (props.result.meta.current_page - 1) * props.result.meta.per_page + 1)
const last = computed(() => first.value + props.result.data.length - 1)
</script>
<template>
    <section class="panel dashboard-backorders" aria-labelledby="backorders-title" :aria-busy="busy">
        <header class="section-header">
            <div class="actions">
                <h2 id="backorders-title">Backordered Inventory</h2>
                <span class="badge pending">{{ result.meta.total }} items</span>
            </div>
            <NuxtLink v-if="!sort" to="/backorders">View all backorders</NuxtLink>
            <BackorderExports @wanted-list="showWantedList = true" />
        </header>
        <p class="muted">
            Items with negative available inventory across all locations. Quantity needed is the remaining shortage after
            subtracting units already on order.
        </p>
        <div v-if="result.data.length" class="table-viewport">
            <table>
                <thead>
                    <tr>
                        <th scope="col">SKU</th>
                        <th scope="col">Product</th>
                        <th
                            v-for="(label, key) in columns"
                            :key="key"
                            scope="col"
                            :aria-sort="sort === key ? (direction === 'asc' ? 'ascending' : 'descending') : undefined"
                        >
                            <button v-if="sort" class="table-sort" type="button" :disabled="busy" @click="emit('sort', key)">
                                {{ label }}
                                <span aria-hidden="true">{{ sort !== key ? '↕' : direction === 'asc' ? '↑' : '↓' }}</span>
                            </button>
                            <template v-else>{{ label }}</template>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="item in result.data" :key="item.id">
                        <td>{{ item.sku }}</td>
                        <td>
                            <NuxtLink :to="`/products/${item.id}`">{{ item.name }}</NuxtLink>
                        </td>
                        <td v-for="(_, key) in columns" :key="key">{{ item[key] }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-else class="dashboard-empty">No backordered inventory.</p>
        <footer v-if="result.meta.total" class="pagination">
            <button
                v-if="sort && result.meta.total > result.meta.per_page"
                type="button"
                :disabled="busy || result.meta.current_page <= 1"
                @click="emit('page', result.meta.current_page - 1)"
            >
                Previous backorders
            </button>
            <span role="status"
                >Showing {{ first }}–{{ last }} of {{ result.meta.total }} items ·
                {{ result.meta.total_quantity_needed }} units needed</span
            >
            <button
                v-if="sort && result.meta.total > result.meta.per_page"
                type="button"
                :disabled="busy || last >= result.meta.total"
                @click="emit('page', result.meta.current_page + 1)"
            >
                Next backorders
            </button>
        </footer>
        <WantedListDialog v-if="showWantedList" @close="showWantedList = false" />
    </section>
</template>
