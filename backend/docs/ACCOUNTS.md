# User accounts

Users sign in with their email address and password. Symfony Security checks the
database account, upgrades password hashes when needed, and throttles failed sign-in
attempts. Browser sessions use an encrypted HTTP-only cookie backed by a revocable
eight-hour credential. Password changes and resets revoke existing credentials.
The integration bearer token has inventory access and cannot manage accounts.

## Setup

From `backend/`:

```sh
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console inventory:user admin@example.com --name='Workspace administrator' --admin
```

The command prompts privately for a password. Omit `--admin` for a regular user.
Use `php bin/console inventory:user admin@example.com --set-password` to set an existing
user's password and revoke their sessions. For automation, `--password-stdin` reads
one line from standard input. Passwords require at least 12 characters and support
up to 72 bytes.

Configure the Nuxt server's `NUXT_SESSION_PASSWORD` with a high-entropy secret of at
least 32 characters and serve the frontend over HTTPS for production sessions.
Set `INVENTORY_APP_URL` to the public frontend origin, `INVENTORY_MAIL_FROM` to the
sender address, and `MAILER_DSN` to a working mail transport. Reset emails use the
existing Messenger `async` transport. Run its worker with
`php bin/console messenger:consume async --env=prod` if it is not already running.
Reset links expire after 30 minutes and can be used once.
For deployments where Nuxt accepts browser connections directly, configure Symfony's
`SYMFONY_TRUSTED_PROXIES` with the private Nuxt address and include `x-forwarded-for`
in `SYMFONY_TRUSTED_HEADERS` to use per-client IP throttles. Nuxt forwards the
connection address. If Nuxt sits behind another reverse proxy, requests through
that proxy share its IP-based limit.

## My account

Users can change their display name and password from **My account**. Administrators
can create regular users with a name, email, and temporary password. Share the
temporary password securely. The new user must change it before accessing inventory.
Create additional administrators through the CLI.

The additive account migration retains account tables during application rollback.
