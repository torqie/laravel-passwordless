import { readable } from 'svelte/store'
import { createPasswordlessFlow, type PasswordlessClient } from '@torqie/laravel-passwordless-client'

export * from '@torqie/laravel-passwordless-client'

export function createPasswordlessStore(client: PasswordlessClient) {
  const flow = createPasswordlessFlow(client)
  const state = readable(flow.snapshot(), (set) => {
    set(flow.snapshot())
    return flow.subscribe(() => set(flow.snapshot()))
  })

  return { state, ...flow.actions }
}
