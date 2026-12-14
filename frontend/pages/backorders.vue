<script setup lang="ts">
import BackorderedInventory from '~/components/dashboard/BackorderedInventory.vue'
import type { BackorderedInventoryPage, BackorderSort } from '~/shared/dashboard'
import { errorMessage } from '~/utils/inventory'

const api = useInventoryApi()
const query = ref<{ page: number; sort: BackorderSort; direction: 'asc' | 'desc' }>({
    page: 1,
    sort: 'quantity_needed',
    direction: 'desc',
})
const { data, error, status, refresh } = await useAsyncData('backorders', async () => {
    const result = await api.request<BackorderedInventoryPage>('dashboard/backorders', { query: query.value })
    const last = Math.max(1, Math.ceil(result.meta.total / result.meta.per_page))
    if (query.value.page > last) {
        query.value.page = last
        return api.request<BackorderedInventoryPage>('dashboard/backorders', { query: query.value })
    }
    return result
})
function sortBy(sort: BackorderSort) {
    const direction = query.value.sort === sort && query.value.direction === 'desc' ? 'asc' : 'desc'
    query.value = { page: 1, sort, direction }
    refresh()
}
function changePage(page: number) {
    query.value.page = page
    refresh()
}
</script>
<template>
    <div>
        <NuxtLink to="/">Back to dashboard</NuxtLink>
        <p v-if="error" class="error" role="alert">
            {{ errorMessage(error) }} <button type="button" @click="refresh()">Retry backorders</button>
        </p>
        <BackorderedInventory
            v-else-if="data"
            :result="data"
            :sort="query.sort"
            :direction="query.direction"
            :busy="status === 'pending'"
            @sort="sortBy"
            @page="changePage"
        />
    </div>
</template>
