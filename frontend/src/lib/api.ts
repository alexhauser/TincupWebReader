// Small fetch wrapper for the PHP JSON API. Adds the CSRF header and turns errors into ApiError.

import { tServer } from './i18n'

export class ApiError extends Error {
  constructor(
    public status: number,
    public code: string,
    message: string,
  ) {
    super(tServer(message))
  }
}

let csrfToken: string | null = null
let onUnauthenticated: (() => void) | null = null

export function setCsrfToken(token: string | null | undefined): void {
  csrfToken = token ?? null
}

export function setUnauthenticatedHandler(fn: () => void): void {
  onUnauthenticated = fn
}

const base = new URL('./api/', document.baseURI).pathname

type Query = Record<string, string | number | boolean | null | undefined>

function url(path: string, query?: Query): string {
  let u = base + path.replace(/^\/?(api\/)?/, '')
  if (query) {
    const qs = new URLSearchParams()
    for (const [k, v] of Object.entries(query)) {
      if (v === null || v === undefined || v === '') continue
      qs.set(k, typeof v === 'boolean' ? (v ? '1' : '0') : String(v))
    }
    const s = qs.toString()
    if (s) u += '?' + s
  }
  return u
}

async function request<T>(method: string, path: string, body?: unknown, query?: Query): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' }
  let payload: BodyInit | undefined
  if (body instanceof FormData) {
    payload = body
  } else if (body !== undefined) {
    headers['Content-Type'] = 'application/json'
    payload = JSON.stringify(body)
  }
  if (method !== 'GET' && csrfToken) headers['X-CSRF-Token'] = csrfToken

  let res: Response
  try {
    res = await fetch(url(path, query), { method, headers, body: payload, credentials: 'same-origin' })
  } catch {
    throw new ApiError(0, 'network', navigator.onLine ? 'The server could not be reached.' : 'You are offline.')
  }
  const text = await res.text()
  let data: any = null
  try {
    data = text ? JSON.parse(text) : null
  } catch {
    // non-JSON (e.g. PHP fatal error page)
  }
  if (!res.ok) {
    if (res.status === 401 && data?.error === 'unauthenticated' && onUnauthenticated) onUnauthenticated()
    throw new ApiError(res.status, data?.error ?? 'http_' + res.status, data?.message ?? `Request failed (${res.status})`)
  }
  return data as T
}

export const api = {
  get: <T>(path: string, query?: Query) => request<T>('GET', path, undefined, query),
  post: <T>(path: string, body?: unknown, query?: Query) => request<T>('POST', path, body ?? {}, query),
  put: <T>(path: string, body?: unknown) => request<T>('PUT', path, body ?? {}),
  del: <T>(path: string) => request<T>('DELETE', path),
  url,
}
