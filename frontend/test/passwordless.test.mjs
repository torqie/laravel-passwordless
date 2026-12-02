import assert from 'node:assert/strict'
import { test } from 'node:test'
import { effectScope } from 'vue'
import { get } from 'svelte/store'
import { createPasswordlessClient, PasswordlessError, readMagicLink } from '@torqie/laravel-passwordless-client'
import { usePasswordless as useReactPasswordless } from '@torqie/laravel-passwordless-react'
import { createPasswordlessStore } from '@torqie/laravel-passwordless-svelte'
import { usePasswordless as useVuePasswordless } from '@torqie/laravel-passwordless-vue'

const baseUrl = 'https://api.example.test'
const email = 'person@example.test'
const signedUrl = `${baseUrl}/auth/magic-link/signed-token?expires=12345&signature=abcd`

test('uses cookie-backed CSRF and sends all four JSON actions to the configured API', async () => {
  const posts = []
  let csrfReads = 0
  const client = createPasswordlessClient({
    baseUrl,
    fetch: async (url, init) => {
      assert.equal(init.credentials, 'include')
      assert.equal(init.redirect, 'error')
      assert.equal(init.headers.Accept, 'application/json')
      if (url.pathname === '/auth/csrf') {
        return Response.json({ token: `session-token-${++csrfReads}` })
      }
      assert.equal(init.headers['X-CSRF-TOKEN'], `session-token-${csrfReads}`)
      posts.push([init.method, url.href.slice(baseUrl.length), JSON.parse(init.body)])
      return new Response(null, { status: posts.length % 2 ? 202 : 204 })
    },
  })

  await client.requestCode(email)
  await client.verifyCode(email, '000491')
  await client.requestMagicLink(email)
  await client.confirmMagicLink(email, readMagicLink(`#passwordless=${encodeURIComponent(signedUrl)}`))
  assert.deepEqual(posts, [
    ['POST', '/auth/code', { email }],
    ['POST', '/auth/code/verify', { email, code: '000491' }],
    ['POST', '/auth/magic-link', { email }],
    ['POST', signedUrl.slice(baseUrl.length), { email }],
  ])
  assert.equal(csrfReads, 4)
})

test('rejects unrelated links before obtaining or transmitting a CSRF token', async () => {
  const client = createPasswordlessClient({ baseUrl, fetch: () => assert.fail('Unexpected request') })
  for (const link of [
    signedUrl.replace('api.example.test', 'elsewhere.test'),
    signedUrl.replace('magic-link', 'dashboard'),
    signedUrl.replace('signed-token', 'nested/path'),
    signedUrl.replace('signature=abcd', ''),
  ]) {
    await assert.rejects(client.confirmMagicLink(email, link), { status: 422 })
  }
})

test('surfaces validation without silently retrying a submitted credential', async () => {
  let submits = 0
  const client = createPasswordlessClient({
    baseUrl,
    routePrefix: '/api/sign-in/',
    fetch: async (url) => {
      if (url.pathname === '/api/sign-in/csrf') return Response.json({ token: 'csrf' })
      assert.equal(url.pathname, '/api/sign-in/code/verify')
      submits++
      return Response.json({ errors: { code: ['The code has expired.'] } }, { status: 422 })
    },
  })
  await assert.rejects(client.verifyCode(email, '123456'), (error) => {
    assert.ok(error instanceof PasswordlessError)
    assert.equal(error.message, 'The code has expired.')
    assert.deepEqual(error.fields.code, ['The code has expired.'])
    return true
  })
  assert.equal(submits, 1)
})

test('Vue and Svelte expose status updates and keep the code step available after an error', async () => {
  const client = createPasswordlessClient({
    baseUrl,
    fetch: async (url) => {
      if (url.pathname === '/auth/csrf') return Response.json({ token: 'csrf' })
      if (url.pathname === '/auth/code') return new Response(null, { status: 202 })
      return Response.json({ errors: { code: ['Incorrect code.'] } }, { status: 422 })
    },
  })
  const scope = effectScope()
  try {
    const vue = scope.run(() => useVuePasswordless(client))
    const svelte = createPasswordlessStore(client)
    for (const [flow, snapshot] of [[vue, () => vue.state.value], [svelte, () => get(svelte.state)]]) {
      const sending = flow.requestCode(email)
      assert.ok(snapshot().pending)
      assert.equal(await flow.requestCode(email), false)
      assert.equal(await sending, true)
      assert.equal(snapshot().phase, 'code-sent')
      assert.equal(await flow.verifyCode(email, '123456'), false)
      assert.equal(snapshot().phase, 'code-sent')
      assert.equal(snapshot().error.message, 'Incorrect code.')
    }
  } finally {
    scope.stop()
  }
  assert.equal(typeof useReactPasswordless, 'function')
})
