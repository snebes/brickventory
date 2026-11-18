import { test, expect, type Page } from '@playwright/test'
const backend = 'http://127.0.0.1:4318'
async function login(page: Page) {
    await page.goto('/login')
    await page.getByLabel('Workspace access token').fill('frontend-test-token')
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Dashboard', exact: true })).toBeVisible()
}
async function choose(page: Page, id: string, value = '1') {
    await expect(page.locator(`#${id}`)).toBeAttached()
    if ((await page.locator(`#${id}`).getAttribute('role')) === 'combobox') {
        await page.locator(`#${id}`).fill('BRICK-RED')
        await page.getByRole('option').filter({ hasText: 'BRICK-RED' }).click()
        return
    }
    await expect(page.locator(`#${id} option[value="${value}"]`)).toBeAttached()
    await page.locator(`#${id}`).selectOption(value)
}
test.beforeEach(async ({ request }) => {
    await request.get(`${backend}/__reset`)
})

test('requires sign-in, protects the proxy, and never exposes the shared token', async ({ page, request }) => {
    expect((await request.get('/api/inventory/products')).status()).toBe(401)
    await page.goto('/products')
    await expect(page).toHaveURL(/\/login$/)
    await page.getByLabel('Workspace access token').fill('wrong')
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()
    await expect(page.getByRole('alert')).toContainText('not accepted')
    await page.getByLabel('Workspace access token').fill('backend-error')
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()
    await expect(page.getByRole('alert')).toContainText('server error')
    await expect(page.getByRole('alert')).not.toContainText('Private database diagnostic')
    await login(page)
    const cookies = await page.context().cookies()
    const session = cookies.find((cookie) => cookie.name === 'brickventory-session')!
    expect(session.httpOnly).toBe(true)
    expect(session.sameSite).toBe('Strict')
    expect(session.value).not.toContain('frontend-test-token')
    await page.screenshot({ path: '/tmp/brickventory-overview.png', fullPage: true, animations: 'disabled' })
    expect(await page.evaluate(() => JSON.stringify({ ...localStorage }))).not.toContain('frontend-test-token')
    const response = await page.request.get('/api/inventory/products')
    expect(response.status()).toBe(200)
    const crossSite = await page.request.post('/api/inventory/products', {
        headers: { Origin: 'https://attacker.invalid' },
        data: { name: 'Bad', sku: 'BAD' },
    })
    expect(crossSite.status()).toBe(403)
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.requests.every((entry: any) => !entry.cookie)).toBe(true)
    await page.getByRole('button', { name: 'Sign out', exact: true }).click()
    await expect(page).toHaveURL(/\/login$/)
    expect((await page.request.get('/api/inventory/products')).status()).toBe(401)
})

test('creates and edits a product using the Symfony payload', async ({ page, request }) => {
    await login(page)
    await page.goto('/products/new')
    await page.getByLabel('Name *', { exact: true }).fill('New brick')
    await page.getByLabel('SKU *', { exact: true }).fill('NEW-1')
    await page.getByLabel('Selling price').fill('0.10')
    await page.getByRole('button', { name: 'Save product', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'New brick', exact: true })).toBeVisible()
    await page.getByRole('link', { name: 'Edit', exact: true }).click()
    await page.getByLabel('Name *', { exact: true }).fill('Updated brick')
    await page.getByRole('button', { name: 'Save product', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Updated brick', exact: true })).toBeVisible()
    const state = await (await request.get(`${backend}/__state`)).json()
    const create = state.requests.find((entry: any) => entry.method === 'POST' && entry.path === '/api/v1/products')
    expect(create.body.price).toBe('0.10')
    expect(create.body).not.toHaveProperty('id')
    expect(create.body).not.toHaveProperty('stock')
})

test('creates an order, processes it, partially ships, and records payment', async ({ page, request }) => {
    await login(page)
    await page.goto('/orders/new')
    await page.getByLabel('Customer name', { exact: true }).fill('Walk-in buyer')
    await choose(page, 'field-location_id')
    await page.getByRole('button', { name: '+ Add line', exact: true }).click()
    await choose(page, 'product-0')
    await page.locator('#quantity-0').fill('3')
    await page.getByLabel('Unit price *', { exact: true }).fill('1.25')
    await page.getByRole('button', { name: 'Save order', exact: true }).click()
    await expect(page.getByRole('heading', { name: /ORDERS-1/ })).toBeVisible()
    await page.getByRole('button', { name: 'Process', exact: true }).click()
    await page.getByRole('button', { name: 'Confirm process', exact: true }).click()
    await page.getByRole('button', { name: 'Ship', exact: true }).click()
    await page.getByLabel('Quantity (up to 3)').fill('1')
    await page.getByRole('button', { name: 'Confirm ship', exact: true }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await page.getByRole('button', { name: 'Record payment', exact: true }).click()
    await page.getByLabel('Amount', { exact: true }).fill('2.50')
    await page.getByRole('button', { name: 'Confirm pay', exact: true }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records.orders[0].items[0].shipped_quantity).toBe(1)
    expect(state.requests.find((entry: any) => entry.path.endsWith('/ship')).body).toEqual({
        items: [{ id: 1, quantity: 1 }],
    })
})

test('receives a purchase order immediately after saving by document line ID', async ({ page, request }) => {
    await login(page)
    await page.goto('/purchase-orders/new')
    await page.getByRole('combobox', { name: 'Vendor *', exact: true }).fill('Brick')
    await page.getByRole('option', { name: 'Brick supply', exact: true }).click()
    await page.getByRole('button', { name: '+ Add line', exact: true }).click()
    await choose(page, 'product-0')
    await page.locator('#quantity-0').fill('5')
    await page.locator('#price-0').fill('0.75')
    await page.getByRole('button', { name: 'Save purchase order', exact: true }).click()
    await page.getByRole('button', { name: 'Receive', exact: true }).click()
    await page.getByLabel('Quantity (up to 5)').fill('2')
    await choose(page, 'receive-1', '2')
    await page.getByRole('button', { name: 'Confirm receive', exact: true }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders'][0].status).toBe('partially_received')
    expect(state.requests.find((entry: any) => entry.path.endsWith('/receive')).body).toEqual({
        items: [{ id: 1, quantity_to_receive: 2, receiving_location_id: 2 }],
    })
})

test('supports mobile navigation without horizontal page overflow', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 })
    await login(page)
    await page.getByRole('button', { name: 'Toggle navigation' }).click()
    await page.getByRole('link', { name: 'Stock transfers', exact: true }).click()
    await expect(page.getByRole('heading', { name: /Stock transfers/ })).toBeVisible()
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
    await page.screenshot({ path: '/tmp/brickventory-mobile.png', fullPage: true, animations: 'disabled' })
})

test('creates contacts and completes a stock transfer', async ({ page, request }) => {
    await login(page)
    for (const [resource, name] of [
        ['customers', 'New customer'],
        ['suppliers', 'New supplier'],
    ]) {
        await page.goto(`/${resource}/new`)
        await page.getByLabel('Name *', { exact: true }).fill(name!)
        if (resource === 'customers') await page.getByLabel('Email', { exact: true }).fill(`${resource}@example.com`)
        await page
            .getByRole('button', { name: `Save ${resource === 'customers' ? 'customer' : 'vendor'}`, exact: true })
            .click()
        await expect(page.getByRole('heading', { name, exact: true })).toBeVisible()
    }
    await page.goto('/stock-transfers/new')
    await choose(page, 'field-from_location_id')
    await choose(page, 'field-to_location_id', '2')
    await page.getByRole('button', { name: '+ Add line', exact: true }).click()
    await choose(page, 'product-0')
    await page.locator('#quantity-0').fill('2')
    await page.getByRole('button', { name: 'Save stock transfer', exact: true }).click()
    for (const action of ['Prepare', 'Ship', 'Complete']) {
        await page.getByRole('button', { name: action, exact: true }).click()
        await page.getByRole('button', { name: `Confirm ${action.toLowerCase()}`, exact: true }).click()
        await expect(page.getByRole('dialog')).toHaveCount(0)
    }
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['stock-transfers'][0].status).toBe('completed')
    expect(
        state.requests.find((entry: any) => entry.method === 'POST' && entry.path === '/api/v1/stock-transfers').body
            .items,
    ).toEqual([{ product_id: 1, quantity: 2 }])
})

test('creates a zero physical count and a customer return request', async ({ page, request }) => {
    await login(page)
    await page.goto('/stock-audits/new')
    await choose(page, 'field-location_id')
    await page.getByRole('button', { name: '+ Add line', exact: true }).click()
    await choose(page, 'product-0')
    await page.locator('#quantity-0').fill('0')
    await page.getByRole('button', { name: 'Save stock count', exact: true }).click()
    await page.getByRole('button', { name: 'Complete', exact: true }).click()
    await page.getByRole('button', { name: 'Confirm complete', exact: true }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await page.request.post('/api/inventory/orders', {
        data: { customer_name: 'Buyer', location_id: 1, items: [{ product_id: 1, quantity: 3, unit_price: '1.25' }] },
    })
    await page.request.post('/api/inventory/orders/1/process', { data: {} })
    await page.request.post('/api/inventory/orders/1/ship', { data: { items: [{ id: 1, quantity: 3 }] } })
    await page.goto('/order-returns/new')
    await choose(page, 'field-order_id')
    await page.getByLabel('Return quantity', { exact: true }).fill('1')
    await choose(page, 'return-location-0', '2')
    await page.getByRole('button', { name: 'Save return request', exact: true }).click()
    await expect(page.getByRole('heading', { name: /ORDER-RETURNS-1/ })).toBeVisible()
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(
        state.requests.find((entry: any) => entry.method === 'POST' && entry.path === '/api/v1/order-returns').body
            .items,
    ).toEqual([{ id: 1, quantity: 1, receiving_location_id: 2 }])
})

test('uses a flat product catalog with no variation entry points', async ({ page, request }) => {
    await login(page)
    await page.goto('/products/1')
    await expect(page.getByRole('link', { name: 'New variant' })).toHaveCount(0)
    await page.goto('/products/new')
    await expect(page.getByText('Product options', { exact: true })).toHaveCount(0)
    await page.goto('/purchase-orders/new')
    await page.getByRole('button', { name: '+ Add line', exact: true }).click()
    await choose(page, 'product-0')
    await expect(page.getByLabel('Variant', { exact: true })).toHaveCount(0)
    await expect(page.getByRole('navigation').getByText('Variants', { exact: true })).toHaveCount(0)
    const response = await page.request.get('/api/inventory/variants')
    expect(response.status()).toBe(400)
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.requests.some((entry: any) => entry.path.includes('/variants'))).toBe(false)
})

test('dashboard metrics, stock review, reorder drafts and browser preferences', async ({ page, request }) => {
    await login(page)
    await expect(page.getByTestId('dashboard-metric-products')).toContainText('1')
    await expect(page.getByTestId('dashboard-metric-value')).toContainText('$2.50')
    await expect(page.getByTestId('dashboard-metric-revenue')).toContainText('€5.00')
    await expect(page.getByRole('heading', { name: 'Replenishment', exact: true })).toBeVisible()
    await page.getByRole('button', { name: 'Review stock: Red brick' }).click()
    await expect(page.getByRole('dialog')).toContainText('3 units below')
    await page.getByRole('link', { name: 'Prepare purchase order', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'New purchase order', exact: true })).toBeVisible()
    await expect(page.locator('#field-supplier_id')).toHaveValue('Brick supply')
    await expect(page.locator('#product-0')).toHaveValue('BRICK-RED')
    await expect(page.locator('#quantity-0')).toHaveValue('3')
    await expect(page.locator('#price-0')).toHaveValue('0.50')
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders']).toHaveLength(0)
    await page.goto('/')
    await page.getByRole('button', { name: 'Customize', exact: true }).click()
    await page.getByRole('dialog').getByLabel('Recent products', { exact: true }).uncheck()
    await page.getByRole('button', { name: 'Save dashboard', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Recent products', exact: true })).toHaveCount(0)
    await page.reload()
    await expect(page.getByRole('heading', { name: 'Recent products', exact: true })).toHaveCount(0)
    await page.screenshot({ path: '/tmp/brickventory-dashboard.png', fullPage: true, animations: 'disabled' })
    await page.setViewportSize({ width: 390, height: 844 })
    await expect(page.getByRole('heading', { name: 'Replenishment', exact: true })).toBeVisible()
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
    await page.screenshot({ path: '/tmp/brickventory-dashboard-mobile.png', fullPage: true, animations: 'disabled' })
})

test('links a primary supplier and reviews replenishment before creating a draft', async ({ page, request }) => {
    await login(page)
    await page.goto('/products/1')
    await page.getByRole('button', { name: '+ Link supplier', exact: true }).click()
    await choose(page, 'catalog-supplier')
    await page.locator('#catalog-cost').fill('0.50')
    await page.locator('#catalog-currency').fill('USD')
    await page.getByRole('button', { name: 'Save supplier terms', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Link supplier', exact: true })).toHaveCount(0)
    await expect(page.locator('#suppliers')).toContainText('Brick supply')
    await page.goto('/replenishment')
    await page.getByLabel('Search products or suppliers', { exact: true }).fill('Red')
    await page.getByRole('combobox', { name: 'Readiness', exact: true }).selectOption('true')
    await page.getByRole('button', { name: 'Filter suggestions', exact: true }).click()
    await page.getByRole('checkbox', { name: 'Select Red brick', exact: true }).check()
    await page.getByRole('button', { name: 'Review 1 selected', exact: true }).click()
    await expect(page.getByRole('dialog')).toContainText('0.50 USD')
    let state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders']).toHaveLength(0)
    await page.getByRole('button', { name: 'Create purchase orders', exact: true }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(page.getByRole('heading', { name: '1 purchase order created', exact: true })).toBeVisible()
    state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders']).toHaveLength(1)
    const draftCall = state.requests.find((entry: any) => entry.path === '/api/v1/replenishment/drafts')
    expect(
        state.requests.some(
            (entry: any) =>
                entry.path === '/api/v1/replenishment' &&
                entry.query.eligible === 'true' &&
                entry.query.search === 'Red',
        ),
    ).toBe(true)
    expect(draftCall.body.expected).toEqual({ 1: 'a'.repeat(64) })
    expect(draftCall.body.request_id).toMatch(/^[a-f0-9-]{36}$/)
    await expect(page.getByRole('heading', { name: 'No replenishment needed', exact: true })).toBeVisible()
})

test('bulk adjusts prices, duplicates a product and configures warehouse levels', async ({ page, request }) => {
    await login(page)
    await page.goto('/products')
    await page.getByRole('checkbox', { name: 'Select Red brick', exact: true }).check()
    await page.getByLabel('Adjustment value', { exact: true }).fill('10')
    await page.getByRole('button', { name: 'Review bulk operation', exact: true }).click()
    await page.getByRole('button', { name: 'Confirm bulk price', exact: true }).click()
    await expect(page.getByText('1.38', { exact: true })).toBeVisible()
    await page.goto('/products/1')
    await page.getByRole('button', { name: 'Duplicate product', exact: true }).click()
    await page.getByLabel('New SKU', { exact: true }).fill('COPY-RED')
    await page.getByRole('button', { name: 'Create product copy', exact: true }).click()
    await expect(page).toHaveURL(/\/products\/2$/)
    await page.getByLabel('min stock', { exact: true }).fill('5')
    await page.getByLabel('max stock', { exact: true }).fill('20')
    await page.getByRole('button', { name: 'Save Main warehouse levels', exact: true }).click()
    await page.getByRole('combobox', { name: 'Active warehouse', exact: true }).selectOption('1')
    await page.goto('/stock-balances')
    await expect
        .poll(async () => {
            const state = await (await request.get(`${backend}/__state`)).json()
            return state.requests.some((r: any) => r.path === '/api/v1/stock-balances' && r.query.warehouse_id === '1')
        })
        .toBe(true)
})

test('schedules, records and reviews a physical stock count', async ({ page }) => {
    await login(page)
    await page.goto('/cycle-counts')
    await page.getByRole('button', { name: 'New count schedule', exact: true }).click()
    await page.getByLabel('Schedule name', { exact: true }).fill('Weekly bins')
    await page.getByRole('button', { name: 'Save schedule', exact: true }).click()
    await page.getByRole('button', { name: 'Run count now', exact: true }).click()
    await page.getByRole('status').getByRole('link', { name: 'COUNT-1', exact: true }).click()
    await page.getByLabel('Physical quantity', { exact: true }).fill('8')
    await page.getByRole('button', { name: 'Record count for line 1', exact: true }).click()
    await page.getByRole('button', { name: 'Review line 1', exact: true }).click()
    await expect(page.getByText('Expected 10 · Counted 8 · Reviewed', { exact: true })).toBeVisible()
    await page.locator('summary').filter({ hasText: 'Count history' }).click()
    await expect(page.getByText(/8 units/)).toBeVisible()
})

test('registers and reserves serial stock', async ({ page, request }) => {
    await login(page)
    await request.patch(`${backend}/api/v1/products/1`, {
        headers: { Authorization: 'Bearer frontend-test-token' },
        data: { tracking: 'serial' },
    })
    await page.goto('/products/1')
    await page.getByRole('button', { name: 'Register serial', exact: true }).click()
    await page.getByLabel('Serial number', { exact: true }).fill('SER-100')
    await choose(page, 'serial-location')
    await page.getByRole('button', { name: 'Save serial registration', exact: true }).click()
    await page.getByRole('combobox', { name: 'Availability', exact: true }).selectOption('reserved')
    await page.getByRole('button', { name: 'Save SER-100', exact: true }).click()
    await expect
        .poll(async () => {
            const state = await (await request.get(`${backend}/__state`)).json()
            return state.requests.some(
                (r: any) => r.method === 'PATCH' && r.path.endsWith('/serials/SER-100') && r.body.status === 'reserved',
            )
        })
        .toBe(true)
})

test('fulfillment shows shipment documents and updates tracking', async ({ page, request }) => {
    await login(page)
    const headers = { Authorization: 'Bearer frontend-test-token' }
    const order = await (
        await request.post(`${backend}/api/v1/orders`, {
            headers,
            data: { customer_name: 'Buyer', location_id: 1, items: [{ product_id: 1, quantity: 2 }] },
        })
    ).json()
    await request.post(`${backend}/api/v1/orders/${order.data.id}/ship`, {
        headers,
        data: { items: [{ id: 1, quantity: 1 }], carrier: 'Manual' },
    })
    await page.goto('/shipments')
    await expect(page.getByRole('link', { name: 'Download packing slip', exact: true })).toHaveAttribute(
        'href',
        /shipments\/1\/packing-slip$/,
    )
    await page.getByRole('button', { name: 'Update tracking', exact: true }).click()
    await page.getByLabel('Tracking number', { exact: true }).fill('TRACK-100')
    await page.getByRole('button', { name: 'Save shipment tracking', exact: true }).click()
    await expect(page.getByText(/Manual TRACK-100/)).toBeVisible()
})

test('queues product CSVs and can leave, cancel and resume the background import', async ({ page, request }) => {
    await login(page)
    await page.goto('/inventory-import')
    await page.getByLabel('CSV file', { exact: true }).setInputFiles({
        name: 'bulk-products.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from('sku,name\nQUEUED,Queued product\n'),
    })
    await page.getByRole('button', { name: 'Queue product import', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'bulk-products.csv', exact: true })).toBeVisible()
    await expect(page.getByText('queued', { exact: true })).toBeVisible()
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records.products).toHaveLength(1)
    expect(state.requests.some((r: any) => r.method === 'POST' && r.path === '/api/v1/product-imports')).toBe(true)
    await page.goto('/products')
    await page.goto('/inventory-import')
    await page.getByRole('button', { name: 'Cancel import', exact: true }).click()
    await page.getByRole('button', { name: 'Confirm cancel', exact: true }).click()
    await expect(page.getByText('cancelled', { exact: true })).toBeVisible()
    await page.getByRole('button', { name: 'Resume import', exact: true }).click()
    await page.getByRole('button', { name: 'Confirm resume', exact: true }).click()
    await expect(page.getByText('queued', { exact: true })).toBeVisible()
})

test('creates a name-only vendor inline without losing the purchase order', async ({ page, request }) => {
    await login(page)
    await page.goto('/purchase-orders/new')
    await page.getByText('Additional information', { exact: true }).click()
    await page.getByLabel('Memo', { exact: true }).fill('Keep my unfinished order')
    await page.getByRole('button', { name: '+ Add line', exact: true }).click()
    await choose(page, 'product-0')
    await page.locator('#quantity-0').fill('7')
    await page.locator('#price-0').fill('0.85')
    const vendor = page.getByRole('combobox', { name: 'Vendor *', exact: true })
    await vendor.fill('New inline vendor')
    await page.getByRole('button', { name: '+ Create vendor…', exact: true }).click()
    await expect(page.getByLabel('Vendor name', { exact: true })).toHaveValue('New inline vendor')
    await expect(page.getByRole('dialog').locator('input')).toHaveCount(1)
    await page.getByRole('button', { name: 'Save and select vendor', exact: true }).click()
    await expect(page.getByRole('dialog')).not.toBeVisible()
    await expect(vendor).toHaveValue('New inline vendor')
    await expect(page.getByLabel('Memo', { exact: true })).toHaveValue('Keep my unfinished order')
    await expect(page.locator('#quantity-0')).toHaveValue('7')
    await page.getByRole('button', { name: 'Save purchase order', exact: true }).click()
    await expect(page).toHaveURL(/\/purchase-orders\/1$/)
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.requests.find((r: any) => r.method === 'POST' && r.path === '/api/v1/vendors').body).toEqual({
        name: 'New inline vendor',
    })
    expect(state.records['purchase-orders'][0].supplier_id).toBe(2)
    expect(state.records['purchase-orders'][0].items[0].quantity).toBe(7)
    await page.goto('/suppliers/2/edit')
    await expect(page.getByRole('textbox')).toHaveCount(1)
    await page.getByLabel('Name *', { exact: true }).fill('Vendor renamed')
    await page.getByRole('button', { name: 'Save vendor', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Vendor renamed', exact: true })).toBeVisible()
})

test('vendor selection supports keyboard use and cancelling inline creation', async ({ page, request }) => {
    await login(page)
    await page.goto('/purchase-orders/new')
    const vendor = page.getByRole('combobox', { name: 'Vendor *', exact: true })
    await vendor.fill('Brick')
    await expect(page.getByRole('option', { name: 'Brick supply', exact: true })).toBeVisible()
    await vendor.press('ArrowDown')
    await vendor.press('Enter')
    await expect(vendor).toHaveValue('Brick supply')
    await vendor.fill('Cancelled vendor')
    await page.getByRole('button', { name: '+ Create vendor…', exact: true }).click()
    await page.getByRole('dialog').getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(page.getByRole('dialog')).not.toBeVisible()
    expect((await (await request.get(`${backend}/__state`)).json()).records.suppliers).toHaveLength(1)
})

test('purchase orders start pending receipt and can close and reopen', async ({ page, request }) => {
    await login(page)
    const headers = { Authorization: 'Bearer frontend-test-token' }
    const result = await (
        await request.post(`${backend}/api/v1/purchase-orders`, {
            headers,
            data: { supplier_id: 1, items: [{ product_id: 1, quantity: 5 }] },
        })
    ).json()
    await page.goto(`/purchase-orders/${result.data.id}`)
    await expect(page.getByText('pending receipt', { exact: true }).first()).toBeVisible()
    await page.getByRole('button', { name: 'Close', exact: true }).click()
    await page.getByRole('button', { name: 'Confirm close', exact: true }).click()
    await expect(page.getByRole('button', { name: 'Reopen', exact: true })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Receive', exact: true })).toHaveCount(0)
    await page.getByRole('button', { name: 'Reopen', exact: true }).click()
    await page.getByRole('button', { name: 'Confirm reopen', exact: true }).click()
    await expect(page.getByRole('button', { name: 'Receive', exact: true })).toBeVisible()
})

test('purchase-order layout shows the five item fields and has no approval controls', async ({ page }) => {
    await login(page)
    await page.goto('/purchase-orders/new')
    await expect(page.getByRole('heading', { name: 'Primary information', exact: true })).toBeVisible()
    await expect(page.getByLabel('Require approval')).toHaveCount(0)
    await page.getByRole('combobox', { name: 'Vendor *', exact: true }).fill('Brick')
    await page.getByRole('option', { name: 'Brick supply', exact: true }).click()
    await page.getByRole('button', { name: '+ Add line', exact: true }).click()
    await choose(page, 'product-0')
    await expect(page.locator('#product-0')).toHaveValue('BRICK-RED')
    expect(await page.getByRole('columnheader').allTextContents()).toEqual([
        'Item',
        'Quantity',
        'Rate',
        'Amount',
        'Vendor SKU',
    ])
    await expect(page.locator('.po-item-name').first()).toContainText('Red brick')
    await page.locator('#quantity-0').fill('3')
    await page.locator('#price-0').fill('1.25')
    await expect(page.locator('.po-total')).toContainText('3.75')
    await page.screenshot({ path: '/tmp/brickventory-po-editor.png', fullPage: true, animations: 'disabled' })
    await page.getByRole('button', { name: 'Save purchase order', exact: true }).click()
    await expect(page.getByRole('button', { name: 'Submit', exact: true })).toHaveCount(0)
    await expect(page.getByRole('heading', { name: 'Related records', exact: true })).toBeVisible()
    await expect(page.locator('.po-product').first()).toContainText('BRICK-RED')
    await expect(page.locator('.po-item-name').first().first()).toContainText('Red brick')
    await page.screenshot({ path: '/tmp/brickventory-po-detail.png', fullPage: true, animations: 'disabled' })
    await page.setViewportSize({ width: 390, height: 844 })
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
})

test('partially received purchase orders allow safe edits and preserve unsaved work on conflict', async ({
    page,
    request,
}) => {
    await login(page)
    const headers = { Authorization: 'Bearer frontend-test-token' }
    const po = (
        await (
            await request.post(`${backend}/api/v1/purchase-orders`, {
                headers,
                data: { supplier_id: 1, currency: 'USD', items: [{ product_id: 1, quantity: 5, unit_cost: '0.75' }] },
            })
        ).json()
    ).data
    const receive = () =>
        request.post(`${backend}/api/v1/purchase-orders/${po.id}/receive`, {
            headers,
            data: { items: [{ id: 1, quantity_to_receive: 1, receiving_location_id: 1 }] },
        })
    await receive()
    await page.goto(`/purchase-orders/${po.id}`)
    await page.getByRole('link', { name: 'Edit', exact: true }).click()
    await expect(page.getByRole('combobox', { name: 'Vendor *', exact: true })).toBeDisabled()
    await expect(page.locator('#product-0')).toBeDisabled()
    await expect(page.locator('#price-0')).toBeDisabled()
    await expect(page.getByRole('button', { name: 'Remove line 1', exact: true })).toBeDisabled()
    await page.locator('#quantity-0').fill('7')
    await page.getByRole('button', { name: 'Save purchase order', exact: true }).click()
    await expect(page).toHaveURL(new RegExp(`/purchase-orders/${po.id}$`))
    await page.getByRole('link', { name: 'Edit', exact: true }).click()
    await page.locator('#quantity-0').fill('8')
    await receive()
    await page.getByRole('button', { name: 'Save purchase order', exact: true }).click()
    await expect(page.getByRole('alert')).toContainText('This purchase order changed')
    await expect(page.locator('#quantity-0')).toHaveValue('8')
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders'][0].items[0]).toMatchObject({
        id: 1,
        quantity: 7,
        received_quantity: 2,
        unit_price: '0.75',
    })
    expect(state.records['purchase-orders'][0].details.receipts).toHaveLength(2)
})

test('enters purchase-order lines with Tab and Enter without submitting the form', async ({ page, request }) => {
    await login(page)
    await page.goto('/purchase-orders/new')
    await page.getByRole('combobox', { name: 'Vendor *', exact: true }).fill('Brick')
    await page.getByRole('option', { name: 'Brick supply', exact: true }).click()
    const item = page.locator('#product-0')
    await item.fill('BRICK-RED')
    await expect(page.getByRole('option').filter({ hasText: 'BRICK-RED' })).toBeVisible()
    await item.press('ArrowDown')
    await item.press('Enter')
    await expect(page.locator('#product-1')).toHaveCount(0)
    await item.press('Tab')
    await expect(page.locator('#quantity-0')).toBeFocused()
    await page.locator('#quantity-0').fill('3')
    await page.locator('#quantity-0').press('Tab')
    await expect(page.locator('#price-0')).toBeFocused()
    await page.locator('#price-0').fill('0.10')
    await expect(page.getByLabel('Amount for line 1', { exact: true })).toHaveText('0.30')
    await page.locator('#price-0').press('Shift+Tab')
    await expect(page.locator('#quantity-0')).toBeFocused()
    await page.locator('#quantity-0').press('Tab')
    await page.locator('#price-0').press('Enter')
    await expect(page.locator('#product-1')).toBeFocused()
    let state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders']).toHaveLength(0)
    await page.locator('#product-1').fill('Red brick')
    await page.getByRole('option').filter({ hasText: 'BRICK-RED' }).click()
    await page.locator('#product-1').press('Tab')
    await page.locator('#quantity-1').fill('2')
    await page.locator('#quantity-1').press('Tab')
    await page.locator('#price-1').fill('0.20')
    await page.locator('#price-1').press('Enter')
    await expect(page.locator('#product-2')).toBeFocused()
    await page.locator('#product-2').press('Escape')
    await page.getByRole('button', { name: 'Save purchase order', exact: true }).click()
    await expect(page).toHaveURL(/\/purchase-orders\/1$/)
    state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders'][0].items).toHaveLength(2)
    expect(state.records['purchase-orders'][0].items.map((l: any) => [l.quantity, l.unit_price])).toEqual([
        [3, '0.10'],
        [2, '0.20'],
    ])
})

test('uses vendor item search and refreshes automatic rates while preserving manual rates', async ({
    page,
    request,
}) => {
    const headers = { Authorization: 'Bearer frontend-test-token' }
    const vendor = (
        await (await request.post(`${backend}/api/v1/vendors`, { headers, data: { name: 'Second vendor' } })).json()
    ).data
    await request.post(`${backend}/api/v1/products/1/suppliers`, {
        headers,
        data: { supplier_id: 1, supplier_sku: 'SUP-RED', cost_price: '0.85', currency: 'USD' },
    })
    await request.post(`${backend}/api/v1/products/1/suppliers`, {
        headers,
        data: { supplier_id: vendor.id, supplier_sku: 'SECOND-RED', cost_price: '1.35', currency: 'USD' },
    })
    const unlinked = (
        await (
            await request.post(`${backend}/api/v1/products`, {
                headers,
                data: { name: 'Unlinked item', sku: 'NO-LINK', cost: '2.55', is_active: true },
            })
        ).json()
    ).data
    await login(page)
    await page.goto('/purchase-orders/new')
    await page.locator('#field-currency').fill('USD')
    async function vendorPick(name: string) {
        await page.getByRole('combobox', { name: 'Vendor *', exact: true }).fill(name)
        await page.getByRole('option', { name, exact: true }).click()
    }
    await vendorPick('Brick supply')
    await page.locator('#product-0').fill('SUP-RED')
    await page.getByRole('option').filter({ hasText: 'BRICK-RED' }).click()
    await expect(page.locator('#price-0')).toHaveValue('0.85')
    await expect(page.getByLabel('Vendor SKU for line 1', { exact: true })).toHaveText('SUP-RED')
    await expect(page.locator('.po-vendor-sku input')).toHaveCount(0)
    await page.locator('#price-0').fill('1.11')
    await page.locator('#price-0').press('Enter')
    await page.locator('#product-1').fill('Red brick')
    await page.getByRole('option').filter({ hasText: 'BRICK-RED' }).click()
    await expect(page.locator('#price-1')).toHaveValue('0.85')
    await vendorPick('Second vendor')
    await expect(page.getByLabel('Vendor SKU for line 1', { exact: true })).toHaveText('SECOND-RED')
    await expect(page.locator('#price-0')).toHaveValue('1.11')
    await expect(page.locator('#price-1')).toHaveValue('1.35')
    await page.locator('#field-currency').fill('EUR')
    await expect(page.locator('#price-1')).toHaveValue('0.50')
    await expect(page.locator('#price-0')).toHaveValue('1.11')
    await page.locator('#quantity-1').press('Enter')
    await page.locator('#product-2').fill(unlinked.sku)
    await page.getByRole('option').filter({ hasText: unlinked.sku }).click()
    await expect(page.locator('#price-2')).toHaveValue('2.55')
    await expect(page.getByLabel('Vendor SKU for line 3', { exact: true })).toHaveText('—')
})

test('paginates item search and keeps incomplete lines active without creating items', async ({ page, request }) => {
    const headers = { Authorization: 'Bearer frontend-test-token' }
    for (let i = 0; i < 25; i++)
        await request.post(`${backend}/api/v1/products`, {
            headers,
            data: {
                name: `Lookup item ${i}`,
                sku: `LOOKUP-${String(i).padStart(2, '0')}`,
                cost: '1.00',
                is_active: true,
            },
        })
    await login(page)
    await page.goto('/purchase-orders/new')
    const item = page.locator('#product-0')
    await item.fill('LOOKUP-')
    await expect(page.locator('.po-item-options').getByRole('option')).toHaveCount(20)
    await expect(page.getByRole('button', { name: /create item|new item/i })).toHaveCount(0)
    await item.press('PageDown')
    await expect(page.locator('.po-item-options').getByRole('option')).toHaveCount(5)
    await item.press('Enter')
    await expect(item).toHaveValue('LOOKUP-20')
    await page.locator('#quantity-0').fill('0')
    await page.locator('#quantity-0').press('Enter')
    await expect(page.getByRole('alert')).toContainText('whole-number quantity')
    await expect(page.locator('#quantity-0')).toBeFocused()
    await expect(page.locator('#product-1')).toHaveCount(0)
    await item.fill('No such item')
    await expect(page.getByText('No items found.', { exact: true })).toBeVisible()
    await item.press('Escape')
    await item.press('Enter')
    await expect(page.getByRole('alert')).toContainText('Select an existing item')
    await expect(item).toBeFocused()
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records.products).toHaveLength(26)
    expect(state.records['purchase-orders']).toHaveLength(0)
})

test('pastes Excel rows into a partially received PO without changing existing lines or history', async ({
    page,
    request,
}) => {
    const headers = { Authorization: 'Bearer frontend-test-token' }
    await request.post(`${backend}/api/v1/products/1/suppliers`, {
        headers,
        data: { supplier_id: 1, supplier_sku: 'V-RED', cost_price: '8.00', currency: 'USD' },
    })
    const po = (
        await (
            await request.post(`${backend}/api/v1/purchase-orders`, {
                headers,
                data: {
                    supplier_id: 1,
                    currency: 'USD',
                    items: [{ product_id: 1, quantity: 5, unit_cost: '9.00', supplier_sku: 'HISTORIC-RED' }],
                },
            })
        ).json()
    ).data
    await request.post(`${backend}/api/v1/purchase-orders/${po.id}/receive`, {
        headers,
        data: { items: [{ id: 1, quantity_to_receive: 2, receiving_location_id: 1 }] },
    })
    const before = (await (await request.get(`${backend}/__state`)).json()).records['purchase-orders'][0]
    await login(page)
    await page.goto(`/purchase-orders/${po.id}/edit`)
    await page.getByRole('button', { name: 'Paste items', exact: true }).click()
    let dialog = page.getByRole('dialog', { name: 'Paste items', exact: true })
    await dialog
        .getByLabel('Items from Excel or CSV')
        .fill('Item\tQuantity\tRate\r\nV-RED\t3\t0.75\r\nBRICK-RED\t4\t1.25')
    await dialog.getByRole('button', { name: 'Validate items', exact: true }).click()
    dialog = page.getByRole('dialog', { name: 'Review pasted items', exact: true })
    await expect(dialog.getByRole('status')).toContainText('All 2 rows are ready')
    let state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders'][0]).toEqual(before)
    await dialog.getByRole('button', { name: 'Append 2 items', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await expect(page.locator('#quantity-0')).toHaveValue('5')
    await expect(page.locator('#price-0')).toHaveValue('9.00')
    await expect(page.locator('#product-0')).toBeDisabled()
    await expect(page.getByLabel('Vendor SKU for line 1', { exact: true })).toHaveText('HISTORIC-RED')
    await expect(page.locator('#quantity-1')).toHaveValue('3')
    await expect(page.locator('#price-1')).toHaveValue('0.75')
    await expect(page.locator('#quantity-2')).toHaveValue('4')
    await expect(page.locator('#price-2')).toHaveValue('1.25')
    await expect(page.locator('#product-3')).toBeFocused()
    await page.locator('#product-3').press('Escape')
    state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders'][0]).toEqual(before)
    await page.getByRole('button', { name: 'Save purchase order', exact: true }).click()
    await expect(page).toHaveURL(new RegExp(`/purchase-orders/${po.id}$`))
    state = await (await request.get(`${backend}/__state`)).json()
    const saved = state.records['purchase-orders'][0]
    expect(saved.items).toHaveLength(3)
    expect(saved.items[0]).toEqual(before.items[0])
    expect(saved.details.receipts).toEqual(before.details.receipts)
    expect(saved.items.map((l: any) => l.id)).toEqual([1, 2, 3])
    expect(saved.items.slice(1).map((l: any) => [l.quantity, l.unit_price])).toEqual([
        [3, '0.75'],
        [4, '1.25'],
    ])
})

test('reviews CSV errors, corrects rows in the popup and can cancel without changing the PO', async ({
    page,
    request,
}) => {
    const headers = { Authorization: 'Bearer frontend-test-token' }
    await request.post(`${backend}/api/v1/products`, {
        headers,
        data: { name: 'Quoted item', sku: 'SKU,COMMA', cost: '1.00', is_active: true },
    })
    await login(page)
    await page.goto('/purchase-orders/new')
    await page.getByRole('button', { name: 'Paste items', exact: true }).click()
    let dialog = page.getByRole('dialog', { name: 'Paste items', exact: true })
    await dialog
        .getByLabel('Items from Excel or CSV')
        .fill('Item,Quantity,Rate\nDOES-NOT-EXIST,0,bad\n"SKU,COMMA",2,1.00')
    await dialog.getByRole('button', { name: 'Validate items', exact: true }).click()
    dialog = page.getByRole('dialog', { name: 'Review pasted items', exact: true })
    await expect(dialog.getByText('No active item matches', { exact: false })).toBeVisible()
    await expect(dialog.getByText('Enter a whole-number quantity', { exact: false })).toBeVisible()
    await expect(dialog.getByText('Enter a non-negative rate', { exact: false })).toBeVisible()
    await expect(dialog.getByRole('button', { name: 'Append 2 items', exact: true })).toBeDisabled()
    await dialog.locator('#paste-item-0').fill('BRICK-RED')
    await dialog.getByRole('option').filter({ hasText: 'BRICK-RED' }).click()
    await dialog.locator('#paste-quantity-0').fill('3')
    await dialog.locator('#paste-rate-0').fill('0.55')
    await expect(dialog.getByRole('button', { name: 'Append 2 items', exact: true })).toBeDisabled()
    await dialog.getByRole('button', { name: 'Validate corrections', exact: true }).click()
    await expect(dialog.getByRole('status')).toContainText('All 2 rows are ready')
    await dialog.locator('#paste-item-0').press('Escape')
    await page.screenshot({ path: '/tmp/brickventory-po-paste-review.png', fullPage: true })
    await dialog.getByRole('button', { name: 'Back to paste', exact: true }).click()
    dialog = page.getByRole('dialog', { name: 'Paste items', exact: true })
    await expect(dialog.getByLabel('Items from Excel or CSV')).toContainText('BRICK-RED\t3\t0.55')
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Paste items', exact: true })).toBeFocused()
    await expect(page.locator('#product-0')).toHaveValue('')
    await expect(page.locator('#product-1')).toHaveCount(0)
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders']).toHaveLength(0)
    expect(state.records.products).toHaveLength(2)
})

test('requires an explicit choice for ambiguous pasted vendor SKUs', async ({ page, request }) => {
    const headers = { Authorization: 'Bearer frontend-test-token' }
    const second = (
        await (
            await request.post(`${backend}/api/v1/products`, {
                headers,
                data: { name: 'Second item', sku: 'SECOND-ITEM', cost: '1.00', is_active: true },
            })
        ).json()
    ).data
    for (const id of [1, second.id])
        await request.post(`${backend}/api/v1/products/${id}/suppliers`, {
            headers,
            data: { supplier_id: 1, supplier_sku: 'SHARED', cost_price: '8.00', currency: 'USD' },
        })
    await login(page)
    await page.goto('/purchase-orders/new')
    await page.getByRole('combobox', { name: 'Vendor *', exact: true }).fill('Brick')
    await page.getByRole('option', { name: 'Brick supply', exact: true }).click()
    await page.getByRole('button', { name: 'Paste items', exact: true }).click()
    await page.getByRole('dialog').getByLabel('Items from Excel or CSV').fill('SHARED,2,0.65')
    await page.getByRole('dialog').getByRole('button', { name: 'Validate items', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Review pasted items', exact: true })
    await expect(dialog.getByText('More than one item matches', { exact: false })).toBeVisible()
    await expect(dialog.getByRole('button', { name: 'Append 1 item', exact: true })).toBeDisabled()
    await dialog.locator('#paste-item-0').fill('SECOND-ITEM')
    await dialog.getByRole('option').filter({ hasText: 'SECOND-ITEM' }).click()
    await dialog.getByRole('button', { name: 'Validate corrections', exact: true }).click()
    await expect(dialog.getByRole('button', { name: 'Append 1 item', exact: true })).toBeEnabled()
    await dialog.getByRole('button', { name: 'Append 1 item', exact: true }).click()
    await expect(page.locator('#product-0')).toHaveValue('SECOND-ITEM')
    await expect(page.locator('#quantity-0')).toHaveValue('2')
    await expect(page.locator('#price-0')).toHaveValue('0.65')
})
