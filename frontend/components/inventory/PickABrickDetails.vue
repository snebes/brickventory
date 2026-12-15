<script setup lang="ts">
defineProps<{ part: Record<string, unknown> }>()
const fields = {
    part_name: 'LEGO part name',
    color_name: 'LEGO color',
    color_id: 'LEGO color ID',
    color_hex: 'Color hexadecimal',
    color_family: 'Color family',
    category: 'Category',
    subcategory: 'Subcategory',
}
</script>

<template>
    <div v-for="(label, key) in fields" :key="key">
        <dt>{{ label }}</dt>
        <dd>
            <span
                v-if="key === 'color_hex' && typeof part.color_hex === 'string'"
                class="color-swatch"
                :style="{ backgroundColor: part.color_hex }"
                aria-hidden="true"
            ></span>
            {{ part[key] ?? '—' }}
        </dd>
    </div>
</template>

<style scoped>
.color-swatch {
    display: inline-block;
    width: 1em;
    height: 1em;
    margin-right: 0.4em;
    vertical-align: -0.12em;
    border: 1px solid hsl(var(--border-subtle));
    border-radius: 3px;
}
</style>
