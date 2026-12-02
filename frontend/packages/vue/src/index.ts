import { computed, onScopeDispose, shallowRef } from 'vue'
import { createPasswordlessFlow, type PasswordlessClient } from '@torqie/laravel-passwordless-client'

export * from '@torqie/laravel-passwordless-client'

export function usePasswordless(client: PasswordlessClient) {
  const flow = createPasswordlessFlow(client)
  const snapshot = shallowRef(flow.snapshot())
  onScopeDispose(flow.subscribe(() => { snapshot.value = flow.snapshot() }))

  return { state: computed(() => snapshot.value), ...flow.actions }
}
