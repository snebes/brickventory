<script setup lang="ts">
import { errorMessage } from '~/utils/inventory'

useHead({ title: 'Reset password · Brickventory' })
const email = ref('')
const token = ref('')
const password = ref('')
const confirmation = ref('')
const busy = ref(false)
const error = ref('')
const sent = ref(false)
const ready = ref(false)

function readResetLink() {
    const fragment = new URLSearchParams(window.location.hash.slice(1))
    const value = fragment.get('token')
    if (!value) return
    token.value = value
    sent.value = false
    window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search)
}
onMounted(() => {
    readResetLink()
    window.addEventListener('hashchange', readResetLink)
    ready.value = true
})
onBeforeUnmount(() => window.removeEventListener('hashchange', readResetLink))

async function submit() {
    if (busy.value) return
    busy.value = true
    error.value = ''
    try {
        if (token.value) {
            if (password.value !== confirmation.value) throw new Error('The new passwords do not match.')
            await $fetch('/api/password-reset/complete', { method: 'POST', body: { token: token.value, password: password.value } })
            token.value = ''
            await navigateTo('/login?password=changed')
        } else {
            await $fetch('/api/password-reset/request', { method: 'POST', body: { email: email.value } })
            sent.value = true
        }
    } catch (cause) {
        error.value = errorMessage(cause)
    } finally {
        password.value = confirmation.value = ''
        busy.value = false
    }
}
</script>

<template>
    <main class="login-page">
        <section class="login-card">
            <h1>Reset your password</h1>
            <p v-if="sent" role="status">If an account matches that email, you’ll receive a password reset link.</p>
            <form v-else @submit.prevent="submit">
                <template v-if="token">
                    <label for="reset-new-password">New password</label>
                    <input id="reset-new-password" v-model="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" :disabled="!ready || busy" required />
                    <label for="reset-confirm-password">Confirm new password</label>
                    <input id="reset-confirm-password" v-model="confirmation" type="password" autocomplete="new-password" minlength="12" maxlength="72" :disabled="!ready || busy" required />
                </template>
                <template v-else>
                    <label for="reset-email">Email</label>
                    <input id="reset-email" v-model="email" type="email" autocomplete="username" maxlength="180" :disabled="!ready || busy" required />
                </template>
                <p v-if="error" class="error" role="alert">{{ error }}</p>
                <button class="primary" :disabled="!ready || busy">{{ token ? 'Set new password' : 'Send reset link' }}</button>
                <button v-if="token && error" type="button" :disabled="busy" @click="token = ''; error = ''">Request a new link</button>
            </form>
            <p><NuxtLink to="/login">Back to sign in</NuxtLink></p>
        </section>
    </main>
</template>
