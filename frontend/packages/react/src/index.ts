'use client'

import { useMemo, useSyncExternalStore } from 'react'
import { createPasswordlessFlow, type PasswordlessClient } from '@torqie/laravel-passwordless-client'

export * from '@torqie/laravel-passwordless-client'

export function usePasswordless(client: PasswordlessClient) {
  const flow = useMemo(() => createPasswordlessFlow(client), [client])
  const state = useSyncExternalStore(flow.subscribe, flow.snapshot, flow.snapshot)

  return { state, ...flow.actions }
}
