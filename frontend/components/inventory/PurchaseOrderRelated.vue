<script setup lang="ts">
import type { InventoryRecord } from '~/shared/inventory'
import { display } from '~/utils/inventory'
defineProps<{ record: InventoryRecord }>()
</script>
<template>
    <section class="panel detail-section">
        <h2>Related records</h2>
        <details open>
            <summary>Item receipts ({{ record.details?.receipts?.length || 0 }})</summary>
            <div v-for="(receipt, index) in record.details?.receipts || []" :key="index" class="history-row">
                <strong>Receipt {{ Number(index) + 1 }}</strong
                ><time>{{ display(receipt.created_at, 'created_at') }}</time>
                <ul>
                    <li v-for="line in receipt.items" :key="line.id">
                        Line {{ line.id }} · {{ line.quantity_to_receive }} received ·
                        <InventoryReference resource="locations" :id="line.receiving_location_id" /><span
                            v-if="line.batch"
                        >
                            · Batch {{ line.batch }}</span
                        ><span v-if="line.serials?.length"> · Serials {{ line.serials.join(', ') }}</span>
                    </li>
                </ul>
            </div>
            <p v-if="!record.details?.receipts?.length" class="muted">No items received yet.</p>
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
            <p v-for="(entry, index) in record.details?.lifecycle_history || []" :key="index">
                {{ display(entry.created_at, 'created_at') }} · {{ entry.action }} ·
                {{ entry.reason || 'No reason recorded' }}
            </p>
        </details>
    </section>
</template>
