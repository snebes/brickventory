import { describe, expect, it } from 'vitest'
import { normalizeDecimal, displayDecimal, currencyDecimal, decimalProduct } from '../../shared/decimal'
import { formPayload } from '../../utils/inventory'
import { inventoryResources } from '../../shared/inventory'
describe('shared decimal policy', () => {
    it.each([
        ['.07', '0.07', '0.07'],
        ['.1234567890', '0.1235', '0.12'],
        ['1.2349999999', '1.235', '1.24'],
        ['0.0049999999', '0.005', '0.01'],
        ['0.0000499999', '0.00', '0.00'],
        ['0.0000500000', '0.0001', '0.00'],
        ['9.9999999999', '10.00', '10.00'],
        ['9999999999.1234567890', '9999999999.1235', '9999999999.12'],
    ])('rounds %s exactly to storage %s and display %s', (value, stored, shown) => {
        expect(normalizeDecimal(value)).toBe(stored)
        expect(displayDecimal(value)).toBe(shown)
        expect(displayDecimal(stored)).toBe(shown)
    })
    it('multiplies rounded unit rates without floating point or aggregate input limits', () => {
        expect(decimalProduct('.1234567890', 3)).toBe('0.3705')
        expect(decimalProduct('9999999999.1234', 1000000000)).toBe('9999999999123400000.0000')
    })
    it('rejects unsupported precision, exponent notation, negatives and overflow', () => {
        for (const value of ['1.12345678901', '1e-4', '-1', 'NaN', '9999999999.9999999999'])
            expect(() => normalizeDecimal(value)).toThrow()
        expect(normalizeDecimal('-.12345', true)).toBe('-0.1235')
    })
    it('formats currency without converting decimal values through floats', () => {
        expect(currencyDecimal('9007199254740993.125', 'USD')).toBe('$9,007,199,254,740,993.13')
        expect(currencyDecimal('-.005', 'USD')).toBe('-$0.01')
    })
    it('preserves four-decimal prices on unchanged form submission', () => {
        expect(
            formPayload(inventoryResources.products!.fields, {
                name: 'Precise',
                sku: 'P',
                price: '1.2345',
                cost: '.1234567890',
            }),
        ).toMatchObject({ price: '1.2345', cost: '0.1235' })
    })
})
