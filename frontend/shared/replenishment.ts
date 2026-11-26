export interface SupplierLink {
    id: number
    product_id: number
    product_name: string
    product_sku: string
    supplier_id: number
    supplier_name: string
    supplier_active: boolean
    supplier_sku: string
    cost_price: string
    currency: string
    minimum_order_quantity: number
    lead_time_days: number
    is_primary: boolean
}
export interface ReplenishmentRow {
    id: number
    product_id: number
    name: string
    sku: string
    stock: number
    min_stock: number
    reorder_point: number
    max_stock: number
    reserved_quantity: number
    available_quantity: number
    on_order_quantity: number
    projected_quantity: number
    suggested_quantity: number
    supplier_id: number | null
    supplier: string | null
    supplier_sku: string
    unit_cost: string
    currency: string | null
    lead_time_days: number
    can_create_draft: boolean
    blocked_reason: string | null
    fingerprint: string
}
export function draftRequest(rows: ReplenishmentRow[], requestId: string, vendorNumbers: Record<string, string>) {
    if (!rows.length || rows.length > 100 || rows.some((row) => !row.can_create_draft))
        throw new Error('Select up to 100 eligible products.')
    const numbers: Record<string, string> = {}
    const used = new Set<string>()
    for (const row of rows) {
        const key = `${row.supplier_id}:${row.currency}`
        if (numbers[key]) continue
        const number = vendorNumbers[key]?.trim() || ''
        if (!number || number.length > 255)
            throw new Error('Enter a Vendor # for each purchase order (maximum 255 characters).')
        const unique = `${row.supplier_id}:${number.toLowerCase()}`
        if (used.has(unique)) throw new Error('Each purchase order for the same vendor needs a unique Vendor #.')
        used.add(unique)
        numbers[key] = number
    }
    return {
        vendor_numbers: numbers,
        request_id: requestId,
        product_ids: rows.map((row) => row.id),
        expected: Object.fromEntries(rows.map((row) => [row.id, row.fingerprint])),
    }
}
