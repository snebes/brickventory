<script setup lang="ts">
import PurchaseOrderEditorFields from './PurchaseOrderEditorFields.vue'
import PurchaseOrderItems from './PurchaseOrderItems.vue'
import SalesOrderItems from './SalesOrderItems.vue'
import PurchaseOrderPasteDialog from './PurchaseOrderPasteDialog.vue'
import type { BrickLinkOrder } from '~/shared/brickLinkOrder'
import { appendPurchaseOrderPaste, type PurchaseOrderPasteResult } from '~/shared/purchaseOrderPaste'
import { emptyPurchaseOrderLine, purchaseOrderLines } from '~/shared/purchaseOrders'
import { inventoryResources, type InventoryRecord, type InventoryLine } from '~/shared/inventory'
import { formValues, formPayload, linePayload, errorMessage, canEdit } from '~/utils/inventory'
import InventoryFields from './InventoryFields.vue'
import ProductInformation from './ProductInformation.vue'
import InventoryLines from './InventoryLines.vue'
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
const importedOrder = ref('')
const fields = computed(() =>
    config.fields.filter((field) => {
        if (!props.id) return props.resource !== 'purchase-orders' || field.key !== 'discount_value' || !!importedOrder.value
        if (['orders', 'purchase-orders'].includes(props.resource)) return field.key !== 'approval_required'
        return props.resource !== 'stock-transfers' || field.key === 'notes'
    }).map((field) =>
        props.resource === 'purchase-orders' && field.key === 'discount_value' && record.value?.details?.discount_type === 'percent'
            ? { ...field, label: 'Discount (%)' }
            : field,
    ).map((field) =>
        (field.key === 'stock_location_id' && (hasReceipts.value || !!record.value?.details?.shipments?.length) && !record.value?.stock_location_id) ||
        // Orders created before sales channels existed stay editable without one.
        (field.key === 'sales_channel_id' && record.value && !record.value.sales_channel_id)
            ? { ...field, required: false }
            : field,
    ),
)
const orderSummaryKeys = ['tax', 'shipping', 'discount_value']
const orderSummaryFields = computed(() => fields.value.filter((field) => orderSummaryKeys.includes(field.key)))
const orderPrimaryFields = computed(() => fields.value.filter((field) => !orderSummaryKeys.includes(field.key)))
const orderLockedFields = computed(() =>
    record.value?.details?.shipments?.length
        ? ['customer_name', 'customer_email', 'customer_address', 'stock_location_id']
        : [],
)
const values = ref(formValues(fields.value, record.value || undefined))
if (['purchase-orders', 'orders'].includes(props.resource) && !props.id && !values.value.order_date)
    values.value.order_date = new Date().toISOString().slice(0, 10)
const lines = ref<InventoryLine[]>(
    (record.value?.items || []).map((line) => ({ ...line })),
)
// A dashboard suggestion opens a reviewable draft; it never creates stock or a PO automatically.
const route = useRoute()
if (!props.id && props.resource === 'products' && typeof route.query.sku === 'string')
    values.value.sku = route.query.sku
const purchaseOrderCurrency = ref<string | undefined>(record.value?.details?.currency)
const pasteBrickLink = ref(false)
function importBrickLink(order: BrickLinkOrder, results: PurchaseOrderPasteResult[], vendorId?: number) {
    lines.value = appendPurchaseOrderPaste([], results, 0)
    values.value = {
        ...values.value,
        supplier_id: vendorId ?? values.value.supplier_id,
        vendor_number: order.number,
        order_date: order.date,
        shipping: order.shipping,
        tax: order.tax,
        discount_value: order.discount,
    }
    purchaseOrderCurrency.value = order.currency
    importedOrder.value = [`BrickLink #${order.number}`, order.seller, order.total && `Original total ${order.total} ${order.currency}`]
        .filter(Boolean).join(' · ')
    pasteBrickLink.value = false
}
if (!props.id && props.resource === 'purchase-orders') {
    const expectedDate = new Date(values.value.order_date)
    expectedDate.setUTCDate(expectedDate.getUTCDate() + 7)
    values.value.expected_date = expectedDate.toISOString().slice(0, 10)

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
            purchaseOrderCurrency.value = route.query.currency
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
        if (props.resource === 'products' && record.value?.preferred_vendor_id && !values.value.preferred_vendor_id)
            body.preferred_vendor_id = ''
        if (props.resource === 'purchase-orders') {
            if (props.id) body.discount_value ??= '0.00'
            if (!body.supplier_id) throw new Error('Select or create a vendor before saving the purchase order.')
            if (!props.id && purchaseOrderCurrency.value) body.currency = purchaseOrderCurrency.value
        }
        if (config.document)
            body.items = linePayload(
                props.resource,
                lines.value,
                ['purchase-orders', 'orders'].includes(props.resource) && !!props.id,
            )
        if (props.resource === 'orders') {
            body.discount_value ??= '0.00'
            const previousNumber = record.value?.channel_order_number || ''
            const submittedNumber = body.channel_order_number?.trim() || ''
            if (props.id && submittedNumber === previousNumber)
                delete body.channel_order_number
            else if (props.id && !submittedNumber && previousNumber)
                body.channel_order_number = ''
        }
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
    <div :class="{ 'purchase-order-page': resource === 'purchase-orders', 'sales-order-page': resource === 'orders' }">
        <NuxtLink :to="`/${resource}`" class="back-link">← Back to {{ config.title.toLowerCase() }}</NuxtLink>
        <header class="page-header">
            <div>
                <p class="eyebrow">{{ config.title }}</p>
                <h1>{{ id ? 'Edit' : 'New' }} {{ config.singular.toLowerCase() }}</h1>
                <p v-if="resource === 'products' && record?.name">{{ record.name }}</p>
                <p v-else-if="resource !== 'products'">{{ config.description }}</p>
            </div>
            <div v-if="resource === 'purchase-orders'" class="actions">
                <button
                    v-if="!id"
                    type="button"
                    :disabled="busy || poLookupBusy || purchaseOrderLines(lines).length > 0"
                    title="Import into a new purchase order with no existing lines"
                    @click="pasteBrickLink = true"
                >Paste BrickLink order XML</button>
                <NuxtLink class="button" :to="id ? `/purchase-orders/${id}` : '/purchase-orders'"
                    >Back to purchase orders</NuxtLink
                ><button type="submit" form="inventory-editor-form" class="primary" :disabled="busy || poLookupBusy">
                    Save
                </button>
            </div>
            <div v-if="resource === 'products' && !loadError" class="actions">
                <NuxtLink class="button" :to="id ? `/products/${id}` : '/products'">Cancel</NuxtLink>
                <button type="submit" form="inventory-editor-form" class="primary" :disabled="busy">
                    {{ busy ? 'Saving…' : 'Save product' }}
                </button>
            </div>
        </header>
        <PurchaseOrderPasteDialog
            v-if="pasteBrickLink"
            brick-link
            :supplier-id="values.supplier_id"
            @close="pasteBrickLink = false"
            @import-order="importBrickLink"
        />
        <p v-if="importedOrder" role="status">{{ importedOrder }} · Review vendor, location and totals before saving.</p>
        <div v-if="loadError" class="error" role="alert">
            {{ errorMessage(loadError) }} <NuxtLink :to="`/${resource}`">Return to list</NuxtLink>
        </div>
        <form id="inventory-editor-form" v-else :class="{ 'panel editor': resource !== 'products' }" @submit.prevent="save">
            <PurchaseOrderEditorFields
                v-if="resource === 'purchase-orders'"
                v-model="values"
                :fields="fields"
                :lines="lines"
                :has-receipts="hasReceipts"
                :discount-type="record?.details?.discount_type"
                :currency="purchaseOrderCurrency"
                @amounts="poAmounts = $event"
                :disabled="busy"
            />
            <div v-else-if="resource === 'orders'" class="po-overview">
                <section>
                    <h2>Primary information</h2>
                    <InventoryFields
                        v-model="values"
                        :fields="orderPrimaryFields"
                        :locked="orderLockedFields"
                        :disabled="busy"
                    />
                </section>
                <aside class="po-total">
                    <h2>Summary</h2>
                    <InventoryFields v-model="values" :fields="orderSummaryFields" :disabled="busy" />
                </aside>
            </div>
            <ProductInformation v-else-if="resource === 'products'" v-model="values" :disabled="busy" />
            <InventoryFields
                v-else
                v-model="values"
                :fields="fields"
                :disabled="busy"
            /><PurchaseOrderItems
                :key="importedOrder"
                :amounts="poAmounts"
                v-if="resource === 'purchase-orders'"
                v-model="lines"
                @resolving="poLookupBusy = $event"
                :supplier-id="values.supplier_id"
                :currency="purchaseOrderCurrency"
                :disabled="busy"
            /><SalesOrderItems v-else-if="resource === 'orders'" v-model="lines" :location-id="Number(values.stock_location_id) || undefined" :disabled="busy" /><InventoryLines
                v-else-if="config.document"
                v-model="lines"
                :resource="resource"
                :disabled="busy"
            />
            <p v-if="resource === 'purchase-orders' && hasReceipts" class="muted">
                Received lines keep their item identity. Quantity and rate can change; quantities must
                cover received units. Vendor, tax, shipping and location are locked.
            </p>
            <p v-if="error" class="error" role="alert">
                {{ error }}
                <NuxtLink v-if="resource === 'purchase-orders' && id" :to="`/purchase-orders/${id}`"
                    >View latest purchase order</NuxtLink
                >
            </p>
            <footer v-if="resource !== 'products'" class="form-footer">
                <NuxtLink class="button" :to="id ? `/${resource}/${id}` : `/${resource}`">Cancel</NuxtLink
                ><button class="primary" :disabled="busy || poLookupBusy">
                    {{ busy ? 'Saving…' : `Save ${config.singular.toLowerCase()}` }}
                </button>
            </footer>
        </form>
    </div>
</template>
