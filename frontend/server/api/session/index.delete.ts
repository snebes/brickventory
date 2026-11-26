export default defineEventHandler(async (event) => {
    checkInventoryOrigin(event)
    setResponseHeader(event, 'Cache-Control', 'no-store')
    const session = await inventorySession(event)
    try {
        if (isAccountSessionToken(session.data.token)) {
            await $fetch(inventoryApiUrl(event, 'account/session'), {
                method: 'DELETE',
                headers: { Authorization: `Bearer ${session.data.token}` },
                retry: 0,
                timeout: 10000,
            })
        }
    } catch (error: any) {
        if (![401, 403].includes(error?.response?.status)) {
            throw createError({ statusCode: 502, statusMessage: 'Could not revoke your session. Please try again.' })
        }
    }
    await session.clear()
    return { authenticated: false }
})
