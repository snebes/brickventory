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
    committed_quantity?: number
    backordered_quantity?: number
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
const pricing = [
    field('currency', 'Currency'),
    field('order_date', 'Order date', 'date'),
    field('tax', 'Tax', 'money'),
    field('shipping', 'Shipping', 'money'),
    field('approval_required', 'Require approval', 'checkbox'),
    field('notes', 'Notes', 'textarea'),
]
export const productSections = [
    {
        id: 'primary-information',
        title: 'Primary information',
        fields: [
            name,
            field('sku', 'SKU', 'text', { required: true }),
            field('barcode', 'Barcode'),
            field('preferred_vendor_id', 'Preferred vendor ID'),
            field('unit', 'Unit', 'text', { detail: true }),
            field('description', 'Description', 'textarea'),
            active,
        ],
    },
    {
        id: 'inventory-settings',
        title: 'Inventory',
        fields: [
            field('min_stock', 'Minimum stock', 'number'),
            field('reorder_point', 'Reorder point', 'number', { detail: true }),
            field('max_stock', 'Target stock', 'number', { detail: true }),
            field('reorder_quantity', 'Fixed reorder quantity (0 uses shortfall)', 'number', { detail: true }),
        ],
    },
    {
        id: 'pricing',
        title: 'Pricing',
        fields: [field('price', 'Selling price', 'money'), field('cost', 'Cost', 'money')],
    },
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
        fields: productSections.flatMap((section) => section.fields),
    },
    'sales-channels': {
        title: 'Sales channels',
        singular: 'Sales channel',
        description: 'Marketplaces and storefronts that sales orders come from.',
        columns: ['name', 'is_active', 'created_at'],
        fields: [field('name', 'Name', 'text', { required: true, maxLength: 255 }), active],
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
        description: 'Record channel orders, then pick, pack and ship linked fulfillments.',
        document: true,
        columns: ['number', 'status', 'sales_channel', 'channel_order_number', 'customer_name', 'total', 'order_date'],
        statuses: ['pending_fulfillment', 'partially_fulfilled', 'fulfilled', 'closed', 'cancelled'],
        fields: [
            field('sales_channel_id', 'Sales channel', 'combobox', { resource: 'sales-channels', required: true, selectable: true }),
            field('channel_order_number', 'Channel order #', 'text', { maxLength: 255 }),
            field('customer_name', 'Customer name', 'text', { required: true, maxLength: 255 }),
            field('customer_email', 'Customer email', 'email', { maxLength: 255 }),
            field('customer_address', 'Customer address', 'textarea'),
            field('stock_location_id', 'Ship-from location', 'combobox', { resource: 'locations', required: true, selectable: true }),
            ...pricing.filter((f) => ['order_date', 'tax', 'shipping'].includes(f.key)),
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
        columns: ['number', 'vendor_number', 'status', 'supplier_id', 'total', 'order_date'],
        statuses: ['pending_receipt', 'partially_received', 'received', 'closed'],
        fields: [
            field('supplier_id', 'Vendor', 'select', { required: true, resource: 'suppliers' }),
            field('vendor_number', 'Vendor #', 'text', { required: true, maxLength: 255 }),
            ...pricing.filter((f) => ['order_date', 'tax', 'shipping'].includes(f.key)),
            field('discount_value', 'Discount', 'money'),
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
    'stock-adjustments': {
        title: 'Stock adjustments',
        singular: 'Stock adjustment',
        description: 'Record opening stock, damage and manual corrections.',
        columns: ['product_id', 'location_id', 'quantity', 'type', 'created_at'],
        fields: [
            field('product_id', 'Product', 'select', { required: true, resource: 'products' }),
            field('stock_location_id', 'Location', 'combobox', { required: true, resource: 'locations', selectable: true }),
            field('quantity', 'Change in quantity', 'integer', { required: true }),
            field('type', 'Reason type', 'select', { options: ['manual', 'count', 'damage'] }),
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
    { label: 'Catalog', resources: ['products'] },
    { label: 'Sales', resources: ['orders', 'shipments', 'sales-channels'] },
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
