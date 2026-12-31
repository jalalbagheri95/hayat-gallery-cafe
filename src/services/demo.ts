import type { AdminUser, BackupRecord, Category, MenuSnapshot, Product, ReleaseHistoryItem, Revision, SystemStatus, UpdateCheck, UpdateHistoryItem, UploadedMedia } from '../types'
import { defaultSettings, makeSnapshot } from '../data'

const demoCategories: Category[] = [
  { id: 'cat-coffee', name_fa: 'قهوه', name_en: 'Coffee', sort_order: 1, is_active: true },
  { id: 'cat-cold', name_fa: 'نوشیدنی سرد', name_en: 'Cold Drinks', sort_order: 2, is_active: true },
  { id: 'cat-food', name_fa: 'خوراکی', name_en: 'Food', sort_order: 3, is_active: true },
  { id: 'cat-dessert', name_fa: 'دسر', name_en: 'Dessert', sort_order: 4, is_active: true },
]

const demoProducts: Product[] = [
  { id: 'prd-espresso', category_id: 'cat-coffee', name_fa: 'اسپرسو', name_en: 'Espresso', description_fa: 'قهوه‌ای غلیظ با عطر و طعم ماندگار', description_en: 'A rich, concentrated coffee.', price: 95000, image_url: '/brand/gallery-coffee.webp', variants: [], is_available: true, is_active: true, is_featured: true, sort_order: 1 },
  { id: 'prd-americano', category_id: 'cat-coffee', name_fa: 'آمریکانو', name_en: 'Americano', description_fa: 'اسپرسو و آب داغ', description_en: 'Espresso with hot water.', price: 115000, image_url: '/brand/gallery-coffee.webp', variants: [], is_available: true, is_active: true, is_featured: false, sort_order: 2 },
  { id: 'prd-latte', category_id: 'cat-coffee', name_fa: 'لاته', name_en: 'Latte', description_fa: 'اسپرسو با شیر بخار داده‌شده', description_en: 'Espresso with steamed milk.', price: 145000, image_url: '/brand/gallery-coffee.webp', variants: [{ name_fa: 'دبل', name_en: 'Double', price: 175000 }], is_available: true, is_active: true, is_featured: true, sort_order: 3 },
  { id: 'prd-iced', category_id: 'cat-cold', name_fa: 'آیس آمریکانو', name_en: 'Iced Americano', description_fa: 'اسپرسو، آب و یخ', description_en: 'Espresso, water and ice.', price: 125000, image_url: '/brand/gallery-coffee.webp', variants: [], is_available: true, is_active: true, is_featured: false, sort_order: 1 },
  { id: 'prd-cake', category_id: 'cat-dessert', name_fa: 'کیک روز', name_en: 'Cake of the Day', description_fa: 'کیک تازه روز، مناسب کنار قهوه', description_en: 'Fresh daily cake, perfect with coffee.', price: 165000, image_url: '/brand/gallery-coffee.webp', variants: [], is_available: true, is_active: true, is_featured: true, sort_order: 1 },
]

const clone = <T,>(value: T): T => structuredClone(value)
const now = () => new Date().toISOString()
const demoBase = import.meta.env.BASE_URL
const withDemoBase = (path: string) => `${demoBase}${path.replace(/^\//, '')}`
const demoInitialSettings = { ...clone(defaultSettings), logo_url: withDemoBase(defaultSettings.logo_url), hero_image_url: withDemoBase(defaultSettings.hero_image_url), gallery_image_1_url: withDemoBase(defaultSettings.gallery_image_1_url), gallery_image_2_url: withDemoBase(defaultSettings.gallery_image_2_url) }
const demoInitialProducts = demoProducts.map((product) => ({ ...product, image_url: withDemoBase(product.image_url || '') }))
let draft: MenuSnapshot = makeSnapshot(demoInitialSettings, clone(demoCategories), clone(demoInitialProducts))
draft.draft_version = 4
let published: MenuSnapshot = clone(draft)
published.revision_id = 4
published.published_at = now()
let revisions: Revision[] = [{ id: 4, version_label: '4', summary: 'نمونه منوی منتشرشده', published_at: now(), published_by: 'demo-admin', publisher_name: 'مدیر دمو', snapshot_sha256: 'demo-snapshot', draft_version: 4, schema_version: 9, snapshot: clone(draft) }]
let updateHistory: UpdateHistoryItem[] = []
let releases: ReleaseHistoryItem[] = [{ id: 1, version: '1.2.9', commit_sha: 'demo000', schema_version: 9, source: 'demo', installed_at: now(), installed_by_name: 'Demo', rollback_available: true }]
let backups: BackupRecord[] = []
let nextId = 10

export const demoAdmin: AdminUser = { id: 'demo-admin', email: 'demo@hayat.local', display_name: 'مدیر نسخه نمایشی' }

const status: SystemStatus = { application: 'Hayat Gallery Cafe Demo', version: '1.2.9', schema_version: 9, draft_version: 4, php_version: '8.3 (simulated)', database_engine: 'mariadb', database_version: '10.11 (simulated)', release_channel: 'demo', update_installation_ready: false, update_installation_note: 'در نسخه نمایشی نصب و بازیابی واقعی غیرفعال است.' }

export function demoPublicMenu() { return clone(published) }
export function demoDraft() { return { ...clone(draft), draft_version: draft.draft_version || 1 } }
export function demoRevisions() { return clone(revisions) }
export function demoStatus() { return clone(status) }
export function demoUpdateHistory() { return clone(updateHistory) }
export function demoReleaseHistory() { return clone(releases) }
export function demoBackupHistory() { return clone(backups) }

export function demoRequest<T>(path: string, options: RequestInit = {}): T {
  const method = (options.method || 'GET').toUpperCase()
  const route = path.split('?')[0]
  const body = typeof options.body === 'string' ? JSON.parse(options.body) : {}
  const result = (value: unknown) => clone(value) as T
  const touch = () => { draft.draft_version = Number(draft.draft_version || 0) + 1 }

  if (route === '/auth/csrf') return result({ csrf_token: 'demo-csrf-token' })
  if (route === '/auth/me') return result({ admin: demoAdmin, csrf_token: 'demo-csrf-token' })
  if (route === '/auth/logout') return result(undefined)
  if (route === '/menu') return result(published)
  if (route === '/admin/draft') return result(draft)
  if (route === '/admin/revisions') return result(revisions)
  if (route === '/admin/system') return result(status)
  if (route === '/admin/system/updates') return result(updateHistory)
  if (route === '/admin/system/releases') return result(releases)
  if (route === '/admin/backups') return result(backups)
  if (route === '/admin/logs') return result({ files: [{ file: 'demo.log', size: 0, modified_at: null, exists: true, readable: true }] })
  if (route.startsWith('/admin/logs/')) return result({ file: route.split('/').pop(), size: 0, modified_at: null, exists: true, readable: true, content: '[DEMO] لاگ واقعی در نسخه نمایشی در دسترس نیست.' })

  if (route === '/admin/publish' && method === 'POST') {
    published = clone(draft); published.revision_id = nextId; published.published_at = now()
    revisions.unshift({ id: nextId++, version_label: String(revisions.length + 1), summary: String(body.summary || 'انتشار آزمایشی'), published_at: now(), published_by: demoAdmin.id, publisher_name: demoAdmin.display_name || 'Demo', snapshot_sha256: 'demo-snapshot', draft_version: Number(draft.draft_version), schema_version: 9, snapshot: clone(draft) })
    return result({ revision_id: published.revision_id, version_label: String(revisions.length), summary: String(body.summary || ''), snapshot_sha256: 'demo-snapshot', draft_version: draft.draft_version, published_at: published.published_at })
  }
  if (route === '/admin/draft/import' && method === 'POST') { draft = clone(body.snapshot); touch(); return result({ draft_version: draft.draft_version }) }
  if (route === '/admin/settings' && method === 'PUT') { draft.settings = clone(body); touch(); return result(draft.settings) }
  if (route === '/admin/categories' && method === 'POST') { const item = { ...body, id: `demo-cat-${nextId++}`, created_at: now() } as Category; draft.categories.push(item); touch(); return result(item) }
  if (route.match(/^\/admin\/categories\/[^/]+$/) && method === 'PUT') { const id = route.split('/').pop()!; draft.categories = draft.categories.map((item) => item.id === id ? { ...body, id, created_at: item.created_at } : item); touch(); return result(draft.categories.find((item) => item.id === id)) }
  if (route.match(/^\/admin\/categories\/[^/]+$/) && method === 'DELETE') { const id = route.split('/').pop(); draft.categories = draft.categories.filter((item) => item.id !== id); touch(); return result(undefined) }
  if (route.match(/^\/admin\/categories\/[^/]+\/move$/)) { const id = route.split('/')[3]; const index = draft.categories.findIndex((item) => item.id === id); const next = index + (body.direction === 'up' ? -1 : 1); if (index >= 0 && next >= 0 && next < draft.categories.length) [draft.categories[index], draft.categories[next]] = [draft.categories[next], draft.categories[index]]; touch(); return result({ moved: true, categories: draft.categories }) }
  if (route === '/admin/products' && method === 'POST') { const item = { ...body, id: `demo-product-${nextId++}`, created_at: now() } as Product; draft.products.push(item); touch(); return result(item) }
  if (route.match(/^\/admin\/products\/[^/]+$/) && method === 'PUT') { const id = route.split('/').pop()!; draft.products = draft.products.map((item) => item.id === id ? { ...body, id, created_at: item.created_at } : item); touch(); return result(draft.products.find((item) => item.id === id)) }
  if (route.match(/^\/admin\/products\/[^/]+$/) && method === 'DELETE') { const id = route.split('/').pop(); draft.products = draft.products.filter((item) => item.id !== id); touch(); return result(undefined) }
  if (route.match(/^\/admin\/products\/[^/]+\/move$/)) { const id = route.split('/')[3]; const index = draft.products.findIndex((item) => item.id === id); const next = index + (body.direction === 'up' ? -1 : 1); if (index >= 0 && next >= 0 && next < draft.products.length) [draft.products[index], draft.products[next]] = [draft.products[next], draft.products[index]]; touch(); return result({ moved: true, products: draft.products }) }
  if (route === '/admin/products/bulk-price') { draft.products = draft.products.map((item) => ({ ...item, price: item.price === null ? null : Math.round(item.price * (1 + Number(body.percent) / 100)) })); touch(); return result({ affected: draft.products.length, products: draft.products }) }
  if (route.match(/^\/admin\/revisions\/\d+$/)) { const id = Number(route.split('/').pop()); const revision = revisions.find((item) => item.id === id); return result(revision || null) }
  if (route.match(/^\/admin\/revisions\/\d+\/restore$/)) { const id = Number(route.split('/')[3]); const revision = revisions.find((item) => item.id === id); if (revision?.snapshot) draft = clone(revision.snapshot); touch(); return result({ restored_revision_id: id, draft_version: draft.draft_version, public_revision_id: published.revision_id }) }
  if (route === '/admin/system/update/check') { const item: UpdateCheck = { update_id: nextId++, current_version: '1.2.9', target_version: '1.3.0', current_schema: 9, target_schema: 9, php_version: '8.3', min_php: '8.3', database_engine: 'mariadb', database_version: '10.11', min_mariadb: '10.6', min_mysql: '8.0', update_available: true, compatible: true, reasons: [], commit: 'demo000', release_notes_url: null, update_archive: { file: 'demo-update.zip', size: 0, sha256: 'demo-only' } }; updateHistory.unshift({ id: item.update_id, from_version: '1.2.9', target_version: '1.3.0', commit_sha: 'demo000', status: 'checked', stage: 'check', archive_sha256: null, started_by: demoAdmin.id, error_code: null, created_at: now(), updated_at: now(), completed_at: now() }); return result(item) }
  if (route === '/admin/system/update/stage') return result({ update_id: nextId++, version: '1.2.9', status: 'staged', archive_path: 'demo-only', archive_sha256: 'demo-only', archive_size: 0, installation_ready: false, installation_note: 'نصب در نسخه نمایشی غیرفعال است.' })
  if (route.includes('/admin/system/update/install') || route.includes('/admin/system/update/rollback')) throw new Error('نصب یا بازگشت نسخه در محیط نمایشی غیرفعال است؛ این عملیات فقط روی نصب واقعی برنامه انجام می‌شود.')
  if (route === '/admin/backups' && method === 'POST') { const item: BackupRecord = { id: nextId++, backup_uuid: `demo-${nextId}`, file_name: 'demo-backup.zip', backup_type: 'manual', encryption_mode: 'passphrase', app_version: '1.2.9', schema_version: 9, archive_sha256: 'demo-only', file_count: 0, table_count: 0, total_bytes: 0, status: 'ready', created_at: now(), completed_at: now(), restored_at: null, error_code: null }; backups.unshift(item); return result({ ...item, file_size: 0, sha256: 'demo-only' }) }
  if (route.includes('/admin/backups/') && method === 'POST') return result({ restored_backup_id: Number(route.split('/')[3]) || 1, pre_restore_backup_id: nextId++, app_version: '1.2.9', schema_version: 9 })
  if (route === '/admin/media' && method === 'POST') { const item: UploadedMedia = { id: `demo-media-${nextId++}`, original_name: 'demo-upload', public_url: '/brand/gallery-coffee.webp', media_type: 'image', mime_type: 'image/webp', extension: 'webp', file_size: 0, sha256: 'demo-only', width: null, height: null, created_at: now() }; return result(item) }
  if (route.startsWith('/admin/media/')) return result(undefined)
  if (route.startsWith('/auth/')) return result({ admin: demoAdmin, csrf_token: 'demo-csrf-token' })
  return result(undefined)
}

