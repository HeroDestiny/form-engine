// Armazena apenas um marcador não-sensível de estado de sessão para sincronização entre abas.
// A credencial real reside exclusivamente no cookie HttpOnly gerenciado pelo Laravel Sanctum.
const SESSION_MARKER_KEY = 'fe_session_state'
const LEGACY_TOKEN_KEY = 'fe_token'
const listeners = new Set()
let sequence = 0

function removeLegacyToken() {
  try {
    window.localStorage?.removeItem?.(LEGACY_TOKEN_KEY)
  } catch {
    // Ignora falhas de acesso ao storage em contextos restritos.
  }
}

export function getSessionState() {
  return window.localStorage.getItem(SESSION_MARKER_KEY) ?? ''
}

export function hasSessionState() {
  return getSessionState() !== ''
}

export function onSessionChange(listener) {
  listeners.add(listener)
  return () => listeners.delete(listener)
}

function notify(reason) {
  for (const listener of listeners) listener(reason)
}

export function markSessionActive(marker = `${Date.now()}-${++sequence}`) {
  removeLegacyToken()
  window.localStorage.setItem(SESSION_MARKER_KEY, String(marker))
  notify('login')
  return String(marker)
}

export function clearSessionState(reason = 'logout', expectedMarker = getSessionState()) {
  removeLegacyToken()
  // Uma resposta atrasada de uma sessão anterior não pode invalidar um login mais recente.
  if (!expectedMarker || getSessionState() !== expectedMarker) return
  window.localStorage.removeItem(SESSION_MARKER_KEY)
  notify(reason)
}

export function syncSessionState(event) {
  if (
    event.storageArea === window.localStorage &&
    (event.key === SESSION_MARKER_KEY || event.key === null)
  ) {
    notify('storage')
  }
}
