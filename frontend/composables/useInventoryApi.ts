import type { InventoryRecord, PageResult } from '~/shared/inventory'

export function useInventoryApi() {
    const fetcher = useRequestFetch()
    const labels = useState<Record<string, { label: string; resource: string }>>('inventory-labels', () => ({}))
    const request = async <T = { data: InventoryRecord }>(path: string, options: Record<string, any> = {}) => {
        const result = await fetcher<T>(`/api/inventory/${path}`, { retry: 0, ...options })
        if (options.method && options.method !== 'GET') labels.value = {}
        return result
    }
    const resourcePath = (resource: string) => (resource === 'suppliers' ? 'vendors' : resource)
    return {
        request,
        list: (resource: string, query: Record<string, any> = {}) =>
            request<PageResult>(resourcePath(resource), { query }),
        get: (resource: string, id: number | string) => request(`${resourcePath(resource)}/${id}`),
        create: (resource: string, body: Record<string, any>) =>
            request(['orders', 'purchase-orders'].includes(resource) ? `location-${resource}` : resourcePath(resource), { method: 'POST', body }),
        update: (resource: string, id: number, body: Record<string, any>) =>
            request(`${resourcePath(resource)}/${id}`, { method: 'PATCH', body }),
        action: (resource: string, id: number, action: string, body: Record<string, any> = {}) =>
            request(`${resource}/${id}/${action}`, { method: 'POST', body }),
        remove: (resource: string, id: number) => request(`${resourcePath(resource)}/${id}`, { method: 'DELETE' }),
    }
}
