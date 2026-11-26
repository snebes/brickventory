<script setup lang="ts">
import type { PageResult, InventoryRecord } from '~/shared/inventory'
import { display, errorMessage } from '~/utils/inventory'
const props = defineProps<{ record: InventoryRecord }>()
const api = useInventoryApi(),
    receipts = ref<InventoryRecord[]>([]),
    total = ref(0),
    page = ref(1),
    error = ref(''),
    loading = ref(false)
async function load() {
    loading.value = true
    error.value = ''
    try {
        const result = await api.request<PageResult>(`purchase-orders/${props.record.id}/item-receipts`, {
            query: { page: page.value, per_page: 20 },
        })
        receipts.value = result.data
        total.value = result.meta.total
    } catch (cause) {
        error.value = errorMessage(cause)
    } finally {
        loading.value = false
    }
}
onMounted(load)
watch(page, load)
</script>
<template>
    <section class="panel detail-section">
        <h2>Related records</h2>
        <details open>
            <summary>Item receipts ({{ total }})</summary>
            <div v-for="receipt in receipts" :key="receipt.id" class="history-row">
                <NuxtLink :to="`/item-receipts/${receipt.id}`">{{ receipt.number }}</NuxtLink><time>{{
                    display(receipt.received_date, 'received_date')
                }}</time>
                <span v-if="receipt.status === 'voided'" class="badge">Voided</span>
                <span v-if="receipt.warehouse">{{ receipt.warehouse }}</span>
                <ul>
                    <li v-for="line in receipt.items" :key="line.id">
                        Line {{ line.id }} · {{ line.quantity_to_receive }} received ·
                        <InventoryReference
                            v-if="!receipt.warehouse"
                            resource="stock-posting"
                            :id="line.receiving_location_id"
                        /><span v-if="line.batch"> · Batch {{ line.batch }}</span
                        ><span v-if="line.serials?.length"> · Serials {{ line.serials.join(', ') }}</span>
                    </li>
                </ul>
            </div>
            <p v-if="loading" role="status">Loading item receipts…</p>
            <p v-if="error" class="error" role="alert">{{ error }} <button @click="load">Retry receipts</button></p>
            <p v-if="!total && !loading && !error" class="muted">No items received yet.</p>
            <div v-if="total > 20" class="pagination">
                <button :disabled="page <= 1 || loading" @click="page--">Previous receipts</button
                ><span>Page {{ page }}</span
                ><button :disabled="page * 20 >= total || loading" @click="page++">Next receipts</button>
            </div>
        </details>
        <details>
            <summary>Communication and history</summary>
            <p v-if="record.details?.last_sent_at">
                Last emailed: {{ display(record.details.last_sent_at, 'last_sent_at') }}
            </p>
            <p v-else class="muted">No purchase-order email recorded.</p>
            <p v-for="(email, index) in record.details?.email_history || []" :key="`email-${index}`">
                {{ display(email.created_at, 'created_at') }} · Emailed to {{ email.to
                }}<span v-if="email.cc?.length"> · CC {{ email.cc.join(', ') }}</span>
            </p>
            <p v-for="(entry, index) in record.details?.location_history || []" :key="`location-${index}`">
                {{ display(entry.created_at, 'created_at') }} · {{ entry.actor || 'System' }}
                changed receiving from
                {{ entry.before.warehouse_id ? `location #${entry.before.warehouse_id}` : 'an unassigned location' }}
                to {{ entry.after.warehouse_id ? `location #${entry.after.warehouse_id}` : 'an unassigned location' }}
            </p>
            <p v-for="(entry, index) in record.details?.lifecycle_history || []" :key="index">
                {{ display(entry.created_at, 'created_at') }} · {{ entry.action }} ·
                {{ entry.reason || 'No reason recorded' }}
            </p>
        </details>
    </section>
</template>
