<script setup lang="ts">
import type { AccountProfile } from '~/shared/account'
import { errorMessage } from '~/utils/inventory'
useHead({ title: 'Sign in · Brickventory' })
const route = useRoute()
const email = ref('')
const password = ref('')
const busy = ref(false)
const error = ref('')
const ready = ref(false)
onMounted(() => { ready.value = true })
async function login() {
    if (busy.value) return
    error.value = ''
    busy.value = true
    try {
        const { user } = await $fetch<{ user: AccountProfile }>('/api/session', {
            method: 'POST',
            body: { email: email.value, password: password.value },
        })
        clearNuxtData()
        clearNuxtState('inventory-labels')
        await navigateTo(user.mustChangePassword ? '/account' : '/')
    } catch (cause) {
        error.value = errorMessage(cause)
    } finally {
        password.value = ''
        busy.value = false
    }
}
</script>
<template>
    <main class="login-page">
        <section class="login-card">
            <div class="brand">
                <img
                    class="brand-logo"
                    src="/branding/brickventory-logo.png"
                    width="64"
                    height="56"
                    alt=""
                    aria-hidden="true"
                /><span>Brickventory</span>
            </div>
            <h1>Your inventory, in order.</h1>
            <p>Sign in to manage stock, orders and purchasing.</p>
            <p v-if="route.query.password === 'changed'" role="status">Password updated. Sign in with your new password.</p>
            <form @submit.prevent="login">
                <label for="email">Email</label>
                <input id="email" v-model="email" type="email" autocomplete="username" maxlength="180" required autofocus :disabled="!ready || busy" />
                <label for="password">Password</label>
                <input id="password" v-model="password" type="password" autocomplete="current-password" required :disabled="!ready || busy" />
                <p v-if="error" class="error" role="alert">{{ error }}</p>
                <button class="primary" :disabled="!ready || busy">{{ busy ? 'Signing in…' : 'Sign in' }}</button>
            </form>
            <p><NuxtLink to="/reset-password">Forgot your password?</NuxtLink></p>
        </section>
    </main>
</template>
