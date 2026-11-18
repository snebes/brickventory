<script setup lang="ts">
import type { InventoryRecord } from '~/shared/inventory'
import { display } from '~/utils/inventory'
defineProps<{ record: InventoryRecord }>()
</script>
<template>
    <section class="po-overview">
        <div class="panel detail-section">
            <h2>Primary information</h2>
            <dl class="details-grid">
                <div>
                    <dt>Vendor</dt>
                    <dd><InventoryReference resource="suppliers" :id="record.supplier_id" /></dd>
                </div>
                <div>
                    <dt>Order date</dt>
                    <dd>{{ display(record.details?.order_date || record.created_at, 'order_date') }}</dd>
                </div>
                <div>
                    <dt>Expected receipt date</dt>
                    <dd>{{ display(record.details?.expected_date, 'expected_date') }}</dd>
                </div>
                <div>
                    <dt>Currency</dt>
                    <dd>{{ record.details?.currency || '—' }}</dd>
                </div>
                <div>
                    <dt>Terms</dt>
                    <dd>{{ record.details?.payment_terms || '—' }}</dd>
                </div>
                <div>
                    <dt>Receiving location</dt>
                    <dd>
                        <InventoryReference
                            v-if="record.details?.location_id"
                            resource="locations"
                            :id="record.details.location_id"
                        /><span v-else>Choose when receiving</span>
                    </dd>
                </div>
            </dl>
            <p v-if="record.details?.notes" class="po-memo"><strong>Memo</strong><br />{{ record.details.notes }}</p>
        </div>
        <aside class="panel detail-section po-total">
            <h2>Summary</h2>
            <dl>
                <div v-for="key in ['subtotal', 'discount', 'tax', 'shipping', 'total']" :key="key">
                    <dt>{{ key === 'shipping' ? 'Shipping' : key[0]!.toUpperCase() + key.slice(1) }}</dt>
                    <dd>{{ record[key] ?? '—' }} {{ record.details?.currency || '—' }}</dd>
                </div>
            </dl>
        </aside>
    </section>
</template>
