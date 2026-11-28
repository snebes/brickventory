<script setup lang="ts">
import type { BackorderedInventoryPage } from '~/shared/dashboard'
import { errorMessage } from '~/utils/inventory'
const props = defineProps<{ initial: BackorderedInventoryPage }>()
const api = useInventoryApi()
const result = ref(props.initial),
    busy = ref(false),
    error = ref('')
let generation = 0,
    requestedPage = 1
watch(
    () => props.initial,
    (value) => {
        ++generation
        result.value = value
        busy.value = false
        error.value = ''
        requestedPage = 1
    },
)
async function load(page: number) {
    const current = ++generation
    requestedPage = page
    busy.value = true
    error.value = ''
    try {
        const response = await api.request<BackorderedInventoryPage>('dashboard/backorders', {
            query: { page, per_page: result.value.meta.per_page },
        })
        if (current !== generation) return
        const finalPage = Math.max(1, Math.ceil(response.meta.total / response.meta.per_page))
        if (page > finalPage) {
            await load(finalPage)
            return
        }
        result.value = response
    } catch (cause) {
        if (current === generation) error.value = errorMessage(cause)
    } finally {
        if (current === generation) busy.value = false
    }
}
onBeforeUnmount(() => ++generation)
const first = computed(() =>
    result.value.meta.total ? (result.value.meta.current_page - 1) * result.value.meta.per_page + 1 : 0,
)
const last = computed(() => first.value + result.value.data.length - 1)
</script>
<template>
    <section class="panel dashboard-backorders" aria-labelledby="backorders-title" :aria-busy="busy">
        <header class="section-header">
            <div class="actions">
                <h2 id="backorders-title">Backordered Inventory</h2>
                <span class="badge pending">{{ result.meta.total }} items</span>
            </div>
            <a
                href="/api/inventory/dashboard/backorders/export"
                download="backordered-inventory.csv"
                aria-label="Download backordered inventory CSV"
                >Download CSV</a
            >
        </header>
        <p class="muted">
            Items with negative available inventory across all locations. Quantity needed brings availability back to
            zero.
        </p>
        <p v-if="error" class="error" role="alert">
            {{ error }} <button type="button" :disabled="busy" @click="load(requestedPage)">Retry backorders</button>
        </p>
        <div v-if="result.data.length" class="table-viewport">
            <table>
                <thead>
                    <tr>
                        <th scope="col">SKU</th>
                        <th scope="col">Product</th>
                        <th scope="col">Available</th>
                        <th scope="col">Quantity needed</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="item in result.data" :key="item.id">
                        <td>{{ item.sku }}</td>
                        <td>
                            <NuxtLink :to="`/products/${item.id}`">{{ item.name }}</NuxtLink>
                        </td>
                        <td>{{ item.available_quantity }}</td>
                        <td>{{ item.quantity_needed }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-else class="dashboard-empty">No backordered inventory.</p>
        <footer v-if="result.meta.total" class="pagination">
            <button
                v-if="result.meta.total > result.meta.per_page"
                type="button"
                :disabled="busy || result.meta.current_page <= 1"
                @click="load(result.meta.current_page - 1)"
            >
                Previous backorders
            </button>
            <span role="status"
                >Showing {{ first }}–{{ last }} of {{ result.meta.total }} items ·
                {{ result.meta.total_quantity_needed }} units needed</span
            >
            <button
                v-if="result.meta.total > result.meta.per_page"
                type="button"
                :disabled="busy || last >= result.meta.total"
                @click="load(result.meta.current_page + 1)"
            >
                Next backorders
            </button>
        </footer>
    </section>
</template>
