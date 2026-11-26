import { normalizeDecimal, displayDecimal } from '~/shared/decimal'
import { purchaseOrderLines } from '~/shared/purchaseOrders'
import type { Field, InventoryRecord } from '~/shared/inventory'

export function errorMessage(error: any): string {
    return (
        error?.data?.message ||
        error?.data?.data?.message ||
        error?.data?.statusMessage ||
        error?.statusMessage ||
        error?.message ||
        'The request failed. Please try again.'
    )
}
export function label(key: string): string {
    const buckets: Record<string, string> = {
        quantityOnOrder: 'On order',
        quantityOnHand: 'On hand',
        quantityAvailable: 'Available',
        quantityBackOrdered: 'Backordered',
        quantityCommitted: 'Committed',
    }
    if (buckets[key]) return buckets[key]
    const storage: Record<string, string> = {
        warehouse_id: 'Location',
        stock_location: 'Location',
        stock_location_id: 'Location',
        warehouse: 'Location',
        location_id: 'Location',
        location: 'Location',
        from_location_id: 'From location',
        to_location_id: 'To location',
        receiving_location_id: 'Receiving location',
        receiving_bin_id: 'Receiving location',
    }
    if (storage[key]) return storage[key]
    if (key === 'vendor_number') return 'Vendor #'
    return key
        .replaceAll('_', ' ')
        .replace(/\bid\b/g, 'ID')
        .replace(/^./, (value) => value.toUpperCase())
}
export function display(value: any, key = ''): string {
    if (value === undefined || value === null || value === '') return '—'
    if (
        [
            'price',
            'cost',
            'unit_price',
            'unit_cost',
            'cost_price',
            'rate',
            'default_rate',
            'line_amount',
            'subtotal',
            'total',
            'discount',
            'discount_value',
            'tax',
            'shipping',
            'amount',
            'amount_paid',
            'balance_due',
            'credit_limit',
            'total_value',
            'cost_value',
        ].includes(key)
    )
        return displayDecimal(value)
    if (typeof value === 'boolean') return value ? 'Active' : 'Inactive'
    if (key.endsWith('_at') || key.endsWith('_date')) {
        const date = new Date(value)
        if (!Number.isNaN(date.getTime()))
            return date.toLocaleDateString('en-US', { dateStyle: 'medium', timeZone: 'UTC' })
    }
    if (typeof value === 'object') return JSON.stringify(value)
    return String(value).replaceAll('_', ' ')
}
export function formValues(fields: Field[], record?: InventoryRecord): Record<string, any> {
    return Object.fromEntries(
        fields.map((field) => {
            let value =
                (field.detail ? record?.details?.[field.key] : record?.[field.key]) ?? record?.details?.[field.key]
            if (value == null)
                value =
                    field.type === 'checkbox'
                        ? field.key === 'is_active'
                        : field.type === 'money'
                          ? '0.00'
                          : field.key === 'tracking'
                            ? 'none'
                            : ''
            if (['json'].includes(field.type || '')) value = value ? JSON.stringify(value, null, 2) : ''
            return [field.key, value]
        }),
    )
}
export function formPayload(fields: Field[], values: Record<string, any>): Record<string, any> {
    const result: Record<string, any> = {}
    for (const field of fields) {
        const value = values[field.key]
        if (value === '' || value == null) {
            if (field.required) throw new Error(`${field.label} is required.`)
            continue
        }
        if (['json'].includes(field.type || '')) {
            try {
                result[field.key] = JSON.parse(value)
            } catch {
                throw new Error(`${field.label} must contain valid JSON.`)
            }
        } else if (['number', 'integer'].includes(field.type || '') || field.resource) {
            const number = Number(value)
            if (!Number.isSafeInteger(number)) throw new Error(`${field.label} must be a whole number.`)
            result[field.key] = number
        } else if (field.type === 'money') {
            result[field.key] = normalizeDecimal(value)
        } else result[field.key] = value
    }
    return result
}
export function canEdit(resource: string, record: InventoryRecord): boolean {
    if (resource === 'orders')
        return ['pending', 'processing', 'pending_fulfillment', 'partially_fulfilled', 'fulfilled'].includes(
            record.status || '',
        )
    if (resource === 'purchase-orders')
        return ['pending_receipt', 'partially_received', 'received'].includes(record.status || '')
    if (['stock-transfers'].includes(resource)) return record.status === 'draft'
    return ![
        'stock-audits',
        'item-receipts',
        'order-returns',
        'stock-adjustments',
        'stock-balances',
        'stock-movements',
    ].includes(resource)
}
export function workflowActions(resource: string, record: InventoryRecord): string[] {
    const state = record.status || ''
    const approval = record.details?.approval_status
    if (resource !== 'purchase-orders' && approval === 'pending') return ['approve', 'reject', 'cancel']
    if (resource === 'orders' && state === 'processing' && record.items?.some((line) => line.shipped_quantity > 0))
        return ['ship']
    if (resource === 'orders' && ['pending_fulfillment', 'partially_fulfilled', 'fulfilled', 'closed'].includes(state))
        return state === 'closed' ? ['reopen'] : state === 'fulfilled' ? ['close'] : ['close', 'cancel']
    if (resource === 'orders')
        return (
            (
                {
                    pending: ['process', 'cancel', 'submit'],
                    processing: ['ship', 'cancel', 'submit'],
                    shipped: ['deliver', 'revert-shipment'],
                    delivered: [],
                    cancelled: [],
                } as Record<string, string[]>
            )[state] || []
        )
    if (resource === 'purchase-orders')
        return (
            (
                {
                    pending_receipt: ['receive', 'close'],
                    partially_received: ['receive', 'close'],
                    received: ['close'],
                    closed: ['reopen'],
                } as Record<string, string[]>
            )[state] || []
        )
    if (resource === 'stock-transfers')
        return (
            (
                {
                    draft: ['prepare', 'ship', 'complete', 'cancel', 'submit'],
                    prepared: ['ship', 'complete', 'cancel'],
                    shipped: ['complete'],
                } as Record<string, string[]>
            )[state] || []
        )
    if (resource === 'stock-audits') return state === 'draft' ? ['complete', 'cancel'] : []
    if (resource === 'order-returns')
        return (
            ({ requested: ['approve', 'cancel'], approved: ['receive', 'cancel'] } as Record<string, string[]>)[
                state
            ] || []
        )
    return []
}

export function linePayload(resource: string, lines: any[], preserveIds = false): any[] {
    if (['purchase-orders', 'orders'].includes(resource)) lines = purchaseOrderLines(lines)
    if (!lines.length) throw new Error('Add at least one line item.')
    return lines.map((line) => {
        if (!Number.isInteger(Number(line.product_id)) || Number(line.product_id) < 1)
            throw new Error('Choose a product on every line.')
        if (!Number.isInteger(Number(line.quantity)) || Number(line.quantity) < (resource === 'stock-audits' ? 0 : 1))
            throw new Error('Enter a valid whole-number quantity on every line.')
        const result: Record<string, any> = { product_id: Number(line.product_id), quantity: Number(line.quantity) }
        if (preserveIds && line.id != null) {
            if (!Number.isSafeInteger(line.id) || line.id < 1) throw new Error('Invalid document line ID.')
            result.id = line.id
        }
        if (['orders', 'purchase-orders'].includes(resource)) {
            result[resource === 'orders' ? 'unit_price' : 'unit_cost'] = normalizeDecimal(line.unit_price)
        }
        if (resource === 'orders')
            for (const key of ['tax', 'discount_type', 'discount_value'])
                if (line[key] !== '' && line[key] != null) result[key] = String(line[key])
        if (resource === 'purchase-orders' && line.supplier_sku) result.supplier_sku = line.supplier_sku
        if (resource === 'purchase-orders' && preserveIds && line.id != null) {
            // An explicit empty value clears editable metadata instead of retaining the old value.
            result.supplier_sku = line.supplier_sku || ''
        }
        return result
    })
}

export function referenceResource(resource: string, key: string): string | undefined {
    return (
        {
            product_id: 'products',
            customer_id: 'customers',
            supplier_id: 'suppliers',
            warehouse_id: 'locations',
            category_id: 'categories',
            location_id: 'stock-posting',
            from_location_id: 'stock-posting',
            to_location_id: 'stock-posting',
            order_id: 'orders',
            purchase_order_id: 'purchase-orders',
            item_receipt_id: 'item-receipts',
            parent_id: resource,
        } as Record<string, string>
    )[key]
}
