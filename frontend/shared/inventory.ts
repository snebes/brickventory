export interface InventoryRecord {
    id: number
    name?: string
    sku?: string
    number?: string
    status?: string
    details?: Record<string, any>
    items?: InventoryLine[]
    [key: string]: any
}
export interface InventoryLine {
    id?: number
    product_id: number | ''
    quantity: number
    unit_price?: string
    unit_cost?: string
    tax?: string
    discount_type?: string
    discount_value?: string
    batch?: string
    serials?: string[]
    expires_at?: string
    [key: string]: any
}
export interface PageResult {
    data: InventoryRecord[]
    meta: { total: number; current_page: number; per_page: number }
}
export interface Field {
    key: string
    label: string
    type?: string
    required?: boolean
    resource?: string
    options?: string[]
    detail?: boolean
    maxLength?: number
    selectable?: boolean
}
export interface Resource {
    title: string
    singular: string
    description: string
    columns: string[]
    fields: Field[]
    document?: boolean
    readonly?: boolean
    statuses?: string[]
}
const field = (key: string, label: string, type = 'text', extra: Partial<Field> = {}): Field => ({
    key,
    label,
    type,
    ...extra,
})
const name = field('name', 'Name', 'text', { required: true })
const notes = field('notes', 'Notes', 'textarea', { detail: true })
const active = field('is_active', 'Active', 'checkbox')
const contact = [
    name,
    field('code', 'Code'),
    field('email', 'Email', 'email'),
    field('phone', 'Phone', 'text', { detail: true }),
    field('company_name', 'Company', 'text', { detail: true }),
    field('contact_name', 'Contact person', 'text', { detail: true }),
    field('currency', 'Currency', 'text', { detail: true }),
    field('payment_terms', 'Payment terms', 'text', { detail: true }),
    notes,
    active,
]
const pricing = [
    field('currency', 'Currency'),
    field('order_date', 'Order date', 'date'),
    field('tax', 'Tax', 'money'),
    field('shipping', 'Shipping', 'money'),
    field('approval_required', 'Require approval', 'checkbox'),
    field('notes', 'Notes', 'textarea'),
]
export const inventoryResources: Record<string, Resource> = {
    'item-fulfillments': {
        title: 'Item fulfillments',
        singular: 'Item fulfillment',
        description: 'Picked, packed and shipped order records.',
        columns: ['number', 'status', 'order_number', 'customer', 'fulfillment_date', 'total_quantity'],
        fields: [],
        readonly: true,
    },
    shipments: {
        title: 'Fulfillment',
        singular: 'Shipment',
        description: 'Shipment management',
        columns: [],
        fields: [],
        readonly: true,
    },
    replenishment: {
        title: 'Replenishment',
        singular: 'Replenishment suggestion',
        description: 'Review projected stock and prepare supplier purchase orders.',
        columns: [],
        fields: [],
        readonly: true,
    },
    products: {
        title: 'Inventory',
        singular: 'Product',
        description: 'Manage products and stock across your locations.',
        columns: [
            'sku',
            'name',
            'stock',
            'quantityOnOrder',
            'quantityAvailable',
            'quantityBackOrdered',
            'quantityCommitted',
            'price',
            'is_active',
        ],
        fields: [
            name,
            field('sku', 'SKU', 'text', { required: true }),
            field('barcode', 'Barcode'),
            field('category_id', 'Category', 'select', { resource: 'categories' }),
            field('price', 'Selling price', 'money'),
            field('cost', 'Cost', 'money'),
            field('min_stock', 'Minimum stock', 'number'),
            field('reorder_point', 'Reorder point', 'number', { detail: true }),
            field('max_stock', 'Target stock', 'number', { detail: true }),
            field('reorder_quantity', 'Fixed reorder quantity (0 uses shortfall)', 'number', { detail: true }),
            field('unit', 'Unit', 'text', { detail: true }),
            field('description', 'Description', 'textarea'),
            active,
        ],
    },
    customers: {
        title: 'Customers',
        singular: 'Customer',
        description: 'Keep customer details and order history together.',
        columns: ['name', 'code', 'email', 'is_active'],
        fields: [
            ...contact,
            ...['billing', 'shipping'].flatMap((prefix) =>
                ['address', 'city', 'state', 'zip_code', 'country'].map((part) =>
                    field(`${prefix}_${part}`, `${prefix} ${part.replaceAll('_', ' ')}`, 'text', { detail: true }),
                ),
            ),
            field('tax_id', 'Tax ID', 'text', { detail: true }),
            field('credit_limit', 'Credit limit', 'money', { detail: true }),
        ],
    },
    suppliers: {
        title: 'Vendors',
        singular: 'Vendor',
        description: 'Manage vendor names and purchase history.',
        columns: ['name'],
        fields: [name],
    },
    orders: {
        title: 'Sales orders',
        singular: 'Sales order',
        description: 'Record customer demand, then pick, pack and ship linked fulfillments.',
        document: true,
        columns: ['number', 'status', 'customer_id', 'customer_reference', 'total', 'order_date'],
        statuses: ['pending_fulfillment', 'partially_fulfilled', 'fulfilled', 'closed', 'cancelled'],
        fields: [
            field('customer_id', 'Customer', 'combobox', { resource: 'customers' }),
            field('customer_name', 'Customer name'),
            field('customer_email', 'Customer email', 'email'),
            field('customer_address', 'Customer address', 'textarea'),
            field('stock_location_id', 'Ship-from location', 'combobox', { resource: 'locations', required: true, selectable: true }),
            field('customer_reference', 'Customer PO #'),
            ...pricing.filter((f) => f.key !== 'approval_required'),
            field('expected_ship_date', 'Expected ship date', 'date'),
            field('payment_terms', 'Terms'),
            field('discount_type', 'Order discount', 'select', { options: ['fixed', 'percent'] }),
            field('discount_value', 'Discount value', 'money'),
        ],
    },
    'item-receipts': {
        title: 'Item receipts',
        singular: 'Item receipt',
        description: 'Posted purchase-order receipts and stock arrivals.',
        columns: ['number', 'purchase_order_number', 'vendor_number', 'status', 'received_date', 'total_quantity'],
        fields: [],
        readonly: true,
    },
    'purchase-orders': {
        title: 'Purchase orders',
        singular: 'Purchase order',
        description: 'Order from suppliers and receive stock into the right location.',
        document: true,
        columns: ['number', 'vendor_number', 'status', 'supplier_id', 'total', 'created_at'],
        statuses: ['pending_receipt', 'partially_received', 'received', 'closed'],
        fields: [
            field('supplier_id', 'Vendor', 'select', { required: true, resource: 'suppliers' }),
            field('vendor_number', 'Vendor #', 'text', { required: true, maxLength: 255 }),
            ...pricing.filter((f) => f.key !== 'approval_required'),
            field('payment_terms', 'Terms'),
            field('stock_location_id', 'Location', 'combobox', { resource: 'locations', required: true, selectable: true }),
            field('expected_date', 'Expected receipt date', 'date'),
        ],
    },
    'stock-transfers': {
        title: 'Stock transfers',
        singular: 'Stock transfer',
        description: 'Reserve and move stock between locations.',
        document: true,
        columns: ['number', 'status', 'total', 'created_at'],
        statuses: ['draft', 'prepared', 'shipped', 'completed', 'cancelled'],
        fields: [
            field('from_stock_location_id', 'From location', 'combobox', { required: true, resource: 'locations', selectable: true }),
            field('to_stock_location_id', 'To location', 'combobox', { required: true, resource: 'locations', selectable: true }),
            field('approval_required', 'Require approval', 'checkbox'),
            field('notes', 'Notes', 'textarea'),
        ],
    },

    locations: {
        title: 'Locations',
        singular: 'Location',
        description: 'Manage storage sites.',
        columns: ['name', 'is_active', 'created_at'],
        fields: [name, active],
    },
    categories: {
        title: 'Categories',
        singular: 'Category',
        description: 'Group your inventory into a useful hierarchy.',
        columns: ['name', 'parent_id'],
        fields: [
            name,
            field('parent_id', 'Parent category', 'select', { resource: 'categories' }),
            field('description', 'Description', 'textarea', { detail: true }),
        ],
    },
    'stock-adjustments': {
        title: 'Stock adjustments',
        singular: 'Stock adjustment',
        description: 'Record opening stock, damage and manual corrections.',
        columns: ['product_id', 'location_id', 'quantity', 'type', 'created_at'],
        fields: [
            field('product_id', 'Product', 'select', { required: true, resource: 'products' }),
            field('stock_location_id', 'Location', 'combobox', { required: true, resource: 'locations', selectable: true }),
            field('quantity', 'Change in quantity', 'integer', { required: true }),
            field('type', 'Reason type', 'select', { options: ['manual', 'count', 'damage', 'return'] }),
            field('reason', 'Reason', 'textarea'),
        ],
    },
    'stock-audits': {
        title: 'Stock counts',
        singular: 'Stock count',
        description: 'Compare physical counts with stock records and reconcile differences.',
        document: true,
        columns: ['number', 'status', 'created_at'],
        statuses: ['draft', 'completed', 'cancelled'],
        fields: [
            field('stock_location_id', 'Location', 'combobox', { required: true, resource: 'locations', selectable: true }),
            field('notes', 'Notes', 'textarea'),
        ],
    },
    'order-returns': {
        title: 'Returns',
        singular: 'Return request',
        description: 'Approve and receive customer returns.',
        document: true,
        columns: ['number', 'status', 'total', 'created_at'],
        statuses: ['requested', 'approved', 'received', 'cancelled'],
        fields: [
            field('order_id', 'Order', 'select', { required: true, resource: 'orders' }),
            field('reason', 'Reason', 'textarea'),
            field('notes', 'Notes', 'textarea'),
        ],
    },
    'stock-balances': {
        title: 'Stock balances',
        singular: 'Stock balance',
        description: 'See on-hand, reserved and available quantities by location.',
        readonly: true,
        columns: ['product_id', 'location_id', 'quantity', 'reserved_quantity', 'available_quantity'],
        fields: [],
    },
    'stock-movements': {
        title: 'Stock movements',
        singular: 'Stock movement',
        description: 'An immutable history of every stock change.',
        readonly: true,
        columns: [
            'product_id',
            'location_id',
            'quantity',
            'quantity_before',
            'quantity_after',
            'type',
            'reference',
            'created_at',
        ],
        fields: [],
    },
}
export const navigation = [
    { label: 'Catalog', resources: ['products', 'categories'] },
    { label: 'Sales', resources: ['orders', 'shipments', 'order-returns', 'customers'] },
    { label: 'Purchasing', resources: ['purchase-orders', 'item-receipts', 'replenishment', 'suppliers'] },
    {
        label: 'Stock control',
        resources: [
            'stock-balances',
            'stock-movements',
            'stock-transfers',
            'stock-adjustments',
            'stock-audits',
        ],
    },
    { label: 'Storage', resources: ['locations'] },
]
