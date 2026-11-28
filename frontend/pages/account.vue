<script setup lang="ts">
import type { AccountProfile } from '~/shared/account'
import { errorMessage } from '~/utils/inventory'

useHead({ title: 'My account · Brickventory' })
useResponseHeader('Cache-Control').value = 'private, no-store'
const api = useInventoryApi()
const { data: account, error: loadError } = await useAsyncData(
    'my-account',
    async () => (await api.request<{ user: AccountProfile }>('account')).user,
)

const name = ref(account.value?.name || '')
const current = ref('')
const password = ref('')
const confirmation = ref('')
const newName = ref('')
const newEmail = ref('')
const temporary = ref('')
const pending = ref('')
const feedback = ref<{ section: string; text: string; error: boolean }>()

async function saveName() {
    await save('profile', async () => {
        const { user } = await api.request<{ user: AccountProfile }>('account', {
            method: 'PATCH',
            body: { name: name.value },
        })
        account.value = user
        name.value = user.name
        return 'Name updated.'
    })
}

async function changePassword() {
    await save('password', async () => {
        if (password.value !== confirmation.value) throw new Error('The new passwords do not match.')
        try {
            await api.request('account/password', {
                method: 'POST',
                body: { current_password: current.value, password: password.value },
            })
            await $fetch('/api/session', { method: 'DELETE' })
            clearNuxtData()
            clearNuxtState('inventory-labels')
            await navigateTo('/login?password=changed')
            return ''
        } finally {
            current.value = password.value = confirmation.value = ''
        }
    })
}

async function createUser() {
    await save('users', async () => {
        const { user } = await api.request<{ user: AccountProfile }>('admin/users', {
            method: 'POST',
            body: { name: newName.value, email: newEmail.value, password: temporary.value },
        })
        newName.value = newEmail.value = temporary.value = ''
        return `Account created for ${user.email}. They must change their temporary password when they sign in.`
    })
}

async function save(section: string, work: () => Promise<string>) {
    if (pending.value) return
    pending.value = section
    feedback.value = undefined
    try {
        feedback.value = { section, text: await work(), error: false }
    } catch (cause) {
        feedback.value = { section, text: errorMessage(cause), error: true }
    } finally {
        pending.value = ''
    }
}
</script>

<template>
    <div>
        <header class="page-header"><div><h1>My account</h1></div></header>
        <p v-if="loadError" class="error" role="alert">{{ errorMessage(loadError) }}</p>
        <template v-if="account">
            <section v-if="!account.mustChangePassword" class="panel detail-section">
                <h2>Profile</h2>
                <p>{{ account.email }} · {{ account.admin ? 'Administrator' : 'Regular user' }}</p>
                <form @submit.prevent="saveName">
                    <div class="form-grid">
                        <label>Name<input v-model="name" autocomplete="name" maxlength="120" required /></label>
                    </div>
                    <button type="submit" :disabled="!!pending">Save name</button>
                    <p v-if="feedback?.section === 'profile'" :class="{ error: feedback.error }" :role="feedback.error ? 'alert' : 'status'">{{ feedback.text }}</p>
                </form>
            </section>

            <section class="panel detail-section">
                <h2>{{ account.mustChangePassword ? 'Choose a new password' : 'Change password' }}</h2>
                <p v-if="account.mustChangePassword">Change your temporary password to access the workspace.</p>
                <form @submit.prevent="changePassword">
                    <input type="email" :value="account.email" autocomplete="username" hidden />
                    <div class="form-grid">
                        <label>
                            {{ account.mustChangePassword ? 'Temporary password' : 'Current password' }}
                            <input v-model="current" type="password" autocomplete="current-password" required />
                        </label>
                        <label>New password<input v-model="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required /></label>
                        <label>Confirm new password<input v-model="confirmation" type="password" autocomplete="new-password" minlength="12" maxlength="72" required /></label>
                    </div>
                    <p>Use at least 12 characters. Changing your password signs out your other sessions.</p>
                    <button type="submit" class="primary" :disabled="!!pending">Change password</button>
                    <p v-if="feedback?.section === 'password'" :class="{ error: feedback.error }" :role="feedback.error ? 'alert' : 'status'">{{ feedback.text }}</p>
                </form>
                <p><NuxtLink to="/reset-password">Reset a forgotten password</NuxtLink></p>
            </section>

            <section v-if="account.admin && !account.mustChangePassword" class="panel detail-section">
                <h2>Create a user</h2>
                <form autocomplete="off" @submit.prevent="createUser">
                    <div class="form-grid">
                        <label>User name<input v-model="newName" maxlength="120" required /></label>
                        <label>User email<input v-model="newEmail" type="email" maxlength="180" required /></label>
                        <label>New user’s temporary password<input v-model="temporary" type="password" autocomplete="new-password" minlength="12" maxlength="72" required /></label>
                    </div>
                    <p>The user signs in with their email and changes the temporary password before using the workspace.</p>
                    <button type="submit" :disabled="!!pending">Create user</button>
                    <p v-if="feedback?.section === 'users'" :class="{ error: feedback.error }" :role="feedback.error ? 'alert' : 'status'">{{ feedback.text }}</p>
                </form>
            </section>
        </template>
    </div>
</template>
