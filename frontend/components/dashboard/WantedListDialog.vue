<script setup lang="ts">
const emit = defineEmits<{ close: [] }>()
const api = useInventoryApi()
const dialog = ref<HTMLDialogElement>()
const preview = ref<HTMLTextAreaElement>()
const xml = ref('')
const failed = ref(false)
const feedback = ref('')
const controller = new AbortController()

onMounted(async () => {
    dialog.value?.showModal()
    try {
        xml.value = await api.request<string>('dashboard/backorders/wanted-list', {
            responseType: 'text',
            signal: controller.signal,
        })
    } catch {
        failed.value = true
    }
})
onBeforeUnmount(() => controller.abort())

async function copyXml() {
    try {
        await navigator.clipboard.writeText(xml.value)
        feedback.value = 'XML copied to clipboard.'
    } catch {
        preview.value?.focus()
        preview.value?.select()
        feedback.value = 'Clipboard unavailable. Copy the selected XML manually.'
    }
}
</script>

<template>
    <dialog ref="dialog" class="action-dialog" aria-labelledby="wanted-list-title" @close="emit('close')">
        <header class="section-header">
            <h2 id="wanted-list-title">Bricklink Wanted List</h2>
            <button type="button" aria-label="Close" @click="dialog?.close()">×</button>
        </header>
        <p v-if="failed" role="alert">Could not load the wanted list. Close and reopen this dialog to try again.</p>
        <p v-else-if="!xml" role="status">Loading wanted list…</p>
        <template v-else>
            <textarea ref="preview" aria-label="Wanted list XML" readonly rows="16" :value="xml"></textarea>
            <footer class="form-footer">
                <span role="status">{{ feedback }}</span>
                <button class="primary" type="button" @click="copyXml">Copy to clipboard</button>
            </footer>
        </template>
    </dialog>
</template>

<style scoped>
textarea {
    width: 100%;
    font-family: ui-monospace, monospace;
    white-space: pre;
}
</style>
