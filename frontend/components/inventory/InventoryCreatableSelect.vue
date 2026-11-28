<script setup lang="ts">
import type { InventoryRecord } from '~/shared/inventory'
import { errorMessage } from '~/utils/inventory'
const props = defineProps<{
    id: string
    resource: 'suppliers' | 'sales-channels' | 'carriers'
    modelValue?: number | string
    required?: boolean
    disabled?: boolean
}>()
const isChannel = computed(() => props.resource === 'sales-channels')
const isCarrier = computed(() => props.resource === 'carriers')
const entity = computed(() => isChannel.value ? 'sales channel' : isCarrier.value ? 'carrier' : 'vendor')
const entities = computed(() => entity.value + 's')
const entityTitle = computed(() => entity.value.charAt(0).toUpperCase() + entity.value.slice(1))
const listTitle = computed(() => entityTitle.value + 's')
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
const input = ref<HTMLInputElement>(),
    drawer = ref<HTMLDialogElement>(),
    nameInput = ref<HTMLInputElement>(),
    newName = ref(''),
    saving = ref(false),
    createError = ref('')
let timer: ReturnType<typeof setTimeout> | undefined
let generation = 0,
    mounted = false
const listId = computed(() => `${props.id}-options`)
async function load() {
    const current = ++generation
    loading.value = true
    error.value = ''
    try {
        const result = await api.list(props.resource, {
            search: props.resource !== 'suppliers' && selected.value ? '' : query.value,
            ...(isChannel.value ? { selectable: true } : props.resource === 'suppliers' ? { is_active: true } : {}),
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
    if (!id || selected.value?.id === id) return
    try {
        const result = await api.get(props.resource, id)
        if (Number(props.modelValue) !== id || !mounted) return
        selected.value = result.data
        query.value = result.data.name || ''
        validate()
    } catch (e) {
        error.value = errorMessage(e)
    }
}
function validate() {
    input.value?.setCustomValidity(
        (props.required || (isCarrier.value && query.value.trim())) && !props.modelValue ? `Select an existing ${entity.value} or create a new one.` : '',
    )
}
function changed() {
    rows.value = []
    loading.value = true
    selected.value = undefined
    emit('update:modelValue', '')
    nextTick(validate)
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
    if (props.disabled || open.value) return
    open.value = true
    page.value = 1
    load()
}
function toggleCarriers() {
    if (open.value) {
        open.value = false
        return
    }
    input.value?.focus()
    focus()
}
function key(event: KeyboardEvent) {
    if (event.key === 'Escape') {
        open.value = false
        return
    }
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault()
        if (!open.value) {
            focus()
            return
        }
        active.value = rows.value.length
            ? (active.value + (event.key === 'ArrowDown' ? 1 : -1) + rows.value.length) % rows.value.length
            : -1
    }
    if (event.key === 'Enter') {
        event.preventDefault()
        if (open.value && active.value >= 0 && rows.value[active.value]) choose(rows.value[active.value]!)
    }
}
async function create() {
    newName.value = selected.value ? '' : query.value.trim()
    createError.value = ''
    open.value = false
    await nextTick()
    drawer.value?.showModal()
    nameInput.value?.focus()
}
function closeCreate() {
    if (saving.value) return
    drawer.value?.close()
    input.value?.focus()
    open.value = false
}
async function saveRecord() {
    const name = newName.value.trim()
    if (!name) {
        createError.value = `Enter the ${entity.value} name.`
        return
    }
    saving.value = true
    createError.value = ''
    try {
        const result = await api.create(props.resource, { name })
        choose(result.data)
        drawer.value?.close()
        input.value?.focus()
        open.value = false
    } catch (e) {
        createError.value = errorMessage(e)
    } finally {
        saving.value = false
    }
}
async function paginate(delta: number) {
    page.value += delta
    await load()
}
watch(
    () => props.modelValue,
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
    drawer.value?.close()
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
        <div :class="{ 'carrier-combobox': isCarrier }">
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
                :placeholder="`Search or create a ${entity}…`"
                @input="changed"
                @focus="focus"
                @click="focus"
                @keydown="key"
            />
            <button
                v-if="isCarrier"
                type="button"
                class="carrier-combobox-toggle"
                :disabled="disabled"
                :aria-label="open ? 'Hide carriers' : 'Show carriers'"
                :aria-expanded="open"
                :aria-controls="open ? listId : undefined"
                @mousedown.prevent
                @click="toggleCarriers"
            >
                <span aria-hidden="true">▾</span>
            </button>
        </div>
        <div v-if="open && !disabled" class="vendor-options">
            <div :id="listId" role="listbox" :aria-label="listTitle" :aria-busy="loading">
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
            <p v-if="loading" class="muted" role="status">Searching {{ entities }}…</p>
            <p v-else-if="!rows.length && !error" class="muted">No {{ entities }} found. Create one below.</p>
            <p v-if="error" class="error" role="alert">
                {{ error }} <button type="button" @click="load">Retry</button>
            </p>
            <div v-if="total > 20" class="lookup-pages">
                <button type="button" :disabled="page <= 1 || loading" @click="paginate(-1)">Previous {{ entities }}</button
                ><small>Page {{ page }}</small
                ><button type="button" :disabled="page * 20 >= total || loading" @click="paginate(1)">
                    Next {{ entities }}
                </button>
            </div>
            <button type="button" class="vendor-create" @click="create">+ Create {{ entity }}…</button>
        </div>
        <ClientOnly
            ><Teleport to="body"
                ><dialog
                    ref="drawer"
                    class="action-dialog vendor-drawer"
                    :aria-labelledby="`${id}-create-title`"
                    @cancel.prevent="closeCreate"
                >
                    <form @submit.prevent="saveRecord">
                        <header class="section-header">
                            <div>
                                <p class="eyebrow">{{ entityTitle }}</p>
                                <h2 :id="`${id}-create-title`">Create {{ entity }}</h2>
                            </div>
                            <button
                                type="button"
                                :aria-label="`Close ${entity} creation`"
                                :disabled="saving"
                                @click="closeCreate"
                            >
                                ×
                            </button>
                        </header>
                        <label :for="`${id}-new-name`"
                            >{{ entityTitle }} name<input
                                :id="`${id}-new-name`"
                                ref="nameInput"
                                v-model="newName"
                                required
                                maxlength="255"
                                :disabled="saving"
                        /></label>
                        <p v-if="createError" class="error" role="alert">{{ createError }}</p>
                        <footer class="form-footer">
                            <button type="button" :disabled="saving" @click="closeCreate">Cancel</button
                            ><button class="primary" :disabled="saving">
                                {{ saving ? 'Saving…' : `Save and select ${entity}` }}
                            </button>
                        </footer>
                    </form>
                </dialog></Teleport
            ></ClientOnly
        >
    </div>
</template>

<style scoped>
.carrier-combobox {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
}
.carrier-combobox input {
    border-start-end-radius: 0;
    border-end-end-radius: 0;
}
.carrier-combobox-toggle {
    min-width: 38px;
    border-inline-start: 0;
    border-start-start-radius: 0;
    border-end-start-radius: 0;
}
</style>
