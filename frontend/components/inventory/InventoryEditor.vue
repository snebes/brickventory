<script setup lang="ts">
import PurchaseOrderEditorFields from './PurchaseOrderEditorFields.vue'
import PurchaseOrderItems from './PurchaseOrderItems.vue'
import SalesOrderItems from './SalesOrderItems.vue'
import { emptyPurchaseOrderLine } from '~/shared/purchaseOrders'
import { inventoryResources, type InventoryRecord, type InventoryLine } from '~/shared/inventory'
import { formValues, formPayload, linePayload, errorMessage, canEdit } from '~/utils/inventory'
import InventoryFields from './InventoryFields.vue'
import InventoryLines from './InventoryLines.vue'
import InventoryReturnLines from './InventoryReturnLines.vue'
const props = defineProps<{ resource: string; id?: string }>()
const config = inventoryResources[props.resource]!
const api = useInventoryApi()
const { data: record, error: loadError } = await useAsyncData(
    `edit-${props.resource}-${props.id || 'new'}`,
    async () => (props.id ? (await api.get(props.resource, props.id)).data : null),
)
if (record.value && !canEdit(props.resource, record.value))
    throw createError({ statusCode: 409, statusMessage: 'This record can no longer be edited.' })
const hasReceipts = computed(
    () => (record.value?.items || []).some((l) => l.received_quantity > 0) || !!record.value?.details?.receipts?.length,
)
const fields = computed(() =>
    config.fields.filter(
        (field) =>
            !props.id ||
            (props.resource === 'orders'
                ? !['approval_required'].includes(field.key)
                : props.resource === 'purchase-orders'
                  ? field.key !== 'approval_required'
                  : props.resource === 'stock-transfers'
                    ? field.key === 'notes'
                    : true),
    ).map((field) =>
        field.key === 'stock_location_id' && (hasReceipts.value || !!record.value?.details?.shipments?.length) && !record.value?.stock_location_id
            ? { ...field, required: false }
            : field,
    ),
)
const values = ref(formValues(fields.value, record.value || undefined))
if (['purchase-orders', 'orders'].includes(props.resource) && !props.id && !values.value.order_date)
    values.value.order_date = new Date().toISOString().slice(0, 10)
const lines = ref<InventoryLine[]>(
    (record.value?.items || []).map((line) => ({ ...line })),
)
// A dashboard suggestion opens a reviewable draft; it never creates stock or a PO automatically.
const route = useRoute()
if (!props.id && props.resource === 'purchase-orders') {
    const productId = Number(route.query.product_id)
    const quantity = Number(route.query.quantity)
    const supplierId = Number(route.query.supplier_id)
    if (
        Number.isSafeInteger(productId) &&
        productId > 0 &&
        Number.isSafeInteger(quantity) &&
        quantity > 0 &&
        quantity <= 1000000000
    ) {
        const unitCost =
            typeof route.query.unit_cost === 'string' && /^\d{1,10}(?:\.\d{1,10})?$/.test(route.query.unit_cost)
                ? route.query.unit_cost
                : '0.00'
        lines.value = [
            {
                product_id: productId,
                quantity,
                unit_price: unitCost,
            },
        ]
        if (Number.isSafeInteger(supplierId) && supplierId > 0) values.value.supplier_id = supplierId
        if (typeof route.query.currency === 'string' && /^[A-Z]{3}$/.test(route.query.currency))
            values.value.currency = route.query.currency
    }
}
if (['purchase-orders', 'orders'].includes(props.resource)) {
    lines.value = lines.value.map((line, index) => ({
        ...line,
        _entryKey: index,
        _manualRate: !!line.id,
        _originalQuantity: line.quantity,
    }))
    lines.value.push(emptyPurchaseOrderLine(lines.value.length))
}
const poAmounts = ref<string[]>([])
const poLookupBusy = ref(false)
const busy = ref(false),
    error = ref('')
useHead({ title: `${props.id ? 'Edit' : 'New'} ${config.singular.toLowerCase()} · Brickventory` })
async function save() {
    busy.value = true
    error.value = ''
    try {
        if (poLookupBusy.value) throw new Error('Wait for the vendor item details to finish loading before saving.')
        const body = formPayload(fields.value, values.value)
        if (props.resource === 'purchase-orders' && !body.supplier_id)
            throw new Error('Select or create a vendor before saving the purchase order.')
        if (config.document)
            body.items =
                props.resource === 'order-returns'
                    ? lines.value
                          .filter((line) => line.quantity > 0)
                          .map((line) => {
                              if (!line.receiving_stock_location_id)
                                  throw new Error('Choose a receiving location for each return.')
                              return {
                                  id: line.id,
                                  quantity: Number(line.quantity),
                                  receiving_stock_location_id: Number(line.receiving_stock_location_id),
                              }
                          })
                    : linePayload(
                          props.resource,
                          lines.value,
                          ['purchase-orders', 'orders'].includes(props.resource) && !!props.id,
                      )
        if (props.resource === 'orders' && !body.customer_id && !body.customer_name)
            throw new Error('Choose a customer or enter a customer name.')
        if (['purchase-orders', 'orders'].includes(props.resource) && props.id)
            body.edit_token = record.value?.edit_token
        const result = props.id
            ? await api.update(props.resource, Number(props.id), body)
            : await api.create(props.resource, body)
        await navigateTo(`/${props.resource}/${result.data.id}`)
    } catch (cause) {
        error.value = errorMessage(cause)
    } finally {
        busy.value = false
    }
}
</script>
<template>
    <div :class="{ 'purchase-order-page': resource === 'purchase-orders' }">
        <NuxtLink :to="`/${resource}`" class="back-link">← Back to {{ config.title.toLowerCase() }}</NuxtLink>
        <header class="page-header">
            <div>
                <p class="eyebrow">{{ config.title }}</p>
                <h1>{{ id ? 'Edit' : 'New' }} {{ config.singular.toLowerCase() }}</h1>
                <p>{{ config.description }}</p>
            </div>
            <div v-if="resource === 'purchase-orders'" class="actions">
                <NuxtLink class="button" :to="id ? `/purchase-orders/${id}` : '/purchase-orders'"
                    >Back to purchase orders</NuxtLink
                ><button type="submit" form="inventory-editor-form" class="primary" :disabled="busy || poLookupBusy">
                    Save
                </button>
            </div>
        </header>
        <div v-if="loadError" class="error" role="alert">
            {{ errorMessage(loadError) }} <NuxtLink :to="`/${resource}`">Return to list</NuxtLink>
        </div>
        <form id="inventory-editor-form" v-else class="panel editor" @submit.prevent="save">
            <PurchaseOrderEditorFields
                v-if="resource === 'purchase-orders'"
                v-model="values"
                :fields="fields"
                :lines="lines"
                :has-receipts="hasReceipts"
                @amounts="poAmounts = $event"
                :disabled="busy"
            /><InventoryFields
                v-else
                v-model="values"
                :fields="fields"
                :locked="
                    resource === 'orders' && record?.details?.shipments?.length
                        ? [
                              'customer_id',
                              'customer_name',
                              'customer_email',
                              'customer_address',
                              'currency',
                              'stock_location_id',
                          ]
                        : []
                "
                :disabled="busy"
            /><InventoryReturnLines
                v-if="resource === 'order-returns'"
                v-model="lines"
                :order-id="values.order_id"
                :disabled="busy"
            /><PurchaseOrderItems
                :amounts="poAmounts"
                v-else-if="resource === 'purchase-orders'"
                v-model="lines"
                @resolving="poLookupBusy = $event"
                :supplier-id="values.supplier_id"
                :currency="values.currency"
                :disabled="busy"
            /><SalesOrderItems v-else-if="resource === 'orders'" v-model="lines" :location-id="Number(values.stock_location_id) || undefined" :disabled="busy" /><InventoryLines
                v-else-if="config.document"
                v-model="lines"
                :resource="resource"
                :disabled="busy"
            />
            <details v-if="resource === 'purchase-orders'" class="po-additional">
                <summary>Additional information</summary>
                <label>Memo<textarea v-model="values.notes" :disabled="busy" /></label>
            </details>
            <p v-if="resource === 'purchase-orders' && hasReceipts" class="muted">
                Received lines keep their item identity. Quantity and rate can change; quantities must
                cover received units. Vendor, currency, tax, shipping and location are locked.
            </p>
            <p v-if="error" class="error" role="alert">
                {{ error }}
                <NuxtLink v-if="resource === 'purchase-orders' && id" :to="`/purchase-orders/${id}`"
                    >View latest purchase order</NuxtLink
                >
            </p>
            <footer class="form-footer">
                <NuxtLink class="button" :to="id ? `/${resource}/${id}` : `/${resource}`">Cancel</NuxtLink
                ><button class="primary" :disabled="busy || poLookupBusy">
                    {{ busy ? 'Saving…' : `Save ${config.singular.toLowerCase()}` }}
                </button>
            </footer>
        </form>
    </div>
</template>
