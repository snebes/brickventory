export default defineEventHandler(async (event) => {
    checkInventoryOrigin(event)
    setResponseHeader(event, 'Cache-Control', 'no-store')
    const action = getRouterParam(event, 'action')
    if (action !== 'request' && action !== 'complete') throw createError({ statusCode: 404 })
    const body = await readBody(event)
    const values = action === 'request' ? { email: body?.email } : { token: body?.token, password: body?.password }
    try {
        return await $fetch(inventoryApiUrl(event, `auth/reset/${action}`), {
            method: 'POST',
            headers: accountClientHeaders(event),
            body: values,
            timeout: 10000,
            retry: 0,
        })
    } catch (error: any) {
        const status = error?.response?.status
        if (status === 422) {
            throw createError({ statusCode: 422, statusMessage: error?.data?.message || 'Check the information you entered.' })
        }
        throw createError({ statusCode: 503, statusMessage: 'Password reset is temporarily unavailable.' })
    }
})
