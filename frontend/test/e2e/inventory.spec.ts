import { test, expect, type Page } from '@playwright/test'
const backend = 'http://127.0.0.1:4318'
async function login(page: Page) {
    await page.goto('/login')
    await page.getByLabel('Email', { exact: true }).fill('admin@example.test')
    await page.getByLabel('Password', { exact: true }).fill('Browser test passphrase')
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Dashboard', exact: true })).toBeVisible()
}
async function selectLocation(page: Page) {
    const warehouse = page.locator('#field-stock_location_id')
    if ((await warehouse.isEnabled()) && !(await warehouse.inputValue())) {
        await warehouse.fill('Main')
        await page
            .getByRole('listbox', { name: 'Locations', exact: true })
            .getByRole('option', { name: 'Main warehouse', exact: true })
            .click()
    }
}
async function savePurchaseOrder(page: Page) {
    await selectLocation(page)
    const field = page.getByLabel('Vendor # *', { exact: true })
    if (!(await field.inputValue())) await field.fill('UI-101')
    await page.getByRole('button', { name: 'Save purchase order', exact: true }).click()
}
async function choose(page: Page, id: string, value = '1') {
    const input = page.locator(`#${id}`)
    await expect(input).toBeAttached()
    if ((await input.getAttribute('placeholder')) === 'Search locations…') {
        const name = value === '2' ? 'Secondary location' : 'Main warehouse'
        await input.fill(name)
        await page.getByRole('listbox', { name: 'Locations', exact: true })
            .getByRole('option', { name, exact: true }).click()
        return
    }
    if (id === 'field-sales_channel_id') {
        const name = value === '2' ? 'BrickLink' : 'Amazon'
        await input.fill(name)
        await page.getByRole('listbox', { name: 'Sales channels', exact: true })
            .getByRole('option', { name, exact: true }).click()
        return
    }
    if ((await input.getAttribute('role')) === 'combobox') {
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

test('requires sign-in and protects the browser session', async ({ page, request }) => {
    expect((await request.get('/api/inventory/products')).status()).toBe(401)
    await page.goto('/products')
    await expect(page).toHaveURL(/\/login$/)
    await page.getByLabel('Email', { exact: true }).fill('admin@example.test')
    await page.getByLabel('Password', { exact: true }).fill('wrong')
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()
    await expect(page.getByRole('alert')).toContainText('not accepted')
    await page.getByLabel('Password', { exact: true }).fill('backend-error')
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()
    await expect(page.getByRole('alert')).toContainText('server error')
    await expect(page.getByRole('alert')).not.toContainText('Private database diagnostic')
    await login(page)
    const cookies = await page.context().cookies()
    const session = cookies.find((cookie) => cookie.name === 'brickventory-session')!
    expect(session.httpOnly).toBe(true)
    expect(session.sameSite).toBe('Strict')
    expect(session.value).not.toContain('bv_')
    await page.screenshot({ path: '/tmp/brickventory-overview.png', fullPage: true, animations: 'disabled' })
    expect(await page.evaluate(() => JSON.stringify({ ...localStorage }))).not.toContain('bv_')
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

test('admin creates a regular user who must change their temporary password', async ({ page }) => {
    await login(page)
    await page.getByRole('link', { name: 'My account' }).click()
    await page.getByLabel('Name', { exact: true }).fill('Workspace Admin')
    await page.getByRole('button', { name: 'Save name', exact: true }).click()
    await expect(page.getByRole('status').filter({ hasText: 'Name updated.' })).toBeVisible()
    await page.getByLabel('User name', { exact: true }).fill('Receiving Staff')
    await page.getByLabel('User email', { exact: true }).fill('staff@example.test')
    await page.getByLabel('New user’s temporary password', { exact: true }).fill('Staff temporary passphrase')
    await page.getByRole('button', { name: 'Create user', exact: true }).click()
    await expect(page.getByRole('status').filter({ hasText: 'Account created for staff@example.test' })).toBeVisible()
    await page.getByRole('button', { name: 'Sign out', exact: true }).click()

    await page.getByLabel('Email', { exact: true }).fill('staff@example.test')
    await page.getByLabel('Password', { exact: true }).fill('Staff temporary passphrase')
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()
    await expect(page).toHaveURL(/\/account$/)
    await expect(page.getByRole('heading', { name: 'Choose a new password' })).toBeVisible()
    expect((await page.request.get('/api/inventory/products')).status()).toBe(403)
    await page.goto('/products')
    await expect(page).toHaveURL(/\/account$/)
    await page.getByLabel('Temporary password', { exact: true }).fill('Staff temporary passphrase')
    await page.getByLabel('New password', { exact: true }).fill('Staff updated passphrase')
    await page.getByLabel('Confirm new password', { exact: true }).fill('Staff updated passphrase')
    await page.getByRole('button', { name: 'Change password', exact: true }).click()
    await expect(page.getByText('Password updated. Sign in with your new password.')).toBeVisible()
    await page.getByLabel('Email', { exact: true }).fill('staff@example.test')
    await page.getByLabel('Password', { exact: true }).fill('Staff updated passphrase')
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Dashboard', exact: true })).toBeVisible()
    await page.getByRole('link', { name: 'My account' }).click()
    await expect(page.getByText('staff@example.test · Regular user')).toBeVisible()
    await expect(page.getByRole('button', { name: 'Create user', exact: true })).toHaveCount(0)
})

test('requests a reset email and sets a new password from the reset link', async ({ page }) => {
    await page.goto('/login')
    await page.getByRole('link', { name: 'Forgot your password?' }).click()
    await expect(page.getByRole('heading', { name: 'Reset your password' })).toBeVisible()
    await page.getByLabel('Email', { exact: true }).fill('admin@example.test')
    await page.getByRole('button', { name: 'Send reset link' }).click()
    await expect(page.getByText(/If an account matches/)).toBeVisible()

    await page.goto('/reset-password#token=br_' + '0'.repeat(64))
    await page.getByLabel('New password', { exact: true }).fill('Browser reset passphrase')
    await page.getByLabel('Confirm new password', { exact: true }).fill('Browser reset passphrase')
    await page.getByRole('button', { name: 'Set new password' }).click()
    await expect(page.getByText('Password updated. Sign in with your new password.')).toBeVisible()
    await page.getByLabel('Email', { exact: true }).fill('admin@example.test')
    await page.getByLabel('Password', { exact: true }).fill('Browser reset passphrase')
    await page.getByRole('button', { name: 'Sign in', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Dashboard', exact: true })).toBeVisible()
})

test('creates and edits a product using the Symfony payload', async ({ page, request }) => {
    await login(page)
    await page.goto('/products/new')
    await page.getByLabel('Name *', { exact: true }).fill('New brick')
    const primary = page.locator('#primary-information')
    const inventory = page.getByRole('tab', { name: 'Inventory', exact: true })
    const pricing = page.getByRole('tab', { name: 'Pricing', exact: true })
    const save = page.getByRole('button', { name: 'Save product', exact: true })
    const minimumStock = page.getByLabel('Minimum stock', { exact: true })
    await primary.getByLabel('SKU *', { exact: true }).fill('NEW-1')
    await minimumStock.fill('-1')
    await pricing.click()
    await expect(pricing).toHaveAttribute('aria-selected', 'true')
    await expect(primary).toBeVisible()
    await page.locator('#pricing').getByLabel('Selling price').fill('0.10')
    await save.click()
    await expect(inventory).toHaveAttribute('aria-selected', 'true')
    await expect(minimumStock).toBeFocused()
    await minimumStock.fill('3')
    await save.click()
    await expect(page.getByRole('heading', { name: 'New brick', exact: true })).toBeVisible()
    await expect(primary).toContainText('NEW-1')
    await expect(page.locator('#inventory-settings')).toContainText(/Minimum stock\s*3/)
    await expect(page.locator('#inventory-settings')).toContainText('Available')
    await pricing.click()
    await expect(page.getByRole('tabpanel', { name: 'Pricing' })).toContainText('0.10')
    await expect(page.locator('#inventory-settings')).toBeHidden()
    await page.getByRole('tab', { name: 'Vendors', exact: true }).click()
    await expect(page.getByRole('tabpanel', { name: 'Vendors' }).getByRole('heading', { name: 'Supplier catalog' })).toBeVisible()
    await page.getByRole('tab', { name: 'Vendors', exact: true }).press('ArrowRight')
    await expect(page.getByRole('tabpanel', { name: 'Attachments' }).getByRole('heading', { name: 'Images & documents' })).toBeVisible()
    await expect(primary).toBeVisible()
    await page.getByRole('link', { name: 'Edit', exact: true }).click()
    await page.getByLabel('Name *', { exact: true }).fill('Updated brick')
    await page.getByRole('button', { name: 'Save product', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Updated brick', exact: true })).toBeVisible()
    const state = await (await request.get(`${backend}/__state`)).json()
    const create = state.requests.find((entry: any) => entry.method === 'POST' && entry.path === '/api/v1/products')
    expect(create.body.price).toBe('0.10')
    expect(create.body.min_stock).toBe(3)
    expect(create.body).not.toHaveProperty('id')
    expect(create.body).not.toHaveProperty('stock')
})

test('shows paginated related records under the item information and links to the source transaction', async ({ page, request }) => {
    const headers = { Authorization: 'Bearer frontend-test-token' }
    const order = await request.post(`${backend}/api/v1/orders`, {
        headers,
        data: { customer_name: 'Related Buyer', sales_channel_id: 1, location_id: 1, order_date: '2026-11-17', items: [{ product_id: 1, quantity: 1 }] },
    })
    expect(order.status()).toBe(201)
    for (let i = 0; i < 25; i++) {
        const adjustment = await request.post(`${backend}/api/v1/stock-adjustments`, {
            headers,
            data: { product_id: 1, location_id: 1, quantity: 1 },
        })
        expect(adjustment.status()).toBe(201)
    }
    await login(page)
    await page.goto('/products/1')
    await page.getByRole('tab', { name: 'Inventory', exact: true }).press('End')
    const tab = page.getByRole('tab', { name: 'Related Records', exact: true })
    await expect(tab).toBeFocused()
    await expect(tab).toHaveAttribute('aria-selected', 'true')
    await expect(page.locator('#primary-information')).toBeVisible()
    const panel = page.getByRole('tabpanel', { name: 'Related Records' })
    const link = panel.getByRole('link', { name: 'ORDERS-1', exact: true })
    await expect(link).toHaveAttribute('href', '/orders/1')
    await expect(panel.getByRole('row').filter({ has: page.getByRole('link', { name: 'ORDERS-1', exact: true }) })
        .getByRole('cell', { name: '-1', exact: true })).toBeVisible()
    await expect(panel.getByRole('cell', { name: '+1', exact: true }).first()).toBeVisible()
    await expect(panel.getByText('Page 1 of 2', { exact: true })).toBeVisible()
    await panel.getByRole('button', { name: 'Next', exact: true }).click()
    await expect(panel.getByRole('link', { name: '#1', exact: true })).toBeVisible()
    await expect(panel.getByRole('row')).toHaveCount(2)
    await panel.getByRole('button', { name: 'Previous', exact: true }).click()
    await link.click()
    await expect(page).toHaveURL(/\/orders\/1$/)
    await expect(page.getByText('Related Buyer', { exact: true })).toBeVisible()
})

test('sorts inventory by clicking Stock and keeps sorting across pages and reloads', async ({ page, request }) => {
    for (let index = 0; index < 28; index++) {
        await request.post(`${backend}/api/v1/products`, {
            headers: { Authorization: 'Bearer frontend-test-token' },
            data: { sku: `HEADER-${index}`, name: `Header item ${index}`, stock: index, price: '1.00', details: {} },
        })
    }
    await login(page)
    await page.goto('/products?page=2&search=HEADER')
    await expect(page.getByRole('combobox', { name: 'Sort by', exact: true })).toHaveCount(0)
    await expect(page.getByRole('combobox', { name: 'Direction', exact: true })).toHaveCount(0)
    const header = page.getByRole('columnheader', { name: 'Stock', exact: true })
    const button = header.getByRole('button', { name: 'Stock', exact: true })
    const rows = page.locator('main tbody tr')
    await button.click()
    await expect(header).toHaveAttribute('aria-sort', 'ascending')
    await expect(rows.first()).toContainText('HEADER-0')
    await expect(page).toHaveURL(/sort_by=stock/)
    await expect(page).toHaveURL(/sort_dir=asc/)
    await expect(page).toHaveURL(/page=1/)
    await expect(page.getByRole('searchbox', { name: 'Search Inventory', exact: true })).toHaveValue('HEADER')
    await button.click()
    await expect(header).toHaveAttribute('aria-sort', 'descending')
    await expect(rows.first()).toContainText('HEADER-27')
    await button.click()
    await expect(header).toHaveAttribute('aria-sort', 'ascending')
    await page.getByRole('button', { name: 'Next →', exact: true }).click()
    await expect(rows).toHaveCount(3)
    await expect(rows.first()).toContainText('HEADER-25')
    await expect(page).toHaveURL(/page=2/)
    await page.reload()
    await expect(header).toHaveAttribute('aria-sort', 'ascending')
    await expect(rows.first()).toContainText('HEADER-25')
    await button.focus()
    await page.keyboard.press('Enter')
    await expect(header).toHaveAttribute('aria-sort', 'descending')
    await expect(rows.first()).toContainText('HEADER-27')
})

test('sales-order columns use order dates and channels with paged header sorting', async ({
    page,
    request,
}) => {
    const headers = { Authorization: 'Bearer frontend-test-token' }
    for (let i = 0; i < 28; i++)
        await request.post(`${backend}/api/v1/orders`, {
            headers,
            data: {
                sales_channel_id: i % 2 ? 2 : 1,
                channel_order_number: `CH-${String(27 - i).padStart(2, '0')}`,
                customer_name: `Customer-${String(27 - i).padStart(2, '0')}`,
                order_date: `2026-01-${String(28 - i).padStart(2, '0')}`,
                location_id: 1,
                items: [{ product_id: 1, quantity: 1, unit_price: String(i + 1) }],
            },
        })
    await login(page)
    await page.goto('/orders')
    await expect(page.getByRole('combobox', { name: 'Sort by', exact: true })).toHaveCount(0)
    await expect(page.getByRole('combobox', { name: 'Direction', exact: true })).toHaveCount(0)
    await expect(page.getByRole('columnheader', { name: 'Payment status', exact: true })).toHaveCount(0)
    await expect(page.getByRole('columnheader', { name: 'Created at', exact: true })).toHaveCount(0)
    await expect(page.locator('thead th')).toHaveText([
        /Number/,
        /Status/,
        /Sales channel/,
        /Channel order #/,
        /^Customer\s/,
        /Total/,
        /Order date/,
        /View record/,
    ])
    const rows = page.locator('main tbody tr'),
        date = page.getByRole('columnheader', { name: 'Order date', exact: true }),
        dateButton = date.getByRole('button', { name: 'Order date', exact: true })
    await expect(date).toHaveAttribute('aria-sort', 'descending')
    await expect(rows.first().getByRole('link', { name: 'ORDERS-1', exact: true })).toBeVisible()
    await expect(rows.first()).toContainText('Customer-27')
    await expect(rows.first()).toContainText('CH-27')
    await expect(rows.first().getByRole('link', { name: 'Amazon', exact: true })).toHaveAttribute(
        'href',
        '/sales-channels/1',
    )
    await dateButton.click()
    await expect(date).toHaveAttribute('aria-sort', 'ascending')
    await expect(rows.first().getByRole('link', { name: 'ORDERS-28', exact: true })).toBeVisible()
    await dateButton.click()
    await expect(date).toHaveAttribute('aria-sort', 'descending')
    await page.getByRole('button', { name: 'Next →', exact: true }).click()
    await expect(page).toHaveURL(/page=2/)
    await expect(rows.first().getByRole('link', { name: 'ORDERS-26', exact: true })).toBeVisible()
    await page.reload()
    await expect(date).toHaveAttribute('aria-sort', 'descending')
    await expect(rows.first().getByRole('link', { name: 'ORDERS-26', exact: true })).toBeVisible()
    for (const [name, field] of [
        ['Customer', 'customer_name'],
        ['Sales channel', 'sales_channel'],
        ['Channel order #', 'channel_order_number'],
        ['Number', 'number'],
        ['Status', 'status'],
        ['Total', 'total'],
    ]) {
        const header = page.getByRole('columnheader', { name, exact: true }),
            button = header.getByRole('button', { name, exact: true })
        await button.click()
        await expect(header).toHaveAttribute('aria-sort', 'ascending')
        await expect(page).toHaveURL(new RegExp(`sort_by=${field}`))
        await expect(page).toHaveURL(/page=1/)
        await button.click()
        await expect(header).toHaveAttribute('aria-sort', 'descending')
    }
    await expect(rows.first().getByRole('link', { name: 'ORDERS-28', exact: true })).toBeVisible()
    await page.getByRole('button', { name: 'Clear', exact: true }).click()
    await expect(date).toHaveAttribute('aria-sort', 'descending')
    await expect(rows.first().getByRole('link', { name: 'ORDERS-1', exact: true })).toBeVisible()
})

test('creates a non-posting sales order, partially fulfills and corrects it, and records payment', async ({
    page,
    request,
}) => {
    await login(page)
    await page.goto('/orders/new')
    await expect(page.locator('#field-customer_id')).toHaveCount(0)
    await expect(page.getByRole('combobox', { name: 'Sales channel *', exact: true })).toBeVisible()
    for (const key of ['currency', 'expected_ship_date', 'payment_terms', 'discount_type', 'customer_reference'])
        await expect(page.locator(`#field-${key}`)).toHaveCount(0)
    const summary = page.locator('aside').filter({ has: page.getByRole('heading', { name: 'Summary', exact: true }) })
    for (const label of ['Tax', 'Shipping', 'Discount value'])
        await expect(summary.getByLabel(label, { exact: true })).toBeVisible()
    await choose(page, 'field-sales_channel_id', '2')
    await page.locator('#field-channel_order_number').fill(' BL-1001 ')
    await page.locator('#field-customer_name').fill('Walk-in buyer')
    await page.locator('#field-customer_email').fill('walk-in@example.com')
    await page.locator('#field-customer_address').fill('1 Brick Lane')
    const location = page.getByRole('combobox', { name: /Ship-from location/ })
    await location.fill('Missing location')
    await expect(page.getByText('No locations found.', { exact: true })).toBeVisible()
    await expect(location).toHaveJSProperty('validationMessage', 'Select an active location from the results.')
    await expect(page.getByRole('button', { name: /Create location|Add location/ })).toHaveCount(0)
    await location.fill('Main')
    await expect(page.getByRole('listbox', { name: 'Locations' }).getByRole('option', { name: 'Main warehouse' })).toBeVisible()
    await location.press('ArrowDown')
    await location.press('Enter')
    await expect(location).toHaveValue('Main warehouse')
    await choose(page, 'sales-item-0')
    await expect(page.getByRole('cell', { name: '10', exact: true })).toBeVisible()
    await choose(page, 'field-stock_location_id', '2')
    await expect(page.locator('tr').filter({ has: page.locator('#sales-item-0') }).locator('td').nth(2)).toHaveText('0')
    await choose(page, 'field-stock_location_id')
    await expect(page.getByRole('cell', { name: '10', exact: true })).toBeVisible()
    await page.locator('#sales-quantity-0').fill('3')
    await page.locator('#sales-rate-0').fill('.1234567890')
    await summary.getByLabel('Discount value', { exact: true }).fill('.10')
    await page.getByRole('button', { name: 'Save sales order', exact: true }).click()
    await expect(page.getByRole('heading', { name: /ORDERS-1/ })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'Primary information', exact: true })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Email document', exact: true })).toHaveCount(0)
    const items = page.getByRole('table').filter({ has: page.getByRole('columnheader', { name: 'Committed', exact: true }) })
    await expect(items.getByRole('columnheader', { name: /^(Picked|Packed)$/ })).toHaveCount(0)
    const committedColumn = await items.getByRole('columnheader', { name: 'Committed', exact: true })
        .evaluate((header: HTMLTableCellElement) => header.cellIndex)
    await expect(items.locator('tbody tr').first().getByRole('cell').nth(committedColumn)).toHaveText('3')
    const details = page.locator('.details-grid')
    await expect(details).toContainText(/Ship-from location\s*Main warehouse/)
    await expect(details).toContainText(/Sales channel\s*BrickLink/)
    await expect(details.getByRole('link', { name: 'BrickLink' })).toHaveAttribute('href', '/sales-channels/2')
    await expect(page.locator('aside').filter({ has: page.getByRole('heading', { name: 'Summary', exact: true }) }))
        .toContainText('Balance due')
    await expect(page.locator('.totals')).toHaveCount(0)
    await expect(details).toContainText(/Channel order #\s*BL-1001/)
    await expect(details).toContainText(/Customer email\s*walk-in@example\.com/)
    const saved = (await (await request.get(`${backend}/__state`)).json()).requests.find(
        (entry: any) => entry.method === 'POST' && entry.path === '/api/v1/location-orders',
    ).body
    expect(saved).toMatchObject({ sales_channel_id: 2, customer_name: 'Walk-in buyer', customer_address: '1 Brick Lane' })
    expect(saved.channel_order_number.trim()).toBe('BL-1001')
    expect(saved).toMatchObject({ discount_value: '0.10' })
    for (const key of ['customer_id', 'currency', 'expected_ship_date', 'payment_terms', 'discount_type', 'notes'])
        expect(saved).not.toHaveProperty(key)
    await page.getByRole('link', { name: 'Fulfill order', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'New item fulfillment', exact: true })).toBeVisible()
    await expect(page.locator('.details-grid')).toContainText(/Channel order #\s*BL-1001/)
    await expect(page.getByLabel('Quantity for fulfillment line 1', { exact: true })).toHaveValue('3')
    await expect(page.getByRole('columnheader', { name: 'Available at location' })).toBeVisible()
    await expect(page.getByRole('cell', { name: '10', exact: true })).toBeVisible()
    await page.getByLabel('Quantity for fulfillment line 1', { exact: true }).fill('1')
    for (const field of ['Reference', 'Memo', 'Shipping method'])
        await expect(page.getByLabel(field, { exact: true })).toHaveCount(0)
    const carrier = page.getByRole('combobox', { name: 'Carrier', exact: true })
    await page.getByRole('button', { name: 'Show carriers', exact: true }).click()
    await expect(carrier).toHaveAttribute('aria-expanded', 'true')
    await expect(page.getByRole('button', { name: '+ Create carrier…', exact: true })).toBeVisible()
    await carrier.fill('Parcel Express')
    await page.getByRole('button', { name: '+ Create carrier…', exact: true }).click()
    const carrierDialog = page.getByRole('dialog', { name: 'Create carrier', exact: true })
    await expect(carrierDialog.getByLabel('Carrier name', { exact: true })).toHaveValue('Parcel Express')
    await carrierDialog.getByRole('button', { name: 'Save and select carrier', exact: true }).click()
    await expect(carrierDialog).toBeHidden()
    await expect(carrier).toHaveValue('Parcel Express')
    const tracking = page.getByLabel('Tracking number', { exact: true })
    await tracking.fill('PX-101')
    await expect(tracking).toHaveValue('PX-101')
    await page.getByRole('button', { name: 'Save fulfillment', exact: true }).click()
    await expect(page).toHaveURL(/\/shipments\/1$/)
    const carrierDisplay = page.getByLabel('Carrier', { exact: true })
    await expect(carrierDisplay).toHaveValue('Parcel Express')
    await expect(carrierDisplay).toBeDisabled()
    await expect(page.getByRole('button', { name: 'Show carriers', exact: true })).toHaveCount(0)
    await page.getByRole('button', { name: 'Edit fulfillment', exact: true }).click()
    await expect(carrier).toBeEnabled()
    await page.getByRole('button', { name: 'Show carriers', exact: true }).click()
    await page.getByRole('listbox', { name: 'Carriers', exact: true })
        .getByRole('option', { name: 'Parcel Express', exact: true }).click()
    await expect(page.getByRole('button', { name: 'Save fulfillment', exact: true })).toBeVisible()
    await page.getByLabel('Quantity for fulfillment line 1', { exact: true }).fill('2')
    await page.getByRole('button', { name: 'Save fulfillment', exact: true }).click()
    await expect(page.getByRole('button', { name: 'Edit fulfillment', exact: true })).toBeVisible()
    await page.goto('/orders/1')
    await expect(page.getByRole('link', { name: 'Download pick list', exact: true })).toHaveCount(0)
    await expect(
        page.locator('main').locator('h2').filter({ hasText: /^(Line items|Fulfillments)$/ }),
    ).toHaveText(['Line items', 'Fulfillments'])
    const orderActions = page.getByRole('button', { name: 'Record payment', exact: true }).locator('..')
    await expect(orderActions.getByRole('button', { name: 'Receive return', exact: true })).toHaveCount(0)
    await expect(orderActions.getByRole('link', { name: 'Create return request', exact: true })).toHaveCount(0)
    await page.getByRole('button', { name: 'Record payment', exact: true }).click()
    await page.getByLabel('Amount', { exact: true }).fill('2.50')
    await page.getByRole('button', { name: 'Confirm pay', exact: true }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records.orders[0].items[0].shipped_quantity).toBe(2)
    expect(state.records['item-fulfillments']).toHaveLength(1)
    expect(state.records['item-fulfillments'][0]).toMatchObject({
        carrier_id: 1, carrier: 'Parcel Express', tracking_number: 'PX-101',
    })
    expect(state.records.orders[0].items[0].unit_price).toBe('0.1235')
    const fulfillments = page.getByRole('heading', { name: 'Fulfillments', exact: true }).locator('..')
    await fulfillments.getByRole('link', { name: 'IF-1', exact: true }).click()
    await expect(page.getByRole('link', { name: 'ORDERS-1', exact: true })).toHaveAttribute('href', '/orders/1')
    await page.getByRole('button', { name: 'Delete fulfillment', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Delete IF-1?', exact: true })).toBeVisible()
    await page.getByRole('button', { name: 'Confirm delete fulfillment', exact: true }).click()
    await expect(page).toHaveURL(/\/orders\/1$/)
    await expect(page.getByText('No active fulfillments.', { exact: true })).toBeVisible()
    const deleted = (await (await request.get(`${backend}/__state`)).json()).records['item-fulfillments'][0]
    expect(deleted.status).toBe('voided')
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
    await selectLocation(page)
    await savePurchaseOrder(page)
    await expect(page.locator('.po-received-count').first()).toHaveText('0 of 5 received')
    await page.getByRole('button', { name: 'Receive', exact: true }).click()
    await page.getByLabel('Quantity to receive for line 1').fill('2')
    await expect(page.getByRole('dialog')).toContainText('Location: Main warehouse')
    await expect(
        page.getByRole('dialog').getByRole('columnheader', { name: /Tracking|Receiving bin/ }),
    ).toHaveCount(0)
    await expect(page.getByRole('dialog').getByRole('combobox')).toHaveCount(0)
    await page.getByRole('button', { name: 'Save item receipt', exact: true }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(page.locator('.po-received-count').first()).toHaveText('2 of 5 received')
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders'][0].status).toBe('partially_received')
    expect(
        state.requests.find((entry: any) => entry.method === 'POST' && entry.path.endsWith('/item-receipts')).body,
    ).toMatchObject({
        items: [{ id: 1, quantity_to_receive: 2 }],
    })
    expect(state.records['item-receipts']).toHaveLength(1)
    await expect(page.getByRole('columnheader', { name: 'Quantity received', exact: true })).toBeVisible()
    await page.getByRole('button', { name: 'Receive', exact: true }).click()
    await expect(page.getByLabel('Quantity to receive for line 1')).toHaveValue('3')
    await page.getByLabel('Quantity to receive for line 1').fill('4')
    await expect(page.getByRole('dialog')).toContainText('Location: Main warehouse')
    await expect(
        page.getByRole('dialog').getByRole('columnheader', { name: /Tracking|Receiving bin/ }),
    ).toHaveCount(0)
    await expect(page.getByRole('dialog').getByRole('combobox')).toHaveCount(0)
    await page.getByRole('button', { name: 'Save item receipt', exact: true }).click()
    await expect(page.getByRole('alertdialog')).toContainText('1 extra')
    expect((await (await request.get(`${backend}/__state`)).json()).records['item-receipts']).toHaveLength(1)
    await page.getByRole('button', { name: 'Review quantities', exact: true }).click()
    await page.getByRole('button', { name: 'Save item receipt', exact: true }).click()
    await page.getByRole('button', { name: 'Confirm and save over-receipt', exact: true }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(page.locator('.po-received-count').first()).toHaveText('6 of 5 received')
    await expect(page.getByRole('button', { name: 'Receive', exact: true })).toHaveCount(0)
    await page.getByRole('link', { name: 'IR-2', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'IR-2', exact: true })).toBeVisible()
    await expect(page.getByText('Over-receipt explicitly confirmed when posted.')).toBeVisible()
    await expect(page.getByRole('link', { name: 'Edit', exact: true })).toHaveCount(0)
    expect((await (await request.get(`${backend}/__state`)).json()).records['item-receipts']).toHaveLength(2)
})

async function receivedPo(request: any, quantities = [5, 3]) {
    const headers = { Authorization: 'Bearer frontend-test-token' }
    const po = (
        await (
            await request.post(`${backend}/api/v1/purchase-orders`, {
                headers,
                data: {
                    supplier_id: 1,
                    vendor_number: 'CORRECTION-PO',
                    warehouse_id: 1,
                    items: quantities.map((quantity, index) => ({
                        product_id: 1,
                        quantity,
                        unit_cost: index === 0 ? '0.1235' : '0.8765',
                    })),
                },
            })
        ).json()
    ).data
    const receipt = (
        await (
            await request.post(`${backend}/api/v1/purchase-orders/${po.id}/item-receipts`, {
                headers,
                data: {
                    request_id: '11111111-2222-4333-8444-555555555555',
                    edit_token: po.edit_token,
                    items: quantities.map((quantity, index) => ({ id: index + 1, quantity_to_receive: quantity })),
                },
            })
        ).json()
    ).data
    return { po, receipt, headers }
}

test('edits receipt quantities, removes rows and safely changes received PO quantity and rate', async ({
    page,
    request,
}) => {
    const { po, receipt } = await receivedPo(request)
    await login(page)
    await page.goto(`/item-receipts/${receipt.id}`)
    await page.getByRole('button', { name: 'Edit item receipt', exact: true }).click()
    await page.getByLabel('Received quantity for line 1', { exact: true }).fill('2')
    await page.getByRole('button', { name: 'Remove receipt line 2', exact: true }).click()
    await page.getByRole('button', { name: 'Save receipt changes', exact: true }).click()
    await expect(page.getByRole('button', { name: 'Edit item receipt', exact: true })).toBeVisible()
    await expect(page.getByText('Correction history (1)', { exact: true })).toBeVisible()
    await page.getByRole('link', { name: 'View purchase order', exact: true }).click()
    await expect(page.getByText('partially received', { exact: true }).first()).toBeVisible()
    await expect(page.locator('.po-received-count').first()).toHaveText('2 of 5 received')
    await page.getByRole('link', { name: 'Edit', exact: true }).click()
    await expect(page.locator('#product-0')).toBeDisabled()
    await expect(page.locator('#price-0')).toBeEnabled()
    await expect(page.getByRole('button', { name: 'Remove line 1', exact: true })).toBeDisabled()
    await expect(page.getByRole('button', { name: 'Remove line 2', exact: true })).toBeEnabled()
    await expect(page.locator('#quantity-0')).toHaveAttribute('min', '2')
    await page.locator('#quantity-0').fill('1')
    await page.getByRole('button', { name: 'Save purchase order', exact: true }).click()
    await expect(page.locator('#quantity-0:invalid')).toHaveCount(1)
    await page.locator('#quantity-0').fill('4')
    await page.locator('#price-0').fill('.3333333333')
    await page.keyboard.press('Tab')
    await savePurchaseOrder(page)
    await expect(page).toHaveURL(new RegExp(`/purchase-orders/${po.id}$`))
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders'][0].items[0]).toMatchObject({
        quantity: 4,
        received_quantity: 2,
        unit_price: '0.3333',
    })
    expect(state.records['purchase-orders'][0].items[1].received_quantity).toBe(0)
    expect(state.records['item-receipts'][0].items[0].unit_cost).toBe('0.1235')
    expect(state.records.products[0].stock).toBe(12)
})

test('voids an item receipt by removing all rows and reopens the linked purchase order', async ({ page, request }) => {
    const { receipt } = await receivedPo(request, [3])
    await login(page)
    await page.goto(`/item-receipts/${receipt.id}`)
    await page.getByRole('button', { name: 'Edit item receipt', exact: true }).click()
    await page.getByRole('button', { name: 'Remove receipt line 1', exact: true }).click()
    await page.getByRole('button', { name: 'Save receipt changes', exact: true }).click()
    await expect(page.getByRole('dialog')).toContainText('void the receipt')
    await page.getByRole('button', { name: 'Confirm and save correction', exact: true }).click()
    await expect(page.getByText('Item receipt · Voided', { exact: true })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Edit item receipt', exact: true })).toHaveCount(0)
    await page.getByRole('link', { name: 'View purchase order', exact: true }).click()
    await expect(page.getByText('pending receipt', { exact: true }).first()).toBeVisible()
    await expect(page.getByRole('button', { name: 'Receive', exact: true })).toBeVisible()
    await expect(page.locator('.po-received-count').first()).toHaveText('0 of 3 received')
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['item-receipts']).toHaveLength(1)
    expect(state.records['item-receipts'][0].status).toBe('voided')
    expect(state.records.products[0].stock).toBe(10)
})

test('confirms receipt overages and preserves corrections when another editor changes the receipt', async ({
    page,
    request,
}) => {
    const { receipt, headers } = await receivedPo(request, [5])
    await login(page)
    await page.goto(`/item-receipts/${receipt.id}`)
    await page.getByRole('button', { name: 'Edit item receipt', exact: true }).click()
    await page.getByLabel('Received quantity for line 1', { exact: true }).fill('6')
    await page.getByRole('button', { name: 'Save receipt changes', exact: true }).click()
    await expect(page.getByRole('dialog')).toContainText('exceed the purchase order')
    await page.getByRole('button', { name: 'Confirm and save correction', exact: true }).click()
    await expect(page.getByRole('button', { name: 'Edit item receipt', exact: true })).toBeVisible()
    await page.getByRole('button', { name: 'Edit item receipt', exact: true }).click()
    await page.getByLabel('Received quantity for line 1', { exact: true }).fill('4')
    const fresh = (await (await request.get(`${backend}/api/v1/item-receipts/${receipt.id}`, { headers })).json()).data
    await request.patch(`${backend}/api/v1/item-receipts/${receipt.id}`, {
        headers,
        data: {
            request_id: '22222222-3333-4444-8555-666666666666',
            edit_token: fresh.edit_token,
            items: [{ id: 1, quantity_to_receive: 3 }],
        },
    })
    await page.getByRole('button', { name: 'Save receipt changes', exact: true }).click()
    await expect(page.getByRole('alert')).toContainText('changed')
    await expect(page.getByLabel('Received quantity for line 1', { exact: true })).toHaveValue('4')
    await expect(page.getByRole('button', { name: 'Save receipt changes', exact: true })).toBeDisabled()
    await page.getByRole('button', { name: 'Reload latest receipt', exact: true }).click()
    await expect(page.getByLabel('Received quantity for line 1', { exact: true })).toHaveValue('3')
    await page.getByRole('button', { name: 'Cancel', exact: true }).click()
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['item-receipts'][0].total_quantity).toBe(3)
    expect(state.records['item-receipts'][0].items[0].quantity_to_receive).toBe(3)
})

test('receipt drafts prefill outstanding lines and cancellation leaves the PO unchanged', async ({ page, request }) => {
    const response = await request.post(`${backend}/api/v1/purchase-orders`, {
        headers: { Authorization: 'Bearer frontend-test-token' },
        data: {
            supplier_id: 1,
            vendor_number: 'RECEIPT-DRAFT',
            warehouse_id: 1,
            items: [
                { product_id: 1, quantity: 5, unit_price: '0.75' },
                { product_id: 1, quantity: 2, unit_price: '0.75' },
            ],
        },
    })
    const po = (await response.json()).data
    await request.post(`${backend}/api/v1/purchase-orders/${po.id}/receive`, {
        headers: { Authorization: 'Bearer frontend-test-token' },
        data: {
            items: [
                { id: 1, quantity_to_receive: 2, receiving_location_id: 2 },
                { id: 2, quantity_to_receive: 2, receiving_location_id: 2 },
            ],
        },
    })
    await login(page)
    await page.goto(`/purchase-orders/${po.id}`)
    await page.getByRole('button', { name: 'Receive', exact: true }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.locator('tbody tr')).toHaveCount(1)
    await expect(page.getByLabel('Quantity to receive for line 1')).toHaveValue('3')
    await expect(dialog).toContainText('Location: Main warehouse')
    expect(await dialog.getByRole('columnheader').allTextContents()).toEqual([
        'SKU',
        'Product',
        'Ordered',
        'Previously received',
        'Remaining',
        'Quantity to receive',
    ])
    await expect(page.locator('#receipt-date')).toHaveValue('2026-11-18')
    await page.getByLabel('Quantity to receive for line 1').fill('1')
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['item-receipts']).toHaveLength(1)
    expect(state.records['purchase-orders'][0].items.map((line: any) => line.received_quantity)).toEqual([2, 2])
    await page.getByRole('button', { name: 'Receive', exact: true }).click()
    await expect(page.getByLabel('Quantity to receive for line 1')).toHaveValue('3')
    await page.getByRole('button', { name: 'Save item receipt', exact: true }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await page.goto('/item-receipts')
    await expect(page.getByRole('link', { name: 'IR-2', exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: '+ New item receipt' })).toHaveCount(0)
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

test('creates a vendor and completes a stock transfer', async ({ page, request }) => {
    await login(page)
    await expect(page.getByRole('link', { name: 'Customers', exact: true })).toHaveCount(0)
    await page.goto('/suppliers/new')
    await page.getByLabel('Name *', { exact: true }).fill('New supplier')
    await page.getByRole('button', { name: 'Save vendor', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'New supplier', exact: true })).toBeVisible()
    await page.goto('/stock-transfers/new')
    await choose(page, 'field-from_stock_location_id')
    await choose(page, 'field-to_stock_location_id', '2')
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

test('manages sales channels and rejects duplicate channel order numbers on new orders', async ({ page, request }) => {
    await login(page)
    await page.goto('/orders/new')
    await page.getByLabel('Customer name *', { exact: true }).fill('Draft buyer')
    const channel = page.getByRole('combobox', { name: 'Sales channel *', exact: true })
    await channel.fill('eBay')
    await page.getByRole('button', { name: '+ Create sales channel…', exact: true }).click()
    const dialog = page.getByRole('dialog', { name: 'Create sales channel', exact: true })
    await expect(dialog.getByLabel('Sales channel name', { exact: true })).toHaveValue('eBay')
    await dialog.getByRole('button', { name: 'Save and select sales channel', exact: true }).click()
    await expect(dialog).toBeHidden()
    await expect(channel).toHaveValue('eBay')
    await channel.click()
    await expect(page.getByRole('option', { name: 'eBay', exact: true })).toHaveAttribute('aria-selected', 'true')
    await expect(page.getByLabel('Customer name *', { exact: true })).toHaveValue('Draft buyer')
    await page.goto('/sales-channels')
    await page.getByRole('link', { name: 'eBay', exact: true }).click()
    await page.getByRole('link', { name: 'Edit', exact: true }).click()
    await page.getByLabel('Active', { exact: true }).uncheck()
    await page.getByRole('button', { name: 'Save sales channel', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'eBay', exact: true })).toBeVisible()
    await expect(page.locator('.details-grid')).toContainText(/Inactive/i)
    await page.goto('/sales-channels')
    await expect(page.getByRole('link', { name: 'eBay', exact: true })).toBeVisible()

    await request.post(`${backend}/api/v1/orders`, {
        headers: { Authorization: 'Bearer frontend-test-token' },
        data: { sales_channel_id: 1, channel_order_number: 'AMZ-1', customer_name: 'First', location_id: 1, items: [{ product_id: 1, quantity: 1 }] },
    })
    await page.goto('/orders/new')
    expect(await channel.evaluate((el: HTMLInputElement) => el.validity.valueMissing)).toBe(true)
    await channel.fill('eBay')
    await expect(page.getByText('No sales channels found. Create one below.')).toBeVisible()
    await expect(channel).toHaveJSProperty('validationMessage', 'Select an existing sales channel or create a new one.')
    await choose(page, 'field-sales_channel_id', '1')
    await page.locator('#field-channel_order_number').fill('amz-1')
    await page.locator('#field-customer_name').fill('Second')
    await selectLocation(page)
    await choose(page, 'sales-item-0')
    await page.locator('#sales-quantity-0').fill('1')
    await page.getByRole('button', { name: 'Save sales order', exact: true }).click()
    await expect(page.getByRole('alert')).toContainText('Channel order # amz-1 already exists for Amazon on sales order ORDERS-1.')
    await expect(page).toHaveURL(/\/orders\/new$/)
})

test('deletes completed and draft stock counts from the detail screen', async ({ page }) => {
    await login(page)
    await page.goto('/stock-audits/new')
    await choose(page, 'field-stock_location_id')
    await page.getByRole('button', { name: '+ Add line', exact: true }).click()
    await choose(page, 'product-0')
    await page.locator('#quantity-0').fill('0')
    await page.getByRole('button', { name: 'Save stock count', exact: true }).click()
    await page.getByRole('button', { name: 'Complete', exact: true }).click()
    await page.getByRole('button', { name: 'Confirm complete', exact: true }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    const completed = page.url()
    await page.getByRole('button', { name: 'Delete stock count', exact: true }).click()
    await expect(page.getByRole('alert')).toContainText('Any posted adjustments stay in the stock ledger.')
    await page.getByRole('button', { name: 'Confirm delete stock count', exact: true }).click()
    await expect(page).toHaveURL(/\/stock-audits$/)
    const deleted = await page.request.get(new URL(completed).pathname.replace('/stock-audits/', '/api/inventory/stock-audits/'))
    expect(deleted.status()).toBe(404)

    const draft = await page.request.post('/api/inventory/stock-audits', {
        data: { stock_location_id: 1, items: [{ product_id: 1, quantity: 3 }] },
    })
    expect(draft.status()).toBe(201)
    const count = (await draft.json()).data
    await page.goto(`/stock-audits/${count.id}`)
    await page.getByRole('button', { name: 'Delete stock count', exact: true }).click()
    await expect(page.getByRole('heading', { name: `Delete ${count.number}?`, exact: true })).toBeVisible()
    await page.getByRole('button', { name: 'Keep stock count', exact: true }).click()
    await page.getByRole('button', { name: 'Delete stock count', exact: true }).click()
    await page.getByRole('button', { name: 'Confirm delete stock count', exact: true }).click()
    await expect(page).toHaveURL(/\/stock-audits$/)
    await expect(page.getByRole('link', { name: count.number, exact: true })).toHaveCount(0)
})

test('confirms stock adjustment deletion from the detail screen', async ({ page }) => {
    await login(page)
    const response = await page.request.post('/api/inventory/stock-adjustments', {
        data: { product_id: 1, stock_location_id: 1, quantity: 2 },
    })
    expect(response.status()).toBe(201)
    const { id } = (await response.json()).data
    await page.goto(`/stock-adjustments/${id}`)
    await page.getByRole('button', { name: 'Delete stock adjustment', exact: true }).click()
    await expect(page.getByRole('alert')).toContainText('reverses the adjustment’s effect on stock')
    await page.getByRole('button', { name: 'Confirm delete stock adjustment', exact: true }).click()
    await expect(page).toHaveURL(/\/stock-adjustments$/)
    expect((await page.request.get(`/api/inventory/stock-adjustments/${id}`)).status()).toBe(404)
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

test('dashboard metrics, backorders, reorder drafts and browser preferences', async ({ page, request }) => {
    await login(page)
    await expect(page.getByTestId('dashboard-metric-products')).toContainText('1')
    await expect(page.getByRole('link', { name: 'Categories', exact: true })).toHaveCount(0)
    await expect(page.getByRole('heading', { name: 'Stock by category', exact: true })).toHaveCount(0)
    await expect(page.getByTestId('dashboard-metric-value')).toContainText('$2.50')
    await expect(page.getByTestId('dashboard-metric-revenue')).toContainText('€5.00')
    await expect(page.getByRole('heading', { name: 'Backordered Inventory', exact: true })).toBeVisible()
    await expect(page.getByText('No backordered inventory.', { exact: true })).toBeVisible()
    await page.getByRole('link', { name: 'Prepare order', exact: true }).click()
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
    await expect(page.getByRole('heading', { name: 'Backordered Inventory', exact: true })).toBeVisible()
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
    await page.screenshot({ path: '/tmp/brickventory-dashboard-mobile.png', fullPage: true, animations: 'disabled' })
})

test('dashboard links to sortable paginated backorders with CSV download', async ({ page, request }) => {
    for (let index = 1; index <= 23; index++) {
        await request.post(`${backend}/api/v1/products`, {
            headers: { Authorization: 'Bearer frontend-test-token' },
            data: {
                sku: `BACK-${index}`,
                name: `Backordered item ${index}`,
                stock: -index,
                price: '1.00',
                details: {},
            },
        })
    }
    await login(page)
    const section = page.getByRole('region', { name: 'Backordered Inventory', exact: true })
    await expect(section.locator('tbody tr')).toHaveCount(20)
    await expect(section.getByRole('status')).toContainText('Showing 1–20 of 23 items')
    await expect(section.getByRole('status')).toContainText('276 units needed')
    await expect(section.locator('tbody tr').first()).toContainText('Backordered item 23')
    await expect(section.getByRole('columnheader', { name: 'On order' })).toBeVisible()
    await expect(section.getByRole('button', { name: 'Next backorders' })).toHaveCount(0)
    const xml = '<INVENTORY>\n<ITEM><ITEMTYPE>P</ITEMTYPE><ITEMID>3001</ITEMID><MINQTY>3</MINQTY></ITEM>\n</INVENTORY>'
    await page.route('**/api/inventory/dashboard/backorders/wanted-list', (route) =>
        route.fulfill({ contentType: 'application/xml', body: xml }),
    )
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write'])
    const exportsButton = section.getByRole('button', { name: 'Export Parts' })
    const wantedList = section.getByRole('button', { name: 'Bricklink XML' })
    await exportsButton.click()
    await expect(section.getByRole('link', { name: 'HTML Table' })).toHaveAttribute('href', '/api/inventory/dashboard/backorders/table')
    await page.keyboard.press('Escape')
    await expect(wantedList).toBeHidden()
    await exportsButton.click()
    await wantedList.click()
    const dialog = page.getByRole('dialog', { name: 'Bricklink Wanted List' })
    await expect(dialog.getByLabel('Wanted list XML')).toHaveValue(xml)
    await dialog.getByRole('button', { name: 'Copy to clipboard' }).click()
    await expect(dialog.getByRole('status')).toContainText('XML copied')
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(xml)
    await dialog.getByRole('button', { name: 'Close' }).click()
    await expect(dialog).toBeHidden()
    await section.getByRole('link', { name: 'View all backorders' }).click()
    await expect(page).toHaveURL(/\/backorders$/)
    await exportsButton.click()
    await wantedList.click()
    await expect(dialog.getByLabel('Wanted list XML')).toHaveValue(xml)
    await page.keyboard.press('Escape')
    await expect(dialog).toBeHidden()
    await expect(section.locator('th[aria-sort="descending"]')).toContainText('Quantity needed')
    await section.getByRole('button', { name: 'Quantity needed' }).click()
    await expect(section.locator('tbody tr').first()).toContainText('Backordered item 1')
    await section.getByRole('button', { name: 'Next backorders', exact: true }).click()
    await expect(section.locator('tbody tr')).toHaveCount(3)
    await expect(section.getByRole('link', { name: 'Backordered item 23', exact: true })).toBeVisible()
    await page.route('**/api/inventory/dashboard/backorders/pick-a-brick', (route) =>
        route.fulfill({ contentType: 'text/csv', body: 'elementId,quantity\r\n6016172,2\r\n' }),
    )
    await exportsButton.click()
    const downloadPromise = page.waitForEvent('download')
    await section.getByRole('link', { name: 'LEGO Pick-A-Brick CSV' }).click()
    const download = await downloadPromise
    expect(download.suggestedFilename()).toBe('lego-pick-a-brick.csv')
    await expect(wantedList).toBeHidden()
    await section.getByRole('button', { name: 'Previous backorders', exact: true }).click()
    await expect(section.getByRole('link', { name: 'Backordered item 1', exact: true })).toBeVisible()
    await section.getByRole('button', { name: 'On order' }).click()
    await expect(section.locator('th[aria-sort="descending"]')).toContainText('On order')
    await page.getByRole('link', { name: 'Back to dashboard' }).click()
    await page.getByRole('button', { name: 'Customize', exact: true }).click()
    await page.getByRole('dialog').getByLabel('Backordered Inventory', { exact: true }).uncheck()
    await page.getByRole('button', { name: 'Save dashboard', exact: true }).click()
    await expect(section).toHaveCount(0)
    await page.reload()
    await expect(section).toHaveCount(0)
})

test('links a primary supplier and reviews replenishment before creating a draft', async ({ page, request }) => {
    await login(page)
    await page.goto('/products/1')
    await page.getByRole('tab', { name: 'Vendors', exact: true }).click()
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
    await page.getByLabel('Vendor # for Brick supply (USD)', { exact: true }).fill('REORDER-101')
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

test('bulk adjusts prices and configures warehouse levels', async ({ page, request, baseURL }) => {
    await page.context().addCookies([{ name: 'inventory-warehouse', value: '1', url: baseURL! }])
    await login(page)
    await page.goto('/products')
    await page.getByRole('checkbox', { name: 'Select Red brick', exact: true }).check()
    await page.getByLabel('Adjustment value', { exact: true }).fill('10')
    await page.getByRole('button', { name: 'Review bulk operation', exact: true }).click()
    await page.getByRole('button', { name: 'Confirm bulk price', exact: true }).click()
    await expect(page.getByText('1.38', { exact: true })).toBeVisible()
    await page.goto('/products/1')
    await expect(page.getByRole('button', { name: 'Duplicate product', exact: true })).toHaveCount(0)
    const locations = page.getByRole('table', { name: 'Inventory by location' })
    const inventory = page.getByRole('tabpanel', { name: 'Inventory', exact: true })
    await expect(inventory.locator('#inventory-settings').getByRole('table', { name: 'Inventory by location' })).toBeVisible()
    for (const tab of ['Pricing', 'Vendors', 'Attachments', 'Related Records']) {
        await page.getByRole('tab', { name: tab, exact: true }).click()
        await expect(locations).toBeHidden()
    }
    await page.getByRole('tab', { name: 'Inventory', exact: true }).click()
    await expect(locations).toBeVisible()
    await expect(locations.getByRole('columnheader')).toHaveText([
        'Location', 'On hand', 'Committed', 'Available', 'On order', 'Backordered', 'Actions',
    ])
    const editLevels = locations.getByRole('button', { name: 'Edit stock settings for Main warehouse' })
    await editLevels.click()
    const levels = page.getByRole('dialog', { name: 'Main warehouse stock settings' })
    await levels.getByLabel('Minimum stock').fill('5')
    await levels.getByLabel('Maximum stock').fill('20')
    await levels.getByLabel('Reorder point').fill('8')
    await levels.getByLabel('Reorder quantity').fill('12')
    await levels.getByRole('button', { name: 'Save settings' }).click()
    await expect(levels).toBeHidden()
    await editLevels.click()
    await expect(levels.getByLabel('Minimum stock')).toHaveValue('5')
    await expect(levels.getByLabel('Maximum stock')).toHaveValue('20')
    await expect(levels.getByLabel('Reorder point')).toHaveValue('8')
    await expect(levels.getByLabel('Reorder quantity')).toHaveValue('12')
    await levels.getByLabel('Minimum stock').fill('9')
    await levels.getByRole('button', { name: 'Cancel', exact: true }).click()
    await editLevels.click()
    await expect(levels.getByLabel('Minimum stock')).toHaveValue('5')
    await levels.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(page.getByRole('combobox', { name: 'Active location', exact: true })).toHaveCount(0)
    await page.goto('/stock-balances?warehouse_id=1')
    await page.goto('/stock-movements')
    const state = await (await request.get(`${backend}/__state`)).json()
    for (const resource of ['products', 'stock-balances', 'stock-movements']) {
        const calls = state.requests.filter((entry: any) => entry.path === `/api/v1/${resource}` && entry.method === 'GET')
        expect(calls.length).toBeGreaterThan(0)
        expect(calls.every((entry: any) => !('warehouse_id' in entry.query))).toBe(true)
    }
})

test('records and reviews a manual stock count without a scheduling page', async ({ page }) => {
    await login(page)
    await expect(page.getByRole('link', { name: 'Cycle counts', exact: true })).toHaveCount(0)
    expect((await page.goto('/cycle-counts'))?.status()).toBe(404)
    await page.goto('/stock-audits/new')
    await choose(page, 'field-stock_location_id')
    await page.getByRole('button', { name: '+ Add line', exact: true }).click()
    await choose(page, 'product-0')
    await page.locator('#quantity-0').fill('0')
    await page.getByRole('button', { name: 'Save stock count', exact: true }).click()
    await page.getByLabel('Physical quantity', { exact: true }).fill('8')
    await page.getByRole('button', { name: 'Record count for line 1', exact: true }).click()
    await page.getByRole('button', { name: 'Review line 1', exact: true }).click()
    await expect(page.getByText('Expected 10 · Counted 8 · Reviewed', { exact: true })).toBeVisible()
    await page.locator('summary').filter({ hasText: 'Count history' }).click()
    await expect(page.getByText(/8 units/)).toBeVisible()
})

test('omits stock tracking controls from product and adjustment forms', async ({ page }) => {
    await login(page)
    await page.goto('/products/1/edit')
    await expect(page.getByLabel('Stock tracking')).toHaveCount(0)
    await page.goto('/stock-adjustments/new')
    await expect(page.getByLabel(/Batch|Serials|Expiry/)).toHaveCount(0)
    await expect(page.getByRole('link', { name: 'Batches & serials' })).toHaveCount(0)
})

test('pastes sales-order items, corrects validation errors, and appends without changing fulfilled lines', async ({
    page,
    request,
}) => {
    await login(page)
    const headers = { Authorization: 'Bearer frontend-test-token' }
    const order = (
        await (
            await request.post(`${backend}/api/v1/orders`, {
                headers,
                data: {
                    sales_channel_id: 1,
                    customer_name: 'Paste buyer',
                    location_id: 1,
                    items: [{ product_id: 1, quantity: 3, unit_price: '2.3456' }],
                },
            })
        ).json()
    ).data
    await request.post(`${backend}/api/v1/orders/${order.id}/item-fulfillments`, {
        headers,
        data: {
            edit_token: order.edit_token,
            request_id: crypto.randomUUID(),
            status: 'shipped',
            items: [{ id: 1, quantity: 1 }],
        },
    })
    await page.goto(`/orders/${order.id}/edit`)
    const before = (await (await request.get(`${backend}/__state`)).json()).records.orders[0].items[0]
    await page.getByRole('button', { name: 'Paste items', exact: true }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog).toContainText('Item, Quantity, Unit price')
    await dialog
        .getByLabel('Items from Excel or CSV', { exact: true })
        .fill('Item,Quantity,Unit Price\nBRICK-RED,2,.1234567890\nMISSING,0,bad')
    await dialog.getByRole('button', { name: 'Validate items', exact: true }).click()
    await expect(dialog.getByRole('button', { name: 'Append 2 items', exact: true })).toBeDisabled()
    await dialog.getByLabel('Item in pasted row 3', { exact: true }).fill('BRICK-RED')
    await dialog.getByRole('option').filter({ hasText: 'BRICK-RED' }).click()
    await dialog.getByLabel('Quantity in pasted row 3', { exact: true }).fill('4')
    await dialog.getByLabel('Unit price in pasted row 3', { exact: true }).fill('.07')
    await dialog.getByRole('button', { name: 'Validate corrections', exact: true }).click()
    await expect(dialog.getByRole('button', { name: 'Append 2 items', exact: true })).toBeEnabled()
    expect((await (await request.get(`${backend}/__state`)).json()).records.orders[0].items).toHaveLength(1)
    await dialog.getByRole('button', { name: 'Append 2 items', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await expect(page.locator('#sales-item-0')).toBeDisabled()
    await expect(page.locator('#sales-quantity-0')).toHaveValue('3')
    await expect(page.locator('#sales-rate-0')).toHaveValue('2.35')
    await expect(page.locator('#sales-item-3')).toBeFocused()
    await page.getByRole('button', { name: 'Save sales order', exact: true }).click()
    await expect(page).toHaveURL(`/orders/${order.id}`)
    const state = await (await request.get(`${backend}/__state`)).json()
    const lines = state.records.orders[0].items
    expect(lines).toHaveLength(3)
    expect(lines[0]).toMatchObject(before)
    expect(lines.slice(1).map((l: any) => [l.product_id, l.quantity, l.unit_price])).toEqual([
        [1, 2, '0.1235'],
        [1, 4, '0.07'],
    ])
    expect(state.records['item-fulfillments'][0].items[0].quantity).toBe(1)
    await page.goto(`/orders/${order.id}/edit`)
    await page.getByRole('button', { name: 'Paste items', exact: true }).click()
    await dialog.getByLabel('Items from Excel or CSV', { exact: true }).fill('BRICK-RED\t2\t1.00')
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Paste items', exact: true })).toBeFocused()
    expect((await (await request.get(`${backend}/__state`)).json()).records.orders[0].items).toHaveLength(3)
})

test('fulfillment queue supports pick, pack, ship and package tracking', async ({ page, request }) => {
    await login(page)
    const headers = { Authorization: 'Bearer frontend-test-token' }
    await request.post(`${backend}/api/v1/orders`, {
        headers,
        data: { sales_channel_id: 1, customer_name: 'Buyer', location_id: 1, items: [{ product_id: 1, quantity: 2 }] },
    })
    await page.goto('/shipments?view=orders')
    await page.getByRole('link', { name: 'Fulfill order', exact: true }).click()
    await page.getByRole('combobox', { name: 'Status', exact: true }).selectOption('picked')
    await page.getByRole('button', { name: 'Save fulfillment', exact: true }).click()
    await expect(page).toHaveURL(/\/shipments\/1$/)
    await page.getByRole('button', { name: 'Edit fulfillment', exact: true }).click()
    await page.getByRole('combobox', { name: 'Status', exact: true }).selectOption('packed')
    await page.getByRole('button', { name: 'Save fulfillment', exact: true }).click()
    await page.getByRole('button', { name: 'Edit fulfillment', exact: true }).click()
    await page.getByRole('combobox', { name: 'Status', exact: true }).selectOption('shipped')
    await page.getByLabel('Carrier', { exact: true }).fill('Manual')
    await page.getByRole('button', { name: 'Add package', exact: true }).click()
    await page.getByLabel('Tracking number', { exact: true }).fill('TRACK-100')
    await page.getByRole('button', { name: 'Save fulfillment', exact: true }).click()
    await expect(page.getByRole('link', { name: 'Packing slip', exact: true })).toHaveAttribute(
        'href',
        /shipments\/1\/packing-slip$/,
    )
    await page.goto('/shipments')
    await expect(page.getByText('Manual TRACK-100', { exact: true })).toBeVisible()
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
    const orderDate = new Date(await page.locator('#field-order_date').inputValue())
    const expectedDate = new Date(await page.locator('#field-expected_date').inputValue())
    expect(expectedDate.getTime() - orderDate.getTime()).toBe(7 * 24 * 60 * 60 * 1000)
    await expect(page.getByText('Additional information', { exact: true })).toHaveCount(0)
    await expect(page.getByLabel('Currency', { exact: true })).toHaveCount(0)
    await expect(page.getByLabel('Terms', { exact: true })).toHaveCount(0)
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
    await expect(page.locator('#quantity-0')).toHaveValue('7')
    await savePurchaseOrder(page)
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
            data: { supplier_id: 1, vendor_number: 'API-101', items: [{ product_id: 1, quantity: 5 }] },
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

test('purchase-order layout pins the SKU and has no approval controls', async ({ page }) => {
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
        'SKU',
        'Product',
        'Quantity',
        'Quantity received',
        'Rate',
        'Amount',
        'Vendor SKU',
    ])
    await expect(page.locator('.po-item-name').first()).toContainText('Red brick')
    await page.locator('#quantity-0').fill('3')
    await page.locator('#price-0').fill('1.25')
    await expect(page.locator('.po-total')).toContainText('3.75')
    await page.screenshot({ path: '/tmp/brickventory-po-editor.png', fullPage: true, animations: 'disabled' })
    await savePurchaseOrder(page)
    await expect(page.getByRole('button', { name: 'Submit', exact: true })).toHaveCount(0)
    await expect(page.getByRole('heading', { name: 'Related records', exact: true })).toBeVisible()
    await expect(page.locator('.po-product').first()).toContainText('BRICK-RED')
    await expect(page.locator('.po-item-name').first().first()).toContainText('Red brick')
    await page.screenshot({ path: '/tmp/brickventory-po-detail.png', fullPage: true, animations: 'disabled' })
    await page.setViewportSize({ width: 390, height: 844 })
    const items = page.getByRole('region', { name: 'Purchase order line items' })
    const sku = items.getByRole('link', { name: 'BRICK-RED', exact: true })
    await expect(items.locator('tbody tr')).toHaveCount(1)
    const left = await sku.evaluate((element) => element.getBoundingClientRect().left)
    await items.evaluate((element) => {
        element.scrollLeft = element.scrollWidth
    })
    expect(await items.evaluate((element) => element.scrollLeft)).toBeGreaterThan(0)
    expect(await sku.evaluate((element) => element.getBoundingClientRect().left)).toBeCloseTo(left, 0)
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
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
                data: {
                    supplier_id: 1,
                    vendor_number: 'API-101',
                    currency: 'USD',
                    items: [{ product_id: 1, quantity: 5, unit_cost: '0.75' }],
                },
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
    await expect(page.getByRole('combobox', { name: 'Location', exact: true })).toBeDisabled()
    await expect(page.locator('#product-0')).toBeDisabled()
    await expect(page.locator('#price-0')).toBeEnabled()
    await expect(page.getByRole('button', { name: 'Remove line 1', exact: true })).toBeDisabled()
    const discount = page.locator('.po-total').getByLabel('Discount', { exact: true })
    await discount.fill('0.50')
    await expect(page.locator('.po-total')).toContainText('3.25')
    await page.locator('#quantity-0').fill('7')
    await page.getByRole('button', { name: 'Save purchase order', exact: true }).click()
    await expect(page).toHaveURL(new RegExp(`/purchase-orders/${po.id}$`))
    await page.getByRole('link', { name: 'Edit', exact: true }).click()
    await expect(discount).toHaveValue('0.50')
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
    await page.locator('#price-0').fill('.07')
    await expect(page.getByLabel('Amount for line 1', { exact: true })).toHaveText('0.21')
    await page.locator('#price-0').press('Shift+Tab')
    await expect(page.locator('#quantity-0')).toBeFocused()
    await expect(page.locator('#price-0')).toHaveValue('0.07')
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
    await savePurchaseOrder(page)
    await expect(page).toHaveURL(/\/purchase-orders\/1$/)
    state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders'][0].items).toHaveLength(2)
    expect(state.records['purchase-orders'][0].items.map((l: any) => [l.quantity, l.unit_price])).toEqual([
        [3, '0.07'],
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
                    vendor_number: 'PASTE-101',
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
    await savePurchaseOrder(page)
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

test('pastes, appends, edits and receives a purchase order above the old 500-line limit', async ({ page, request }) => {
    test.setTimeout(60000)
    await login(page)
    await page.goto('/purchase-orders/new')
    await page.getByRole('combobox', { name: 'Vendor *', exact: true }).fill('Brick')
    await page.getByRole('option', { name: 'Brick supply', exact: true }).click()
    await page.getByRole('button', { name: 'Paste items', exact: true }).click()
    let dialog = page.getByRole('dialog', { name: 'Paste items', exact: true })
    await dialog.getByLabel('Items from Excel or CSV').fill(Array(501).fill('BRICK-RED,1,.1234567890').join('\n'))
    await dialog.getByRole('button', { name: 'Validate items', exact: true }).click()
    dialog = page.getByRole('dialog', { name: 'Review pasted items', exact: true })
    await expect(dialog.locator('tbody tr')).toHaveCount(501)
    await expect(dialog.getByRole('status')).toContainText('All 501 rows are ready')
    await dialog.getByRole('button', { name: 'Append 501 items', exact: true }).click()
    await expect(page.locator('.po-item-table tbody tr')).toHaveCount(502)
    await expect(page.getByRole('button', { name: '+ Add line', exact: true })).toBeEnabled()
    await choose(page, 'product-501')
    await page.locator('#quantity-501').fill('2')
    await page.locator('#price-501').fill('.0001')
    await page.locator('#price-501').press('Enter')
    await expect(page.locator('#product-502')).toBeFocused()
    await savePurchaseOrder(page)
    await expect(page.getByRole('heading', { name: /PURCHASE-ORDERS-/ })).toBeVisible()
    let state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders'][0].items).toHaveLength(502)
    await page.getByRole('link', { name: 'Edit', exact: true }).click()
    await expect(page.locator('.po-item-table tbody tr')).toHaveCount(503)
    await savePurchaseOrder(page)
    await expect(page.getByRole('heading', { name: /PURCHASE-ORDERS-/ })).toBeVisible()
    await page.getByRole('button', { name: 'Receive', exact: true }).click()
    await expect(page.getByRole('dialog').locator('tbody tr')).toHaveCount(502)
    await page.getByRole('button', { name: 'Save item receipt', exact: true }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders'][0].status).toBe('received')
    expect(state.records['item-receipts'][0].items).toHaveLength(502)
    expect(state.records['item-receipts'][0].total_quantity).toBe(503)
})

test('resolves every product on large purchase orders in internal lookup batches', async ({ page, request }) => {
    test.setTimeout(60000)
    const headers = { Authorization: 'Bearer frontend-test-token' },
        items = []
    for (let index = 0; index < 501; index++) {
        const product = (
            await (
                await request.post(`${backend}/api/v1/products`, {
                    headers,
                    data: { sku: `LARGE-${index}`, name: `Large item ${index}`, cost: '0.1235', is_active: true },
                })
            ).json()
        ).data
        items.push({ product_id: product.id, quantity: 1, unit_cost: '0.1235' })
    }
    const po = (
        await (
            await request.post(`${backend}/api/v1/purchase-orders`, {
                headers,
                data: { supplier_id: 1, vendor_number: 'LARGE-LOOKUP', warehouse_id: 1, items },
            })
        ).json()
    ).data
    await login(page)
    await page.goto(`/purchase-orders/${po.id}/edit`)
    await expect(page.locator('.po-item-table tbody tr')).toHaveCount(502)
    await expect(page.getByRole('button', { name: 'Paste items', exact: true })).toBeEnabled()
    await expect(page.locator('#product-500')).toHaveValue('LARGE-500')
    const state = await (await request.get(`${backend}/__state`)).json()
    const lookups = state.requests.filter(
        (entry: any) => entry.path.endsWith('/purchase-orders/items') && entry.query.ids,
    )
    expect(lookups.some((entry: any) => entry.query.ids.split(',').length === 1)).toBe(true)
    expect(lookups.every((entry: any) => entry.query.ids.split(',').length <= 500)).toBe(true)
    expect(new Set(lookups.flatMap((entry: any) => entry.query.ids.split(','))).size).toBe(501)
    await expect(page.getByRole('alert')).toHaveCount(0)
})

test('uses four-decimal money throughout forms while showing two decimals and preserving unchanged values', async ({
    page,
    request,
}) => {
    const seeded = await request.post(`${backend}/api/v1/products`, {
        headers: { Authorization: 'Bearer frontend-test-token' },
        data: {
            sku: 'PRECISION-UI',
            name: 'Precision item',
            price: '1.2345678901',
            cost: '.1234567890',
            is_active: true,
        },
    })
    const product = (await seeded.json()).data
    await login(page)
    await page.goto(`/products/${product.id}/edit`)
    await page.getByRole('tab', { name: 'Pricing', exact: true }).click()
    await expect(page.getByLabel('Selling price', { exact: true })).toHaveValue('1.23')
    await expect(page.getByLabel('Cost', { exact: true })).toHaveValue('0.12')
    await page.getByLabel('Cost', { exact: true }).focus()
    await page.keyboard.press('Tab')
    await page.getByRole('button', { name: 'Save product', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Precision item', exact: true })).toBeVisible()
    let state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records.products.find((row: any) => row.id === product.id)).toMatchObject({
        price: '1.2346',
        cost: '0.1235',
    })
    await page.goto(`/products/${product.id}/edit`)
    await page.getByRole('tab', { name: 'Pricing', exact: true }).click()
    await page.getByLabel('Selling price', { exact: true }).fill('.5555555555')
    await page.keyboard.press('Tab')
    await expect(page.getByLabel('Selling price', { exact: true })).toHaveValue('0.56')
    await page.getByRole('button', { name: 'Save product', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Precision item', exact: true })).toBeVisible()
    state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records.products.find((row: any) => row.id === product.id)).toMatchObject({
        price: '0.5556',
        cost: '0.1235',
    })
    await page.goto('/purchase-orders/new')
    await page.getByRole('combobox', { name: 'Vendor *', exact: true }).fill('Brick')
    await page.getByRole('option', { name: 'Brick supply', exact: true }).click()
    await page.getByRole('button', { name: 'Paste items', exact: true }).click()
    let dialog = page.getByRole('dialog', { name: 'Paste items', exact: true })
    await dialog
        .getByLabel('Items from Excel or CSV')
        .fill('Item,Quantity,Rate\nBRICK-RED,7,.1234567890\nBRICK-RED,1000,.0000500000')
    await dialog.getByRole('button', { name: 'Validate items', exact: true }).click()
    dialog = page.getByRole('dialog', { name: 'Review pasted items', exact: true })
    await expect(dialog.locator('#paste-rate-0')).toHaveValue('0.12')
    await expect(dialog.locator('#paste-rate-1')).toHaveValue('0.00')
    await dialog.getByRole('button', { name: 'Append 2 items', exact: true }).click()
    await expect(page.locator('#price-0')).toHaveValue('0.12')
    await expect(page.locator('#price-1')).toHaveValue('0.00')
    await expect(page.getByLabel('Amount for line 1', { exact: true })).toHaveText('0.86')
    await expect(page.getByLabel('Amount for line 2', { exact: true })).toHaveText('0.10')
    await savePurchaseOrder(page)
    await expect(page.getByRole('heading', { name: /PURCHASE-ORDERS-/ })).toBeVisible()
    state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders'][0].items.map((line: any) => line.unit_price)).toEqual(['0.1235', '0.0001'])
    await page.getByRole('link', { name: 'Edit', exact: true }).click()
    await page.locator('#price-0').focus()
    await page.keyboard.press('Tab')
    await page.locator('#price-1').focus()
    await page.keyboard.press('Tab')
    await savePurchaseOrder(page)
    await expect(page.getByRole('heading', { name: /PURCHASE-ORDERS-/ })).toBeVisible()
    state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders'][0].items.map((line: any) => line.unit_price)).toEqual(['0.1235', '0.0001'])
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
    await expect(dialog.getByLabel('Items from Excel or CSV')).toHaveValue(/BRICK-RED\t3\t0\.55/)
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

test('requires Vendor # and permits the same reference only for different vendors', async ({ page, request }) => {
    const headers = { Authorization: 'Bearer frontend-test-token' }
    await request.post(`${backend}/api/v1/purchase-orders`, {
        headers,
        data: { supplier_id: 1, vendor_number: '501', items: [{ product_id: 1, quantity: 1 }] },
    })
    const other = (
        await (await request.post(`${backend}/api/v1/vendors`, { headers, data: { name: 'Vendor B' } })).json()
    ).data
    await login(page)
    await page.goto('/purchase-orders/new')
    await selectLocation(page)
    await page.getByRole('combobox', { name: 'Vendor *', exact: true }).fill('Brick')
    await page.getByRole('option', { name: 'Brick supply', exact: true }).click()
    await choose(page, 'product-0')
    const number = page.getByLabel('Vendor # *', { exact: true })
    await expect(number).toHaveAttribute('required', '')
    await page.getByRole('button', { name: 'Save purchase order', exact: true }).click()
    await expect(number).toBeFocused()
    await number.fill('501')
    await page.getByRole('button', { name: 'Save purchase order', exact: true }).click()
    await expect(page.getByRole('alert')).toContainText('Vendor # already exists for this vendor')
    await expect(page.locator('#product-0')).toHaveValue('BRICK-RED')
    await page.getByRole('combobox', { name: 'Vendor *', exact: true }).fill('Vendor B')
    await page.getByRole('option', { name: 'Vendor B', exact: true }).click()
    await page.getByRole('button', { name: 'Save purchase order', exact: true }).click()
    await expect(page).toHaveURL(/\/purchase-orders\/2$/)
    await expect(page.getByText('Vendor #', { exact: true }).locator('..')).toContainText('501')
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(state.records['purchase-orders'].map((row: any) => [row.supplier_id, row.vendor_number])).toEqual([
        [1, '501'],
        [other.id, '501'],
    ])
})

test('location management shows active status without legacy contact fields', async ({ page, request }) => {
    const legacy = (
        await (
            await request.post(`${backend}/api/v1/warehouses`, {
                headers: { Authorization: 'Bearer frontend-test-token' },
                data: {
                    name: 'Legacy warehouse',
                    address: 'Old address',
                    phone: '555-0123',
                    email: 'legacy@example.com',
                    notes: 'Old warehouse notes',
                },
            })
        ).json()
    ).data
    await login(page)
    await page.goto('/locations')
    await expect(page.getByRole('heading', { name: /^Locations \d+$/ })).toBeVisible()
    await expect(page.getByRole('navigation', { name: 'Workspace' }).getByRole('link', { name: 'Bins', exact: true })).toHaveCount(0)
    await page.goto(`/warehouses/${legacy.id}`)
    for (const value of ['Old address', '555-0123', 'legacy@example.com', 'Old warehouse notes'])
        await expect(page.getByText(value, { exact: true })).toHaveCount(0)
    await page.goto('/locations/new')
    for (const name of ['address', 'city', 'state', 'zip code', 'country', 'phone', 'email', 'Notes'])
        await expect(page.getByLabel(name, { exact: true })).toHaveCount(0)
    await page.getByLabel('Name *', { exact: true }).fill('Storage site')
    await page.getByRole('button', { name: 'Save location', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Storage site', exact: true })).toBeVisible()
    await page.getByRole('link', { name: 'Edit', exact: true }).click()
    await expect(page.getByLabel('email', { exact: true })).toHaveCount(0)
    await page.getByLabel('Name *', { exact: true }).fill('Renamed site')
    await page.getByRole('button', { name: 'Save location', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Renamed site', exact: true })).toBeVisible()
    const state = await (await request.get(`${backend}/__state`)).json()
    expect(
        state.requests.find(
            (r: any) => r.method === 'POST' && r.path === '/api/v1/stock-locations' && r.body.name === 'Storage site',
        ).body,
    ).toEqual({
        name: 'Storage site',
        is_active: true,
    })
})

test('item shows the preferred LEGO image and each listed design', async ({ page }) => {
    await login(page)
    await page.route(/\/(300526|6596024)\.jpg$/, (route) =>
        route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"/>' }),
    )
    await page.goto('/products/1')
    const lego = page.getByRole('region', { name: 'LEGO Information' })
    await expect(page.locator('#primary-information')).not.toContainText('LEGO design ID')
    const preferred = lego.locator('details').first()
    await expect(preferred.locator('summary')).toContainText('Preferred')
    await expect(preferred.locator('summary')).toContainText('$0.09')
    const image = preferred.getByRole('img', { name: 'LEGO element 6596024' })
    await expect(image).toHaveAttribute('src', /^data:image\/png;base64,/)
    await expect(image).toHaveJSProperty('naturalWidth', 1)
    await expect(preferred).toContainText(/LEGO design ID\s*7532/)
    for (const value of ['BRICK 1X1, 1/4 CIRCLE', 'Brick Yellow', '5', '#ccb98d', 'Yellow', 'Bricks', 'Bricks, Round & Angles']) {
        await expect(preferred.getByText(value, { exact: true })).toBeVisible()
    }
    const other = lego.locator('details').last()
    await expect(other.locator('summary')).toContainText('Out of stock')
    await other.locator('summary').click()
    await expect(other.getByText('3005', { exact: true })).toBeVisible()
    await expect(other.getByRole('img')).toHaveAttribute('src', '/300526.jpg')
    await page.getByRole('tab', { name: 'Pricing', exact: true }).click()
    await expect(lego).toBeVisible()
    await expect(page.locator('#pricing')).not.toContainText('Pick-A-Brick')
})

test('pastes BrickLink order XML into a reviewable new purchase order', async ({ page, request }) => {
    await request.post(`${backend}/api/v1/products`, {
        headers: { Authorization: 'Bearer frontend-test-token' },
        data: { sku: '3001-05', name: 'Brick', price: '1.00', details: {} },
    })
    await login(page)
    await page.goto('/purchase-orders/new')
    await page.getByRole('button', { name: 'Paste BrickLink order XML' }).click()
    const dialog = page.getByRole('dialog')
    const source = dialog.locator('textarea')
    const validate = dialog.getByRole('button', { name: 'Validate items' })
    await source.fill('<ORDERS><ORDER>')
    await validate.click()
    await expect(dialog.getByRole('alert')).toContainText('Invalid XML')
    await source.fill('<ORDERS><ORDER/><ORDER/></ORDERS>')
    await validate.click()
    await expect(dialog.getByRole('alert')).toContainText('exactly one')
    await source.fill(`<ORDERS><ORDER>
        <ORDERID>987654</ORDERID><ORDERDATE>12/14/2026</ORDERDATE><SELLER>Brick supply</SELLER>
        <BASECURRENCYCODE>USD</BASECURRENCYCODE><BASEGRANDTOTAL>12.43</BASEGRANDTOTAL>
        <ORDERSHIPPING>6.49</ORDERSHIPPING><ORDERSALESTAX>6.15</ORDERSALESTAX><ORDERCREDIT>0.10</ORDERCREDIT>
        <ITEM><ITEMTYPE>P</ITEMTYPE><ITEMID>3001</ITEMID><COLOR>5</COLOR><QTY>3</QTY><PRICE>0.096</PRICE><SALE>20</SALE></ITEM>
        <ITEM><ITEMTYPE>S</ITEMTYPE><ITEMID>75884-1</ITEMID><COLOR>0</COLOR><QTY>1</QTY><PRICE>19.992</PRICE></ITEM>
    </ORDER></ORDERS>`)
    await validate.click()
    await expect(dialog.getByRole('button', { name: 'Import 2 items' })).toBeDisabled()
    await expect(dialog.getByRole('link', { name: 'Create product in new tab' })).toHaveAttribute('href', '/products/new?sku=75884-1')
    await dialog.getByRole('button', { name: 'Remove pasted row 2' }).click()
    await dialog.getByRole('button', { name: 'Validate corrections' }).click()
    await dialog.getByRole('button', { name: 'Import 1 item' }).click()
    await expect(page.locator('#field-vendor_number')).toHaveValue('987654')
    await expect(page.locator('#field-order_date')).toHaveValue('2026-12-14')
    await expect(page.locator('#field-supplier_id')).toHaveValue('Brick supply')
    await expect(page.locator('#field-shipping')).toHaveValue('6.49')
    await expect(page.locator('#field-tax')).toHaveValue('6.15')
    await expect(page.locator('#field-discount_value')).toHaveValue('0.10')
    await expect(page.getByRole('button', { name: 'Paste BrickLink order XML' })).toBeDisabled()
    await savePurchaseOrder(page)
    await expect(page.getByRole('heading', { name: /PURCHASE-ORDERS-/ })).toBeVisible()
    const state = await (await request.get(`${backend}/__state`)).json()
    const order = state.records['purchase-orders'][0]
    expect(order.items[0]).toMatchObject({ quantity: 3, unit_price: '0.096' })
})
