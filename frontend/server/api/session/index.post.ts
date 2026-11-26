import type { AccountProfile } from '../../../shared/account'
import { inventoryLoginFailure } from '../../../shared/inventoryLoginFailure'

export default defineEventHandler(async (event) => {
    checkInventoryOrigin(event)
    setResponseHeader(event, 'Cache-Control', 'no-store')
    const body = await readBody(event)
    if (
        typeof body?.email !== 'string' || body.email.length > 180 ||
        typeof body?.password !== 'string' || !body.password.length || body.password.length > 72
    ) {
        throw createError({ statusCode: 400, statusMessage: 'Enter your email and password.' })
    }

    const session = await inventorySession(event)
    let result: { token: string; user: AccountProfile }
    try {
        result = await $fetch(inventoryApiUrl(event, 'auth/login'), {
            method: 'POST',
            headers: accountClientHeaders(event),
            body: { email: body.email, password: body.password },
            timeout: 10000,
            retry: 0,
        })
    } catch (error: any) {
        throw createError(inventoryLoginFailure(error?.response?.status, error?.cause?.code || error?.cause?.cause?.code))
    }

    if (!isAccountSessionToken(result.token)) {
        throw createError({ statusCode: 502, statusMessage: 'The inventory service returned an invalid session.' })
    }
    const previous = session.data.token
    if (isAccountSessionToken(previous)) {
        await $fetch(inventoryApiUrl(event, 'account/session'), {
            method: 'DELETE',
            headers: { Authorization: `Bearer ${previous}` },
            timeout: 3000,
            retry: 0,
        }).catch(() => undefined)
    }
    await session.clear()
    const renewed = await inventorySession(event)
    await renewed.update({ token: result.token })
    return { authenticated: true, user: result.user }
})
