import { computed, reactive, readonly } from 'vue'
import { getCurrentUser, login, logout } from '../api.js'
import { clearSessionState, getSessionState, onSessionChange } from './token.js'
import { adminRoles, hasRole, managementRoles } from './permissions.js'

const state = reactive({ user: null, tenant: null, error: '' })
export const session = readonly(state)
export const canManageForms = computed(() => hasRole(state.user, managementRoles))
export const canAdminister = computed(() => hasRole(state.user, adminRoles))
export const canManageTenants = computed(() => state.user?.role === 'admin-sistema')
let restoredMarker = ''
let pending = null
let generation = 0

onSessionChange(() => {
  generation++
  restoredMarker = ''
  pending = null
  state.user = null
  state.tenant = null
  state.error = ''
})

export async function restoreSession() {
  const marker = getSessionState()
  if (!marker) return null
  if (restoredMarker === marker && state.user) return state.user
  if (pending?.marker === marker) return pending.promise

  const currentGeneration = generation
  const promise = (async () => {
    try {
      const response = await getCurrentUser()
      if (getSessionState() !== marker || generation !== currentGeneration) return null
      if (!response?.data?.user) {
        clearSessionState('expired', marker)
        return null
      }
      state.user = response.data.user
      state.tenant = response.data.tenant ?? null
      state.error = ''
      restoredMarker = marker
      return state.user
    } catch (error) {
      if (getSessionState() !== marker || generation !== currentGeneration) return null
      state.error = error.status ? error.message : 'Não foi possível conectar ao servidor. Verifique sua conexão e tente novamente.'
      throw error
    } finally {
      if (generation === currentGeneration) pending = null
    }
  })()
  pending = { marker, promise }
  return promise
}

export async function signIn(credentials) {
  await login(credentials)
  return restoreSession()
}

export async function signOut() {
  await logout()
}
