import type { AccountProfile } from '~/shared/account'

export default defineNuxtRouteMiddleware(async (to) => {
    if (['/login', '/reset-password'].includes(to.path)) return
    try {
        const session = await useRequestFetch()<{ authenticated: boolean; user?: AccountProfile }>('/api/session')
        if (!session.authenticated) return navigateTo('/login')
        if (session.user?.mustChangePassword && to.path !== '/account') return navigateTo('/account')
    } catch {
        return navigateTo('/login')
    }
})
