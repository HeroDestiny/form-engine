import { beforeEach, test } from 'node:test'
import assert from 'node:assert/strict'
import { apiRequest, exportSubmissionsCsv, login, uploadFormAttachment } from '../src/api.js'
import { canAdminister, canManageForms, canManageTenants, restoreSession, session, signIn, signOut } from '../src/auth/session.js'
import { clearSessionState, getSessionState, hasSessionState, markSessionActive, syncSessionState } from '../src/auth/token.js'
import { adminRoles, managementRoles, safeReturnPath } from '../src/auth/permissions.js'
import { guardRoute } from '../src/router/guards.js'

const values = new Map()
globalThis.window = {
  localStorage: {
    getItem: (key) => values.get(key) ?? null,
    setItem: (key, value) => values.set(key, value),
    removeItem: (key) => values.delete(key),
  },
}
globalThis.document = { cookie: 'XSRF-TOKEN=csrf-test-token' }

const json = (data, status = 200) => new Response(JSON.stringify(data), {
  status, headers: { 'Content-Type': 'application/json' },
})
const identity = (role = 'user') => ({ data: { user: { id: 1, name: 'Teste', role }, tenant: { id: 1, name: 'Demo' } } })
const route = (overrides = {}) => ({ name: 'home', fullPath: '/', query: {}, meta: {}, ...overrides })

beforeEach(() => {
  globalThis.document.cookie = 'XSRF-TOKEN=csrf-test-token'
  markSessionActive('reset')
  clearSessionState()
  globalThis.fetch = async () => { throw new Error('Unexpected network request') }
})

test('anonymous navigation preserves the requested page for login', async () => {
  assert.deepEqual(await guardRoute(route({ fullPath: '/submissions/42?tab=values' })), {
    name: 'login', query: { redirect: '/submissions/42?tab=values' },
  })
  assert.equal(await guardRoute(route({ name: 'login', meta: { public: true } })), true)
})

for (const [role, manages, administers, tenants] of [
  ['user', false, false, false], ['manager', true, false, false],
  ['admin', true, true, false], ['admin-sistema', true, true, true],
]) {
  test(`${role}: session permissions and direct URL restrictions`, async () => {
    markSessionActive(role)
    globalThis.fetch = async () => json(identity(role))
    assert.equal(await guardRoute(route()), true)
    assert.equal(canManageForms.value, manages)
    assert.equal(canAdminister.value, administers)
    assert.equal(canManageTenants.value, tenants)
    for (const [roles, allowed] of [[managementRoles, manages], [adminRoles, administers], [['admin-sistema'], tenants]]) {
      assert.deepEqual(await guardRoute(route({ meta: { roles } })), allowed ? true : { name: 'forbidden' })
    }
  })
}

test('restoration uses HttpOnly session cookie (same-origin) without Bearer header and caches identity', async () => {
  markSessionActive('valid')
  let calls = 0
  globalThis.fetch = async (_url, options) => {
    calls++
    assert.equal(options.credentials, 'same-origin')
    assert.equal(options.headers.get('Accept'), 'application/json')
    assert.equal(options.headers.get('Authorization'), null)
    return json(identity())
  }
  await Promise.all([restoreSession(), restoreSession(), restoreSession()])
  await restoreSession()
  assert.equal(calls, 1)
  assert.equal(session.tenant.id, 1)
})

test('expired session clears session marker and identity and returns to login', async () => {
  markSessionActive('expired')
  globalThis.fetch = async () => json({ message: 'Unauthenticated.' }, 401)
  assert.deepEqual(await guardRoute(route({ fullPath: '/submissions' })), {
    name: 'login', query: { redirect: '/submissions', reason: 'expired' },
  })
  assert.equal(getSessionState(), '')
  assert.equal(session.user, null)
})

test('401 on a background API call and CSV export invalidates the shared session', async () => {
  for (const request of [() => apiRequest('/forms'), () => exportSubmissionsCsv({ form_id: 1 })]) {
    markSessionActive('valid')
    globalThis.fetch = async () => json(identity())
    await restoreSession()
    globalThis.fetch = async () => json({ message: 'Sessão expirada' }, 401)
    await assert.rejects(request, { status: 401 })
    assert.equal(getSessionState(), '')
    assert.equal(session.user, null)
  }
})

test('forbidden API actions preserve the current session', async () => {
  markSessionActive('valid')
  globalThis.fetch = async () => json(identity())
  await restoreSession()
  globalThis.fetch = async () => json({ message: 'Acesso negado' }, 403)
  await assert.rejects(() => apiRequest('/audit-logs'), { status: 403 })
  assert.equal(getSessionState(), 'valid')
  assert.equal(session.user.role, 'user')
})

test('API downtime and inactive accounts show a retry page without deleting session state', async () => {
  for (const status of [403, 503, 'offline']) {
    markSessionActive(`valid-${status}`)
    globalThis.fetch = async () => {
      if (status === 'offline') throw new Error('Failed to fetch')
      return json({ message: 'Acesso indisponível' }, status)
    }
    assert.deepEqual(await guardRoute(route({ fullPath: '/forms/1' })), {
      name: 'session-error', query: { redirect: '/forms/1' },
    })
    assert.ok(hasSessionState())
    assert.ok(session.error)
    globalThis.fetch = async () => json(identity())
    assert.equal(await guardRoute(route()), true)
    assert.equal(session.error, '')
  }
})

test('login fetches CSRF cookie, authenticates with HttpOnly session, and returns to internal page', async () => {
  const calls = []
  globalThis.fetch = async (url, options) => {
    calls.push(url)
    if (url === '/sanctum/csrf-cookie') {
      assert.equal(options.credentials, 'same-origin')
      globalThis.document.cookie = 'XSRF-TOKEN=fresh-csrf-token'
      return new Response(null, { status: 204 })
    }
    if (url.endsWith('/login')) {
      assert.equal(options.credentials, 'same-origin')
      assert.equal(options.headers.get('X-XSRF-TOKEN'), 'fresh-csrf-token')
      assert.equal(options.headers.get('Authorization'), null)
      assert.deepEqual(JSON.parse(options.body), { email: 'teste@example.com', password: 'example', tenant_slug: 'demo' })
      return json({ data: { user: { id: 1, name: 'Teste', role: 'admin' }, auth_mode: 'session' } })
    }
    return json(identity('admin'))
  }
  await signIn({ email: 'teste@example.com', password: 'example', tenantSlug: 'demo' })
  assert.deepEqual(calls, ['/sanctum/csrf-cookie', '/api/auth/login', '/api/auth/me'])
  assert.equal(values.has('fe_token'), false)
  assert.equal(session.user.role, 'admin')
  assert.equal(await guardRoute(route({ name: 'login', meta: { public: true }, query: { redirect: '/submissions/3' } })), '/submissions/3')
})

test('invalid login does not invalidate an unrelated existing session state', async () => {
  markSessionActive('existing')
  globalThis.fetch = async (url) => {
    if (url === '/sanctum/csrf-cookie') return new Response(null, { status: 204 })
    return json({ message: 'Credenciais inválidas' }, 401)
  }
  await assert.rejects(() => login({ email: 'a@b.com', password: 'wrong' }), { status: 401 })
  assert.equal(getSessionState(), 'existing')
})

test('late responses from an old session cannot erase or restore a newer identity', async () => {
  markSessionActive('old')
  let respond
  globalThis.fetch = () => new Promise((resolve) => { respond = resolve })
  const oldSession = restoreSession()
  markSessionActive('new')
  globalThis.fetch = async () => json(identity('admin'))
  await restoreSession()
  respond(json({ message: 'Old session expired' }, 401))
  await oldSession
  assert.equal(getSessionState(), 'new')
  assert.equal(session.user.role, 'admin')

  markSessionActive('old-success')
  globalThis.fetch = () => new Promise((resolve) => { respond = resolve })
  const oldSuccess = restoreSession()
  clearSessionState()
  respond(json(identity('admin-sistema')))
  await oldSuccess
  assert.equal(session.user, null)
})

test('logout clears local state immediately and sends CSRF header with same-origin credentials', async () => {
  markSessionActive('valid')
  globalThis.fetch = async () => json(identity())
  await restoreSession()
  globalThis.fetch = async (_url, options) => {
    assert.equal(options.credentials, 'same-origin')
    assert.equal(options.headers['X-XSRF-TOKEN'], 'csrf-test-token')
    assert.equal(options.headers.Authorization, undefined)
    throw new Error('offline')
  }
  const leaving = signOut()
  assert.equal(getSessionState(), '')
  assert.equal(session.user, null)
  await leaving
})

test('session changes from another tab invalidate cached identity', async () => {
  markSessionActive('valid')
  globalThis.fetch = async () => json(identity('admin'))
  await restoreSession()
  window.localStorage.setItem('fe_session_state', 'other-tab')
  syncSessionState({ storageArea: window.localStorage, key: 'fe_session_state' })
  assert.equal(session.user, null)
  globalThis.fetch = async () => json(identity('user'))
  await restoreSession()
  assert.equal(canAdminister.value, false)
})

test('return paths reject external URLs and authentication redirect loops', () => {
  for (const path of ['https://example.com', '//example.com', '/\\example.com', '/login', '/LOGIN/', '/login/?redirect=/login', '/session-error', '/SESSION-ERROR', '/forbidden', null, ['/', '/login']]) {
    assert.equal(safeReturnPath(path), '/')
  }
  assert.equal(safeReturnPath('/forms/2/fill?draft=3'), '/forms/2/fill?draft=3')
})

test('419 CSRF mismatch refreshes csrf cookie and retries once for JSON, attachment upload and CSV export', async () => {
  markSessionActive('valid')
  const file = new Blob(['pdf-bytes'], { type: 'application/pdf' })
  globalThis.window.URL = {
    createObjectURL: () => 'blob:mock',
    revokeObjectURL: () => {},
  }
  const prevCreateElement = globalThis.document.createElement
  const prevBody = globalThis.document.body
  globalThis.document.createElement = () => ({ click() {}, remove() {} })
  globalThis.document.body = { appendChild() {} }

  try {
    for (const [label, run, expectedUrl, okResponse] of [
      ['apiRequest', () => apiRequest('/forms', { method: 'POST', body: '{}' }), '/api/forms', () => json({ success: true })],
      ['uploadFormAttachment', () => uploadFormAttachment(5, file, 'doc'), '/api/forms/5/attachments', () => json({ success: true, data: { path: 'tenants/1/attachments/a.pdf' } }, 201)],
      ['exportSubmissionsCsv', () => exportSubmissionsCsv({ form_id: 5 }), '/api/submissions/export', () => new Response('ID\r\n1\r\n', { status: 200, headers: { 'Content-Type': 'text/csv' } })],
    ]) {
      globalThis.document.cookie = 'XSRF-TOKEN=stale-token'
      let attempts = 0
      let csrfRefreshes = 0
      globalThis.fetch = async (url, options) => {
        if (url === '/sanctum/csrf-cookie') {
          csrfRefreshes++
          globalThis.document.cookie = 'XSRF-TOKEN=renewed-token'
          return new Response(null, { status: 204 })
        }
        assert.equal(url, expectedUrl, label)
        attempts++
        const token = options.headers instanceof Headers ? options.headers.get('X-XSRF-TOKEN') : options.headers['X-XSRF-TOKEN']
        if (attempts === 1) {
          assert.equal(token, 'stale-token', `${label} first attempt`)
          return json({ message: 'CSRF token mismatch.' }, 419)
        }
        assert.equal(token, 'renewed-token', `${label} retry attempt`)
        return okResponse()
      }
      await run()
      assert.equal(csrfRefreshes, 1, `${label} should refresh CSRF once`)
      assert.equal(attempts, 2, `${label} should retry once`)
    }
  } finally {
    globalThis.document.createElement = prevCreateElement
    globalThis.document.body = prevBody
  }
})
