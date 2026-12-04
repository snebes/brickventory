<script setup lang="ts">
import { errorMessage } from '~/utils/inventory'

const props = defineProps<{ productId: number }>()
const fields = {
    min_stock: 'Minimum stock',
    max_stock: 'Maximum stock',
    reorder_point: 'Reorder point',
    reorder_quantity: 'Reorder quantity',
} as const
type LevelKey = keyof typeof fields
type LocationStock = {
    warehouse_id: number
    warehouse: string
    quantityOnHand?: number
    quantityCommitted?: number
    quantityAvailable?: number
    quantityOnOrder?: number
    quantityBackOrdered?: number
    stock: number
    available_quantity: number
    levels: Partial<Record<LevelKey, number | null>>
    low_stock?: boolean
    over_capacity?: boolean
}

const api = useInventoryApi()
const path = `products/${props.productId}/warehouse-levels`
const {
    data,
    error: loadError,
    status,
    refresh,
} = await useAsyncData(
    `warehouse-levels-${props.productId}`,
    async () => (await api.request<{ data: LocationStock[] }>(path)).data,
)

const dialog = ref<HTMLDialogElement>()
const selected = ref<LocationStock>()
const draft = reactive<Record<LevelKey, number | ''>>({
    min_stock: '',
    max_stock: '',
    reorder_point: '',
    reorder_quantity: '',
})
const keys = Object.keys(fields) as LevelKey[]
const busy = ref(false)
const error = ref('')

async function edit(row: LocationStock) {
    selected.value = row
    error.value = ''
    for (const key of keys) draft[key] = row.levels[key] ?? ''
    await nextTick()
    dialog.value?.showModal()
}
function close() {
    if (!busy.value) dialog.value?.close()
}
async function save() {
    if (!selected.value || busy.value) return
    error.value = ''
    busy.value = true
    try {
        const level = {
            warehouse_id: selected.value.warehouse_id,
            ...Object.fromEntries(keys.map((key) => [key, draft[key] === '' ? null : draft[key]])),
        }
        const result = await api.request<{ data: LocationStock[] }>(path, { method: 'PUT', body: { levels: [level] } })
        data.value = result.data
        dialog.value?.close()
    } catch (e) {
        error.value = errorMessage(e)
    } finally {
        busy.value = false
    }
}
function quantity(value: number) {
    return value.toLocaleString('en-US')
}
</script>

<template>
    <section class="location-stock" aria-labelledby="location-stock-title">
        <h3 id="location-stock-title">Inventory by location</h3>
        <p v-if="loadError" class="error" role="alert">
            {{ errorMessage(loadError) }} <button type="button" @click="refresh()">Retry</button>
        </p>
        <p v-else-if="status === 'pending'" role="status">Loading location stock…</p>
        <div v-else-if="data?.length" class="table-viewport location-inventory">
            <table aria-label="Inventory by location">
                <thead>
                    <tr>
                        <th scope="col">Location</th>
                        <th scope="col">On hand</th>
                        <th scope="col">Committed</th>
                        <th scope="col">Available</th>
                        <th scope="col">On order</th>
                        <th scope="col">Backordered</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in data" :key="row.warehouse_id">
                        <th scope="row">
                            {{ row.warehouse }}
                            <small v-if="row.low_stock">Low stock</small>
                            <small v-if="row.over_capacity">Over capacity</small>
                        </th>
                        <td>{{ quantity(row.quantityOnHand ?? row.stock) }}</td>
                        <td>{{ quantity(row.quantityCommitted ?? 0) }}</td>
                        <td>{{ quantity(row.quantityAvailable ?? row.available_quantity) }}</td>
                        <td>{{ quantity(row.quantityOnOrder ?? 0) }}</td>
                        <td>{{ quantity(row.quantityBackOrdered ?? 0) }}</td>
                        <td>
                            <button type="button" :aria-label="`Edit stock settings for ${row.warehouse}`" @click="edit(row)">
                                Edit settings
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-else class="muted">No locations yet.</p>

        <dialog ref="dialog" class="action-dialog" aria-labelledby="location-stock-settings-title" @cancel.prevent="close">
            <form @submit.prevent="save">
                <header class="section-header">
                    <h2 id="location-stock-settings-title">{{ selected?.warehouse }} stock settings</h2>
                </header>
                <p>Blank fields use the product defaults.</p>
                <div class="form-grid">
                    <label v-for="(key, index) in keys" :key="key">
                        {{ fields[key] }}
                        <input
                            v-model="draft[key]"
                            type="number"
                            min="0"
                            max="1000000000"
                            step="1"
                            :autofocus="index === 0"
                            :disabled="busy"
                        />
                    </label>
                </div>
                <p v-if="error" class="error" role="alert">{{ error }}</p>
                <footer class="form-footer">
                    <button type="button" :disabled="busy" @click="close">Cancel</button>
                    <button type="submit" class="primary" :disabled="busy">{{ busy ? 'Saving…' : 'Save settings' }}</button>
                </footer>
            </form>
        </dialog>
    </section>
</template>

<style scoped>
.location-stock {
    margin-block-start: 20px;
}
.location-stock h3 {
    margin-block: 0 12px;
}
.location-inventory th[scope='row'] {
    background: transparent;
    color: inherit;
    font-size: 13px;
    letter-spacing: normal;
    text-transform: none;
}
.location-inventory th[scope='row'] small {
    display: block;
    margin-top: 3px;
    color: hsl(var(--text-secondary));
}
.location-inventory th:not(:first-child),
.location-inventory td {
    text-align: right;
    font-variant-numeric: tabular-nums;
}
</style>
