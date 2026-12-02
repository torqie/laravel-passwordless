export type PasswordlessOptions = {
  baseUrl: string
  routePrefix?: string
  fetch?: typeof globalThis.fetch
}

export type PasswordlessFields = Readonly<Record<string, readonly string[]>>

export class PasswordlessError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly fields: PasswordlessFields = {},
  ) {
    super(message)
    this.name = 'PasswordlessError'
  }
}

export type PasswordlessClient = {
  requestCode(email: string): Promise<void>
  verifyCode(email: string, code: string): Promise<void>
  requestMagicLink(email: string): Promise<void>
  confirmMagicLink(email: string, signedUrl: string): Promise<void>
}

export function createPasswordlessClient(options: PasswordlessOptions): PasswordlessClient {
  const base = new URL(options.baseUrl)
  if (!['http:', 'https:'].includes(base.protocol) || base.username || base.password ||
      base.pathname !== '/' || base.search || base.hash) {
    throw new TypeError('Passwordless baseUrl must be an HTTP(S) origin.')
  }

  const prefix = (options.routePrefix ?? 'auth').replace(/^\/|\/$/g, '')
  if (!/^[a-z0-9_-]+(?:\/[a-z0-9_-]+)*$/i.test(prefix)) {
    throw new TypeError('Invalid passwordless route prefix.')
  }

  const endpoint = (suffix: string) => new URL(`/${prefix}/${suffix}`, base)
  const magicPath = endpoint('magic-link/').pathname
  const send = options.fetch ?? ((url, init) => globalThis.fetch(url, init))
  let pendingCsrf: Promise<string> | undefined

  async function request(url: URL, expectedStatus: number, init: RequestInit = {}) {
    let response: Response
    try {
      response = await send(url, {
        ...init,
        credentials: 'include',
        cache: 'no-store',
        redirect: 'error',
        referrerPolicy: 'no-referrer',
        headers: { Accept: 'application/json', ...init.headers },
      })
    } catch {
      throw new PasswordlessError('Could not reach the sign-in service. Try again.', 0)
    }
    if (response.status === expectedStatus) return response
    throw await responseError(response)
  }

  async function loadCsrf() {
    const response = await request(endpoint('csrf'), 200)
    const body: unknown = await response.json().catch(() => null)
    if (!record(body) || typeof body.token !== 'string' || !body.token) {
      throw new PasswordlessError('The sign-in service returned an invalid CSRF response.', 200)
    }
    return body.token
  }

  async function post(url: URL, body: Record<string, string>, expectedStatus: number) {
    // Read the token again after login rotates the session. Share concurrent initial reads.
    pendingCsrf ??= loadCsrf().finally(() => { pendingCsrf = undefined })
    const token = await pendingCsrf
    await request(url, expectedStatus, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
      body: JSON.stringify(body),
    })
  }

  return {
    requestCode: (email) => post(endpoint('code'), { email }, 202),
    verifyCode: (email, code) => post(endpoint('code/verify'), { email, code }, 204),
    requestMagicLink: (email) => post(endpoint('magic-link'), { email }, 202),
    async confirmMagicLink(email, signedUrl) {
      const url = URL.canParse(signedUrl) ? new URL(signedUrl) : null
      if (!url || url.origin !== base.origin || url.username || url.password || url.hash ||
          !url.pathname.startsWith(magicPath) ||
          !/^[a-z0-9_-]+$/i.test(url.pathname.slice(magicPath.length)) ||
          !url.searchParams.get('signature') || !url.searchParams.get('expires')) {
        throw new PasswordlessError('This magic link is invalid or has expired.', 422)
      }
      await post(url, { email }, 204)
    },
  }
}

export function readMagicLink(hash: string): string | null {
  const links = new URLSearchParams(hash.replace(/^#/, '')).getAll('passwordless')
  return links.length === 1 && links[0] ? links[0] : null
}

/** Read the emailed credential once and remove it from the current browser URL. */
export function takeMagicLink(): string | null {
  if (typeof window === 'undefined') return null
  const { hash, pathname, search } = window.location
  const link = readMagicLink(hash)
  if (link) window.history.replaceState(window.history.state, '', pathname + search)
  return link
}

function record(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

async function responseError(response: Response): Promise<PasswordlessError> {
  const { status } = response
  if (status === 419) return new PasswordlessError('Your session expired. Try again.', status)
  if (status === 429) return new PasswordlessError('Too many attempts. Try again later.', status)
  if (status === 422) {
    const body: unknown = await response.json().catch(() => null)
    const fields = record(body) && record(body.errors)
      ? Object.fromEntries(Object.entries(body.errors).flatMap(([field, value]) => {
        const messages = (Array.isArray(value) ? value : [value]).filter(
          (message): message is string => typeof message === 'string' && message.length > 0,
        )
        return messages.length ? [[field, messages]] : []
      }))
      : {}
    const message = Object.values(fields)[0]?.[0] ?? 'Check your sign-in details and try again.'
    return new PasswordlessError(message, status, fields)
  }
  return new PasswordlessError('The sign-in service could not complete the request.', status)
}

export type PasswordlessPhase = 'idle' | 'code-sent' | 'link-sent' | 'authenticated'

export type PasswordlessState = Readonly<{
  phase: PasswordlessPhase
  pending: boolean
  error: PasswordlessError | null
}>

export function createPasswordlessFlow(client: PasswordlessClient) {
  let state: PasswordlessState = { phase: 'idle', pending: false, error: null }
  const listeners = new Set<() => void>()

  function update(next: PasswordlessState) {
    state = next
    for (const listener of listeners) listener()
  }

  async function run(phase: PasswordlessPhase, action: () => Promise<void>) {
    if (state.pending) return false
    update({ ...state, pending: true, error: null })
    try {
      await action()
    } catch (error) {
      const failure = error instanceof PasswordlessError
        ? error
        : new PasswordlessError('Could not complete sign-in. Try again.', 0)
      update({ ...state, pending: false, error: failure })
      return false
    }
    update({ phase, pending: false, error: null })
    return true
  }

  return {
    snapshot: () => state,
    subscribe(listener: () => void) {
      listeners.add(listener)
      return () => { listeners.delete(listener) }
    },
    actions: {
      requestCode: (email: string) => run('code-sent', () => client.requestCode(email)),
      verifyCode: (email: string, code: string) => run('authenticated', () => client.verifyCode(email, code)),
      requestMagicLink: (email: string) => run('link-sent', () => client.requestMagicLink(email)),
      confirmMagicLink: (email: string, signedUrl: string) =>
        run('authenticated', () => client.confirmMagicLink(email, signedUrl)),
    },
  }
}
