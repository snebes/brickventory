import type { AccountProfile } from '../../../shared/account'

export default defineEventHandler(async (event) => {
    setResponseHeader(event, 'Cache-Control', 'no-store')
    const session = await inventorySession(event)
    if (!isAccountSessionToken(session.data.token)) return { authenticated: false }

    try {
        const result = await $fetch<{ user: AccountProfile }>(inventoryApiUrl(event, 'account'), {
            headers: { Authorization: `Bearer ${session.data.token}` },
            retry: 0,
            timeout: 10000,
        })
        return { authenticated: true, user: result.user }
    } catch (error: any) {
        if (![401, 403].includes(error?.response?.status)) {
            throw createError({ statusCode: 502, statusMessage: 'Could not verify your session.' })
        }
        await session.clear()
        return { authenticated: false }
    }
})
