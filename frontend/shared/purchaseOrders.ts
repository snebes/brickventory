import { normalizeDecimal } from './decimal'
import type { InventoryLine, InventoryRecord, PageResult } from './inventory'

export interface PurchaseOrderItem extends InventoryRecord {
    sku: string
    name: string
    supplier_sku: string
    default_rate: string
    rate_source: 'vendor' | 'item'
    is_active: boolean
}
export interface PurchaseOrderItemResult {
    data: PurchaseOrderItem[]
    meta: PageResult['meta']
}
export function emptyPurchaseOrderLine(key: number): InventoryLine {
    return { product_id: '', quantity: 1, unit_price: '0.00', _entryKey: key, _entryDraft: true, _entryTouched: false }
}
export function purchaseOrderLines(lines: InventoryLine[]): InventoryLine[] {
    return lines.filter((line) => !(line._entryDraft && !line._entryTouched && !line.product_id))
}
export function normalizePurchaseOrderRate(value: unknown): string {
    try {
        return normalizeDecimal(value)
    } catch {
        return String(value ?? '')
    }
}
export function purchaseOrderLineError(
    line: InventoryLine,
): { field: 'product' | 'quantity' | 'price'; message: string } | null {
    if (!Number.isSafeInteger(Number(line.product_id)) || Number(line.product_id) < 1)
        return { field: 'product', message: 'Select an existing item from the search results.' }
    if (
        !Number.isInteger(Number(line.quantity)) ||
        Number(line.quantity) < 1 ||
        Number(line.quantity) < (line.received_quantity || 0) ||
        Number(line.quantity) > 1000000000
    )
        return { field: 'quantity', message: 'Enter a whole-number quantity that covers received units.' }
    if (!/^\d{1,10}(?:\.\d{1,4})?$/.test(normalizePurchaseOrderRate(line.unit_price)))
        return { field: 'price', message: 'Enter a rate with at most 10 decimal places.' }
    return null
}
