import { describe, it, expect } from 'vitest'
import {
    parsePurchaseOrderPaste,
    purchaseOrderPasteText,
    appendPurchaseOrderPaste,
} from '../../shared/purchaseOrderPaste'
import { emptyPurchaseOrderLine } from '../../shared/purchaseOrders'

describe('pasted PO rows', () => {
    it('parses Excel tabs, optional headers, BOM, CRLF and blank rows without losing SKU zeroes', () => {
        expect(
            parsePurchaseOrderPaste('\uFEFFItem\tQuantity\tRate\r\n000012\t3\t0.75\r\n\t\t\r\nVENDOR-1\t2\t1.00'),
        ).toEqual([
            { sourceRow: 2, item: '000012', quantity: '3', rate: '0.75' },
            { sourceRow: 4, item: 'VENDOR-1', quantity: '2', rate: '1.00' },
        ])
    })
    it('accepts sales-order Unit Price headers and preserves them when returning to paste', () => {
        const rows = parsePurchaseOrderPaste('Item,Quantity,Unit Price\nPART-1,2,.1234567890', 'Unit price')
        expect(rows).toEqual([{ sourceRow: 2, item: 'PART-1', quantity: '2', rate: '.1234567890' }])
        expect(purchaseOrderPasteText(rows, 'Unit price')).toBe('Item\tQuantity\tUnit price\nPART-1\t2\t.1234567890')
        expect(() => parsePurchaseOrderPaste('PART-1,2', 'Unit price')).toThrow('Item, Quantity, Unit price')
    })
    it('supports CSV quotes, quoted delimiters/newlines and escaped quotes', () => {
        expect(parsePurchaseOrderPaste('"A,B",2,0.50\n"A""B",1,1.25')[0]?.item).toBe('A,B')
        expect(parsePurchaseOrderPaste('"A,B",2,0.50\n"A""B",1,1.25')[1]?.item).toBe('A"B')
        const rows = parsePurchaseOrderPaste('"A\nB"\t1\t2.00')
        expect(rows[0]?.item).toBe('A\nB')
        expect(parsePurchaseOrderPaste(purchaseOrderPasteText(rows))[0]?.item).toBe('A\nB')
    })
    it('retains invalid data for review and rejects structurally broken pastes', () => {
        expect(parsePurchaseOrderPaste('MISSING,not-a-number,bad-rate')[0]).toMatchObject({
            quantity: 'not-a-number',
            rate: 'bad-rate',
        })
        for (const source of ['', 'A,1', 'A,1,2,extra', '"A,1,2', '"A"x,1,2'])
            expect(() => parsePurchaseOrderPaste(source)).toThrow()
        expect(parsePurchaseOrderPaste(Array(1501).fill('A,1,2').join('\n'))).toHaveLength(1501)
        expect(
            parsePurchaseOrderPaste(
                Array(5001)
                    .fill(`${'A'.repeat(250)},1,2`)
                    .join('\n'),
            ),
        ).toHaveLength(5001)
    })
    it('appends separate lines without changing existing IDs, quantities, tracking, prices or in-progress data', () => {
        const line = {
            id: 8,
            product_id: 1 as const,
            quantity: 5,
            received_quantity: 3,
            unit_price: '9.00',
            batch: 'OLD',
            _entryKey: 1,
        }
        const partial = { ...emptyPurchaseOrderLine(2), _entryTouched: true, _itemQuery: 'unfinished' }
        const existing = [line, partial, emptyPurchaseOrderLine(3)]
        const before = JSON.stringify(existing)
        const item = {
            id: 1,
            sku: 'PART',
            name: 'Part',
            supplier_sku: 'V-PART',
            default_rate: '4.00',
            rate_source: 'item' as const,
            is_active: true,
        }
        const valid = { valid: true, item, quantity: 2, rate: '0.75', errors: {} }
        const result = appendPurchaseOrderPaste(existing, [valid, valid], 4)
        expect(JSON.stringify(existing)).toBe(before)
        expect(result[0]).toBe(line)
        expect(result[1]).toBe(partial)
        expect(result.slice(2, 4).map((l) => [l.product_id, l.quantity, l.unit_price])).toEqual([
            [1, 2, '0.75'],
            [1, 2, '0.75'],
        ])
        expect(result.slice(2, 4).some((l) => l.id)).toBe(false)
        expect(result[4]?._entryTouched).toBe(false)
    })
    it('rejects invalid batches and appends beyond the old capacity without changing existing lines', () => {
        expect(() => appendPurchaseOrderPaste([], [], 1)).toThrow('Validate')
        expect(() =>
            appendPurchaseOrderPaste(
                [],
                [{ valid: false, item: null, quantity: null, rate: null, errors: { item: 'Missing' } }],
                1,
            ),
        ).toThrow('Validate')
        const item = {
            id: 1,
            sku: 'P',
            name: 'P',
            supplier_sku: '',
            default_rate: '1.00',
            rate_source: 'item' as const,
            is_active: true,
        }
        const existing = Array(1500).fill({ product_id: 1, quantity: 1 })
        const appended = appendPurchaseOrderPaste(
            existing,
            [{ valid: true, item, quantity: 1, rate: '1.00', errors: {} }],
            1501,
        )
        expect(appended).toHaveLength(1502)
        expect(appended[0]).toBe(existing[0])
        expect(appended[1500]?.unit_price).toBe('1.00')
        expect(appended[1501]?._entryDraft).toBe(true)
    })
})
