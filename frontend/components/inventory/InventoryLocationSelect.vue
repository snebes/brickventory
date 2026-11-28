<script setup lang="ts">
import type { InventoryRecord } from '~/shared/inventory'
import { errorMessage } from '~/utils/inventory'
const props = defineProps<{ id: string; modelValue?: number | string; required?: boolean; disabled?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [number | ''] }>()
const api = useInventoryApi()
const query = ref(''),
    rows = ref<InventoryRecord[]>([]),
    selected = ref<InventoryRecord>(),
    open = ref(false),
    active = ref(-1),
    page = ref(1),
    total = ref(0),
    loading = ref(false),
    error = ref('')
const input = ref<HTMLInputElement>()
let timer: ReturnType<typeof setTimeout> | undefined
let generation = 0,
    mounted = false
const listId = computed(() => `${props.id}-locations`)
async function load() {
    const current = ++generation
    loading.value = true
    error.value = ''
    try {
        const result = await api.list('locations', {
            selectable: true,
            search: query.value,
            page: page.value,
            per_page: 20,
        })
        if (current !== generation || !mounted) return
        rows.value = result.data
        total.value = result.meta.total
        active.value = -1
    } catch (e) {
        if (current === generation) error.value = errorMessage(e)
    } finally {
        if (current === generation) loading.value = false
    }
}
async function syncSelection() {
    const id = Number(props.modelValue)
    if (!id && selected.value) {
        selected.value = undefined
        query.value = ''
    }
    if (!id || selected.value?.id === id) return
    try {
        const result = await api.get('locations', id)
        if (Number(props.modelValue) !== id || !mounted) return
        selected.value = result.data
        query.value = result.data.name || ''
        validate()
    } catch (e) {
        if (Number(props.modelValue) === id && mounted) error.value = errorMessage(e)
    }
}
function validate() {
    input.value?.setCustomValidity(
        (props.required || query.value.trim()) && (!selected.value || selected.value.id !== Number(props.modelValue))
            ? 'Select an active location from the results.'
            : '',
    )
}
function changed() {
    rows.value = []
    loading.value = true
    selected.value = undefined
    emit('update:modelValue', '')
    validate()
    open.value = true
    page.value = 1
    active.value = -1
    ++generation
    clearTimeout(timer)
    timer = setTimeout(load, 200)
}
function choose(row: InventoryRecord) {
    selected.value = row
    query.value = row.name || ''
    emit('update:modelValue', row.id)
    open.value = false
    nextTick(validate)
}
function focus() {
    if (props.disabled) return
    open.value = true
    page.value = 1
    load()
}
function key(event: KeyboardEvent) {
    if (event.key === 'Escape') {
        open.value = false
        return
    }
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault()
        open.value = true
        if (!rows.value.length) return
        const direction = event.key === 'ArrowDown' ? 1 : -1
        const current = active.value < 0 && direction < 0 ? 0 : active.value
        active.value = (current + direction + rows.value.length) % rows.value.length
    }
    if (event.key === 'Enter') {
        event.preventDefault()
        if (open.value && active.value >= 0 && rows.value[active.value]) choose(rows.value[active.value]!)
    }
}
async function paginate(delta: number) {
    page.value += delta
    await load()
}
watch(
    () => [props.modelValue, props.required],
    () => {
        syncSelection()
        nextTick(validate)
    },
)
onMounted(() => {
    mounted = true
    syncSelection()
    validate()
})
onBeforeUnmount(() => {
    mounted = false
    ++generation
    clearTimeout(timer)
})
</script>
<template>
    <div
        class="vendor-lookup"
        @focusout="
            (event) => {
                if (!(event.currentTarget as HTMLElement).contains(event.relatedTarget as Node)) open = false
            }
        "
    >
        <input
            :id="id"
            ref="input"
            v-model="query"
            role="combobox"
            aria-autocomplete="list"
            :aria-controls="listId"
            :aria-expanded="open"
            :aria-activedescendant="open && active >= 0 ? `${listId}-${active}` : undefined"
            :required="required"
            :disabled="disabled"
            autocomplete="off"
            placeholder="Search locations…"
            @input="changed"
            @focus="focus"
            @keydown="key"
        />
        <div v-if="open && !disabled" class="vendor-options">
            <div :id="listId" role="listbox" aria-label="Locations" :aria-busy="loading">
                <button
                    v-for="(row, index) in rows"
                    :id="`${listId}-${index}`"
                    :key="row.id"
                    type="button"
                    role="option"
                    :aria-selected="Number(modelValue) === row.id"
                    :class="{ highlighted: active === index }"
                    @mousedown.prevent
                    @click="choose(row)"
                >
                    {{ row.name }}
                </button>
            </div>
            <p v-if="loading" class="muted" role="status">Searching locations…</p>
            <p v-else-if="!rows.length && !error" class="muted">No locations found.</p>
            <p v-if="error" class="error" role="alert">
                {{ error }} <button type="button" @click="load">Retry</button>
            </p>
            <div v-if="total > 20" class="lookup-pages">
                <button type="button" :disabled="page <= 1 || loading" @click="paginate(-1)">Previous locations</button
                ><small>Page {{ page }}</small
                ><button type="button" :disabled="page * 20 >= total || loading" @click="paginate(1)">
                    Next locations
                </button>
            </div>
        </div>
    </div>
</template>
