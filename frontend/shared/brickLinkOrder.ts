import { normalizeDecimal } from './decimal'
import type { PurchaseOrderPasteRow } from './purchaseOrderPaste'

export interface BrickLinkOrder {
    number: string
    seller: string
    date: string
    currency: string
    shipping: string
    tax: string
    discount: string
    total: string
    rows: PurchaseOrderPasteRow[]
}

function field(node: Element, tag: string) {
    return node.querySelector(`:scope > ${tag}`)?.textContent?.trim() ?? ''
}

function amount(order: Element, ...tags: string[]) {
    let units = 0n
    for (const tag of tags) {
        const [whole, fraction = ''] = normalizeDecimal(field(order, tag) || '0').split('.')
        units += BigInt(whole!) * 10000n + BigInt(fraction.padEnd(4, '0'))
    }
    return normalizeDecimal(`${units / 10000n}.${String(units % 10000n).padStart(4, '0')}`)
}

export function parseBrickLinkOrder(source: string): BrickLinkOrder {
    if (/<!DOCTYPE/i.test(source)) throw new Error('BrickLink XML cannot contain a document type declaration.')
    const doc = new DOMParser().parseFromString(source.trim(), 'application/xml')
    if (doc.querySelector('parsererror')) throw new Error('Invalid XML. Paste the complete BrickLink order export.')
    const root = doc.documentElement
    const orders = root.tagName === 'ORDERS' ? root.querySelectorAll(':scope > ORDER') : [root]
    const order = orders[0]
    if (orders.length !== 1 || order?.tagName !== 'ORDER') throw new Error('Paste exactly one BrickLink order.')
    const number = field(order, 'ORDERID')
    if (!number) throw new Error('Missing BrickLink order number (ORDERID).')
    const currency = field(order, 'BASECURRENCYCODE')
    if (!/^[A-Z]{3}$/.test(currency)) throw new Error('Missing or invalid BrickLink base currency.')
    const match = /^(\d{1,2})\/(\d{1,2})\/(\d{4})$/.exec(field(order, 'ORDERDATE'))
    if (!match) throw new Error('Expected a BrickLink order date in MM/DD/YYYY format.')
    const date = `${match[3]}-${match[1]!.padStart(2, '0')}-${match[2]!.padStart(2, '0')}`
    const parsed = new Date(date)
    if (!Number.isFinite(parsed.getTime()) || parsed.toISOString().slice(0, 10) !== date)
        throw new Error('Invalid BrickLink order date.')

    const rows = Array.from(order.querySelectorAll(':scope > ITEM'), (lot, index) => {
        const id = field(lot, 'ITEMID')
        const type = field(lot, 'ITEMTYPE')
        const color = field(lot, 'COLOR')
        if (!id || !type || (type === 'P' && !/^\d+$/.test(color)))
            throw new Error(`Check the item ID, type and color in lot ${index + 1}.`)
        return {
            sourceRow: index + 1,
            item: type === 'P' ? `${id}-${color.padStart(2, '0')}` : id,
            quantity: field(lot, 'QTY'),
            rate: field(lot, 'PRICE'),
        }
    })
    const lots = field(order, 'ORDERLOTS')
    if (!rows.length || (lots && Number(lots) !== rows.length))
        throw new Error('The item count does not match the order. Paste the full XML including all lots.')
    return {
        number, date, currency, rows,
        seller: field(order, 'SELLER'),
        shipping: amount(order, 'ORDERSHIPPING', 'ORDERINSURANCE', 'ORDERADDCHRG1', 'ORDERADDCHRG2'),
        tax: amount(order, 'ORDERSALESTAX', 'ORDERVAT'),
        discount: amount(order, 'ORDERCREDIT', 'ORDERCREDITCOUPON'),
        total: field(order, 'BASEGRANDTOTAL'),
    }
}
