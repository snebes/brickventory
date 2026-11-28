<script setup lang="ts">
import ItemFulfillmentEditor from '~/components/inventory/ItemFulfillmentEditor.vue'
const route=useRoute();if(!/^\d+$/.test(String(route.params.id)))throw createError({statusCode:404,statusMessage:'Fulfillment not found.'})
</script>
<template><ItemFulfillmentEditor :fulfillment-id="Number(route.params.id)" /></template>
