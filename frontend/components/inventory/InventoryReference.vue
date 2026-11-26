<script setup lang="ts">
const props = defineProps<{ resource: string; id: number | string }>()
const api = useInventoryApi()
const cache = useState<Record<string, { label: string; resource: string; id?: number }>>('inventory-labels', () => ({}))
const key = computed(() => `${props.resource}/${props.id}`)
const item = computed(() => cache.value[key.value])
async function load() {
    if (item.value || !props.id) return
    let target = props.resource
    try {
        const response = await api.get(target, props.id)
        const row = response.data
        cache.value[key.value] = {
            label: target === 'stock-posting' ? row.warehouse_name || row.name : [row.sku || row.code, row.name || row.number || `#${row.id}`].filter(Boolean).join(' · '),
            resource: target === 'stock-posting' ? 'locations' : target,
            id: target === 'stock-posting' ? row.warehouse_id : row.id,
        }
    } catch {
        /* The numeric reference remains usable if its label cannot be loaded. */
    }
}
onMounted(load)
watch(key, load)
</script>
<template>
    <span v-if="resource === 'stock-posting' && !item?.id">{{ item?.label || `#${id}` }}</span>
    <NuxtLink v-else :to="`/${item?.resource || resource}/${item?.id || id}`">{{ item?.label || `#${id}` }}</NuxtLink>
</template>
