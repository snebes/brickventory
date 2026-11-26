<script setup lang="ts">
import type { Field } from '~/shared/inventory'
import InventoryMoneyInput from './InventoryMoneyInput.vue'
import InventorySelect from './InventorySelect.vue'
import InventoryCustomerSelect from './InventoryCustomerSelect.vue'
defineProps<{ fields: Field[]; modelValue: Record<string, any>; disabled?: boolean; locked?: string[] }>()
const emit = defineEmits<{ 'update:modelValue': [Record<string, any>] }>()
function update(values: Record<string, any>, key: string, value: any) {
    emit('update:modelValue', { ...values, [key]: value })
}
</script>
<template>
    <div class="form-grid">
        <div
            v-for="field in fields"
            :key="field.key"
            class="field"
            :class="{
                wide: ['textarea', 'json'].includes(field.type || ''),
                checkbox: field.type === 'checkbox',
            }"
        >
            <label :for="`field-${field.key}`">{{ field.label }}<span v-if="field.required"> *</span></label
            ><InventoryVendorSelect
                v-if="field.resource === 'suppliers'"
                :id="`field-${field.key}`"
                :model-value="modelValue[field.key]"
                :required="field.required"
                :disabled="disabled || locked?.includes(field.key)"
                @update:model-value="update(modelValue, field.key, $event)"
            /><InventoryCustomerSelect
                v-else-if="field.resource === 'customers' && field.type === 'combobox'"
                :id="`field-${field.key}`" :model-value="modelValue[field.key]" :required="field.required"
                :disabled="disabled || locked?.includes(field.key)" @update:model-value="update(modelValue, field.key, $event)"
            /><InventorySelect
                v-else-if="field.resource"
                :id="`field-${field.key}`"
                :resource="field.resource"
                :filters="field.selectable ? { selectable: true } : undefined"
                :model-value="modelValue[field.key]"
                :required="field.required"
                :disabled="disabled || locked?.includes(field.key)"
                @update:model-value="update(modelValue, field.key, $event)"
            /><select
                v-else-if="field.options"
                :id="`field-${field.key}`"
                :value="modelValue[field.key]"
                :disabled="disabled || locked?.includes(field.key)"
                @change="update(modelValue, field.key, ($event.target as HTMLSelectElement).value)"
            >
                <option value="">Select…</option>
                <option v-for="option in field.options" :key="option" :value="option">{{ option }}</option></select
            ><textarea
                v-else-if="['textarea', 'json'].includes(field.type || '')"
                :id="`field-${field.key}`"
                :value="modelValue[field.key]"
                :required="field.required"
                :disabled="disabled || locked?.includes(field.key)"
                rows="3"
                @input="update(modelValue, field.key, ($event.target as HTMLTextAreaElement).value)"
            /><input
                v-else-if="field.type === 'checkbox'"
                :id="`field-${field.key}`"
                type="checkbox"
                :checked="modelValue[field.key]"
                :disabled="disabled || locked?.includes(field.key)"
                @change="update(modelValue, field.key, ($event.target as HTMLInputElement).checked)"
            /><InventoryMoneyInput
                v-else-if="field.type === 'money'"
                :id="`field-${field.key}`"
                :model-value="modelValue[field.key]"
                :required="field.required"
                :disabled="disabled || locked?.includes(field.key)"
                @update:model-value="update(modelValue, field.key, $event)"
            /><input
                v-else
                :id="`field-${field.key}`"
                :type="
                    field.type === 'money'
                        ? 'text'
                        : ['number', 'integer'].includes(field.type || '')
                          ? 'number'
                          : field.type || 'text'
                "
                :inputmode="field.type === 'money' ? 'decimal' : undefined"
                :min="field.type === 'number' ? 0 : undefined"
                :value="modelValue[field.key]"
                :required="field.required"
                :disabled="disabled || locked?.includes(field.key)"
                :maxlength="field.maxLength || 10000"
                @input="update(modelValue, field.key, ($event.target as HTMLInputElement).value)"
            />
        </div>
    </div>
</template>
