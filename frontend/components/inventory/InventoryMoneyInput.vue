<script setup lang="ts">
import { displayDecimal, normalizeDecimal } from '~/shared/decimal'
defineOptions({ inheritAttrs: false })
const props = defineProps<{ modelValue?: string | number; signed?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [string] }>()
const input = ref<HTMLInputElement>(),
    editing = ref(false),
    draft = ref(''),
    dirty = ref(false)
const formatted = computed(() => {
    if (props.modelValue === '' || props.modelValue == null) return ''
    try {
        normalizeDecimal(props.modelValue, props.signed)
        return displayDecimal(props.modelValue)
    } catch {
        return String(props.modelValue)
    }
})
function validate() {
    let message = ''
    if (props.modelValue !== '' && props.modelValue != null) {
        try {
            normalizeDecimal(props.modelValue, props.signed)
        } catch (cause: any) {
            message = cause.message
        }
    }
    input.value?.setCustomValidity(message)
}
function focus() {
    editing.value = true
    dirty.value = false
    draft.value = formatted.value
}
function change(event: Event) {
    dirty.value = true
    draft.value = (event.target as HTMLInputElement).value
    emit('update:modelValue', draft.value)
}
function blur() {
    if (dirty.value && draft.value !== '') {
        try {
            emit('update:modelValue', normalizeDecimal(draft.value, props.signed))
        } catch {
            /* Keep invalid input correctable. */
        }
    }
    editing.value = false
    nextTick(validate)
}
watch(
    () => props.modelValue,
    () => nextTick(validate),
)
onMounted(validate)
</script>
<template>
    <input
        v-bind="$attrs"
        ref="input"
        :value="editing ? draft : formatted"
        inputmode="decimal"
        :pattern="signed ? '-?(\\d{1,10}(\\.\\d{1,10})?|\\.\\d{1,10})' : '(\\d{1,10}(\\.\\d{1,10})?|\\.\\d{1,10})'"
        @focus="focus"
        @input="change"
        @blur="blur"
    />
</template>
