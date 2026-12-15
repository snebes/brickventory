<script setup lang="ts">
const emit = defineEmits<{ wantedList: [] }>()
const open = ref(false)
const trigger = ref<HTMLButtonElement>()
const container = ref<HTMLElement>()

function dismissOutside(event: Event) {
    if (!container.value?.contains(event.target as Node)) open.value = false
}

function close() {
    open.value = false
    trigger.value?.focus()
}

onMounted(() => {
    document.addEventListener('pointerdown', dismissOutside)
    document.addEventListener('focusin', dismissOutside)
})
onBeforeUnmount(() => {
    document.removeEventListener('pointerdown', dismissOutside)
    document.removeEventListener('focusin', dismissOutside)
})
</script>

<template>
    <div ref="container" class="exports" @keydown.esc="close">
        <button ref="trigger" type="button" :aria-expanded="open" @click="open = !open">
            <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2 2h9l3 3v9H2z M5 2v4h5V2 M5 14V9h6v5" /></svg>
            Export Parts
            <svg viewBox="0 0 16 16" aria-hidden="true"><path d="m4 6 4 4 4-4" /></svg>
        </button>
        <div v-show="open" class="options" @click="close">
            <a href="/api/inventory/dashboard/backorders/pick-a-brick" download="lego-pick-a-brick.csv"
                title="Only items with a preferred vendor ID and a positive quantity needed">
                <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 1h6l4 4v10H3z M9 1v4h4" /></svg>
                LEGO Pick-A-Brick CSV
            </a>
            <button type="button" aria-haspopup="dialog" @click="emit('wantedList')">
                <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 1h6l4 4v10H3z M9 1v4h4" /></svg>
                Bricklink XML
            </button>
            <a href="/api/inventory/dashboard/backorders/table" target="_blank" rel="noopener">
                <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M1 2h14v12H1z M1 6h14M1 10h14M6 2v12" /></svg>
                HTML Table
            </a>
        </div>
    </div>
</template>

<style scoped>
.exports {
    position: relative;
    margin-inline-start: auto;
}
svg {
    width: 14px;
    height: 14px;
    fill: none;
    stroke: currentColor;
    stroke-width: 1.3;
    stroke-linejoin: round;
}
.options {
    position: absolute;
    z-index: 10;
    top: calc(100% + 4px);
    right: 0;
    width: max-content;
    padding: 4px 0;
    border: 1px solid hsl(var(--border-subtle));
    border-radius: var(--control-radius);
    background: hsl(var(--surface-raised));
    box-shadow: var(--ds-shadow-lg);
}
.options > * {
    display: flex;
    align-items: center;
    justify-content: start;
    gap: 8px;
    width: 100%;
    padding: 9px 16px;
    border: none;
    border-radius: 0;
    color: hsl(var(--text-primary));
    line-height: 1.3;
    font-family: inherit;
    font-size: 14px;
    font-weight: 400;
    text-decoration: none;
}
.options > :last-child {
    border-top: 1px solid hsl(var(--border-subtle));
    margin-top: 4px;
}
.options > :is(:hover, :focus-visible) {
    background: hsl(var(--surface-overlay));
}
</style>
