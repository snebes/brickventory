import { describe, expect, it } from 'vitest'
import { formPayload, formValues, linePayload, workflowActions, canEdit, label } from '../../utils/inventory'
import { inventoryResources, navigation } from '../../shared/inventory'

it('uses the order date column on the purchase orders list', () => {
    const columns = inventoryResources['purchase-orders']!.columns
    expect(columns).toContain('order_date')
    expect(columns).not.toContain('created_at')
})

describe('Symfony inventory form contracts', () => {
    it('preserves money strings and converts identifiers and booleans', () => {
        const fields = inventoryResources.products!.fields
        const values = {
            ...formValues(fields),
            name: 'Brick',
            sku: 'PART',
            price: '0.10',
            cost: '0.00',
            min_stock: '3',
        }
        expect(formPayload(fields, values)).toMatchObject({
            price: '0.10',
            min_stock: 3,
            is_active: true,
        })
        expect(formPayload(fields, values)).not.toHaveProperty('stock')
    })
    it('keeps locations free of legacy contact fields and requires a PO vendor number', () => {
        expect(inventoryResources.locations!.fields.map((field) => field.key)).toEqual(['name', 'is_active'])
        expect(
            formPayload(inventoryResources.locations!.fields, {
                name: 'Main',
                address: 'Unused',
                phone: '123',
                email: 'old@example.com',
                notes: 'Unused',
            }),
        ).toEqual({ name: 'Main' })
        expect(inventoryResources.locations!.title).toBe('Locations')
        const fields = inventoryResources['purchase-orders']!.fields
        expect(formPayload(fields, { supplier_id: 1, vendor_number: '00101-A', stock_location_id: '12' }))
            .toMatchObject({ stock_location_id: 12 })
        expect(() => formPayload(fields, { supplier_id: 1 })).toThrow('Vendor # is required')
        expect(formPayload(fields, { supplier_id: 1, vendor_number: '00101-A', stock_location_id: 1 }).vendor_number).toBe(
            '00101-A',
        )
    })
    it('submits sales orders with a sales channel and order-level customer details only', () => {
        const fields = inventoryResources.orders!.fields
        const keys = fields.map((field) => field.key)
        expect(keys).not.toContain('customer_id')
        expect(keys.slice(0, 5)).toEqual([
            'sales_channel_id',
            'channel_order_number',
            'customer_name',
            'customer_email',
            'customer_address',
        ])
        expect(fields.find((field) => field.key === 'sales_channel_id')).toMatchObject({
            resource: 'sales-channels',
            required: true,
            selectable: true,
        })
        const values = {
            ...formValues(fields),
            sales_channel_id: '3',
            channel_order_number: '114-0000001-0000001',
            customer_name: 'Ada Buyer',
            customer_email: 'ada@example.com',
            customer_address: '1 Brick Lane',
            stock_location_id: '2',
        }
        expect(formPayload(fields, values)).toMatchObject({
            sales_channel_id: 3,
            channel_order_number: '114-0000001-0000001',
            customer_name: 'Ada Buyer',
            customer_email: 'ada@example.com',
            customer_address: '1 Brick Lane',
        })
        expect(formPayload(fields, { ...values, channel_order_number: '' })).not.toHaveProperty('channel_order_number')
        expect(() => formPayload(fields, { ...values, sales_channel_id: '' })).toThrow('Sales channel is required')
        expect(() => formPayload(fields, { ...values, customer_name: '' })).toThrow('Customer name is required')
        expect(formValues(fields, { id: 1, sales_channel_id: 3, channel_order_number: 'EB-1' })).toMatchObject({
            sales_channel_id: 3,
            channel_order_number: 'EB-1',
        })
    })
    it('manages sales channels as configurable name and active records', () => {
        const channels = inventoryResources['sales-channels']!
        expect(channels.fields.map((field) => field.key)).toEqual(['name', 'is_active'])
        expect(formPayload(channels.fields, { name: 'BrickLink', is_active: false })).toEqual({
            name: 'BrickLink',
            is_active: false,
        })
        expect(navigation.find((group) => group.label === 'Sales')?.resources).toContain('sales-channels')
        expect(inventoryResources.orders!.columns).toEqual(
            expect.arrayContaining(['sales_channel', 'channel_order_number', 'customer_name']),
        )
        expect(label('channel_order_number')).toBe('Channel order #')
        expect(label('sales_channel')).toBe('Sales channel')
    })
    it('rejects fractional quantities before submitting', () => {
        expect(() => linePayload('orders', [{ product_id: 1, quantity: 1.5, unit_price: '1.00' }])).toThrow(
            'whole-number',
        )
    })
    it('omits line taxes and discounts when saving sales orders', () => {
        const lines = [{
            id: 7,
            product_id: 1,
            quantity: 5,
            unit_price: '0.75',
            tax: '2.00',
            discount_type: 'fixed',
            discount_value: '1.00',
        }]
        expect(linePayload('orders', lines, true)).toEqual([
            { id: 7, product_id: 1, quantity: 5, unit_price: '0.75' },
        ])
    })
    it('uses purchase unit_cost and omits sale discount fields from receipts', () => {
        expect(
            linePayload('purchase-orders', [
                {
                    product_id: '1',
                    quantity: 5,
                    unit_price: '0.75',
                    tax: '5',
                    discount_value: '7',
                    supplier_sku: 'SUP',
                    serialText: 'A\nB',
                },
            ]),
        ).toEqual([
            {
                product_id: 1,
                quantity: 5,
                unit_cost: '0.75',
                supplier_sku: 'SUP',
            },
        ])
    })
    it('preserves purchase-order line IDs only when editing', () => {
        const lines = [{ id: 7, product_id: 1, quantity: 5, received_quantity: 2, unit_price: '0.75' }]
        expect(linePayload('purchase-orders', lines, true)[0]).toEqual({
            id: 7,
            product_id: 1,
            quantity: 5,
            unit_cost: '0.75',
            supplier_sku: '',
        })
        expect(linePayload('purchase-orders', lines)[0]).not.toHaveProperty('id')
        expect(canEdit('purchase-orders', { id: 1, status: 'partially_received' })).toBe(true)
        expect(canEdit('purchase-orders', { id: 1, status: 'received' })).toBe(true)
        expect(canEdit('purchase-orders', { id: 1, status: 'closed' })).toBe(false)
    })
    it('counts absolute quantities including zero without sending financial fields', () => {
        expect(linePayload('stock-audits', [{ product_id: 1, quantity: 0, unit_price: '5.00', tax: '2.00' }])).toEqual([
            { product_id: 1, quantity: 0 },
        ])
    })
    it('omits legacy tracking and internal editor state', () => {
        expect(
            linePayload('stock-transfers', [
                {
                    id: 44,
                    product_id: 1,
                    quantity: 2,
                    batch: 'B',
                    serialText: ' A \n\n B ',
                    received_quantity: 20,
                    expires_at: '2030-01-01',
                },
            ]),
        ).toEqual([{ product_id: 1, quantity: 2 }])
    })
    it('does not offer receipt or line edits on completed documents', () => {
        expect(workflowActions('purchase-orders', { id: 1, status: 'received' })).toEqual(['close'])
        expect(canEdit('orders', { id: 1, status: 'shipped' })).toBe(false)
        expect(canEdit('stock-audits', { id: 1, status: 'draft' })).toBe(false)
    })
    it('gates actions while approval is pending', () => {
        expect(
            workflowActions('orders', { id: 1, status: 'pending', details: { approval_status: 'pending' } }),
        ).toEqual(['approve', 'reject', 'cancel'])
    })
})

describe('inventory proxy path restrictions', () => {
    it('allows only inventory resources without traversal', async () => {
        const { inventoryProxyPath } = await import('../../shared/inventoryProxy')
        expect(inventoryProxyPath('locations')).toBe('stock-locations')
        expect(inventoryProxyPath('locations/4')).toBe('stock-locations/4')
        expect(inventoryProxyPath('sales-channels/4')).toBe('sales-channels/4')
        expect(inventoryProxyPath('bins')).toBeNull()
        expect(inventoryProxyPath('products/1/attachments/2')).toBe('products/1/attachments/2')
        for (const path of [
            '../admin',
            'products//1',
            'products/%2e%2e',
            'admin',
            'https://attacker.invalid',
            'barcode-lookup/%2fadmin',
        ])
            expect(inventoryProxyPath(path)).toBeNull()
        expect(inventoryProxyPath('barcode-lookup/ABC.123%20RED')).toBe('barcode-lookup/ABC.123%20RED')
    })
})

describe('sign-in failures', () => {
    it('distinguishes an API server failure from an unreachable API', async () => {
        const { inventoryLoginFailure } = await import('../../shared/inventoryLoginFailure')
        expect(inventoryLoginFailure(500).statusMessage).toContain('server error')
        expect(inventoryLoginFailure(503).statusMessage).toContain('server error')
        expect(inventoryLoginFailure().statusMessage).toBe('Cannot connect to the inventory service.')
        expect(inventoryLoginFailure(401)).toEqual({
            statusCode: 401,
            statusMessage: 'The email or password was not accepted.',
        })
        expect(inventoryLoginFailure(404).statusMessage).toContain('API was not found')
        expect(inventoryLoginFailure(undefined, 'UNABLE_TO_VERIFY_LEAF_SIGNATURE').statusMessage).toContain(
            'certificate could not be verified',
        )
    })
})
