import type { AdminUser, BackupRecord, Category, MenuSettings, MenuSnapshot, Product, ReleaseHistoryItem, Revision, StagedUpdate, SystemStatus, UpdateCheck, UpdateHistoryItem, UploadedMedia } from '../types'
import { demoRequest } from './demo'

type ApiEnvelope<T> = {
  data: T
  error: null | { code?: string; message?: string }
}

export class ApiError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly code: string,
  ) {
    super(message)
    this.name = 'ApiError'
  }
}

export type LogFileInfo = {
  file: string
  size: number
  modified_at: number | null
  exists: boolean
  readable: boolean
}

export type LogFileContent = LogFileInfo & { content: string }

const API_ROOT = '/api/v1'
export const DEMO_MODE = import.meta.env.VITE_DEMO_MODE === 'true'
let csrfToken = ''

async function request<T>(path: string, options: RequestInit = {}): Promise<T> {
  if (DEMO_MODE) return demoRequest<T>(path, options)
  const headers = new Headers(options.headers)
  headers.set('Accept', 'application/json')
  const isFormData = typeof FormData !== 'undefined' && options.body instanceof FormData
  if (options.body !== undefined && !isFormData && !headers.has('Content-Type')) {
    headers.set('Content-Type', 'application/json')
  }

  let response: Response
  try {
    response = await fetch(`${API_ROOT}${path}`, {
      ...options,
      headers,
      credentials: 'same-origin',
      cache: 'no-store',
    })
  } catch {
    throw new ApiError('ارتباط با سرور برقرار نشد. اتصال شبکه و وضعیت هاست را بررسی کنید.', 0, 'network_error')
  }

  if (response.status === 204) return undefined as T

  let payload: ApiEnvelope<T> | null = null
  try {
    payload = await response.json() as ApiEnvelope<T>
  } catch {
    if (response.ok) throw new ApiError('پاسخ سرور قابل خواندن نیست.', response.status, 'invalid_response')
  }

  if (!response.ok) {
    if (response.status === 401) csrfToken = ''
    throw new ApiError(
      payload?.error?.message || `درخواست با خطای ${response.status} مواجه شد.`,
      response.status,
      payload?.error?.code || 'api_error',
    )
  }
  if (!payload || payload.error) throw new ApiError('ساختار پاسخ سرور معتبر نیست.', response.status, 'invalid_response')
  return payload.data
}

async function ensureCsrf(): Promise<string> {
  if (csrfToken) return csrfToken
  const result = await request<{ csrf_token: string }>('/auth/csrf')
  csrfToken = result.csrf_token
  return csrfToken
}

async function mutate<T>(path: string, method: string, body?: unknown): Promise<T> {
  const token = await ensureCsrf()
  return request<T>(path, {
    method,
    headers: { 'X-CSRF-Token': token },
    ...(body === undefined ? {} : { body: JSON.stringify(body) }),
  })
}

export const api = {
  logFiles() {
    return request<{ files: LogFileInfo[] }>('/admin/logs')
  },

  logFile(file: string) {
    return request<LogFileContent>('/admin/logs/' + encodeURIComponent(file) + '?lines=300')
  },

  clearLog(file: string) {
    return mutate<{ cleared: string }>('/admin/logs/' + encodeURIComponent(file) + '/clear', 'POST', {})
  },

  logDownloadUrl(file: string) {
    return API_ROOT + '/admin/logs/' + encodeURIComponent(file) + '/download'
  },

  async csrf() {
    csrfToken = ''
    return ensureCsrf()
  },

  async me() {
    const result = await request<{ admin: AdminUser; csrf_token: string }>('/auth/me')
    csrfToken = result.csrf_token
    return result.admin
  },

  async login(email: string, password: string) {
    const token = await ensureCsrf()
    const result = await request<{ admin: AdminUser; csrf_token: string }>('/auth/login', {
      method: 'POST',
      headers: { 'X-CSRF-Token': token },
      body: JSON.stringify({ email, password }),
    })
    csrfToken = result.csrf_token
    return result.admin
  },

  async logout() {
    await mutate('/auth/logout', 'POST', {})
    csrfToken = ''
  },

  async changePassword(currentPassword: string, newPassword: string) {
    const result = await mutate<{ csrf_token: string }>('/auth/password', 'POST', {
      current_password: currentPassword,
      new_password: newPassword,
    })
    csrfToken = result.csrf_token
  },

  async updateAdminProfile(email: string, displayName: string, currentPassword: string) {
    const result = await mutate<{ admin: AdminUser; csrf_token: string }>('/auth/profile', 'POST', {
      email,
      display_name: displayName,
      current_password: currentPassword,
    })
    csrfToken = result.csrf_token
    return result.admin
  },

  createAdmin(email: string, displayName: string, password: string) {
    return mutate<{ admin: AdminUser }>('/auth/admins', 'POST', {
      email,
      display_name: displayName,
      password,
    }).then((result) => result.admin)
  },

  publicMenu() {
    return request<MenuSnapshot>('/menu')
  },

  draft() {
    return request<MenuSnapshot>('/admin/draft')
  },

  revisions() {
    return request<Revision[]>('/admin/revisions')
  },

  revision(id: number) {
    return request<Revision>(`/admin/revisions/${id}`)
  },

  publish(expectedDraftVersion: number, expectedRevisionId: number | null, summary = '') {
    return mutate<{ revision_id: number; version_label: string; summary: string; snapshot_sha256: string; draft_version: number; published_at: string }>(
      '/admin/publish',
      'POST',
      { expected_draft_version: expectedDraftVersion, expected_revision_id: expectedRevisionId, summary },
    )
  },

  restoreRevision(id: number, expectedDraftVersion: number) {
    return mutate<{ restored_revision_id: number; draft_version: number; public_revision_id: number | null }>(
      `/admin/revisions/${id}/restore`,
      'POST',
      { expected_draft_version: expectedDraftVersion },
    )
  },

  replaceDraft(snapshot: Pick<MenuSnapshot, 'settings' | 'categories' | 'products'>, expectedDraftVersion: number) {
    return mutate<{ draft_version: number }>('/admin/draft/import', 'POST', {
      expected_draft_version: expectedDraftVersion,
      snapshot,
    })
  },

  createCategory(category: Omit<Category, 'id' | 'created_at'>) {
    return mutate<Category>('/admin/categories', 'POST', category)
  },

  updateCategory(id: string, category: Omit<Category, 'id' | 'created_at'>) {
    return mutate<Category>(`/admin/categories/${id}`, 'PUT', category)
  },

  deleteCategory(id: string) {
    return mutate<void>(`/admin/categories/${id}`, 'DELETE')
  },

  moveCategory(id: string, direction: 'up' | 'down') {
    return mutate<{ moved: boolean; categories: Category[] }>(`/admin/categories/${id}/move`, 'POST', { direction })
  },

  createProduct(product: Omit<Product, 'id' | 'created_at'>) {
    return mutate<Product>('/admin/products', 'POST', product)
  },

  updateProduct(id: string, product: Omit<Product, 'id' | 'created_at'>) {
    return mutate<Product>(`/admin/products/${id}`, 'PUT', product)
  },

  deleteProduct(id: string) {
    return mutate<void>(`/admin/products/${id}`, 'DELETE')
  },

  moveProduct(id: string, direction: 'up' | 'down') {
    return mutate<{ moved: boolean; products: Product[] }>(`/admin/products/${id}/move`, 'POST', { direction })
  },

  bulkAdjustPrices(percent: number) {
    return mutate<{ affected: number; products: Product[] }>('/admin/products/bulk-price', 'POST', { percent })
  },

  updateSettings(settings: MenuSettings) {
    return mutate<MenuSettings>('/admin/settings', 'PUT', settings)
  },

  async uploadMedia(file: File, kind: UploadedMedia['media_type']) {
    const token = await ensureCsrf()
    const form = new FormData()
    form.append('kind', kind)
    form.append('file', file)
    return request<UploadedMedia>('/admin/media', {
      method: 'POST',
      headers: { 'X-CSRF-Token': token },
      body: form,
    })
  },

  deleteMedia(id: string) {
    return mutate<void>(`/admin/media/${id}`, 'DELETE')
  },

  systemStatus() {
    return request<SystemStatus>('/admin/system')
  },

  updateHistory() {
    return request<UpdateHistoryItem[]>('/admin/system/updates')
  },

  releaseHistory() {
    return request<ReleaseHistoryItem[]>('/admin/system/releases')
  },

  checkUpdate() {
    return mutate<UpdateCheck>('/admin/system/update/check', 'POST', {})
  },

  stageUpdate() {
    return mutate<StagedUpdate>('/admin/system/update/stage', 'POST', {})
  },

  async installManualUpdate(file: File) {
    const token = await ensureCsrf()
    const form = new FormData()
    form.append('update_archive', file)
    return request<{ update_id: number; version: string; status: string; backup_id: number; installed_file_count: number; source: string }>('/admin/system/update/install-manual', {
      method: 'POST', headers: { 'X-CSRF-Token': token }, body: form,
    })
  },

  installUpdate(updateId: number) {
    return mutate<{ update_id: number; version: string; status: string; backup_id: number; installed_file_count: number }>('/admin/system/update/install', 'POST', { update_id: updateId })
  },

  rollbackUpdate(releaseId: number) {
    return mutate<{ release_id: number; version: string; status: string; safety_backup_id: number }>('/admin/system/update/rollback', 'POST', { release_id: releaseId })
  },

  backupHistory() {
    return request<BackupRecord[]>('/admin/backups')
  },

  createBackup(passphrase: string) {
    return mutate<BackupRecord & { file_size: number; sha256: string }>('/admin/backups', 'POST', { passphrase })
  },

  restoreBackupRecord(id: number, passphrase: string, preserveConfig = true) {
    return mutate<{ restored_backup_id: number; pre_restore_backup_id: number; app_version: string; schema_version: number }>(
      `/admin/backups/${id}/restore`, 'POST', { passphrase, preserve_config: preserveConfig },
    )
  },

  async restoreBackupUpload(file: File, passphrase: string, preserveConfig = true) {
    const token = await ensureCsrf()
    const form = new FormData()
    form.append('backup_file', file)
    form.append('passphrase', passphrase)
    form.append('preserve_config', preserveConfig ? '1' : '0')
    return request<{ pre_restore_backup_id: number; app_version: string; schema_version: number }>('/admin/backups/restore', {
      method: 'POST',
      headers: { 'X-CSRF-Token': token },
      body: form,
    })
  },

  backupDownloadUrl(id: number) {
    return `${API_ROOT}/admin/backups/${id}/download`
  },
}
