<script setup lang="ts">
import { productSections, type Field, type InventoryRecord } from '~/shared/inventory'
import { display } from '~/utils/inventory'
import InventoryBadge from './InventoryBadge.vue'
import InventoryFields from './InventoryFields.vue'

const props = defineProps<{
    modelValue?: Record<string, any>
    record?: InventoryRecord
    disabled?: boolean
}>()
const emit = defineEmits<{ 'update:modelValue': [Record<string, any>] }>()
const [primary, ...fieldTabs] = productSections
const relatedTabs = [
    { id: 'vendors', title: 'Vendors' },
    { id: 'attachments', title: 'Attachments' },
    { id: 'related-records', title: 'Related Records' },
]
const tabs = computed(() => props.record ? [...fieldTabs, ...relatedTabs] : fieldTabs)
const activeTab = ref('inventory-settings')
const counts = computed(() => props.record ? [
    { label: 'On hand', value: props.record.quantityOnHand ?? props.record.stock },
    { label: 'Available', value: props.record.quantityAvailable },
    { label: 'On order', value: props.record.quantityOnOrder },
    { label: 'Committed', value: props.record.quantityCommitted },
    { label: 'Backordered', value: props.record.quantityBackOrdered },
] : [])

function value(field: Field) {
    const raw = (field.detail ? props.record?.details?.[field.key] : props.record?.[field.key])
        ?? props.record?.details?.[field.key]
    return field.type === 'money' ? display(raw, field.key) : raw == null || raw === '' ? '—' : raw
}

function navigateTabs(event: KeyboardEvent, index: number) {
    const count = tabs.value.length
    const next = {
        ArrowLeft: (index + count - 1) % count,
        ArrowRight: (index + 1) % count,
        Home: 0,
        End: count - 1,
    }[event.key]
    if (next === undefined) return
    event.preventDefault()
    const tab = tabs.value[next]!
    activeTab.value = tab.id
    document.getElementById(`item-tab-${tab.id}`)?.focus()
}

let firstInvalidField: HTMLInputElement | undefined
function revealInvalidField(event: Event) {
    if (!(event.target instanceof HTMLInputElement)) return
    const field = event.target
    const panel = field.closest<HTMLElement>('[data-product-tab]')
    const tab = panel?.dataset.productTab
    const hidden = tab && tab !== activeTab.value
    if (hidden) event.preventDefault()
    if (firstInvalidField) return
    firstInvalidField = field
    if (hidden) activeTab.value = tab
    nextTick(() => {
        if (hidden) field.reportValidity()
        firstInvalidField = undefined
    })
}
</script>

<template>
    <div class="product-information" @invalid.capture="revealInvalidField">
        <template v-for="(section, index) in productSections" :key="section.id">
            <div v-if="index === 1" class="product-sections" role="tablist" aria-label="Item sections">
                <button
                    v-for="(tab, tabIndex) in tabs"
                    :id="`item-tab-${tab.id}`"
                    :key="tab.id"
                    type="button"
                    role="tab"
                    :aria-selected="activeTab === tab.id"
                    :aria-controls="`item-panel-${tab.id}`"
                    :tabindex="activeTab === tab.id ? 0 : -1"
                    @click="activeTab = tab.id"
                    @keydown="navigateTabs($event, tabIndex)"
                >
                    {{ tab.title }}
                </button>
            </div>

            <div
                v-show="section === primary || activeTab === section.id"
                :id="section === primary ? undefined : `item-panel-${section.id}`"
                :role="section === primary ? undefined : 'tabpanel'"
                :aria-labelledby="section === primary ? undefined : `item-tab-${section.id}`"
                :data-product-tab="section === primary ? undefined : section.id"
                class="product-tab-content"
            >
                <section :id="section.id" class="panel product-section">
                    <header class="section-header">
                        <h2>{{ section.title }}</h2>
                    </header>
                    <dl v-if="record && section.id === 'inventory-settings'" class="product-stock-summary">
                        <div v-for="count in counts" :key="count.label">
                            <dt>{{ count.label }}</dt>
                            <dd>{{ count.value == null ? '—' : Number(count.value).toLocaleString('en-US') }}</dd>
                        </div>
                    </dl>
                    <InventoryFields
                        v-if="modelValue"
                        :fields="section.fields"
                        :model-value="modelValue"
                        :disabled="disabled"
                        @update:model-value="emit('update:modelValue', $event)"
                    />
                    <dl v-else class="details-grid product-values">
                        <div v-for="field in section.fields.filter((field) => field.key !== 'name')" :key="field.key" :class="{ wide: field.type === 'textarea' }">
                            <dt>{{ field.key === 'is_active' ? 'Status' : field.label }}</dt>
                            <dd>
                                <InventoryBadge v-if="field.key === 'is_active'" :value="!!record?.is_active" />
                                <template v-else>{{ value(field) }}</template>
                            </dd>
                        </div>
                    </dl>
                    <slot v-if="section.id === 'inventory-settings'" name="inventory-by-location" />
                </section>
            </div>
        </template>

        <template v-if="record">
            <div
                v-for="tab in relatedTabs"
                v-show="activeTab === tab.id"
                :id="`item-panel-${tab.id}`"
                :key="tab.id"
                role="tabpanel"
                :aria-labelledby="`item-tab-${tab.id}`"
            >
                <slot :name="tab.id" :active="activeTab === tab.id" />
            </div>
        </template>
    </div>
</template>
