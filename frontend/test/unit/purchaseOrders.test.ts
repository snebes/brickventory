import { describe, expect, it } from 'vitest'
import { emptyPurchaseOrderLine, purchaseOrderLines, purchaseOrderLineError } from '../../shared/purchaseOrders'
import { linePayload } from '../../utils/inventory'

describe('purchase-order entry rows', () => {
    it('omits only untouched empty entry rows from saves', () => {
        const empty = emptyPurchaseOrderLine(1)
        const saved = { id: 4, product_id: 2, quantity: 3, unit_price: '0.10', received_quantity: 1 }
        expect(purchaseOrderLines([saved, empty])).toEqual([saved])
        expect(linePayload('purchase-orders', [saved, empty], true)[0]).toMatchObject({
            id: 4,
            product_id: 2,
            quantity: 3,
            unit_cost: '0.10',
        })
        expect(() => linePayload('purchase-orders', [empty])).toThrow('Add at least one')
        expect(() => linePayload('purchase-orders', [{ ...empty, _entryTouched: true }])).toThrow('Choose a product')
    })
    it('includes a valid current row on Save without requiring Enter', () => {
        const line = {
            ...emptyPurchaseOrderLine(2),
            product_id: 1 as const,
            _entryTouched: true,
            _manualRate: true,
            supplier_sku: 'V-1',
        }
        expect(purchaseOrderLines([line])).toHaveLength(1)
        expect(linePayload('purchase-orders', [line])[0]).toEqual({
            product_id: 1,
            quantity: 1,
            unit_cost: '0.00',
            supplier_sku: 'V-1',
        })
    })
    it('validates item selection, received quantities and decimal precision before committing', () => {
        const line = { product_id: 1 as const, quantity: 3, unit_price: '0.10', received_quantity: 2 }
        expect(purchaseOrderLineError(line)).toBeNull()
        expect(purchaseOrderLineError({ ...line, product_id: '' })?.field).toBe('product')
        for (const quantity of [0, 1, 2.5, 1000000001])
            expect(purchaseOrderLineError({ ...line, quantity })?.field).toBe('quantity')
        for (const unit_price of ['-1', '1.001', '', '10000000000.00'])
            expect(purchaseOrderLineError({ ...line, unit_price })?.field).toBe('price')
    })
})
