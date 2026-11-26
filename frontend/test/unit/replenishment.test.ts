import { describe, expect, it } from 'vitest'
import { draftRequest, type ReplenishmentRow } from '../../shared/replenishment'

describe('replenishment review', () => {
    it('sends reviewed fingerprints and stable request IDs instead of client pricing', () => {
        const result = draftRequest(
            [
                {
                    id: 1,
                    fingerprint: 'a'.repeat(64),
                    can_create_draft: true,
                    unit_cost: '0.10',
                    supplier_id: 2,
                    currency: 'USD',
                } as ReplenishmentRow,
            ],
            'request-id',
            { '2:USD': '101' },
        )
        expect(result).toEqual({
            request_id: 'request-id',
            product_ids: [1],
            expected: { 1: 'a'.repeat(64) },
            vendor_numbers: { '2:USD': '101' },
        })
        expect(result).not.toHaveProperty('unit_cost')
    })
    it('requires distinct vendor references for separate currency groups of one vendor', () => {
        const one = { id: 1, can_create_draft: true, supplier_id: 2, currency: 'USD' } as ReplenishmentRow
        const two = { ...one, id: 2, currency: 'EUR' }
        expect(() => draftRequest([one], 'id', {})).toThrow('Vendor #')
        expect(() => draftRequest([one, two], 'id', { '2:USD': '101', '2:EUR': '101' })).toThrow('unique')
        expect(
            draftRequest([one, { ...two, supplier_id: 3 }], 'id', { '2:USD': '101', '3:EUR': '101' }).vendor_numbers,
        ).toEqual({ '2:USD': '101', '3:EUR': '101' })
    })
    it('rejects blocked, empty and oversized selections', () => {
        expect(() => draftRequest([], 'id', {})).toThrow('eligible')
        expect(() => draftRequest([{ id: 1, can_create_draft: false } as ReplenishmentRow], 'id', {})).toThrow(
            'eligible',
        )
        expect(() =>
            draftRequest(
                Array.from({ length: 101 }, (_, id) => ({ id, can_create_draft: true }) as ReplenishmentRow),
                'id',
                {},
            ),
        ).toThrow('100')
    })
})
