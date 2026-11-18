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
const input = ref<HTMLInputElement>(),
    drawer = ref<HTMLDialogElement>(),
    nameInput = ref<HTMLInputElement>(),
    vendorName = ref(''),
    saving = ref(false),
    createError = ref(''),
    creating = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
let generation = 0,
    mounted = false
const listId = computed(() => `${props.id}-vendors`)
async function load() {
    const current = ++generation
    loading.value = true
    error.value = ''
    try {
        const result = await api.list('suppliers', {
            search: query.value,
            is_active: true,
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
        const result = await api.get('suppliers', id)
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
        props.required && !props.modelValue ? 'Select an existing vendor or create a new one.' : '',
    )
}
function changed() {
    rows.value = []
    loading.value = true
    selected.value = undefined
    emit('update:modelValue', '')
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
    vendorName.value = selected.value ? '' : query.value.trim()
    createError.value = ''
    creating.value = true
    open.value = false
    await nextTick()
    drawer.value?.showModal()
    nameInput.value?.focus()
}
function closeCreate() {
    if (saving.value) return
    drawer.value?.close()
    creating.value = false
    input.value?.focus()
    open.value = false
}
async function saveVendor() {
    const name = vendorName.value.trim()
    if (!name) {
        createError.value = 'Enter the vendor name.'
        return
    }
    saving.value = true
    createError.value = ''
    try {
        const result = await api.create('suppliers', { name })
        choose(result.data)
        drawer.value?.close()
        creating.value = false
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
            placeholder="Search or create a vendor…"
            @input="changed"
            @focus="focus"
            @keydown="key"
        />
        <div v-if="open && !disabled" class="vendor-options">
            <div :id="listId" role="listbox" aria-label="Vendors" :aria-busy="loading">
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
            <p v-if="loading" class="muted" role="status">Searching vendors…</p>
            <p v-else-if="!rows.length && !error" class="muted">No vendors found. Create one below.</p>
            <p v-if="error" class="error" role="alert">
                {{ error }} <button type="button" @click="load">Retry</button>
            </p>
            <div v-if="total > 20" class="lookup-pages">
                <button type="button" :disabled="page <= 1 || loading" @click="paginate(-1)">Previous vendors</button
                ><small>Page {{ page }}</small
                ><button type="button" :disabled="page * 20 >= total || loading" @click="paginate(1)">
                    Next vendors
                </button>
            </div>
            <button type="button" class="vendor-create" @click="create">+ Create vendor…</button>
        </div>
        <ClientOnly
            ><Teleport to="body"
                ><dialog
                    ref="drawer"
                    class="action-dialog vendor-drawer"
                    :aria-labelledby="`${id}-create-title`"
                    @cancel.prevent="closeCreate"
                >
                    <form @submit.prevent="saveVendor">
                        <header class="section-header">
                            <div>
                                <p class="eyebrow">Vendor</p>
                                <h2 :id="`${id}-create-title`">Create vendor</h2>
                            </div>
                            <button
                                type="button"
                                aria-label="Close vendor creation"
                                :disabled="saving"
                                @click="closeCreate"
                            >
                                ×
                            </button>
                        </header>
                        <p>Enter a name to add this vendor and select it on your purchase order.</p>
                        <label :for="`${id}-vendor-name`"
                            >Vendor name<input
                                :id="`${id}-vendor-name`"
                                ref="nameInput"
                                v-model="vendorName"
                                required
                                maxlength="255"
                                :disabled="saving"
                        /></label>
                        <p v-if="createError" class="error" role="alert">{{ createError }}</p>
                        <footer class="form-footer">
                            <button type="button" :disabled="saving" @click="closeCreate">Cancel</button
                            ><button class="primary" :disabled="saving">
                                {{ saving ? 'Saving…' : 'Save and select vendor' }}
                            </button>
                        </footer>
                    </form>
                </dialog></Teleport
            ></ClientOnly
        >
    </div>
</template>
