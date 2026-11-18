import type { InventoryLine } from './inventory'
import type { PurchaseOrderItem } from '~/shared/purchaseOrders'
import { emptyPurchaseOrderLine, purchaseOrderLines } from '~/shared/purchaseOrders'

export interface PurchaseOrderPasteRow {
    sourceRow: number
    item: string
    quantity: string
    rate: string
    product_id?: number
}
export interface PurchaseOrderPasteResult {
    valid: boolean
    item: PurchaseOrderItem | null
    quantity: number | null
    rate: string | null
    errors: Record<string, string>
}
export interface PurchaseOrderPasteValidation {
    data: PurchaseOrderPasteResult[]
    valid: boolean
}
function delimiter(text: string): '\t' | ',' {
    let quoted = false,
        tabs = 0,
        content = false
    for (let i = 0; i < text.length; i++) {
        const char = text[i]
        if (char === '"') {
            if (quoted && text[i + 1] === '"') i++
            else quoted = !quoted
            content = true
        } else if (!quoted && (char === '\n' || char === '\r')) {
            if (content) break
            tabs = 0
        } else {
            if (!quoted && char === '\t') tabs++
            if (char?.trim()) content = true
        }
    }
    return tabs ? '\t' : ','
}
export function parsePurchaseOrderPaste(source: string): PurchaseOrderPasteRow[] {
    if (source.length > 1000000) throw new Error('Paste no more than 1 MB of item data at once.')
    const text = source.replace(/^\uFEFF/, ''),
        separator = delimiter(text)
    const records: { cells: string[]; sourceRow: number }[] = []
    let cells: string[] = [],
        field = '',
        quoted = false,
        afterQuote = false,
        physicalRow = 1,
        startRow = 1
    function cell() {
        cells.push(field.trim())
        field = ''
        afterQuote = false
    }
    function record() {
        cell()
        if (cells.some((value) => value !== '')) records.push({ cells, sourceRow: startRow })
        cells = []
        if (records.length > 501) throw new Error('Paste no more than 500 item rows at once.')
    }
    for (let i = 0; i < text.length; i++) {
        const char = text[i]!
        if (quoted) {
            if (char === '"' && text[i + 1] === '"') {
                field += '"'
                i++
            } else if (char === '"') {
                quoted = false
                afterQuote = true
            } else {
                field += char
                if (char === '\n') physicalRow++
            }
        } else if (char === separator) cell()
        else if (char === '\r' || char === '\n') {
            record()
            if (char === '\r' && text[i + 1] === '\n') i++
            physicalRow++
            startRow = physicalRow
        } else if (afterQuote) {
            if (char.trim()) throw new Error(`Row ${startRow}: unexpected text after a quoted value.`)
        } else if (char === '"') {
            if (field.trim()) throw new Error(`Row ${startRow}: quotes must enclose the whole value.`)
            field = ''
            quoted = true
        } else field += char
    }
    if (quoted) throw new Error(`Row ${startRow}: close the quoted value before validating.`)
    record()
    const first = records[0]?.cells.map((value) => value.toLowerCase())
    if (
        first?.length === 3 &&
        first[0] === 'item' &&
        ['quantity', 'qty'].includes(first[1]!) &&
        ['rate', 'unit cost'].includes(first[2]!)
    )
        records.shift()
    if (!records.length) throw new Error('Paste at least one item row.')
    if (records.length > 500) throw new Error('Paste no more than 500 item rows at once.')
    return records.map(({ cells, sourceRow }) => {
        if (cells.length !== 3)
            throw new Error(`Row ${sourceRow}: expected 3 columns (Item, Quantity, Rate), found ${cells.length}.`)
        return { sourceRow, item: cells[0]!, quantity: cells[1]!, rate: cells[2]! }
    })
}
export function purchaseOrderPasteText(rows: PurchaseOrderPasteRow[]): string {
    const quote = (value: string) => (/[\t\r\n"]/.test(value) ? `"${value.replaceAll('"', '""')}"` : value)
    return [
        'Item\tQuantity\tRate',
        ...rows.map((row) => [row.item, row.quantity, row.rate].map(quote).join('\t')),
    ].join('\n')
}
export function appendPurchaseOrderPaste(
    existing: InventoryLine[],
    results: PurchaseOrderPasteResult[],
    nextKey: number,
): InventoryLine[] {
    const kept = purchaseOrderLines(existing)
    if (!results.length || results.some((row) => !row.valid || !row.item || row.quantity == null || row.rate == null))
        throw new Error('Validate and correct every pasted row before appending.')
    if (kept.length + results.length > 500)
        throw new Error(`This purchase order has room for ${Math.max(0, 500 - kept.length)} more lines.`)
    const added = results.map((row) => ({
        product_id: row.item!.id,
        sku: row.item!.sku,
        name: row.item!.name,
        supplier_sku: row.item!.supplier_sku,
        quantity: row.quantity!,
        unit_price: row.rate!,
        _manualRate: true,
        _entryDraft: false,
        _entryTouched: true,
        _entryKey: nextKey++,
    }))
    const lines = [...kept, ...added]
    return lines.length < 500 ? [...lines, emptyPurchaseOrderLine(nextKey)] : lines
}
