<script setup lang="ts">
import { errorMessage, display } from '~/utils/inventory'
import type { InventoryRecord } from '~/shared/inventory'
import InventoryCreatableSelect from './InventoryCreatableSelect.vue'
const props = defineProps<{ orderId?: number; fulfillmentId?: number }>()
const api = useInventoryApi(),
    editing = ref(!props.fulfillmentId),
    busy = ref(false),
    error = ref(''),
    stale = ref(false),
    confirming = ref(false),
    confirmingDelete = ref(false)
const {
    data: record,
    error: loadError,
    refresh,
} = await useAsyncData(`fulfillment-${props.fulfillmentId || `new-${props.orderId}`}`, async () =>
    props.fulfillmentId
        ? (await api.get('item-fulfillments', props.fulfillmentId)).data
        : (await api.request<{ data: InventoryRecord }>(`orders/${props.orderId}/fulfillment-draft`)).data,
)
const lines = ref<any[]>([]),
    status = ref('shipped'),
    date = ref(''),
    carrierId = ref<number | ''>(''),
    trackingNumber = ref(''),
    packages = ref<any[]>([])
let requestId = '',
    bodyKey = '',
    deleteRequestId = ''
function edit() {
    const r = record.value!
    lines.value = (r.items || []).map((l) => ({
        ...l,
        selected: true,
    }))
    status.value = r.status || 'shipped'
    date.value = r.fulfillment_date || ''
    carrierId.value = r.carrier_id || ''
    trackingNumber.value = r.tracking_number || ''
    packages.value = (r.packages || []).map((p: any) => ({ ...p }))
    editing.value = true
    error.value = ''
    stale.value = false
    requestId = ''
    bodyKey = ''
    deleteRequestId = ''
    confirmingDelete.value = false
}
if (record.value) edit()
if (props.fulfillmentId) editing.value = false
function cancel() {
    if (props.fulfillmentId) {
        edit()
        editing.value = false
    } else navigateTo(`/orders/${props.orderId}`)
}
async function reload() {
    const wasEditing = editing.value
    await refresh()
    if (record.value && !loadError.value) {
        edit()
        editing.value = wasEditing && (!props.fulfillmentId || record.value.can_edit)
    }
}
async function deleteFulfillment() {
    if (!props.fulfillmentId || !record.value?.can_edit || busy.value || stale.value) return
    const orderId = record.value.order_id
    deleteRequestId ||= crypto.randomUUID()
    busy.value = true
    error.value = ''
    try {
        await api.request(`item-fulfillments/${props.fulfillmentId}`, {
            method: 'PATCH',
            body: { status: 'voided', request_id: deleteRequestId, edit_token: record.value.edit_token },
        })
        await refreshNuxtData([`detail-orders-${orderId}`, `order-fulfillments-${orderId}`, 'list-orders', 'item-fulfillments'])
        await navigateTo(`/orders/${orderId}`)
    } catch (e: any) {
        error.value = errorMessage(e)
        stale.value = (e?.statusCode || e?.status || e?.response?.status) === 409
    } finally {
        busy.value = false
    }
}
function remove(id: number) {
    lines.value = lines.value.filter((l) => l.id !== id)
}
function selectAll(value: boolean) {
    lines.value = lines.value.map((l) => ({ ...l, selected: value }))
}
async function save(confirmed = false) {
    if (busy.value || stale.value || !record.value) return
    error.value = ''
    const selected = lines.value.filter((l) => l.selected)
    if (
        selected.some(
            (l) =>
                !Number.isSafeInteger(Number(l.quantity)) || Number(l.quantity) < 0 || Number(l.quantity) > 1000000000,
        )
    ) {
        error.value = 'Enter nonnegative whole quantities.'
        return
    }
    const voiding =
        !!props.fulfillmentId && (status.value === 'voided' || !selected.some((l) => Number(l.quantity) > 0))
    if (voiding && !confirmed) {
        confirming.value = true
        return
    }
    confirming.value = false
    const items = selected.map((l) => ({
        id: l.id,
        quantity: Number(l.quantity),
    }))
    const body = {
        edit_token: record.value.edit_token,
        items,
        status: voiding ? 'voided' : status.value,
        ...(date.value ? { fulfillment_date: date.value } : {}),
        carrier_id: carrierId.value || 0,
        tracking_number: trackingNumber.value,
        packages: packages.value.map((p) => ({
            tracking_number: p.tracking_number || '',
            description: p.description || '',
            weight: p.weight || '0',
        })),
    }
    const key = JSON.stringify(body)
    if (!requestId || key !== bodyKey) {
        requestId = crypto.randomUUID()
        bodyKey = key
    }
    busy.value = true
    try {
        const result = await api.request<{ data: InventoryRecord }>(
            props.fulfillmentId
                ? `item-fulfillments/${props.fulfillmentId}`
                : `orders/${props.orderId}/item-fulfillments`,
            { method: props.fulfillmentId ? 'PATCH' : 'POST', body: { ...body, request_id: requestId } },
        )
        await refreshNuxtData([`detail-orders-${result.data.order_id}`, 'list-orders', 'item-fulfillments'])
        if (!props.fulfillmentId) await navigateTo(`/shipments/${result.data.id}`)
        else {
            record.value = result.data
            edit()
            editing.value = false
        }
    } catch (e: any) {
        error.value = errorMessage(e)
        stale.value = (e?.statusCode || e?.status || e?.response?.status) === 409
    } finally {
        busy.value = false
    }
}
function advance(next: string) {
    status.value = next
    save()
}
useHead({ title: computed(() => `${record.value?.number || 'New item fulfillment'} · Brickventory`) })
</script>
<template>
    <div>
        <NuxtLink class="back-link" :to="`/orders/${record?.order_id || orderId}`">← Sales order</NuxtLink>
        <p v-if="loadError" class="error" role="alert">
            {{ errorMessage(loadError) }} <button @click="refresh()">Retry</button>
        </p>
        <template v-if="record"
            ><header class="page-header">
                <div>
                    <p class="eyebrow">Item fulfillment · {{ record.status || 'New' }}</p>
                    <h1>{{ record.number || 'New item fulfillment' }}</h1>
                </div>
                <div class="actions">
                    <button v-if="!editing && record.can_edit" @click="edit">Edit fulfillment</button
                    ><button
                        v-if="fulfillmentId && !editing && record.can_edit"
                        type="button"
                        class="danger"
                        :disabled="busy || stale"
                        @click="confirmingDelete = true"
                    >Delete fulfillment</button
                    ><a
                        v-if="fulfillmentId && record.status !== 'voided'"
                        class="button"
                        :href="`/api/inventory/orders/${record.order_id}/shipments/${record.fulfillment_key}/packing-slip`"
                        >Packing slip</a
                    >
                </div>
            </header>
            <section v-if="confirmingDelete" class="panel detail-section" role="alert">
                <h2>Delete {{ record.number }}?</h2>
                <p v-if="record.status === 'shipped'">Inventory from this fulfillment will be returned to its original location.</p>
                <p v-else>Inventory reserved by this fulfillment will be released.</p>
                <button type="button" class="danger" :disabled="busy || stale" @click="deleteFulfillment">
                    Confirm delete fulfillment
                </button>
                <button type="button" :disabled="busy" @click="confirmingDelete = false">Cancel</button>
            </section>
            <section class="panel detail-section">
                <dl class="details-grid">
                    <div>
                        <dt>Created from</dt>
                        <dd>
                            <NuxtLink :to="`/orders/${record.order_id || orderId}`">{{ record.order_number }}</NuxtLink>
                        </dd>
                    </div>
                    <div v-if="record.sales_channel">
                        <dt>Sales channel</dt>
                        <dd>{{ record.sales_channel }}</dd>
                    </div>
                    <div v-if="record.channel_order_number">
                        <dt>Channel order #</dt>
                        <dd>{{ record.channel_order_number }}</dd>
                    </div>
                    <div>
                        <dt>Customer</dt>
                        <dd>{{ record.customer }}</dd>
                    </div>
                    <div>
                        <dt>Location</dt>
                        <dd>{{ record.warehouse || record.location }}</dd>
                    </div>
                    <div v-if="fulfillmentId">
                        <dt>Fulfilled units</dt>
                        <dd>{{ record.total_quantity }}</dd>
                    </div>
                </dl>
            </section>
            <form class="panel editor" @submit.prevent="save()">
                <fieldset :disabled="busy || stale" class="fulfillment-fields">
                    <div class="form-grid">
                        <label
                            >Status<select v-model="status" :disabled="!editing">
                                <option v-if="!fulfillmentId || record.status === 'picked'" value="picked">
                                    Picked
                                </option>
                                <option
                                    v-if="!fulfillmentId || ['picked', 'packed'].includes(record.status || '')"
                                    value="packed"
                                >
                                    Packed
                                </option>
                                <option value="shipped">Shipped</option>
                                <option v-if="fulfillmentId" value="voided">Voided</option>
                            </select></label
                        ><label
                            >Fulfillment date<input
                                v-model="date"
                                type="date"
                                :required="!fulfillmentId"
                                :disabled="!editing" /></label
                        >
                        <div class="field">
                            <label for="fulfillment-carrier">Carrier</label>
                            <InventoryCreatableSelect
                                v-if="editing"
                                id="fulfillment-carrier"
                                v-model="carrierId"
                                resource="carriers"
                                :disabled="busy || stale"
                            />
                            <input v-else id="fulfillment-carrier" :value="record.carrier" disabled />
                        </div>
                        <label>Tracking number<input v-model="trackingNumber" maxlength="255" :disabled="!editing" /></label>
                    </div>
                    <header class="section-header">
                        <h2>Items</h2>
                        <div v-if="editing && !fulfillmentId" class="actions">
                            <button type="button" @click="selectAll(true)">Select all</button
                            ><button type="button" @click="selectAll(false)">Clear all</button>
                        </div>
                    </header>
                    <p v-if="editing" class="muted">
                        {{
                            fulfillmentId
                                ? 'Change quantities or remove rows. Saving updates order quantities and posted stock.'
                                : 'Only selected lines are fulfilled. Picking and packing reserve units; shipping posts the stock movement.'
                        }}
                    </p>
                    <div class="table-viewport">
                        <table>
                            <thead>
                                <tr>
                                    <th v-if="editing && !fulfillmentId">Fulfill</th>
                                    <th>SKU</th>
                                    <th>Name</th>
                                    <th>Ordered</th>
                                    <th>Already fulfilled</th>
                                    <th v-if="!fulfillmentId">Available at location</th>
                                    <th>Quantity</th>
                                    <th v-if="editing && fulfillmentId"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="line in lines" :key="line.id">
                                    <td v-if="editing && !fulfillmentId">
                                        <input
                                            v-model="line.selected"
                                            type="checkbox"
                                            :aria-label="`Fulfill line ${line.id}`"
                                        />
                                    </td>
                                    <td>{{ line.sku }}</td>
                                    <td>{{ line.name }}</td>
                                    <td>{{ line.ordered_quantity }}</td>
                                    <td>{{ line.shipped_quantity ?? line.other_allocated_quantity ?? 0 }}</td>
                                    <td v-if="!fulfillmentId">{{ line.location_available_quantity ?? '—' }}</td>
                                    <td>
                                        <label class="sr-only" :for="`fulfill-quantity-${line.id}`"
                                            >Quantity for fulfillment line {{ line.id }}</label
                                        ><input
                                            v-if="editing"
                                            :id="`fulfill-quantity-${line.id}`"
                                            v-model.number="line.quantity"
                                            type="number"
                                            min="0"
                                            max="1000000000"
                                            step="1"
                                            :required="line.selected"
                                            :disabled="!line.selected"
                                        /><span v-else>{{ line.quantity }}</span>
                                    </td>
                                    <td v-if="editing && fulfillmentId">
                                        <button
                                            type="button"
                                            :aria-label="`Remove fulfillment line ${line.id}`"
                                            @click="remove(line.id)"
                                        >
                                            Remove
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <h2>Packages</h2>
                    <div v-for="(p, index) in packages" :key="index" class="form-grid">
                        <label
                            >Package tracking number<input
                                v-model="p.tracking_number"
                                maxlength="255"
                                :disabled="!editing" /></label
                        ><label
                            >Package description<input
                                v-model="p.description"
                                maxlength="255"
                                :disabled="!editing" /></label
                        ><label>Weight<input v-model="p.weight" inputmode="decimal" :disabled="!editing" /></label
                        ><button v-if="editing" type="button" @click="packages.splice(index, 1)">
                            Remove package {{ index + 1 }}
                        </button>
                    </div>
                    <button
                        v-if="editing"
                        type="button"
                        @click="packages.push({ tracking_number: '', description: '', weight: '0' })"
                    >
                        Add package
                    </button>
                </fieldset>
                <p v-if="error" class="error" role="alert">{{ error }}</p>
                <div v-if="stale" role="alert">
                    <p>The record changed. Reload before saving.</p>
                    <button type="button" @click="reload">Reload latest fulfillment</button>
                </div>
                <footer v-if="editing" class="form-footer">
                    <button type="button" :disabled="busy" @click="cancel">Cancel</button
                    ><button class="primary" :disabled="busy || stale">
                        {{ busy ? 'Saving…' : 'Save fulfillment' }}
                    </button>
                </footer>
                <section v-if="confirming" class="error" role="alert">
                    <p>
                        Void this fulfillment? Shipped quantities will be reversed into stock, and picked or packed
                        reservations will be released.
                    </p>
                    <button type="button" :disabled="busy" @click="save(true)">Confirm void fulfillment</button
                    ><button type="button" @click="confirming = false">Review quantities</button>
                </section>
            </form>
            <details v-if="record.history?.length" class="panel detail-section">
                <summary>Correction history ({{ record.history.length }})</summary>
                <p v-for="(entry, index) in record.history" :key="index">
                    {{ display(entry.created_at, 'created_at') }} · {{ entry.before.status }} →
                    {{ entry.after.status }} · {{ entry.movement_ids.length }} stock movements
                </p>
            </details></template
        >
    </div>
</template>
<style scoped>
.fulfillment-fields {
    border: 0;
    padding: 0;
    min-width: 0;
}
</style>
