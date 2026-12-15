import { createServer } from 'node:http'
import { createHash, randomBytes } from 'node:crypto'
function decimal(value) {
    const text = String(value)
    if (!/^(?:\d{1,10}(?:\.\d{1,10})?|\.\d{1,10})$/.test(text)) throw new Error('Invalid decimal')
    const [whole = '0', fraction = ''] = text.split('.')
    const tail = fraction.padEnd(5, '0')
    let units = BigInt(whole || '0') * 10000n + BigInt(tail.slice(0, 4))
    if (tail[4] >= '5') units++
    const digits = units.toString().padStart(5, '0')
    let result = `${digits.slice(0, -4)}.${digits.slice(-4)}`
    while (result.endsWith('0') && result.split('.')[1].length > 2) result = result.slice(0, -1)
    return result
}
function poToken(record) {
    return createHash('sha256')
        .update(JSON.stringify([record.supplier_id, record.status, record.items, record.details]))
        .digest('hex')
}
function receiptView(receipt) {
    const po = records['purchase-orders'].find((p) => p.id === receipt.purchase_order_id)
    const editToken = createHash('sha256')
        .update(JSON.stringify([receipt.id, receipt.items, receipt.revision || 0, poToken(po)]))
        .digest('hex')
    return {
        ...receipt,
        edit_token: editToken,
        can_edit: receipt.items.length > 0,
        revision: receipt.revision || 0,
        history: receipt.history || [],
        items: receipt.items.map((line) => {
            const poLine = po.items.find((l) => l.id === line.id)
            return {
                ...line,
                po_quantity: poLine?.quantity || 0,
                other_received_quantity: Math.max(0, (poLine?.received_quantity || 0) - line.quantity_to_receive),
            }
        }),
    }
}
function syncFulfillments(o) {
    const fs = records['item-fulfillments'].filter((f) => f.order_id === o.id)
    for (const l of o.items) {
        l.picked_quantity = 0
        l.packed_quantity = 0
        l.shipped_quantity = 0
        for (const f of fs) {
            const q = f.items.find((r) => r.id === l.id)?.quantity || 0
            if (f.status !== 'voided') l.picked_quantity += q
            if (['packed', 'shipped'].includes(f.status)) l.packed_quantity += q
            if (f.status === 'shipped') l.shipped_quantity += q
        }
    }
    o.status = o.items.every((l) => l.shipped_quantity >= l.quantity)
        ? 'fulfilled'
        : o.items.some((l) => l.shipped_quantity)
          ? 'partially_fulfilled'
          : 'pending_fulfillment'
    o.details.shipments = fs.map((f) => ({ fulfillment_id: f.id, number: f.number, status: f.status, items: f.items }))
    o.edit_token = poToken(o)
    for (const f of fs) {
        f.edit_token = createHash('sha256')
            .update(JSON.stringify([o.edit_token, f.status, f.items, f.packages, f.history.length]))
            .digest('hex')
        f.total_quantity = f.items.reduce((n, l) => n + l.quantity, 0)
        f.tracking_number ??= f.packages?.[0]?.tracking_number || ''
        f.carrier = records.carriers.find((carrier) => carrier.id === f.carrier_id)?.name || ''
    }
}
const token = 'frontend-test-token'
let records, requests, supplierLinks, reorderBatches, serialRegistry, warehouseLevels, users, sessions
function reset() {
    const now = '2026-11-16T12:00:00+00:00'
    records = Object.fromEntries(
        [
            'products',
            'sales-channels',
            'carriers',
            'suppliers',
            'locations',
            'warehouses',
            'orders',
            'purchase-orders',
            'item-receipts',
            'item-fulfillments',
            'stock-transfers',
            'stock-adjustments',
            'stock-audits',
            'stock-balances',
            'stock-movements',
            'trace-balances',
        ].map((key) => [key, []]),
    )
    records.products = [
        {
            id: 1,
            sku: 'BRICK-RED',
            name: 'Red brick',
            preferred_vendor_id: '6596024',
            pick_a_brick_prices: [
                { element_id: '300526', design_id: '3005', image_url: '/300526.jpg', usd_cents: 12, availability: 'OUT_OF_STOCK', fetched_at: now },
                { element_id: '6596024', design_id: '7532', part_name: 'BRICK 1X1, 1/4 CIRCLE',
                  color_name: 'Brick Yellow', color_id: '5', color_hex: '#ccb98d', color_family: 'Yellow',
                  category: 'Bricks', subcategory: 'Bricks, Round & Angles', image_url: '/6596024.jpg',
                  image_data_uri: 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
                  usd_cents: 9, availability: 'AVAILABLE', fetched_at: now },
            ],
            price: '1.25',
            cost: '0.50',
            stock: 10,
            min_stock: 3,
            is_active: true,
            details: {},
            created_at: now,
        },
    ]
    records['sales-channels'] = [
        { id: 1, name: 'Amazon', is_active: true, is_selectable: true, created_at: now },
        { id: 2, name: 'BrickLink', is_active: true, is_selectable: true, created_at: now },
        { id: 3, name: 'Retired market', is_active: false, is_selectable: false, created_at: now },
    ]
    records.suppliers = [
        { id: 1, name: 'Brick supply', code: 'SUP', email: 'supplier@example.com', is_active: true, details: {} },
    ]
    records.locations = [
        { id: 1, name: 'Main bin', code: 'A', warehouse_id: 1, warehouse_name: 'Main warehouse', details: {} },
        { id: 2, name: 'Receiving bin', code: 'B', warehouse_id: 1, warehouse_name: 'Main warehouse', details: {} },
    ]
    records.warehouses = [{ id: 1, name: 'Main warehouse', details: {} }, { id: 2, name: 'Secondary location', details: {} }]
    users = [{ id: 1, name: 'Test Administrator', email: 'admin@example.test', password: 'Browser test passphrase', admin: true, mustChangePassword: false }]
    sessions = new Map()
    requests = []
    serialRegistry = []
    warehouseLevels = {}
    records['product-imports'] = []
    supplierLinks = []
    reorderBatches = {}
}
function saveReceipt(po, body) {
    const id = records['item-receipts'].length + 1
    const items = body.items.map((line) => {
        const original = po.items.find((item) => item.id === line.id)
        original.received_quantity += line.quantity_to_receive
        const stocked = records.products.find((p) => p.id === original.product_id)
        stocked.stock = Number(stocked.stock || 0) + line.quantity_to_receive
        const product = records.products.find((p) => p.id === original.product_id)
        return {
            ...line,
            product_id: product.id,
            sku: product.sku,
            name: product.name,
            unit_cost: original.unit_price,
            location: po.details.warehouse_id
                  ? 'Receiving'
                : records.locations.find((l) => l.id === line.receiving_location_id)?.name,
            receiving_location_id: (po.details.warehouse_id
                ? 1000 + po.details.warehouse_id
                : line.receiving_location_id),
        }
    })
    const receipt = {
        id,
        number: `IR-${id}`,
        request_id: body.request_id,
        status: 'posted',
        warehouse_id: po.details.warehouse_id || null,
        warehouse: records.warehouses.find((w) => w.id === po.details.warehouse_id)?.name || null,
        purchase_order_id: po.id,
        purchase_order_number: po.number,
        vendor_number: po.vendor_number,
        supplier: records.suppliers.find((r) => r.id === po.supplier_id)?.name,
        received_date: body.received_date || '2026-11-18',
        created_at: new Date().toISOString(),
        reference: body.reference || '',
        notes: body.notes || '',
        currency: po.details.currency || 'USD',
        items,
        total_quantity: items.reduce((sum, l) => sum + l.quantity_to_receive, 0),
        over_receipt_confirmed: !!body.confirm_over_receipt,
    }
    records['item-receipts'].unshift(receipt)
    ;(po.details.receipts ||= []).push({
        items,
        created_at: receipt.created_at,
        receipt_id: id,
        receipt_number: receipt.number,
    })
    po.status = po.items.some((line) => !line.closed && line.received_quantity < line.quantity)
        ? 'partially_received'
        : po.items.some((line) => line.received_quantity < line.quantity)
          ? 'closed'
          : 'received'
    po.edit_token = poToken(po)
    return receipt
}
reset()
createServer(async (req, res) => {
    const url = new URL(req.url, 'http://127.0.0.1:4318')
    const json = (status, body) => {
        if (/^\/api\/v1\/vendors(?:\/\d+)?$/.test(url.pathname) && body.data) {
            const view = (row) => ({ id: row.id, name: row.name })
            body = { ...body, data: Array.isArray(body.data) ? body.data.map(view) : view(body.data) }
        }
        if (body.data) {
            const view = (row) => (row.purchase_order_id && row.number?.startsWith('IR-') ? receiptView(row) : row)
            body = { ...body, data: Array.isArray(body.data) ? body.data.map(view) : view(body.data) }
        }
        res.writeHead(status, { 'Content-Type': 'application/json' })
        res.end(JSON.stringify(body))
    }
    if (url.pathname === '/__reset') {
        reset()
        return json(200, {})
    }
    if (url.pathname === '/__state') return json(200, { records, requests })
    const chunks = []
    for await (const chunk of req) chunks.push(chunk)
    let body = {}
    const raw = Buffer.concat(chunks)
    if (raw.length && req.headers['content-type']?.includes('application/json')) body = JSON.parse(raw)
    const path = url.pathname.replace('/api/v1/', '')
    const profile = ({ password, ...data }) => data
    if (path === 'auth/login') {
        if (body.password === 'backend-error') return json(500, { message: 'Private database diagnostic' })
        const user = users.find((row) => row.email === body.email && row.password === body.password)
        if (!user) return json(401, { message: 'Invalid credentials.' })
        const session = 'bv_' + randomBytes(32).toString('hex')
        sessions.set(session, user)
        return json(200, { token: session, user: profile(user) })
    }
    if (path === 'auth/reset/request')
        return json(202, { message: 'If an account matches that email, you’ll receive a password reset link.' })
    if (path === 'auth/reset/complete') {
        if (body.token !== 'br_' + '0'.repeat(64)) return json(422, { message: 'This reset link is invalid or expired.' })
        users[0].password = body.password
        for (const [key, user] of sessions) if (user === users[0]) sessions.delete(key)
        return json(204, {})
    }
    const session = req.headers.authorization?.replace(/^Bearer /, '')
    const user = sessions.get(session)
    if (session !== token && !user) return json(401, { message: 'Invalid API token.' })
    if (path === 'account' || path.startsWith('account/')) {
        if (!user) return json(403, { message: 'An account is required.' })
        if (path === 'account/session') {
            sessions.delete(session)
            return json(204, {})
        }
        if (path === 'account/password') {
            if (body.current_password !== user.password) return json(422, { message: 'The current password is incorrect.' })
            user.password = body.password
            user.mustChangePassword = false
            for (const [key, account] of sessions) if (account === user) sessions.delete(key)
            return json(204, {})
        }
        if (req.method === 'PATCH') {
            if (user.mustChangePassword) return json(403, { message: 'Password change required.' })
            user.name = body.name
        }
        return json(200, { user: profile(user) })
    }
    if (user?.mustChangePassword) return json(403, { message: 'Password change required.' })
    if (path === 'admin/users') {
        if (!user?.admin) return json(403, { message: 'Administrator required.' })
        const created = { id: users.length + 1, ...body, admin: false, mustChangePassword: true }
        users.push(created)
        return json(201, { user: profile(created) })
    }
    for (const key of [
        'price',
        'cost',
        'cost_price',
        'unit_price',
        'unit_cost',
        'tax',
        'shipping',
        'amount',
        'discount_value',
        'credit_limit',
    ]) {
        if (body[key] !== undefined) {
            try {
                body[key] = decimal(body[key])
            } catch {}
        }
    }
    requests.push({
        method: req.method,
        path: url.pathname,
        query: Object.fromEntries(url.searchParams),
        body,
        authorization: req.headers.authorization,
        cookie: req.headers.cookie,
    })
    const [requestedResource, id, action] = url.pathname.replace('/api/v1/', '').split('/')
    const resource = ({
        vendors: 'suppliers',
        'stock-locations': 'warehouses',
        'location-orders': 'orders',
        'location-purchase-orders': 'purchase-orders',
    })[requestedResource] || requestedResource
    if (requestedResource.startsWith('location-') && !body.stock_location_id)
        return json(422, { message: 'Choose an order location.' })
    if (body.stock_location_id && resource === 'purchase-orders') body.warehouse_id = body.stock_location_id
    if (body.stock_location_id && ['orders', 'stock-audits', 'stock-adjustments'].includes(resource))
        body.location_id = body.stock_location_id
    if (body.stock_location_id && requestedResource === 'products' && action === 'serials')
        body.location_id = body.stock_location_id
    for (const line of (Array.isArray(body.items) ? body.items : [])) {
        if (line.receiving_stock_location_id) line.receiving_location_id = line.receiving_stock_location_id
    }
    if (body.from_stock_location_id) body.from_location_id = body.from_stock_location_id
    if (body.to_stock_location_id) body.to_location_id = body.to_stock_location_id
    if (resource === 'product-imports') {
        if (req.method === 'POST' && !id) {
            const job = {
                id: '019b0000-0000-7000-8000-000000000001',
                filename: 'bulk-products.csv',
                status: 'queued',
                processed: 0,
                progress: 0,
                bytes_processed: 0,
                bytes_total: raw.length,
                error: null,
                created_at: new Date().toISOString(),
                updated_at: new Date().toISOString(),
            }
            records[resource].unshift(job)
            return json(202, { data: job })
        }
        if (req.method === 'POST' && action) {
            const row = records[resource].find((r) => r.id === id)
            row.status = action === 'cancel' ? 'cancelled' : 'queued'
            return json(200, { data: row })
        }
        if (req.method === 'GET')
            return json(200, { data: records[resource], meta: { total: records[resource].length } })
    }
    if (
        ['purchase-orders', 'orders'].includes(resource) &&
        id === 'items' &&
        action === 'validate' &&
        req.method === 'POST'
    ) {
        const supplier = Number(body.supplier_id || 0),
            currency = body.currency || 'USD'
        const candidates = records.products
            .filter((p) => p.is_active !== false)
            .map((p) => {
                const link = supplierLinks.find((l) => l.product_id === p.id && l.supplier_id === supplier)
                return {
                    id: p.id,
                    sku: p.sku,
                    name: p.name,
                    supplier_sku: link?.supplier_sku || '',
                    is_active: true,
                    default_rate:
                        link?.currency === currency && link?.cost_price != null ? link.cost_price : p.cost || '0.00',
                    rate_source: link?.currency === currency ? 'vendor' : 'item',
                }
            })
        const data = body.rows.map((row) => {
            const code = row.item.trim().toLowerCase()
            const matches = candidates.filter(
                (p) =>
                    p.sku.toLowerCase() === code ||
                    (resource === 'orders'
                        ? p.name.toLowerCase() === code
                        : p.supplier_sku && p.supplier_sku.toLowerCase() === code),
            )
            const errors = {}
            let item = null
            if (!matches.length) errors.item = "No active item matches this SKU or the selected vendor's SKU."
            else if (row.product_id) {
                item = matches.find((p) => p.id === row.product_id) || null
                if (!item) errors.item = 'The selected item does not match this identifier. Choose the item again.'
            } else if (matches.length > 1)
                errors.item = 'More than one item matches. Choose the intended item from the dropdown.'
            else item = matches[0]
            const quantity =
                /^\d{1,10}$/.test(row.quantity.trim()) && Number(row.quantity) > 0 && Number(row.quantity) <= 1000000000
                    ? Number(row.quantity)
                    : null
            let rate = null
            try {
                rate = decimal(row.rate.trim())
            } catch {}
            if (quantity == null) errors.quantity = 'Enter a whole-number quantity from 1 to 1000000000.'
            if (rate == null) errors.rate = 'Enter a non-negative rate with at most 10 decimal places.'
            return { valid: Object.keys(errors).length === 0, item, quantity, rate, errors }
        })
        return json(200, { data, valid: data.every((row) => row.valid) })
    }
    if (['purchase-orders', 'orders'].includes(resource) && id === 'items' && req.method === 'GET') {
        const supplier = Number(url.searchParams.get('supplier_id') || 0)
        const currency = url.searchParams.get('currency') || 'USD'
        const ids = url.searchParams.get('ids')?.split(',').map(Number)
        const search = (url.searchParams.get('search') || '').toLowerCase()
        const page = Number(url.searchParams.get('page') || 1)
        const limit = ids ? 500 : Number(url.searchParams.get('per_page') || 20)
        const rows = records.products
            .filter((p) => (ids ? ids.includes(p.id) : p.is_active))
            .map((p) => {
                const link = supplierLinks.find((l) => l.product_id === p.id && l.supplier_id === supplier)
                const vendorRate = link?.currency === currency && link?.cost_price != null
                return {
                    id: p.id,
                    sku: p.sku,
                    name: p.name,
                    supplier_sku: link?.supplier_sku || '',
                    is_active: p.is_active,
                    default_rate: resource === 'orders' ? p.price : vendorRate ? link.cost_price : p.cost || '0.00',
                    rate_source: vendorRate ? 'vendor' : 'item',
                    ...(url.searchParams.has('stock_location_id') ? { quantityAvailable: url.searchParams.get('stock_location_id') === '1' ? 10 : 0 } : {}),
                }
            })
            .filter((p) => `${p.sku} ${p.name} ${p.supplier_sku}`.toLowerCase().includes(search))
            .sort((a, b) => a.sku.localeCompare(b.sku))
        return json(200, {
            data: rows.slice((page - 1) * limit, page * limit),
            meta: { total: rows.length, current_page: page, per_page: limit },
        })
    }
    if (resource === 'purchase-orders' && id === 'preview') {
        const subtotal = (body.items || []).reduce(
            (sum, l) => sum + Number(l.unit_cost || l.unit_price || 0) * l.quantity,
            0,
        )
        return json(200, {
            data: {
                line_amounts: body.items.map((l) => (Number(l.unit_cost || l.unit_price || 0) * l.quantity).toFixed(2)),
                subtotal: subtotal.toFixed(2),
                tax: body.tax || '0.00',
                shipping: body.shipping || '0.00',
                total: (subtotal - Number(body.discount_value || 0) + Number(body.tax || 0) + Number(body.shipping || 0)).toFixed(2),
            },
        })
    }
    if (resource === 'products' && action === 'duplicate') {
        const source = records.products.find((r) => r.id === Number(id))
        const copy = {
            ...source,
            id: Math.max(...records.products.map((r) => r.id)) + 1,
            sku: body.sku,
            name: source.name + ' (copy)',
            stock: 0,
        }
        records.products.push(copy)
        return json(201, { data: copy })
    }
    if (resource === 'products' && id === 'bulk') {
        if (action === 'price')
            for (const p of records.products.filter((p) => body.ids.includes(p.id)))
                p.price = Math.max(
                    0,
                    Number(p.price) +
                        (body.type === 'fixed' ? Number(body.value) : (Number(p.price) * Number(body.value)) / 100),
                ).toFixed(2)
        if (action === 'delete') records.products = records.products.filter((p) => !body.ids.includes(p.id))
        return json(200, { data: { affected: body.ids.length } })
    }
    if (resource === 'products' && action === 'related-records' && req.method === 'GET') {
        const productId = Number(id)
        if (!records.products.some((product) => product.id === productId))
            return json(404, { message: 'Product not found.' })
        const page = Number(url.searchParams.get('page') || 1)
        const limit = Number(url.searchParams.get('per_page') || 25)
        const rows = [
            'orders', 'purchase-orders', 'stock-adjustments', 'stock-audits', 'stock-transfers', 'item-fulfillments', 'item-receipts',
        ].flatMap((type) => records[type]
            .filter((record) => type === 'stock-adjustments'
                ? record.product_id === productId
                : record.status !== 'voided' && record.items?.some((line) => line.product_id === productId))
            .map((record) => ({
                resource: type,
                id: record.id,
                number: record.number || null,
                status: record.status || null,
                quantity: type === 'stock-adjustments' ? record.quantity : record.items
                    .filter((line) => line.product_id === productId)
                    .reduce((sum, line) => sum + (
                        ['orders', 'item-fulfillments'].includes(type) ? -line.quantity
                            : type === 'stock-audits' ? line.quantity - (line.expected_quantity ?? line.quantity)
                              : line.quantity
                    ), 0),
                date: (record.order_date || record.fulfillment_date || record.received_date || record.created_at).slice(0, 10),
            })))
            .sort((a, b) => b.date.localeCompare(a.date) || a.resource.localeCompare(b.resource) || b.id - a.id)
        return json(200, {
            data: rows.slice((page - 1) * limit, page * limit),
            meta: { total: rows.length, current_page: page, per_page: limit },
        })
    }
    if (resource === 'products' && action === 'warehouse-levels') {
        if (req.method === 'PUT')
            for (const level of body.levels) {
                const { warehouse_id, ...values } = level
                warehouseLevels[`${id}-${warehouse_id}`] = values
            }
        return json(200, {
            data: records.warehouses.map((w) => ({
                warehouse_id: w.id,
                warehouse: w.name,
                stock: 10,
                reserved_quantity: 0,
                available_quantity: 10,
                levels: warehouseLevels[`${id}-${w.id}`] || {},
                is_default: w.details.is_default || false,
            })),
        })
    }
    if (resource === 'warehouses' && action === 'set-default') {
        for (const w of records.warehouses) w.details.is_default = w.id === Number(id)
        return json(200, { data: { warehouse_id: Number(id) } })
    }
    if (resource === 'products' && action === 'serials') {
        const number = decodeURIComponent(url.pathname.split('/')[6] || '')
        if (url.pathname.endsWith('/history')) return json(200, { data: [] })
        if (req.method === 'POST') {
            const row = {
                id: serialRegistry.length + 1,
                product_id: Number(id),
                ...body,
                status: body.location_id ? 'available' : 'registered',
                locations: [],
            }
            serialRegistry.push(row)
            return json(201, { data: row })
        }
        if (req.method === 'PATCH') {
            const row = serialRegistry.find((r) => r.product_id === Number(id) && r.serial_number === number)
            Object.assign(row, body)
            return json(200, { data: row })
        }
        const data = serialRegistry.filter((r) => r.product_id === Number(id))
        return json(200, { data, meta: { total: data.length } })
    }
    if (resource === 'stock-audits' && action === 'items') {
        const parts = url.pathname.split('/'),
            lineId = parts[6],
            operation = parts[7],
            audit = records[resource].find((r) => r.id === Number(id)),
            line = audit.items.find((l) => l.id === Number(lineId))
        if (operation === 'count') {
            line.quantity = body.quantity
            audit.details.count_history ||= {}
            ;(audit.details.count_history[lineId] ||= []).push({ ...body, created_at: new Date().toISOString() })
            audit.details.count_reviews ||= {}
            delete audit.details.count_reviews[lineId]
        }
        if (operation === 'review') {
            audit.details.count_reviews ||= {}
            audit.details.count_reviews[lineId] = 'reviewed'
        }
        return json(200, { data: audit })
    }
    if (resource === 'orders' && id === 'fulfillment-queue') {
        const data = records.orders
            .filter((o) => ['pending_fulfillment', 'partially_fulfilled'].includes(o.status))
            .map((o) => ({
                ...o,
                customer: o.details.customer_name,
                remaining_quantity: o.items.reduce((n, l) => n + l.quantity - (l.picked_quantity || 0), 0),
            }))
            .filter((o) => o.remaining_quantity > 0)
        return json(200, { data, meta: { total: data.length, current_page: 1, per_page: 25 } })
    }
    if (resource === 'orders' && ['fulfillment-draft', 'item-fulfillments'].includes(action)) {
        const o = records.orders.find((r) => r.id === Number(id))
        if (!o) return json(404, { message: 'Order not found' })
        if (action === 'fulfillment-draft')
            return json(200, {
                data: {
                    order_id: o.id,
                    order_number: o.number,
                    customer: o.details.customer_name,
                    sales_channel: o.sales_channel,
                    channel_order_number: o.channel_order_number,
                    location: 'Bin A',
                    warehouse: 'Main warehouse',
                    edit_token: o.edit_token,
                    fulfillment_date: '2026-11-20',
                    items: o.items
                        .filter((l) => l.quantity > (l.picked_quantity || 0))
                        .map((l) => ({
                            ...l,
                            ordered_quantity: l.quantity,
                            location_available_quantity: 10,
                            remaining_quantity: l.quantity - (l.picked_quantity || 0),
                            quantity: l.quantity - (l.picked_quantity || 0),
                        })),
                },
            })
        if (req.method === 'GET') {
            const status = url.searchParams.get('status')
            const data = records['item-fulfillments'].filter(
                (f) => f.order_id === o.id && (status ? f.status === status : f.status !== 'voided'),
            )
            return json(200, { data, meta: { total: data.length, current_page: 1, per_page: 25 } })
        }
        if (body.edit_token !== o.edit_token)
            return json(409, { message: 'Sales order changed. Reload before saving.' })
        const f = {
            id: records['item-fulfillments'].length + 1,
            number: `IF-${records['item-fulfillments'].length + 1}`,
            order_id: o.id,
            order_number: o.number,
            fulfillment_key: (o.details.shipments || []).length + 1,
            customer: o.details.customer_name,
            sales_channel: o.sales_channel,
            channel_order_number: o.channel_order_number,
            location: 'Bin A',
            can_edit: true,
            history: [],
            packages: [],
            status: 'shipped',
            ...body,
            items: body.items
                .filter((l) => l.quantity > 0)
                .map((l) => ({
                    ...o.items.find((row) => row.id === l.id),
                    ...l,
                    ordered_quantity: o.items.find((row) => row.id === l.id).quantity,
                })),
        }
        records['item-fulfillments'].push(f)
        syncFulfillments(o)
        return json(201, { data: f })
    }
    if (resource === 'item-fulfillments') {
        if (!id) {
            const data = records[resource].filter(
                (f) =>
                    (url.searchParams.get('status') ? f.status === url.searchParams.get('status') : f.status !== 'voided') &&
                    JSON.stringify(f)
                        .toLowerCase()
                        .includes((url.searchParams.get('search') || '').toLowerCase()),
            )
            return json(200, { data, meta: { total: data.length, current_page: 1, per_page: 25 } })
        }
        const f = records[resource].find((r) => r.id === Number(id))
        if (!f) return json(404, { message: 'Fulfillment not found' })
        if (req.method === 'PATCH') {
            if (body.edit_token !== f.edit_token)
                return json(409, { message: 'Fulfillment changed. Reload before saving.' })
            const before = { status: f.status }
            const old = f.items
            Object.assign(f, body)
            if (body.items)
                f.items = body.items
                    .filter((l) => l.quantity > 0)
                    .map((l) => ({ ...old.find((r) => r.id === l.id), ...l }))
            if (f.status === 'voided' || !f.items.length) {
                f.items = []
                f.status = 'voided'
                f.can_edit = false
            }
            f.history.push({ created_at: '2026-11-20', before, after: { status: f.status }, movement_ids: [1] })
            syncFulfillments(records.orders.find((o) => o.id === f.order_id))
        }
        return json(200, { data: f })
    }
    if (resource === 'shipments') {
        const data = records.orders.flatMap((order) =>
            (order.details.shipments || []).map((row, index) => ({
                ...row,
                id: `${order.id}-${index + 1}`,
                order_id: order.id,
                order_number: order.number,
                customer: order.customer_name || '',
            })),
        )
        return json(200, { data, meta: { total: data.length } })
    }
    if (resource === 'orders' && action === 'shipments' && req.method === 'PATCH') {
        const shipmentId = Number(url.pathname.split('/')[6])
        const row = records.orders.find((r) => r.id === Number(id)).details.shipments[shipmentId - 1]
        Object.assign(row, body)
        return json(200, { data: row })
    }
    if (resource === 'orders' && (action === 'pick-list' || url.pathname.endsWith('/packing-slip'))) {
        res.writeHead(200, { 'Content-Type': 'application/pdf' })
        return res.end('%PDF-1.4\nfixture')
    }
    if (resource === 'barcode-lookup') return json(200, { data: records.products[0] })
    if ((resource === 'products' && action === 'suppliers') || (resource === 'suppliers' && action === 'products')) {
        const linkId = Number(url.pathname.split('/')[6])
        if (req.method === 'GET') {
            const rows = supplierLinks.filter((link) =>
                resource === 'products' ? link.product_id === Number(id) : link.supplier_id === Number(id),
            )
            return json(200, { data: rows, meta: { total: rows.length, current_page: 1, per_page: 20 } })
        }
        const product = records.products.find((row) => row.id === Number(id))
        if (req.method === 'DELETE') {
            supplierLinks = supplierLinks.filter((link) => link.id !== linkId)
            res.writeHead(204)
            return res.end()
        }
        const link =
            req.method === 'PATCH'
                ? supplierLinks.find((row) => row.id === linkId && row.product_id === Number(id))
                : {
                      id: supplierLinks.length + 1,
                      product_id: Number(id),
                      product_name: product.name,
                      product_sku: product.sku,
                      is_primary: !supplierLinks.some((row) => row.product_id === Number(id)),
                      supplier_active: true,
                  }
        if (!link) return json(404, { message: 'Supplier link not found.' })
        Object.assign(link, body, { currency: body.currency || 'USD' })
        link.supplier_name = records.suppliers.find((row) => row.id === link.supplier_id)?.name
        if (link.is_primary)
            for (const other of supplierLinks)
                if (other !== link && other.product_id === link.product_id) other.is_primary = false
        if (req.method === 'POST') supplierLinks.push(link)
        return json(req.method === 'POST' ? 201 : 200, { data: link })
    }
    if (resource === 'replenishment') {
        const primary = supplierLinks.find((link) => link.product_id === 1 && link.is_primary)
        if (req.method === 'GET')
            return json(200, {
                data: records['purchase-orders'].length
                    ? []
                    : [
                          {
                              id: 1,
                              product_id: 1,
                              name: 'Red brick',
                              sku: 'BRICK-RED',
                              stock: 2,
                              min_stock: 5,
                              reorder_point: 5,
                              max_stock: 5,
                              reserved_quantity: 0,
                              available_quantity: 2,
                              on_order_quantity: 0,
                              projected_quantity: 2,
                              suggested_quantity: 3,
                              supplier_id: primary?.supplier_id || null,
                              supplier: primary?.supplier_name || null,
                              supplier_sku: primary?.supplier_sku || '',
                              unit_cost: primary?.cost_price || '0.50',
                              currency: primary?.currency || 'USD',
                              lead_time_days: 0,
                              can_create_draft: Boolean(primary),
                              blocked_reason: primary ? null : 'Choose a primary supplier.',
                              fingerprint: 'a'.repeat(64),
                          },
                      ],
                meta: { total: records['purchase-orders'].length ? 0 : 1, current_page: 1, per_page: 25 },
            })
        if (req.method === 'POST' && id === 'drafts') {
            if (reorderBatches[body.request_id]) return json(201, { data: reorderBatches[body.request_id] })
            if (!primary || body.expected?.[1] !== 'a'.repeat(64))
                return json(409, { message: 'Refresh and review again.' })
            const vendorNumber = body.vendor_numbers?.[`${primary.supplier_id}:${primary.currency || 'USD'}`]?.trim()
            if (!vendorNumber) return json(422, { message: 'Vendor # is required.' })
            const order = {
                vendor_number: vendorNumber,
                id: 1,
                number: 'PO-REORDER-1',
                status: 'pending_receipt',
                supplier_id: primary.supplier_id,
                total: '1.50',
                details: { currency: primary.currency },
                items: [{ id: 1, product_id: 1, quantity: 3, unit_price: primary.cost_price, received_quantity: 0 }],
            }
            records['purchase-orders'].push(order)
            reorderBatches[body.request_id] = { purchase_orders: [order] }
            return json(201, { data: reorderBatches[body.request_id] })
        }
    }
    const backorders = records.products
        .filter((p) => Number(p.stock || 0) < 0)
        .sort((a, b) => a.id - b.id)
        .map((p) => ({ id: p.id, sku: p.sku, name: p.name, available_quantity: p.stock, on_order_quantity: 0, quantity_needed: -p.stock }))
    const column = url.searchParams.get('sort') || 'quantity_needed'
    const orderDirection = url.searchParams.get('direction') === 'asc' ? 1 : -1
    backorders.sort((a, b) => orderDirection * (a[column] - b[column]) || a.id - b.id)
    const backorderPage = (page = 1, perPage = 20) => ({
        data: backorders.slice((page - 1) * perPage, page * perPage),
        meta: {
            total: backorders.length,
            current_page: page,
            per_page: perPage,
            total_quantity_needed: backorders.reduce((sum, p) => sum + p.quantity_needed, 0),
        },
    })
    if (resource === 'dashboard' && id === 'backorders') {
        if (action === 'export') {
            const cell = (value) => '"' + String(value).replaceAll('"', '""') + '"'
            const csv =
                [
                    'SKU,Name,Available quantity,Quantity needed',
                    ...backorders.map((p) =>
                        [p.sku, p.name, p.available_quantity, p.quantity_needed].map(cell).join(','),
                    ),
                ].join('\r\n') + '\r\n'
            res.writeHead(200, {
                'Content-Type': 'text/csv; charset=UTF-8',
                'Content-Disposition': 'attachment; filename="backordered-inventory.csv"',
            })
            return res.end(csv)
        }
        return json(
            200,
            backorderPage(Number(url.searchParams.get('page') || 1), Number(url.searchParams.get('per_page') || 20)),
        )
    }
    if (resource === 'dashboard') {
        const date = new Date().toISOString().slice(0, 10)
        const product = {
            ...records.products[0],
            stock: 2,
            min_stock: 5,
            total_value: '2.50',
            cost_value: '1.00',
        }
        return json(200, {
            data: {
                backorderedInventory: backorderPage(),
                generatedAt: new Date().toISOString(),
                currency: 'USD',
                stats: {
                    totalProducts: 1,
                    lowStockProducts: 1,
                    locations: 2,
                    totalOrders: records.orders.length,
                    pendingOrders: records.orders.filter((row) => row.status === 'pending').length,
                    pendingPurchaseOrders: 0,
                    inTransitTransfers: 0,
                    deadStockCount: 0,
                    totalValue: '2.50',
                    revenueThisMonth: '12.50',
                    outstandingReceivables: '10.00',
                    deadStockValue: '0.00',
                    byCurrency: {
                        revenueThisMonth: [
                            { currency: 'USD', amount: '12.50' },
                            { currency: 'EUR', amount: '5.00' },
                        ],
                    },
                },
                recentProducts: [product],
                lowStockProducts: [product],
                topProducts: [product],
                reorderSuggestions: [
                    {
                        ...product,
                        suggested_quantity: 3,
                        supplier_id: 1,
                        supplier: 'Brick supply',
                        unit_cost: '0.50',
                        currency: 'USD',
                    },
                ],
                recentOrders: [],
                recentPurchaseOrders: [],
                stockMovements: [{ date, inbound: 3, outbound: 1, total: 2 }],
                recentActivity: [],
            },
        })
    }
    if (!records[resource]) return json(404, { message: 'Unknown resource.' })
    if (id === 'export') {
        res.writeHead(200, { 'Content-Type': 'text/csv', 'Content-Disposition': 'attachment; filename="products.csv"' })
        return res.end('sku,name\nBRICK-RED,Red brick\n')
    }
    if (id === 'import-csv') return json(200, { data: records.products })
    if (id && action === 'attachments') return json(200, { data: [] })
    if (id && ['orders', 'price-history'].includes(action))
        return json(200, {
            data: [],
            meta: { total: 0, current_page: 1, per_page: 10 },
        })
    if (id && ['invoice', 'document'].includes(action)) {
        res.writeHead(200, { 'Content-Type': 'application/pdf' })
        return res.end('%PDF-1.4\nfixture')
    }
    if (resource === 'purchase-orders' && id && ['receipt-draft', 'item-receipts'].includes(action)) {
        const po = records[resource].find((row) => row.id === Number(id))
        if (!po) return json(404, { message: 'Purchase order not found.' })
        if (action === 'receipt-draft') {
            if (!['pending_receipt', 'partially_received'].includes(po.status))
                return json(409, { message: 'Purchase order is not open for receiving.' })
            return json(200, {
                data: {
                    purchase_order_id: po.id,
                    purchase_order_number: po.number,
                    vendor_number: po.vendor_number,
                    supplier: records.suppliers.find((r) => r.id === po.supplier_id)?.name,
                    edit_token: poToken(po),
                    received_date: '2026-11-18',
                    warehouse_id: po.details.warehouse_id,
                    warehouse: records.warehouses.find((w) => w.id === po.details.warehouse_id)?.name,
                    items: po.items
                        .filter((line) => !line.closed && line.quantity > line.received_quantity)
                        .map((line) => {
                            const product = records.products.find((p) => p.id === line.product_id)
                            return {
                                id: line.id,
                                sku: product.sku,
                                name: product.name,
                                ordered_quantity: line.quantity,
                                received_quantity: line.received_quantity,
                                remaining_quantity: line.quantity - line.received_quantity,
                                quantity_to_receive: line.quantity - line.received_quantity,
                                tracking: product.details.tracking || 'none',
                            }
                        }),
                },
            })
        }
        if (req.method === 'GET') {
            const rows = records['item-receipts'].filter((r) => r.purchase_order_id === po.id)
            const page = Number(url.searchParams.get('page') || 1),
                perPage = Number(url.searchParams.get('per_page') || 20)
            return json(200, {
                data: rows.slice((page - 1) * perPage, page * perPage),
                meta: { total: rows.length, current_page: page, per_page: perPage },
            })
        }
        if (req.method === 'POST') {
            const old = records['item-receipts'].find((r) => r.request_id === body.request_id)
            if (old) return json(201, { data: old })
            if (body.edit_token !== poToken(po))
                return json(409, {
                    message: 'The purchase order changed. Reload the remaining quantities before receiving.',
                })
            if (
                !body.items?.length ||
                body.items.some((line) => {
                    const original = po.items.find((l) => l.id === line.id)
                    return (
                        !original ||
                        original.closed ||
                        !po.details.warehouse_id ||
                        !Number.isInteger(line.quantity_to_receive) ||
                        line.quantity_to_receive <= 0 ||
                        (line.quantity_to_receive > original.quantity - original.received_quantity &&
                            !body.confirm_over_receipt)
                    )
                })
            )
                return json(422, { message: 'Invalid receipt quantities or locations.' })
            const receipt = saveReceipt(po, body)
            return json(201, { data: receipt })
        }
    }
    if (req.method === 'GET') {
        let data = records[resource]
        if (resource === 'purchase-orders')
            data = data.map((row) => ({
                ...row,
                edit_token: poToken(row),
                warehouse_id: row.details.warehouse_id || null,
                order_date: row.details.order_date || row.created_at.slice(0, 10),
            }))
        if (id) {
            const row = data.find((record) => record.id === Number(id))
            if (!row) return json(404, { message: 'Record not found.' })
            if (resource === 'orders') {
                const location = records.locations.find((l) => l.id === row.details.location_id)
                return json(200, {
                    data: {
                        ...row,
                        items: row.items.map((line) => ({
                            ...line,
                            committed_quantity: line.closed || row.status === 'cancelled' ? 0 : Math.max(
                                0,
                                Math.min(line.quantity - (line.shipped_quantity || 0),
                                    records.products.find((product) => product.id === line.product_id)?.stock ?? 0),
                            ),
                        })),
                        stock_location_id: location?.warehouse_id || null,
                        stock_location: location?.warehouse_name || null,
                        amount_paid: row.amount_paid || '0.00',
                        balance_due: (Number(row.total || 0) - Number(row.amount_paid || 0)).toFixed(2),
                    },
                })
            }
            if (resource === 'purchase-orders')
                return json(200, { data: { ...row, stock_location_id: row.warehouse_id } })
            if (resource === 'stock-audits')
                return json(200, { data: { ...row, can_delete: ['draft', 'cancelled', 'completed'].includes(row.status) } })
            return json(200, { data: row })
        }
        if (url.searchParams.get('selectable') === 'true' && ['warehouses', 'locations', 'sales-channels'].includes(resource))
            data = data.filter((row) => row.is_active !== false)
        if (resource === 'locations' && url.searchParams.has('warehouse_id'))
            data = data.filter((row) => row.warehouse_id === Number(url.searchParams.get('warehouse_id')))
        if (resource === 'orders')
            data = data.map((o) => ({
                ...o,
                order_date: o.details.order_date || o.created_at.slice(0, 10),
                customer_name: o.details.customer_name || '',
            }))
        if (url.searchParams.get('search')) {
            const search = url.searchParams.get('search').toLowerCase()
            data = data.filter((row) =>
                `${row.name || ''} ${row.sku || ''} ${row.number || ''}`.toLowerCase().includes(search),
            )
        }
        if (url.searchParams.get('status')) data = data.filter((row) => row.status === url.searchParams.get('status'))
        if (url.searchParams.get('parent_id'))
            data = data.filter((row) => row.parent_id === Number(url.searchParams.get('parent_id')))
        if (url.searchParams.get('low_stock')) data = data.filter((row) => row.stock <= row.min_stock)
        if (resource === 'products' && ['stock', 'sku', 'name'].includes(url.searchParams.get('sort_by'))) {
            const field = url.searchParams.get('sort_by'),
                direction = url.searchParams.get('sort_dir') === 'asc' ? 1 : -1
            data = [...data].sort(
                (a, b) =>
                    direction *
                    ((field === 'stock'
                        ? Number(a.stock || 0) - Number(b.stock || 0)
                        : String(a[field] || '').localeCompare(String(b[field] || ''))) || a.id - b.id),
            )
        }
        if (resource === 'purchase-orders') {
            const from = url.searchParams.get('date_from'),
                to = url.searchParams.get('date_to')
            data = data.filter((row) => (!from || row.order_date >= from) && (!to || row.order_date <= to))
        }
        if (['orders', 'purchase-orders'].includes(resource)) {
            const field = url.searchParams.get('sort_by') || 'order_date',
                direction = url.searchParams.get('sort_dir') === 'asc' ? 1 : -1
            const value = (o) => o[field]
            data = [...data].sort(
                (a, b) =>
                    direction *
                    ((['id', 'total'].includes(field)
                        ? Number(value(a)) - Number(value(b))
                        : String(value(a) || '').localeCompare(String(value(b) || ''))) || a.id - b.id),
            )
        }
        const page = Number(url.searchParams.get('page') || 1),
            limit = Number(url.searchParams.get('per_page') || 25)
        return json(200, {
            data: data.slice((page - 1) * limit, page * limit),
            meta: { total: data.length, current_page: page, per_page: limit },
        })
    }
    if (resource === 'purchase-orders' && req.method === 'POST' && !id) {
        const reference = String(body.vendor_number || '').trim()
        if (!reference || reference.length > 255)
            return json(422, { message: 'Vendor # is required and must be at most 255 characters.' })
        if (
            records[resource].some(
                (row) =>
                    row.supplier_id === body.supplier_id &&
                    row.vendor_number?.toLowerCase() === reference.toLowerCase(),
            )
        )
            return json(409, { message: 'Vendor # already exists for this vendor. Enter a different number.' })
        body.vendor_number = reference
    }
    if (resource === 'orders' && req.method === 'POST' && !id) {
        if ('customer_id' in body) return json(422, { message: 'Unsupported fields: customer_id' })
        const channel = records['sales-channels'].find((row) => row.id === body.sales_channel_id)
        if (!body.sales_channel_id) return json(422, { message: 'Choose a sales channel.' })
        if (!channel) return json(404, { message: 'Record not found.' })
        if (!channel.is_active) return json(422, { message: 'Choose an active sales channel.' })
        if (!String(body.customer_name || '').trim())
            return json(422, { message: 'Enter the customer name for this order.' })
        const number = String(body.channel_order_number || '').trim() || null
        const duplicate =
            number &&
            records.orders.find(
                (row) =>
                    row.sales_channel_id === channel.id && row.channel_order_number?.toLowerCase() === number.toLowerCase(),
            )
        if (duplicate)
            return json(409, {
                message: `Channel order # ${number} already exists for ${channel.name} on sales order ${duplicate.number}.`,
            })
        body.channel_order_number = number
        body.sales_channel = channel.name
    }
    if (req.method === 'POST' && !id) {
        const doc = ['orders', 'purchase-orders', 'stock-transfers', 'stock-audits'].includes(resource)
        const nextId = records[resource].length ? Math.max(...records[resource].map((row) => row.id)) + 1 : 1
        const items = (body.items || []).map((line, index) => ({
            ...line,
            id: index + 1,
            unit_price: line.unit_cost || line.unit_price || '1.25',
            sku: records.products.find((p) => p.id === line.product_id)?.sku,
            name: records.products.find((p) => p.id === line.product_id)?.name,
            line_amount: (Number(line.unit_cost || line.unit_price || '1.25') * line.quantity).toFixed(2),
            received_quantity: 0,
            shipped_quantity: 0,
            ...(resource === 'stock-audits'
                ? { expected_quantity: records.products.find((p) => p.id === line.product_id)?.stock ?? 0 }
                : {}),
            batch: line.batch || '',
            serials: line.serials || [],
            expires_at: line.expires_at || null,
        }))
        const record = {
            ...body,
            id: nextId,
            ...(doc
                ? {
                      number: `${resource.toUpperCase()}-${nextId}`,
                      status:
                          resource === 'orders'
                              ? 'pending_fulfillment'
                              : resource === 'purchase-orders'
                                ? 'pending_receipt'
                                : 'draft',
                      subtotal: items.reduce((sum, l) => sum + Number(l.line_amount), 0).toFixed(2),
                      discount: '0.00',
                      total: (
                          items.reduce((sum, l) => sum + Number(l.line_amount), 0) +
                          Number(body.tax || 0) +
                          Number(body.shipping || 0)
                      ).toFixed(2),
                      items,
                      details: { ...body, payments: [] },
                  }
                : { details: {} }),
            created_at: '2026-11-16T12:00:00+00:00',
        }
        if (['purchase-orders', 'orders'].includes(resource)) {
            record.edit_token = poToken(record)
            record.warehouse_id = record.details.warehouse_id || null
            if (resource === 'purchase-orders') record.stock_location_id = record.warehouse_id
        }
        records[resource].push(record)
        return json(201, { data: record })
    }
    const record = records[resource].find((row) => row.id === Number(id))
    if (!record) return json(404, { message: 'Record not found.' })
    if (req.method === 'PATCH' && resource === 'item-receipts') {
        const po = records['purchase-orders'].find((p) => p.id === record.purchase_order_id)
        const hash = JSON.stringify([body.items, !!body.confirm_over_receipt])
        const replay = (record.corrections || []).find((entry) => entry.request_id === body.request_id)
        if (replay)
            return replay.hash === hash
                ? json(200, { data: record })
                : json(409, { message: 'Correction request reused with different quantities.' })
        if (body.edit_token !== receiptView(record).edit_token)
            return json(409, {
                message: 'The receipt or purchase order changed. Reload before saving your correction.',
            })
        const quantities = new Map((body.items || []).map((line) => [line.id, line.quantity_to_receive]))
        if (
            quantities.size !== body.items.length ||
            body.items.some(
                (line) =>
                    !record.items.some((old) => old.id === line.id) ||
                    !Number.isInteger(line.quantity_to_receive) ||
                    line.quantity_to_receive < 0,
            )
        )
            return json(422, { message: 'Invalid receipt lines.' })
        const before = structuredClone(record.items),
            after = []
        for (const line of record.items) {
            const poLine = po.items.find((old) => old.id === line.id),
                quantity = quantities.get(line.id) || 0,
                delta = quantity - line.quantity_to_receive
            if (delta > 0 && poLine.received_quantity + delta > poLine.quantity && !body.confirm_over_receipt)
                return json(422, { message: 'Explicitly confirm the over-receipt.' })
            const product = records.products.find((p) => p.id === line.product_id)
            if (Number(product.stock || 0) + delta < 0)
                return json(422, { message: 'Insufficient available stock for correction.' })
        }
        for (const line of record.items) {
            const poLine = po.items.find((old) => old.id === line.id),
                quantity = quantities.get(line.id) || 0,
                delta = quantity - line.quantity_to_receive
            poLine.received_quantity += delta
            if (delta < 0) delete poLine.closed
            const product = records.products.find((p) => p.id === line.product_id)
            product.stock = Number(product.stock || 0) + delta
            if (quantity > 0) after.push({ ...line, quantity_to_receive: quantity })
        }
        record.items = after
        record.total_quantity = after.reduce((sum, line) => sum + line.quantity_to_receive, 0)
        record.revision = (record.revision || 0) + 1
        record.status = after.length ? 'posted' : 'voided'
        ;(record.history ||= []).push({
            created_at: new Date().toISOString(),
            before,
            after,
            movement_ids: [1],
            over_receipt_confirmed: !!body.confirm_over_receipt,
        })
        ;(record.corrections ||= []).push({ request_id: body.request_id, hash })
        const mirrored = po.details.receipts.find((entry) => entry.receipt_id === record.id)
        if (mirrored) Object.assign(mirrored, { items: after, voided: !after.length })
        po.status = po.items.some((line) => !line.closed && line.received_quantity < line.quantity)
            ? po.items.some((line) => line.received_quantity > 0)
                ? 'partially_received'
                : 'pending_receipt'
            : po.items.some((line) => line.received_quantity < line.quantity)
              ? 'closed'
              : 'received'
        po.edit_token = poToken(po)
        return json(200, { data: record })
    }
    if (req.method === 'PATCH' && resource === 'orders') {
        if (body.edit_token !== record.edit_token)
            return json(409, { message: 'Sales order changed. Reload before saving.' })
        if (body.items)
            record.items = body.items.map((l, i) => ({
                ...record.items.find((r) => r.id === l.id),
                ...l,
                id: l.id || i + 1,
                sku: records.products.find((p) => p.id === l.product_id)?.sku,
                name: records.products.find((p) => p.id === l.product_id)?.name,
            }))
        if ('customer_id' in body) return json(422, { message: 'Unsupported fields: customer_id' })
        const changes = Object.fromEntries(Object.entries(body).filter(([k]) => !['items', 'edit_token'].includes(k)))
        if ('channel_order_number' in changes) changes.channel_order_number = String(changes.channel_order_number).trim() || null
        if (changes.sales_channel_id)
            changes.sales_channel = records['sales-channels'].find((row) => row.id === changes.sales_channel_id)?.name
        Object.assign(record.details, changes)
        Object.assign(record, changes)
        record.edit_token = poToken(record)
        return json(200, { data: record })
    }
    if (req.method === 'PATCH') {
        if (resource === 'purchase-orders') {
            const reference = String(body.vendor_number ?? record.vendor_number ?? '').trim()
            if (!reference) return json(422, { message: 'Vendor # is required.' })
            if (
                records[resource].some(
                    (row) =>
                        row.id !== record.id &&
                        row.supplier_id === (body.supplier_id || record.supplier_id) &&
                        row.vendor_number?.toLowerCase() === reference.toLowerCase(),
                )
            )
                return json(409, { message: 'Vendor # already exists for this vendor. Enter a different number.' })
            body.vendor_number = reference
            if (body.edit_token !== poToken(record))
                return json(409, {
                    message:
                        'This purchase order changed. Reload the latest version before saving; your unsaved edits have been kept.',
                })
            const { items, edit_token, ...fields } = body
            if (items) {
                let next = record.details.next_line_id || Math.max(...record.items.map((l) => l.id)) + 1
                record.items = items.map((l) => ({
                    ...record.items.find((old) => old.id === l.id),
                    ...l,
                    id: l.id || next++,
                    unit_price: l.unit_cost || l.unit_price,
                    sku: records.products.find((p) => p.id === l.product_id)?.sku,
                    name: records.products.find((p) => p.id === l.product_id)?.name,
                    line_amount: (Number(l.unit_cost || l.unit_price) * l.quantity).toFixed(2),
                    received_quantity: record.items.find((old) => old.id === l.id)?.received_quantity || 0,
                }))
                record.details.next_line_id = next
            }
            Object.assign(record.details, fields)
            Object.assign(record, fields)
            record.status = record.items.every((l) => l.received_quantity === l.quantity)
                ? 'received'
                : record.items.some((l) => l.received_quantity > 0)
                  ? 'partially_received'
                  : 'pending_receipt'
            record.edit_token = poToken(record)
            return json(200, { data: record })
        }
        Object.assign(record, body)
        if (record.details) Object.assign(record.details, body)
        return json(200, { data: record })
    }
    if (req.method === 'DELETE') {
        records[resource] = records[resource].filter((row) => row.id !== Number(id))
        res.writeHead(204)
        return res.end()
    }
    if (req.method === 'POST' && action) {
        if (action === 'email' && resource === 'purchase-orders')
            return json(202, { message: 'Document queued for delivery.' })
        if (['email', 'email-invoice'].includes(action)) return json(404, { message: 'Route not found.' })
        if (action === 'receive' && resource === 'purchase-orders') {
            if (
                body.items.some(
                    (line) => 'product_id' in line || !line.receiving_location_id || !line.quantity_to_receive,
                )
            )
                return json(422, { message: 'Invalid receipt contract.' })
            saveReceipt(record, body)
        } else if (action === 'ship' && resource === 'orders') {
            ;(record.details.shipments ||= []).push({
                items: body.items,
                carrier: body.carrier || '',
                tracking_number: body.tracking_number || '',
                created_at: new Date().toISOString(),
            })
            for (const line of body.items)
                record.items.find((item) => item.id === line.id).shipped_quantity += line.quantity
            record.status = record.items.some((line) => line.shipped_quantity < line.quantity)
                ? 'processing'
                : 'shipped'
        } else if (action === 'pay') {
            record.amount_paid = body.amount
            record.payment_status = 'paid'
            record.details.payments.push(body)
        } else
            record.status =
                {
                    process: 'processing',
                    cancel: 'cancelled',
                    send: resource === 'purchase-orders' ? record.status : 'sent',
                    close: 'closed',
                    reopen: record.items.some((l) => l.received_quantity > 0)
                        ? 'partially_received'
                        : 'pending_receipt',
                    prepare: 'prepared',
                    ship: 'shipped',
                    complete: 'completed',
                    deliver: 'delivered',
                    approve: 'approved',
                    receive: 'received',
                }[action] || record.status
        if (resource === 'purchase-orders') record.edit_token = poToken(record)
        return json(200, { data: record })
    }
    json(404, { message: 'Route not found.' })
}).listen(4318, '127.0.0.1')
