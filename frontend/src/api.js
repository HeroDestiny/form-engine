import { getSessionState, markSessionActive, clearSessionState } from './auth/token.js';
import { csvDataRows } from './utils/csv.js';

const API_BASE = '/api';

function readCookie(name) {
  const cookies = globalThis.document?.cookie ?? '';
  if (!cookies) return '';
  const prefix = `${name}=`;
  for (const part of cookies.split(';')) {
    const trimmed = part.trim();
    if (trimmed.startsWith(prefix)) {
      try {
        return decodeURIComponent(trimmed.slice(prefix.length));
      } catch {
        return trimmed.slice(prefix.length);
      }
    }
  }
  return '';
}

export function getCsrfToken() {
  return readCookie('XSRF-TOKEN');
}

function isMutatingMethod(method) {
  return ['POST', 'PUT', 'PATCH', 'DELETE'].includes(String(method || 'GET').toUpperCase());
}

export async function ensureCsrfCookie(force = false) {
  if (!force && getCsrfToken()) return;
  const response = await fetch('/sanctum/csrf-cookie', {
    method: 'GET',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
    },
    signal: AbortSignal.timeout(15000),
  });
  if (!response.ok) {
    throw new Error('Não foi possível inicializar a proteção de sessão (CSRF). Tente novamente.');
  }
}

async function responseError(response, sessionMarker, authenticated) {
  if (response.status === 401 && authenticated) clearSessionState('expired', sessionMarker);
  const isJson = response.headers.get('content-type')?.includes('application/json');
  const body = isJson ? await response.json().catch(() => null) : null;
  const error = new Error(body?.message || 'Não foi possível comunicar com o servidor. Tente novamente.');
  error.status = response.status;
  error.body = body;
  return error;
}

export async function apiRequest(path, options = {}, retriedCsrf = false) {
  const headers = new Headers(options.headers || {});
  const method = String(options.method || 'GET').toUpperCase();

  headers.set('Content-Type', 'application/json');
  headers.set('Accept', 'application/json');
  headers.set('X-Requested-With', 'XMLHttpRequest');

  if (isMutatingMethod(method)) {
    if (!getCsrfToken() && path !== '/auth/login') {
      await ensureCsrfCookie();
    }
    const csrfToken = getCsrfToken();
    if (csrfToken) {
      headers.set('X-XSRF-TOKEN', csrfToken);
    }
  }

  const sessionMarker = getSessionState();
  const authenticated = path !== '/auth/login';

  const response = await fetch(`${API_BASE}${path}`, {
    ...options,
    credentials: 'same-origin',
    signal: options.signal ? AbortSignal.any([options.signal, AbortSignal.timeout(15000)]) : AbortSignal.timeout(15000),
    headers,
  });

  if (response.status === 419 && isMutatingMethod(method) && !retriedCsrf) {
    await ensureCsrfCookie(true);
    return apiRequest(path, options, true);
  }

  if (!response.ok) {
    throw await responseError(response, sessionMarker, authenticated);
  }

  const isJson = response.headers.get('content-type')?.includes('application/json');
  return isJson ? response.json() : null;
}

export async function login({ email, password, tenantSlug }) {
  const payload = { email, password };
  if (tenantSlug) {
    payload.tenant_slug = tenantSlug;
  }

  await ensureCsrfCookie(true);

  const data = await apiRequest('/auth/login', {
    method: 'POST',
    body: JSON.stringify(payload),
  });

  if (data?.data?.user) {
    markSessionActive();
  } else {
    throw new Error('O servidor não retornou uma sessão válida. Tente novamente.');
  }

  return data;
}

export async function logout() {
  const sessionMarker = getSessionState();
  clearSessionState('logout', sessionMarker);
  try {
    const headers = {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
    };
    const csrfToken = getCsrfToken();
    if (csrfToken) {
      headers['X-XSRF-TOKEN'] = csrfToken;
    }
    await fetch(`${API_BASE}/auth/logout`, {
      signal: AbortSignal.timeout(15000),
      method: 'POST',
      credentials: 'same-origin',
      headers,
    });
  } catch {
    // Mesmo que a sessão já tenha expirado ou a API esteja indisponível,
    // o logout local deve sempre ser concluído.
  }
}

export function getCurrentUser() {
  return apiRequest('/auth/me');
}

function queryPath(path, params, keys) {
  const query = new URLSearchParams()
  for (const key of keys) {
    const value = params[key]
    if (value !== undefined && value !== null && value !== '') query.set(key, String(value))
  }
  return `${path}${query.size ? `?${query}` : ''}`
}

export function listForms(params = {}, options = {}) {
  return apiRequest(queryPath('/forms', params, ['search', 'sort', 'order']), options)
}

export function listAllForms(params = {}, options = {}) {
  return apiRequest(queryPath('/forms', { ...params, scope: 'all' }, ['scope', 'search', 'sort', 'order']), options)
}

export function getForm(formId) {
  return apiRequest(`/forms/${formId}`);
}

export function createForm({ name, description }) {
  return apiRequest('/forms', {
    method: 'POST',
    body: JSON.stringify({ name, description }),
  });
}

export function updateFormStatus(formId, isActive) {
  return apiRequest(`/forms/${formId}/status`, {
    method: 'PATCH',
    body: JSON.stringify({ is_active: !!isActive }),
  });
}

export function listFormVersions(formId) {
  return apiRequest(`/forms/${formId}/versions`);
}

export function publishFormVersion(formId, versionId) {
  return apiRequest(`/forms/${formId}/versions/${versionId}/publish`, {
    method: 'POST',
  });
}

export function createFormVersion(formId) {
  return apiRequest(`/forms/${formId}/versions`, {
    method: 'POST',
  });
}

export function listFields(formId, versionId) {
  return apiRequest(`/forms/${formId}/versions/${versionId}/fields`);
}

export function createField(formId, versionId, payload) {
  return apiRequest(`/forms/${formId}/versions/${versionId}/fields`, {
    method: 'POST',
    body: JSON.stringify(payload),
  });
}

export function updateField(formId, versionId, fieldId, payload) {
  return apiRequest(`/forms/${formId}/versions/${versionId}/fields/${fieldId}`, {
    method: 'PUT',
    body: JSON.stringify(payload),
  });
}

export function deleteField(formId, versionId, fieldId) {
  return apiRequest(`/forms/${formId}/versions/${versionId}/fields/${fieldId}`, {
    method: 'DELETE',
  });
}

export function submitForm(formId, values, versionId) {
  return apiRequest(`/forms/${formId}/submit`, {
    method: 'POST',
    body: JSON.stringify({ values, version_id: versionId }),
  });
}

export function saveDraft(formId, values, versionId) {
  return apiRequest(`/forms/${formId}/drafts`, {
    method: 'POST',
    body: JSON.stringify({ values, version_id: versionId }),
  });
}

export function listDrafts(formId) {
  return apiRequest(`/forms/${formId}/drafts`);
}

export function updateDraft(formId, draftId, values) {
  return apiRequest(`/forms/${formId}/drafts/${draftId}`, {
    method: 'PATCH', body: JSON.stringify({ values }),
  })
}

export function finalizeDraft(formId, draftId, values) {
  return apiRequest(`/forms/${formId}/drafts/${draftId}/submit`, {
    method: 'POST', body: JSON.stringify({ values }),
  })
}

export async function uploadFormAttachment(formId, file, fieldName, options = {}, retriedCsrf = false) {
  const sessionMarker = getSessionState();
  if (!getCsrfToken()) {
    await ensureCsrfCookie();
  }
  const headers = new Headers();
  headers.set('Accept', 'application/json');
  headers.set('X-Requested-With', 'XMLHttpRequest');
  const csrfToken = getCsrfToken();
  if (csrfToken) {
    headers.set('X-XSRF-TOKEN', csrfToken);
  }
  const formData = new FormData();
  formData.append('file', file);
  formData.append('field_name', fieldName);
  if (options.versionId) {
    formData.append('version_id', String(options.versionId));
  }

  const response = await fetch(`${API_BASE}/forms/${formId}/attachments`, {
    method: 'POST',
    credentials: 'same-origin',
    body: formData,
    headers,
    signal: options.signal ? AbortSignal.any([options.signal, AbortSignal.timeout(30000)]) : AbortSignal.timeout(30000),
  });

  if (response.status === 419 && !retriedCsrf) {
    await ensureCsrfCookie(true);
    return uploadFormAttachment(formId, file, fieldName, options, true);
  }

  if (!response.ok) {
    throw await responseError(response, sessionMarker, true);
  }

  return response.json();
}

export function getSubmissionAttachmentUrl(submissionId, fieldId) {
  return `${API_BASE}/submissions/${submissionId}/attachments/${fieldId}`;
}

export async function downloadSubmissionAttachment(submissionId, fieldId, filename = 'anexo') {
  const sessionMarker = getSessionState();
  const headers = new Headers();
  headers.set('X-Requested-With', 'XMLHttpRequest');
  const response = await fetch(getSubmissionAttachmentUrl(submissionId, fieldId), {
    credentials: 'same-origin',
    headers,
    signal: AbortSignal.timeout(30000),
  });
  if (!response.ok) {
    throw await responseError(response, sessionMarker, true);
  }
  const blob = await response.blob();
  const url = window.URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  window.URL.revokeObjectURL(url);
}

// Admin tenants (admin-sistema)
export function adminListTenants(params = {}, options = {}) {
  return apiRequest(queryPath(`/admin/tenants`, params, ['page', 'per_page']), options)
}

export function adminCreateTenant({ name, slug }) {
  return apiRequest('/admin/tenants', {
    method: 'POST',
    body: JSON.stringify({ name, slug }),
  })
}

export function adminUpdateTenantStatus(tenantId, isActive) {
  return apiRequest(`/admin/tenants/${tenantId}/status`, {
    method: 'PATCH',
    body: JSON.stringify({ is_active: !!isActive }),
  })
}

// Tenant users (admin do tenant)
export function listTenantUsers(tenantId, params = {}, options = {}) {
  return apiRequest(queryPath(`/tenants/${tenantId}/users`, params, ['page', 'per_page']), options)
}

export function createTenantUser(tenantId, { name, email, password, role }) {
  return apiRequest(`/tenants/${tenantId}/users`, {
    method: 'POST',
    body: JSON.stringify({ name, email, password, role }),
  })
}

export function updateTenantUserStatus(tenantId, userId, isActive) {
  return apiRequest(`/tenants/${tenantId}/users/${userId}/status`, {
    method: 'PATCH',
    body: JSON.stringify({ is_active: !!isActive }),
  })
}

// Submissions listing and detail
export function listSubmissions(params = {}, options = {}) {
  return apiRequest(queryPath(`/submissions`, params, ['page', 'per_page', 'status', 'form_id', 'version_id', 'user_id', 'date_from', 'date_to']), options)
}

export function getSubmission(submissionId) {
  return apiRequest(`/submissions/${submissionId}`)
}

export async function exportSubmissionsCsv({ form_id, version_ids, date_from, date_to, separator }, retriedCsrf = false) {
  const sessionMarker = getSessionState()
  if (!getCsrfToken()) {
    await ensureCsrfCookie()
  }
  const headers = {
    'Content-Type': 'application/json',
    Accept: 'text/csv, application/json',
    'X-Requested-With': 'XMLHttpRequest',
  }
  const csrfToken = getCsrfToken()
  if (csrfToken) {
    headers['X-XSRF-TOKEN'] = csrfToken
  }
  const response = await fetch('/api/submissions/export', {
    signal: AbortSignal.timeout(120000),
    method: 'POST',
    credentials: 'same-origin',
    headers,
    body: JSON.stringify({ form_id, version_ids, date_from, date_to, separator, format: 'csv' }),
  })

  if (response.status === 419 && !retriedCsrf) {
    await ensureCsrfCookie(true)
    return exportSubmissionsCsv({ form_id, version_ids, date_from, date_to, separator }, true)
  }

  if (!response.ok) {
    throw await responseError(response, sessionMarker, true)
  }

  const blob = await response.blob()
  const rows = csvDataRows(await blob.text())
  const url = window.URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = 'submissoes.csv'
  document.body.appendChild(a)
  a.click()
  a.remove()
  window.URL.revokeObjectURL(url)
  return { bytes: blob.size, rows }
}

// Audit logs (admin)
export function listAuditLogs(params = {}, options = {}) {
  return apiRequest(queryPath(`/audit-logs`, params, ['page', 'per_page', 'action', 'user_id', 'entity_type', 'entity_id', 'date_from', 'date_to']), options)
}

export function getAuditLog(logId) {
  return apiRequest(`/audit-logs/${logId}`)
}
