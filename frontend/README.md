# Laravel Passwordless for standalone frontends

Use Vue, React, or Svelte to render your own sign-in screens. The frontend packages work with the JSON API mode in the Laravel PHP and Laravel Rust backends and use their session cookies. Your app owns its signed-in routes, current-user endpoint, and logout.

## Configure the backend

Use `torqie/laravel-passwordless` 2.3.0 or later for Laravel PHP, or `laravel-rust-passwordless` 0.2.0 or later for Laravel Rust. In the backend’s `.env` file, set:

```dotenv
APP_URL=https://example.com
PASSWORDLESS_API_ONLY=true
PASSWORDLESS_FRONTEND_CALLBACK_URL=https://example.com/sign-in/confirm
```

Set `APP_URL` to the public origin serving the backend’s passwordless routes. The callback is a frontend route and is required when magic links are enabled. Configure the backend’s mailer and session guard and run the passwordless migrations as usual. If a Laravel PHP app caches configuration or routes, rebuild those caches. Restart the Rust app after changing its environment.

For the simplest setup, serve the frontend and API under one origin. For example, proxy `/auth/*` to the backend and serve `/sign-in` and `/sign-in/confirm` from the frontend. Preserve the public host and scheme through your proxy so the backend can build and validate signed URLs. If the frontend and API use different origins on the same site, use the API origin for `baseUrl`, allow the exact frontend origin in the backend’s CORS policy, and enable credentials. Include the passwordless route prefix in the CORS paths and allow the `Content-Type` and `X-CSRF-TOKEN` headers. Use HTTPS in production. Keep the passwordless routes in the backend’s session and CSRF middleware group.

After login, use the same session cookie for protected backend requests. In Laravel PHP, routes in the `web` group can use the session guard directly. Apps using `auth:sanctum` must configure Sanctum’s [stateful SPA authentication](https://laravel.com/php/docs/13.x/sanctum#spa-authentication).

## Install a frontend package

Install the npm package for your framework.

| Framework | Command | Integration |
| --- | --- | --- |
| React 18 or 19 | `npm install @torqie/laravel-passwordless-react` | `usePasswordless(client)` returns a snapshot and actions. |
| Vue 3.5+ | `npm install @torqie/laravel-passwordless-vue` | `usePasswordless(client)` returns a readonly computed ref and actions. |
| Svelte 5 | `npm install @torqie/laravel-passwordless-svelte` | `createPasswordlessStore(client)` returns a readable store and actions. |
| Vanilla JavaScript | `npm install @torqie/laravel-passwordless-client` | `createPasswordlessClient(options)` returns the asynchronous API methods. |

### React

```tsx
import {
  createPasswordlessClient,
  usePasswordless,
} from '@torqie/laravel-passwordless-react'

const client = createPasswordlessClient({ baseUrl: 'https://example.com' })

export function RequestCode() {
  const { state, requestCode } = usePasswordless(client)

  return (
    <form onSubmit={(event) => {
      event.preventDefault()
      const email = String(new FormData(event.currentTarget).get('email'))
      void requestCode(email)
    }}>
      <label>Email <input name="email" type="email" autoComplete="email" required /></label>
      <button disabled={state.pending}>Email a code</button>
      {state.error && <p role="alert">{state.error.message}</p>}
      {state.phase === 'code-sent' && <p role="status">Check your email.</p>}
    </form>
  )
}
```

### Vue

```vue
<script setup lang="ts">
import { ref } from 'vue'
import {
  createPasswordlessClient,
  usePasswordless,
} from '@torqie/laravel-passwordless-vue'

const email = ref('')
const client = createPasswordlessClient({ baseUrl: 'https://example.com' })
const { state, requestCode } = usePasswordless(client)
</script>

<template>
  <form @submit.prevent="requestCode(email)">
    <label>Email <input v-model="email" type="email" autocomplete="email" required /></label>
    <button :disabled="state.pending">Email a code</button>
    <p v-if="state.error" role="alert">{{ state.error.message }}</p>
    <p v-if="state.phase === 'code-sent'" role="status">Check your email.</p>
  </form>
</template>
```

### Svelte

```svelte
<script lang="ts">
  import {
    createPasswordlessClient,
    createPasswordlessStore,
  } from '@torqie/laravel-passwordless-svelte'

  let email = $state('')
  const client = createPasswordlessClient({ baseUrl: 'https://example.com' })
  const { state: passwordless, requestCode } = createPasswordlessStore(client)
</script>

<form onsubmit={(event) => { event.preventDefault(); void requestCode(email) }}>
  <label>Email <input bind:value={email} type="email" autocomplete="email" required /></label>
  <button disabled={$passwordless.pending}>Email a code</button>
  {#if $passwordless.error}<p role="alert">{$passwordless.error.message}</p>{/if}
  {#if $passwordless.phase === 'code-sent'}<p role="status">Check your email.</p>{/if}
</form>
```

## Complete a sign-in

All three adapters expose the same methods and return `true` when an action succeeds. When an action fails, read `state.error.message` or `state.error.fields` from the framework’s snapshot. Successful verification sets `state.phase` to `authenticated`. Then navigate to your signed-in page or refresh your app’s current-user query.

- For a login code, show the code input after `requestCode(email)` succeeds. Call `verifyCode(email, code)` with the address the user requested the code for. Keep the code as a string so leading zeros survive.
- For a magic link, call `requestMagicLink(email)`. The email opens the frontend callback route. On that route, import `takeMagicLink()` from the adapter and call it after the component mounts. It returns the signed redemption URL and removes it from the browser address. Keep the returned URL in memory. If the mount effect runs again, keep the previous URL when `takeMagicLink()` returns `null`. Show an email field and a **Confirm sign-in** button, then call `confirmMagicLink(email, signedUrl)` when the user submits the form. If the callback has no link, direct the user back to the request form. A page load or email preview leaves the credential unredeemed.

## API contract

Paths below use the default `auth` prefix. For a custom `PASSWORDLESS_ROUTE_PREFIX`, pass the same value as `routePrefix` when creating the client. Requests send `Accept: application/json`. Send the session cookie with each request and the CSRF token as `X-CSRF-TOKEN` on POST requests. The JavaScript client does both automatically.

| Method and path | Body | Success |
| --- | --- | --- |
| `GET /auth/csrf` |  | `200` with `{ "token": "…" }` |
| `POST /auth/code` | `{ "email": "…" }` | `202` |
| `POST /auth/code/verify` | `{ "email": "…", "code": "…" }` | `204` |
| `POST /auth/magic-link` | `{ "email": "…" }` | `202` |
| `POST` to the signed URL from the email callback fragment | `{ "email": "…" }` | `204` |

Issue requests return the same response for an unknown address without sending it email. The default PHP actions and the Rust provider use the existing account rules. If your PHP app overrides the authentication actions, make the overrides raise validation errors on failure in API mode. A custom magic-link action must also check the submitted email against the credential’s account before signing in.

## Build and test locally

From this `frontend` directory, run `npm ci`, `npm test`, and `npm pack --workspaces`. In a separate app, install the client archive and the archive for your framework together. For example:

```sh
npm install /path/to/torqie-laravel-passwordless-client-0.1.0.tgz \
  /path/to/torqie-laravel-passwordless-react-0.1.0.tgz
```
