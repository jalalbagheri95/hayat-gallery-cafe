import { Fragment, useEffect, useMemo, useState, type FormEvent, type ChangeEvent, type ReactNode, type CSSProperties } from 'react'
import { createClient, type Session, type SupabaseClient } from '@supabase/supabase-js'
import { QRCodeSVG } from 'qrcode.react'
import {
  ArrowDown, ArrowLeft, ArrowRight, ArrowUp, Check, ChevronDown, ChevronLeft, ChevronRight,
  Coffee, Download, Eye, FileJson, Globe2, ImagePlus, Languages, LayoutDashboard, LogOut,
  Menu as MenuIcon, MoreHorizontal, Package, Pencil, Plus, Search, Settings, ShieldCheck,
  GlassWater, Croissant, CakeSlice, Salad, Utensils, CupSoda,
  Sparkles, Tag, Trash2, Upload, X, Clock3, ExternalLink, RotateCcw, SlidersHorizontal,
  CircleAlert, CheckCircle2, Copy, Power, History, BarChart3, ShoppingBag, Home, Video, Moon, Sun, Paintbrush, Type, Palette, LayoutGrid, Monitor, Smartphone, MapPin, Instagram, Images, ArrowUpRight,
} from 'lucide-react'
import type { Category, DesignSettings, Language, MenuSettings, MenuSnapshot, Product, Revision, Variant } from './types'
import { defaultSettings, defaultDesign, mergeDesign, mergeMenuSettings, loadDemoState, makeId, makeSnapshot, saveDemoState, type DemoState } from './data'

const env = import.meta.env as Record<string, string | undefined>
const supabaseUrl = env.VITE_SUPABASE_URL
const supabaseKey = env.VITE_SUPABASE_PUBLISHABLE_KEY
const supabase: SupabaseClient | null = supabaseUrl && supabaseKey
  ? createClient(supabaseUrl, supabaseKey)
  : null

const blankProduct = (sortOrder: number): Product => ({
  id: makeId(), category_id: null, name_fa: '', name_en: '', description_fa: '', description_en: '',
  price: null, image_url: '', variants: [], is_available: true, is_active: true,
  is_featured: false, sort_order: sortOrder,
})
const blankCategory = (sortOrder: number): Category => ({
  id: makeId(), name_fa: '', name_en: '', image_url: '', sort_order: sortOrder, is_active: true,
})

function money(value: number | null | undefined, currency: string, language: Language) {
  if (value === null || value === undefined || Number.isNaN(Number(value))) {
    return language === 'fa' ? 'قیمت ثبت نشده' : 'Price not set'
  }
  const formatted = new Intl.NumberFormat(language === 'fa' ? 'fa-IR' : 'en-US', {
    maximumFractionDigits: 2,
  }).format(Number(value))
  return `${formatted} ${currency || ''}`.trim()
}

function textByLang(fa: string | null | undefined, en: string | null | undefined, language: Language) {
  return language === 'fa' ? (fa || en || '') : (en || fa || '')
}

/** Render administrator-authored line breaks as real <br> nodes without injecting HTML. */
function TextWithBreaks({ text }: { text: string }) {
  const lines = text.split(/(?:\r\n|\r|\n|<br\s*\/?\s*>)/gi)
  return <>{lines.map((line, index) => <Fragment key={`${index}-${line}`}>{index > 0 && <br/>}{line}</Fragment>)}</>
}

function productIcon(categoryId: string | null) {
  if (categoryId?.includes('dessert')) return '✳'
  if (categoryId?.includes('breakfast')) return '◒'
  if (categoryId?.includes('cold')) return '◌'
  return '◉'
}

function routeFromHash(): 'home' | 'menu' | 'admin' | 'preview' {
  const hash = window.location.hash
  if (hash.includes('admin')) return 'admin'
  if (hash.includes('preview')) return 'preview'
  if (hash.includes('menu')) return 'menu'
  return 'home'
}

function parseHexColor(value: string): [number, number, number] | null {
  const hex = value.trim().replace(/^#/, '')
  if (/^[0-9a-f]{3}$/i.test(hex)) {
    return [parseInt(hex[0] + hex[0], 16), parseInt(hex[1] + hex[1], 16), parseInt(hex[2] + hex[2], 16)]
  }
  if (/^[0-9a-f]{6}$/i.test(hex)) {
    return [parseInt(hex.slice(0, 2), 16), parseInt(hex.slice(2, 4), 16), parseInt(hex.slice(4, 6), 16)]
  }
  return null
}

function relativeLuminance(rgb: [number, number, number]): number {
  const channels = rgb.map((channel) => {
    const value = channel / 255
    return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4
  })
  return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2]
}

/** Keep footer text readable even when a custom footer background/foreground pair has poor contrast. */
function accessibleFooterForeground(background: string, foreground: string, preferredText: string): string {
  const bg = parseHexColor(background)
  const configured = parseHexColor(foreground)
  if (!bg) return foreground || preferredText
  const bgLum = relativeLuminance(bg)
  const contrast = (color: string) => {
    const rgb = parseHexColor(color)
    if (!rgb) return 0
    const lum = relativeLuminance(rgb)
    return (Math.max(bgLum, lum) + 0.05) / (Math.min(bgLum, lum) + 0.05)
  }
  if (configured && contrast(foreground) >= 4.5) return foreground
  const candidates = [preferredText, '#223727', '#F7F7F1', '#111111', '#FFFFFF']
  return candidates.reduce((best, candidate) => contrast(candidate) > contrast(best) ? candidate : best, candidates[0])
}

function getDesignStyle(settings: MenuSettings, theme: 'light' | 'dark'): CSSProperties {
  const design = mergeDesign(settings.design)
  const colors = design.colors
  const selected = theme === 'dark'
    ? { background: colors.darkBackground, surface: colors.darkSurface, text: colors.darkText, muted: colors.darkMuted, accent: colors.darkAccent, accentStrong: colors.darkAccentStrong, grid: colors.darkGrid, border: colors.darkBorder, heroTitle: colors.darkHeroTitle, sectionTitle: colors.darkSectionTitle, productName: colors.darkProductName, productDescription: colors.darkProductDescription, price: colors.darkPrice, categoryName: colors.darkCategoryName, featureBackground: colors.darkFeatureBackground, featureForeground: colors.darkFeatureForeground, heroOverlayColor: colors.darkHeroOverlayColor, headerBackground: colors.darkHeaderBackground, headerForeground: colors.darkHeaderForeground, buttonBackground: colors.darkButtonBackground, buttonForeground: colors.darkButtonForeground, buttonBorder: colors.darkButtonBorder, categoryBackground: colors.darkCategoryBackground, categoryActiveBackground: colors.darkCategoryActiveBackground, categoryActiveBorder: colors.darkCategoryActiveBorder, footerBackground: colors.darkFooterBackground, footerForeground: colors.darkFooterForeground, gridHighlight: colors.darkGridHighlight }
    : { background: colors.lightBackground, surface: colors.lightSurface, text: colors.lightText, muted: colors.lightMuted, accent: colors.lightAccent, accentStrong: colors.lightAccentStrong, grid: colors.lightGrid, border: colors.lightBorder, heroTitle: colors.lightHeroTitle, sectionTitle: colors.lightSectionTitle, productName: colors.lightProductName, productDescription: colors.lightProductDescription, price: colors.lightPrice, categoryName: colors.lightCategoryName, featureBackground: colors.lightFeatureBackground, featureForeground: colors.lightFeatureForeground, heroOverlayColor: colors.lightHeroOverlayColor, headerBackground: colors.lightHeaderBackground, headerForeground: colors.lightHeaderForeground, buttonBackground: colors.lightButtonBackground, buttonForeground: colors.lightButtonForeground, buttonBorder: colors.lightButtonBorder, categoryBackground: colors.lightCategoryBackground, categoryActiveBackground: colors.lightCategoryActiveBackground, categoryActiveBorder: colors.lightCategoryActiveBorder, footerBackground: colors.lightFooterBackground, footerForeground: colors.lightFooterForeground, gridHighlight: colors.lightGridHighlight }
  const footerForeground = accessibleFooterForeground(selected.footerBackground, selected.footerForeground, selected.text)
  const footerLogoFilter = (parseHexColor(footerForeground) && relativeLuminance(parseHexColor(footerForeground)!) < 0.42)
    ? 'none'
    : 'brightness(0) invert(1)'
  const faStack = design.fonts.faCustomUrl ? '"HayatCustomFa", Vazirmatn, Tahoma, sans-serif' : `"${design.fonts.faFamily}", Vazirmatn, Tahoma, sans-serif`
  const enStack = design.fonts.enCustomUrl ? '"HayatCustomEn", "DM Sans", Arial, sans-serif' : `"${design.fonts.enFamily}", "DM Sans", Arial, sans-serif`
  const { typography, layout, homepage } = design
  return {
    '--paper': selected.background,
    '--white': selected.surface,
    '--surface-color': selected.surface,
    '--ink': selected.text,
    '--muted': selected.muted,
    '--line': selected.grid,
    '--line-dark': selected.border,
    '--hero-title-color': selected.heroTitle,
    '--section-title-color': selected.sectionTitle,
    '--product-name-color': selected.productName,
    '--product-description-color': selected.productDescription,
    '--price-color': selected.price,
    '--category-name-color': selected.categoryName,
    '--feature-background': selected.featureBackground,
    '--feature-foreground': selected.featureForeground,
    '--hero-overlay-color': selected.heroOverlayColor,
    '--header-background': selected.headerBackground,
    '--header-foreground': selected.headerForeground,
    '--button-background': selected.buttonBackground,
    '--button-foreground': selected.buttonForeground,
    '--button-border': selected.buttonBorder,
    '--category-background': selected.categoryBackground,
    '--category-active-background': selected.categoryActiveBackground,
    '--category-active-border': selected.categoryActiveBorder,
    '--footer-background': selected.footerBackground,
    '--footer-foreground': footerForeground,
    '--footer-logo-filter': footerLogoFilter,
    '--grid-highlight': selected.gridHighlight,
    '--warm-accent': theme === 'dark' ? '#D9A48C' : '#A9573D',
    '--grid-lines-color': layout.showGridLines ? selected.grid : 'transparent',
    '--soft': selected.accent,
    '--deep': selected.text,
    '--sage': selected.accent,
    '--green': selected.accentStrong,
    '--font-fa': faStack,
    '--font-en': enStack,
    '--hero-title-size': `${typography.heroTitle}px`,
    '--section-title-size': `${typography.sectionTitle}px`,
    '--product-name-size': `${typography.productName}px`,
    '--product-description-size': `${typography.productDescription}px`,
    '--price-size': `${typography.price}px`,
    '--category-name-size': `${typography.categoryName}px`,
    '--brand-name-size': `${typography.brandName}px`,
    '--brand-tagline-size': `${typography.brandTagline}px`,
    '--eyebrow-size': `${typography.eyebrow}px`,
    '--button-text-size': `${typography.buttonText}px`,
    '--footer-text-size': `${typography.footerText}px`,
    '--body-text-size': `${typography.bodyText}px`,
    '--intro-text-size': `${typography.introText}px`,
    '--navigation-text-size': `${typography.navigationText}px`,
    '--gallery-caption-size': `${typography.galleryCaption}px`,
    '--body-line-height': String(typography.bodyLineHeight),
    '--heading-weight': String(typography.headingWeight),
    '--page-max-width': `${layout.pageWidth}px`,
    '--page-gutter': `${layout.pageGutter}px`,
    '--page-gutter-mobile': `${layout.pageGutterMobile}px`,
    '--header-height': `${layout.headerHeight}px`,
    '--brand-logo-size': `${layout.brandLogoSize}px`,
    '--brand-logo-size-mobile': `${layout.brandLogoSizeMobile}px`,
    '--category-icon-size': `${layout.categoryIconSize}px`,
    '--feature-logo-size': `${layout.featureLogoSize}px`,
    '--menu-intro-padding': `${layout.menuIntroPadding}px`,
    '--product-content-align': layout.productContentAlign,
    '--hero-image-position': homepage.heroImagePosition,
    '--hero-overlay-opacity': String(homepage.heroImageOverlay / 100),
    '--product-columns-desktop': String(layout.productColumnsDesktop),
    '--product-columns-tablet': String(layout.productColumnsTablet),
    '--product-columns-mobile': String(layout.productColumnsMobile),
    '--category-columns-desktop': String(layout.categoryColumnsDesktop),
    '--category-columns-mobile': String(layout.categoryColumnsMobile),
    '--product-image-ratio': layout.productImageRatio,
    '--gallery-image-ratio': layout.galleryImageRatio,
    '--product-image-fit': layout.imageFit,
    '--product-gap': `${layout.productGap}px`,
    '--category-gap': `${layout.categoryGap}px`,
    '--card-radius': `${layout.cardRadius}px`,
    '--category-min-height': `${layout.categoryMinHeight}px`,
    '--grid-cell-size': `${layout.gridCellSize}px`,
    '--grid-lines-opacity': layout.showGridLines ? '0.65' : '0',
    '--hero-height': `${homepage.heroHeight}px`,
    '--gallery-columns': String(homepage.galleryColumns),
    '--section-spacing': `${homepage.sectionSpacing}px`,
  } as CSSProperties
}

function getFontFaceCss(settings: MenuSettings) {
  const design = mergeDesign(settings.design)
  const safe = (value: string) => value.replace(/["\\\n\r]/g, '')
  const rules: string[] = []
  if (design.fonts.faCustomUrl) rules.push(`@font-face{font-family:HayatCustomFa;src:url("${safe(design.fonts.faCustomUrl)}");font-display:swap}`)
  if (design.fonts.enCustomUrl) rules.push(`@font-face{font-family:HayatCustomEn;src:url("${safe(design.fonts.enCustomUrl)}");font-display:swap}`)
  return rules.join('\n')
}

function usePageCanvas(designInput: DesignSettings, theme: 'light' | 'dark') {
  const design = mergeDesign(designInput)
  const background = theme === 'dark' ? design.colors.darkBackground : design.colors.lightBackground
  useEffect(() => {
    const previousBackground = document.body.style.backgroundColor
    const previousColorScheme = document.documentElement.style.colorScheme
    document.body.style.backgroundColor = background
    document.documentElement.style.colorScheme = theme
    return () => {
      document.body.style.backgroundColor = previousBackground
      document.documentElement.style.colorScheme = previousColorScheme
    }
  }, [background, theme])
}

function usePublicTheme(designInput: DesignSettings) {
  const design = mergeDesign(designInput)
  const [theme, setTheme] = useState<'light' | 'dark'>(() => {
    try {
      const saved = localStorage.getItem('hayat-public-theme')
      if (design.allowThemeToggle && (saved === 'light' || saved === 'dark')) return saved
    } catch { /* local storage can be disabled */ }
    return design.defaultTheme
  })
  useEffect(() => {
    let saved: string | null = null
    try { saved = localStorage.getItem('hayat-public-theme') } catch { /* storage may be disabled */ }
    if (!design.allowThemeToggle || (saved !== 'light' && saved !== 'dark')) setTheme(design.defaultTheme)
  }, [design.allowThemeToggle, design.defaultTheme])
  const toggle = () => {
    if (!design.allowThemeToggle) return
    setTheme((current) => {
      const next = current === 'dark' ? 'light' : 'dark'
      try { localStorage.setItem('hayat-public-theme', next) } catch { /* theme still changes for this page */ }
      return next
    })
  }
  return { theme, toggle }
}

function useScrollReveal(scope: string, refreshKey: string | number = 'initial') {
  useEffect(() => {
    const root = document.querySelector(scope)
    if (!root) return
    const elements = Array.from(root.querySelectorAll<HTMLElement>('[data-reveal]'))
    if (!elements.length) return

    const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false
    if (reduceMotion || !('IntersectionObserver' in window)) {
      elements.forEach((element) => element.classList.add('is-revealed'))
      return
    }

    const observer = new IntersectionObserver((entries) => {
      entries.forEach((entry) => {
        if (entry.isIntersecting) {
          entry.target.classList.add('is-revealed')
          observer.unobserve(entry.target)
        }
      })
    }, { threshold: 0.12, rootMargin: '0px 0px -28px 0px' })

    elements.forEach((element) => observer.observe(element))
    return () => observer.disconnect()
  }, [scope, refreshKey])
}

function ThemeButton({ theme, onToggle, enabled, language }: { theme: 'light' | 'dark'; onToggle: () => void; enabled: boolean; language: Language }) {
  if (!enabled) return null
  return <button type="button" className="theme-toggle" onClick={onToggle} title={language === 'fa' ? (theme === 'dark' ? 'حالت روشن' : 'حالت تیره') : (theme === 'dark' ? 'Light mode' : 'Dark mode')} aria-label={language === 'fa' ? 'تغییر حالت نمایش' : 'Toggle appearance'}>
    {theme === 'dark' ? <Sun size={16}/> : <Moon size={16}/>}
  </button>
}

function App() {
  const [view, setView] = useState<'home' | 'menu' | 'admin' | 'preview'>(routeFromHash)
  const [language, setLanguageState] = useState<Language>(() => {
    try { const saved = localStorage.getItem('hayat-language'); if (saved === 'fa' || saved === 'en') return saved } catch { /* storage may be disabled */ }
    return 'fa'
  })
  const setLanguage = (value: Language) => {
    setLanguageState(value)
    try { localStorage.setItem('hayat-language', value) } catch { /* language still changes for this session */ }
  }
  const [categories, setCategories] = useState<Category[]>([])
  const [products, setProducts] = useState<Product[]>([])
  const [settings, setSettings] = useState<MenuSettings>(defaultSettings)
  const [settingsDraft, setSettingsDraft] = useState<MenuSettings>(defaultSettings)
  const [publicSnapshot, setPublicSnapshot] = useState<MenuSnapshot | null>(null)
  const [previewSnapshot, setPreviewSnapshot] = useState<MenuSnapshot | null>(null)
  const [revisions, setRevisions] = useState<Revision[]>([])
  const [session, setSession] = useState<Session | null>(null)
  const [loading, setLoading] = useState(true)
  const [cloudError, setCloudError] = useState('')
  const [notice, setNotice] = useState<{ type: 'success' | 'error' | 'info'; text: string } | null>(null)
  const [adminTab, setAdminTab] = useState<'overview' | 'products' | 'categories' | 'design' | 'settings' | 'history'>('overview')
  const [editingProduct, setEditingProduct] = useState<Product | null>(null)
  const [editingCategory, setEditingCategory] = useState<Category | null>(null)
  const [productQuery, setProductQuery] = useState('')
  const [productCategoryFilter, setProductCategoryFilter] = useState('all')
  const [bulkPercent, setBulkPercent] = useState('')
  const [showBulk, setShowBulk] = useState(false)
  const [loginEmail, setLoginEmail] = useState('')
  const [loginPassword, setLoginPassword] = useState('')
  const [loginBusy, setLoginBusy] = useState(false)
  const [selectedCategory, setSelectedCategory] = useState('all')
  const [selectedProduct, setSelectedProduct] = useState<Product | null>(null)
  const [importBusy, setImportBusy] = useState(false)
  const [publishBusy, setPublishBusy] = useState(false)

  const isDemo = !supabase

  useEffect(() => { setSettingsDraft(settings) }, [settings])

  useEffect(() => {
    if (!publicSnapshot?.settings?.default_language) return
    try { if (localStorage.getItem('hayat-language') === 'fa' || localStorage.getItem('hayat-language') === 'en') return } catch { /* use the published default when storage is unavailable */ }
    setLanguage(publicSnapshot.settings.default_language)
  }, [publicSnapshot?.settings?.default_language])

  useEffect(() => {
    const syncRoute = () => {
      const hash = window.location.hash
      if (hash.includes('admin')) setView('admin')
      else if (hash.includes('preview')) setView('preview')
      else if (hash.includes('menu')) setView('menu')
      else setView('home')
    }
    window.addEventListener('hashchange', syncRoute)
    if (isDemo) {
      const demo = loadDemoState()
      setCategories(demo.categories)
      setProducts(demo.products)
      setSettings(demo.settings)
      setPublicSnapshot(demo.publication || makeSnapshot(demo.settings, demo.categories, demo.products))
      setRevisions(demo.revisions || [])
      try { if (!localStorage.getItem('hayat-language')) setLanguage(demo.settings.default_language || 'fa') } catch { setLanguage(demo.settings.default_language || 'fa') }
      setLoading(false)
    } else {
      supabase!.auth.getSession().then(({ data, error }) => {
        if (error) setCloudError(error.message)
        setSession(data.session)
        setLoading(false)
      })
      const { data: listener } = supabase!.auth.onAuthStateChange((_event, nextSession) => {
        setSession(nextSession)
      })
      return () => {
        window.removeEventListener('hashchange', syncRoute)
        listener.subscription.unsubscribe()
      }
    }
    return () => window.removeEventListener('hashchange', syncRoute)
  }, [isDemo])

  useEffect(() => {
    if (!supabase || !session) return
    let cancelled = false
    const loadAdmin = async () => {
      setLoading(true)
      setCloudError('')
      const access = await supabase!.from('admin_users').select('user_id').eq('user_id', session.user.id).maybeSingle()
      if (access.error || !access.data) {
        if (!cancelled) {
          setCloudError(access.error?.message || 'این حساب در فهرست مدیران مجاز ثبت نشده است. شناسه کاربر را در جدول admin_users اضافه کن.')
          setLoading(false)
        }
        return
      }
      const [cats, prods, prefs, historyRows] = await Promise.all([
        supabase!.from('menu_categories').select('*').order('sort_order'),
        supabase!.from('menu_products').select('*').order('sort_order'),
        supabase!.from('menu_settings').select('*').eq('id', 1).maybeSingle(),
        supabase!.from('menu_revisions').select('*').order('version', { ascending: false }).limit(30),
      ])
      const error = cats.error || prods.error || prefs.error || historyRows.error
      if (error) {
        if (!cancelled) setCloudError(error.message)
      } else if (!cancelled) {
        setCategories((cats.data || []) as Category[])
        setProducts((prods.data || []) as Product[])
        setSettings(prefs.data ? mergeMenuSettings(prefs.data as Partial<MenuSettings>) : defaultSettings)
        setRevisions((historyRows.data || []) as Revision[])
      }
      if (!cancelled) setLoading(false)
    }
    void loadAdmin()
    return () => { cancelled = true }
  }, [session])

  useEffect(() => {
    if (!supabase || view === 'admin' || view === 'preview') return
    let cancelled = false
    setLoading(true)
    supabase.from('public_menu').select('snapshot').eq('id', 1).maybeSingle().then(({ data, error }) => {
      if (cancelled) return
      if (error) setCloudError(error.message)
      setPublicSnapshot((data?.snapshot as MenuSnapshot) || null)
      setLoading(false)
    })
    return () => { cancelled = true }
  }, [view])

  useEffect(() => {
    if (notice) {
      const timer = window.setTimeout(() => setNotice(null), 4200)
      return () => window.clearTimeout(timer)
    }
  }, [notice])

  const notify = (text: string, type: 'success' | 'error' | 'info' = 'success') => setNotice({ text, type })

  const persistDemo = (patch: Partial<DemoState>): boolean => {
    if (!isDemo) return true
    try {
      const current = loadDemoState()
      saveDemoState({ ...current, ...patch })
      return true
    } catch (error: any) {
      console.error('Could not save local demo data:', error)
      notify('ذخیره‌سازی در مرورگر ناموفق بود؛ احتمالاً فضای ذخیره‌سازی پر شده است. حجم تصاویر را کم کن یا Supabase را متصل کن.', 'error')
      return false
    }
  }

  const refreshPublic = async () => {
    if (supabase) {
      const { data } = await supabase.from('public_menu').select('snapshot').eq('id', 1).maybeSingle()
      setPublicSnapshot((data?.snapshot as MenuSnapshot) || null)
    } else {
      const demo = loadDemoState()
      setPublicSnapshot(demo.publication || null)
    }
  }

  const saveProduct = async (item: Product) => {
    const normalized = { ...item, name_fa: item.name_fa.trim(), name_en: item.name_en.trim(), price: item.price === null ? null : Number(item.price) }
    if (!normalized.name_fa && !normalized.name_en) { notify('برای محصول حداقل یکی از نام‌های فارسی یا انگلیسی را وارد کن.', 'error'); return false }
    if (!normalized.category_id || !categories.some((category) => category.id === normalized.category_id)) { notify('دسته‌بندی محصول معتبر نیست.', 'error'); return false }
    if (normalized.price !== null && (!Number.isFinite(normalized.price) || normalized.price < 0)) { notify('قیمت پایه باید یک عدد معتبر و صفر یا بزرگ‌تر باشد.', 'error'); return false }
    if (!Array.isArray(normalized.variants) || normalized.variants.some((variant) => (!String(variant.name_fa || '').trim() && !String(variant.name_en || '').trim()) || !Number.isFinite(Number(variant.price)) || Number(variant.price) < 0)) { notify('اطلاعات تنوع‌های محصول معتبر نیست.', 'error'); return false }
    const next = [...products.filter((product) => product.id !== item.id), normalized].sort((a, b) => a.sort_order - b.sort_order)
    if (supabase) {
      const { error } = await supabase.from('menu_products').upsert(normalized)
      if (error) { notify(error.message, 'error'); return false }
    } else if (!persistDemo({ products: next })) return false
    setProducts(next)
    setEditingProduct(null)
    notify('محصول ذخیره شد؛ برای نمایش عمومی، منو را منتشر کن.')
    return true
  }

  const deleteProduct = async (id: string) => {
    if (!window.confirm('این محصول حذف شود؟')) return
    const next = products.filter((item) => item.id !== id)
    if (supabase) {
      const { error } = await supabase.from('menu_products').delete().eq('id', id)
      if (error) { notify(error.message, 'error'); return }
    } else if (!persistDemo({ products: next })) return
    setProducts(next)
    notify('محصول حذف شد.')
  }

  const saveCategory = async (item: Category) => {
    const normalized = { ...item, name_fa: item.name_fa.trim(), name_en: item.name_en.trim() }
    if (!normalized.name_fa && !normalized.name_en) { notify('برای دسته‌بندی حداقل یکی از نام‌های فارسی یا انگلیسی را وارد کن.', 'error'); return false }
    const next = [...categories.filter((category) => category.id !== item.id), normalized].sort((a, b) => a.sort_order - b.sort_order)
    if (supabase) {
      const { error } = await supabase.from('menu_categories').upsert(normalized)
      if (error) { notify(error.message, 'error'); return false }
    } else if (!persistDemo({ categories: next })) return false
    setCategories(next)
    setEditingCategory(null)
    notify('دسته‌بندی ذخیره شد.')
    return true
  }

  const deleteCategory = async (id: string) => {
    const linked = products.some((product) => product.category_id === id)
    if (linked) {
      notify('ابتدا محصولات این دسته را به دسته دیگری منتقل یا حذف کن.', 'error')
      return
    }
    if (!window.confirm('این دسته‌بندی حذف شود؟')) return
    const next = categories.filter((item) => item.id !== id)
    if (supabase) {
      const { error } = await supabase.from('menu_categories').delete().eq('id', id)
      if (error) { notify(error.message, 'error'); return }
    } else if (!persistDemo({ categories: next })) return
    setCategories(next)
    notify('دسته‌بندی حذف شد.')
  }

  const saveSettings = async (next: MenuSettings) => {
    const normalized = mergeMenuSettings(next)
    if (supabase) {
      const { error } = await supabase.from('menu_settings').upsert(normalized)
      if (error) { notify(error.message, 'error'); return false }
    } else if (!persistDemo({ settings: normalized })) return false
    setSettings(normalized)
    notify('تنظیمات ذخیره شد.')
    return true
  }

  const publishMenu = async () => {
    setPublishBusy(true)
    try {
      if (supabase) {
        const { error } = await supabase.rpc('publish_menu')
        if (error) throw error
        const [publicResult, historyResult] = await Promise.all([
          supabase.from('public_menu').select('snapshot').eq('id', 1).maybeSingle(),
          supabase.from('menu_revisions').select('*').order('version', { ascending: false }).limit(30),
        ])
        if (publicResult.error || historyResult.error) {
          notify('منو منتشر شد، اما تازه‌سازی اطلاعات پنل کامل نشد. صفحه را دوباره بارگذاری کن.', 'info')
        } else {
          setPublicSnapshot((publicResult.data?.snapshot as MenuSnapshot) || null)
          setRevisions((historyResult.data || []) as Revision[])
          notify('منو با موفقیت منتشر شد.')
        }
      } else {
        const snapshot = makeSnapshot(settings, categories, products)
        const current = loadDemoState()
        const nextVersion = (current.revisions?.[0]?.version || 0) + 1
        const revision: Revision = {
          id: makeId(), version: nextVersion, summary: `${snapshot.products.length} محصول · ${snapshot.categories.length} دسته`,
          published_at: new Date().toISOString(), snapshot,
        }
        const nextRevisions = [revision, ...(current.revisions || [])]
        saveDemoState({ ...current, publication: snapshot, revisions: nextRevisions })
        setPublicSnapshot(snapshot)
        setRevisions(nextRevisions)
        notify('منو با موفقیت منتشر شد.')
      }
    } catch (error: any) {
      notify(error?.message || 'انتشار منو انجام نشد.', 'error')
    } finally {
      setPublishBusy(false)
    }
  }

  const uploadImage = async (file: File): Promise<string> => {
    const allowedImages = ['image/jpeg', 'image/png', 'image/webp', 'image/avif']
    if (!allowedImages.includes(file.type)) throw new Error('فرمت تصویر باید JPG، PNG، WebP یا AVIF باشد.')
    if (file.size > 5 * 1024 * 1024) throw new Error('حجم تصویر باید کمتر از ۵ مگابایت باشد.')
    if (!supabase && file.size > 900 * 1024) throw new Error('در حالت نمایشی، تصویر باید کمتر از ۹۰۰ کیلوبایت باشد تا فضای مرورگر پر نشود؛ برای تصاویر بزرگ‌تر Supabase را متصل کن.')
    if (supabase) {
      const safeName = file.name.replace(/[^a-zA-Z0-9._-]/g, '-').slice(-80)
      const path = `${Date.now()}-${makeId()}-${safeName}`
      const { error } = await supabase.storage.from('menu-images').upload(path, file, { upsert: false, contentType: file.type })
      if (error) throw error
      return supabase.storage.from('menu-images').getPublicUrl(path).data.publicUrl
    }
    return await new Promise((resolve, reject) => {
      const reader = new FileReader()
      reader.onload = () => resolve(String(reader.result))
      reader.onerror = () => reject(new Error('خواندن تصویر ناموفق بود.'))
      reader.readAsDataURL(file)
    })
  }

  const uploadVideo = async (file: File): Promise<string> => {
    if (!['video/mp4', 'video/webm'].includes(file.type)) throw new Error('فقط فایل MP4 یا WebM قابل بارگذاری است.')
    if (file.size > 50 * 1024 * 1024) throw new Error('حجم ویدیو باید کمتر از ۵۰ مگابایت باشد.')
    if (supabase) {
      const safeName = file.name.replace(/[^a-zA-Z0-9._-]/g, '-').slice(-80)
      const path = `home-video/${Date.now()}-${makeId()}-${safeName}`
      const { error } = await supabase.storage.from('menu-images').upload(path, file, { upsert: false, contentType: file.type })
      if (error) throw error
      return supabase.storage.from('menu-images').getPublicUrl(path).data.publicUrl
    }
    if (file.size > 1500 * 1024) throw new Error('در حالت نمایشی، برای ویدیوهای بالاتر از ۱٫۵ مگابایت ابتدا Supabase را متصل کن؛ یا لینک مستقیم ویدیو را وارد کن.')
    return await new Promise((resolve, reject) => {
      const reader = new FileReader()
      reader.onload = () => resolve(String(reader.result))
      reader.onerror = () => reject(new Error('خواندن ویدیو ناموفق بود.'))
      reader.readAsDataURL(file)
    })
  }

  const uploadFont = async (file: File): Promise<string> => {
    const extension = file.name.split('.').pop()?.toLowerCase() || ''
    const allowed = ['woff2', 'woff', 'ttf', 'otf']
    if (!allowed.includes(extension)) throw new Error('فرمت فونت باید WOFF2، WOFF، TTF یا OTF باشد.')
    if (file.size > 2 * 1024 * 1024) throw new Error('حجم فونت باید کمتر از ۲ مگابایت باشد.')
    if (supabase) {
      const safeName = file.name.replace(/[^a-zA-Z0-9._-]/g, '-').slice(-80)
      const path = `fonts/${Date.now()}-${makeId()}-${safeName}`
      const mime = ({ woff2: 'font/woff2', woff: 'font/woff', ttf: 'font/ttf', otf: 'font/otf' } as Record<string, string>)[extension]
      const { error } = await supabase.storage.from('menu-images').upload(path, file, { upsert: false, contentType: mime })
      if (error) throw error
      return supabase.storage.from('menu-images').getPublicUrl(path).data.publicUrl
    }
    if (file.size > 900 * 1024) throw new Error('در حالت آزمایشی، فونت باید کمتر از ۹۰۰ کیلوبایت باشد؛ برای فونت‌های بزرگ‌تر Supabase را متصل کن.')
    return await new Promise((resolve, reject) => {
      const reader = new FileReader()
      reader.onload = () => resolve(String(reader.result))
      reader.onerror = () => reject(new Error('خواندن فایل فونت ناموفق بود.'))
      reader.readAsDataURL(file)
    })
  }

  const bulkAdjust = async () => {
    const percent = Number(bulkPercent)
    if (!Number.isFinite(percent) || percent === 0 || percent < -90 || percent > 500) {
      notify('درصد تغییر باید بین ۹۰- تا ۵۰۰ باشد و صفر نباشد.', 'error')
      return
    }
    if (products.length === 0) { notify('هنوز محصولی برای تغییر قیمت ثبت نشده است.', 'info'); return }
    const next = products.map((product) => ({
      ...product,
      price: product.price === null ? null : Math.round(product.price * (1 + percent / 100) * 100) / 100,
    }))
    if (supabase) {
      const { error } = await supabase.from('menu_products').upsert(next)
      if (error) { notify(error.message, 'error'); return }
    } else if (!persistDemo({ products: next })) return
    setProducts(next)
    setShowBulk(false)
    setBulkPercent('')
    notify(`قیمت ${next.length} محصول ${percent > 0 ? 'افزایش' : 'کاهش'} یافت. برای اعمال عمومی، منو را منتشر کن.`)
  }

  const moveProduct = async (product: Product, direction: -1 | 1) => {
    const group = products.filter((item) => item.category_id === product.category_id).sort((a, b) => a.sort_order - b.sort_order)
    const index = group.findIndex((item) => item.id === product.id)
    const target = index + direction
    if (index < 0 || target < 0 || target >= group.length) return
    const a = group[index]
    const b = group[target]
    const nextA = { ...a, sort_order: b.sort_order }
    const nextB = { ...b, sort_order: a.sort_order }
    const next = products.map((item) => item.id === a.id ? nextA : item.id === b.id ? nextB : item)
    if (supabase) {
      const { error } = await supabase.from('menu_products').upsert([nextA, nextB])
      if (error) { notify(error.message, 'error'); return }
    } else if (!persistDemo({ products: next })) return
    setProducts(next)
  }

  const moveCategory = async (category: Category, direction: -1 | 1) => {
    const sorted = [...categories].sort((a, b) => a.sort_order - b.sort_order)
    const index = sorted.findIndex((item) => item.id === category.id)
    const target = sorted[index + direction]
    if (index < 0 || !target) return
    const moved = [
      { ...category, sort_order: target.sort_order },
      { ...target, sort_order: category.sort_order },
    ]
    const next = categories.map((item) => moved.find((m) => m.id === item.id) || item)
    if (supabase) {
      const { error } = await supabase.from('menu_categories').upsert(moved)
      if (error) { notify(error.message, 'error'); return }
    } else if (!persistDemo({ categories: next })) return
    setCategories(next)
  }

  const restoreRevision = async (revision: Revision) => {
    if (!revision.snapshot) { notify('این نسخه اطلاعات قابل‌بازیابی ندارد.', 'error'); return }
    if (!window.confirm(`نسخه ${revision.version} به‌عنوان پیش‌نویس بارگذاری شود؟ منوی عمومی تا زمان انتشار تغییر نمی‌کند.`)) return
    const snapshot = {
      ...revision.snapshot,
      settings: mergeMenuSettings(revision.snapshot.settings),
      categories: revision.snapshot.categories || [],
      products: revision.snapshot.products || [],
    }
    try {
      if (supabase) {
        const { error } = await supabase.rpc('replace_menu_draft', { p_snapshot: snapshot })
        if (error) throw error
      } else if (!persistDemo({ categories: snapshot.categories, products: snapshot.products, settings: snapshot.settings })) {
        return
      }
      setCategories(snapshot.categories)
      setProducts(snapshot.products)
      setSettings(snapshot.settings)
      setAdminTab('overview')
      notify(`نسخه ${revision.version} به پیش‌نویس منتقل شد. برای نمایش عمومی، آن را منتشر کن.`)
    } catch (error: any) {
      notify(error?.message || 'بازیابی نسخه انجام نشد.', 'error')
    }
  }

  const exportMenu = () => {
    const payload = { version: 1, exported_at: new Date().toISOString(), settings, categories, products }
    const url = URL.createObjectURL(new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' }))
    const link = document.createElement('a')
    link.href = url
    link.download = 'cafe-menu-backup.json'
    link.click()
    URL.revokeObjectURL(url)
    notify('فایل پشتیبان آماده شد.')
  }

  const importMenu = async (event: ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0]
    if (!file) return
    setImportBusy(true)
    try {
      if (file.size > 20 * 1024 * 1024) throw new Error('حجم فایل پشتیبان باید کمتر از ۲۰ مگابایت باشد.')
      const parsed = JSON.parse(await file.text())
      if (!parsed || typeof parsed !== 'object' || !Array.isArray(parsed.categories) || !Array.isArray(parsed.products) || !parsed.settings || typeof parsed.settings !== 'object') {
        throw new Error('ساختار فایل پشتیبان معتبر نیست.')
      }
      const isUuid = (value: string) => /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(value)
      const seenCategoryIds = new Set<string>()
      const categoryIdMap = new Map<string, string>()
      const importedCats: Category[] = parsed.categories.map((raw: any, index: number) => {
        if (!raw || typeof raw !== 'object') throw new Error(`اطلاعات دسته‌بندی شماره ${index + 1} معتبر نیست.`)
        const oldId = String(raw.id || '')
        if (oldId && seenCategoryIds.has(oldId)) throw new Error('شناسه تکراری در دسته‌بندی‌های فایل پشتیبان وجود دارد.')
        const id = supabase ? (isUuid(oldId) ? oldId : makeId()) : (oldId || makeId())
        if (oldId) { seenCategoryIds.add(oldId); categoryIdMap.set(oldId, id) }
        const category: Category = {
          id,
          name_fa: String(raw.name_fa || '').trim(),
          name_en: String(raw.name_en || '').trim(),
          image_url: typeof raw.image_url === 'string' ? raw.image_url : null,
          sort_order: Number.isFinite(Number(raw.sort_order)) ? Number(raw.sort_order) : index,
          is_active: raw.is_active !== false,
        }
        if (!category.name_fa && !category.name_en) throw new Error(`دسته‌بندی شماره ${index + 1} نام فارسی و انگلیسی ندارد.`)
        return category
      })
      const seenProductIds = new Set<string>()
      const importedProducts: Product[] = parsed.products.map((raw: any, index: number) => {
        if (!raw || typeof raw !== 'object') throw new Error(`اطلاعات محصول شماره ${index + 1} معتبر نیست.`)
        const oldId = String(raw.id || '')
        if (oldId && seenProductIds.has(oldId)) throw new Error('شناسه تکراری در محصولات فایل پشتیبان وجود دارد.')
        if (oldId) seenProductIds.add(oldId)
        const id = supabase ? (isUuid(oldId) ? oldId : makeId()) : (oldId || makeId())
        const oldCategoryId = raw.category_id == null ? '' : String(raw.category_id)
        const categoryId = categoryIdMap.get(oldCategoryId) || null
        if (!categoryId) throw new Error(`دسته‌بندی محصول شماره ${index + 1} در همین فایل پشتیبان پیدا نشد.`)
        const rawPrice: unknown = raw.price
        const price = rawPrice === null || rawPrice === undefined || rawPrice === '' ? null : Number(rawPrice)
        if (price !== null && (!Number.isFinite(price) || price < 0)) throw new Error(`قیمت محصول شماره ${index + 1} معتبر نیست.`)
        const variants = Array.isArray(raw.variants) ? raw.variants.map((variant: any, variantIndex: number) => {
          if (!variant || typeof variant !== 'object') throw new Error(`تنوع ${variantIndex + 1} محصول شماره ${index + 1} معتبر نیست.`)
          const nameFa = String(variant.name_fa || '').trim()
          const nameEn = String(variant.name_en || '').trim()
          const variantPrice = Number(variant.price)
          if ((!nameFa && !nameEn) || !Number.isFinite(variantPrice) || variantPrice < 0) throw new Error(`نام یا قیمت تنوع ${variantIndex + 1} محصول شماره ${index + 1} معتبر نیست.`)
          return { name_fa: nameFa, name_en: nameEn, price: variantPrice }
        }) : []
        const product: Product = {
          id,
          category_id: categoryId,
          name_fa: String(raw.name_fa || '').trim(),
          name_en: String(raw.name_en || '').trim(),
          description_fa: String(raw.description_fa || ''),
          description_en: String(raw.description_en || ''),
          price,
          image_url: typeof raw.image_url === 'string' ? raw.image_url : null,
          variants,
          is_available: raw.is_available !== false,
          is_active: raw.is_active !== false,
          is_featured: raw.is_featured === true,
          sort_order: Number.isFinite(Number(raw.sort_order)) ? Number(raw.sort_order) : index,
        }
        if (!product.name_fa && !product.name_en) throw new Error(`محصول شماره ${index + 1} نام فارسی و انگلیسی ندارد.`)
        return product
      })
      const importedSettings = mergeMenuSettings({ ...parsed.settings, id: 1 })
      if (supabase) {
        const { error } = await supabase.rpc('replace_menu_draft', {
          p_snapshot: { settings: importedSettings, categories: importedCats, products: importedProducts },
        })
        if (error) throw error
      } else if (!persistDemo({ categories: importedCats, products: importedProducts, settings: importedSettings })) {
        return
      }
      setCategories(importedCats)
      setProducts(importedProducts)
      setSettings(importedSettings)
      notify('اطلاعات فایل پشتیبان وارد شد. برای نمایش عمومی، منو را منتشر کن.')
    } catch (error: any) {
      notify(error?.message || 'ورود فایل انجام نشد.', 'error')
    } finally {
      setImportBusy(false)
      event.target.value = ''
    }
  }

  const signIn = async (event: FormEvent) => {
    event.preventDefault()
    if (!supabase) return
    setLoginBusy(true)
    try {
      const { error } = await supabase.auth.signInWithPassword({ email: loginEmail.trim(), password: loginPassword })
      if (error) notify(error.message, 'error')
    } catch (error: any) {
      notify(error?.message || 'اتصال به سرویس ورود برقرار نشد.', 'error')
    } finally {
      setLoginBusy(false)
    }
  }

  const signOut = async () => {
    try {
      if (supabase) {
        const { error } = await supabase.auth.signOut()
        if (error) { notify(error.message, 'error'); return }
      }
      setSession(null)
      setView('home')
      window.location.hash = '#/home'
    } catch (error: any) {
      notify(error?.message || 'خروج از حساب انجام نشد.', 'error')
    }
  }

  const openHome = () => {
    setView('home')
    window.location.hash = '#/home'
  }
  const openAdmin = () => {
    setView('admin')
    window.location.hash = '#/admin'
  }
  const openMenu = () => {
    if (view === 'menu') void refreshPublic()
    setView('menu')
    window.location.hash = '#/menu'
  }
  const openPreview = (draftSettings?: MenuSettings) => {
    // Preview a draft snapshot without mutating persisted/current settings.
    // This keeps a preview-only change from leaking into Demo publishing or
    // making the in-memory admin state disagree with the Supabase draft.
    const previewSettings = mergeMenuSettings(draftSettings || settings)
    setPreviewSnapshot(makeSnapshot(previewSettings, categories, products))
    setView('preview')
    window.location.hash = '#/preview'
  }

  if (loading) return <div className="screen-loader"><div className="loader-mark"><Coffee size={23}/></div><span>در حال آماده‌سازی منو...</span></div>

  if (view === 'admin') {
    if (supabase && !session) {
      return <LoginScreen email={loginEmail} password={loginPassword} setEmail={setLoginEmail} setPassword={setLoginPassword} onSubmit={signIn} busy={loginBusy} error={cloudError} />
    }
    if (cloudError && supabase) {
      return <div className="login-wrap"><div className="login-card"><div className="login-icon"><ShieldCheck/></div><h1>دسترسی پنل مدیریت</h1><p className="muted">اتصال برقرار شد، اما دریافت اطلاعات مدیریت با خطا روبه‌رو شد.</p><div className="error-box">{cloudError}</div><p className="small muted">بررسی کن کاربر واردشده در جدول admin_users ثبت شده باشد و اسکریپت پایگاه داده اجرا شده باشد.</p><button className="btn btn-dark full" onClick={signOut}>خروج و بازگشت</button></div></div>
      }
    return <AdminScreen
      categories={categories} products={products} settings={settings} settingsDraft={settingsDraft} setSettingsDraft={setSettingsDraft} revisions={revisions}
      activeTab={adminTab} setActiveTab={setAdminTab} onOpenMenu={openMenu} onOpenHome={openHome} onPreview={openPreview}
      onPublish={publishMenu} publishBusy={publishBusy} isDemo={isDemo} onAddProduct={() => setEditingProduct(blankProduct(products.length))}
      onEditProduct={setEditingProduct} editingProduct={editingProduct} onDeleteProduct={deleteProduct} onSaveProduct={saveProduct} onMoveProduct={moveProduct} onMoveCategory={moveCategory} onRestoreRevision={restoreRevision}
      onAddCategory={() => setEditingCategory(blankCategory(categories.length))} onEditCategory={setEditingCategory} editingCategory={editingCategory}
      onDeleteCategory={deleteCategory} onSaveCategory={saveCategory} onSaveSettings={saveSettings}
      query={productQuery} setQuery={setProductQuery} categoryFilter={productCategoryFilter} setCategoryFilter={setProductCategoryFilter}
      bulkPercent={bulkPercent} setBulkPercent={setBulkPercent} showBulk={showBulk} setShowBulk={setShowBulk} onBulkAdjust={bulkAdjust}
      onExport={exportMenu} onImport={importMenu} importBusy={importBusy} onSignOut={signOut} uploadImage={uploadImage} uploadVideo={uploadVideo} uploadFont={uploadFont}
      notice={notice} onDismissNotice={() => setNotice(null)}
    />
  }

  const displaySnapshot = view === 'preview'
    ? (previewSnapshot || makeSnapshot(settings, categories, products))
    : publicSnapshot

  if (view === 'home') return <HomePage
    snapshot={displaySnapshot} language={language} setLanguage={setLanguage}
    onOpenMenu={openMenu} onOpenAdmin={openAdmin} notice={notice}
  />

  return <PublicMenu
    snapshot={displaySnapshot} language={language} setLanguage={setLanguage}
    selectedCategory={selectedCategory} setSelectedCategory={setSelectedCategory} onOpenAdmin={openAdmin} onOpenHome={openHome}
    preview={view === 'preview'} onExitPreview={openAdmin}
    selectedProduct={selectedProduct} setSelectedProduct={setSelectedProduct} notice={notice}
  />
}

function LoginScreen({ email, password, setEmail, setPassword, onSubmit, busy, error }: {
  email: string; password: string; setEmail: (v: string) => void; setPassword: (v: string) => void;
  onSubmit: (e: FormEvent) => void; busy: boolean; error: string;
}) {
  return <div className="login-wrap" dir="rtl">
    <div className="login-card">
      <div className="login-icon"><ShieldCheck size={25}/></div>
      <div className="eyebrow">CAFE MENU / ADMIN</div>
      <h1>ورود به پنل مدیریت</h1>
      <p className="muted">برای ویرایش منو، اطلاعات حساب مدیر را وارد کن.</p>
      {error && <div className="error-box">{error}</div>}
      <form onSubmit={onSubmit} className="stack-form">
        <label>ایمیل مدیر<input type="email" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="admin@example.com" autoComplete="username" required /></label>
        <label>رمز عبور<input type="password" value={password} onChange={(e) => setPassword(e.target.value)} placeholder="رمز عبور" autoComplete="current-password" required /></label>
        <button className="btn btn-dark full" disabled={busy}>{busy ? 'در حال ورود...' : 'ورود به داشبورد'} <ArrowLeft size={16}/></button>
      </form>
      <a className="back-link" href="#/home">بازگشت به صفحه اصلی</a>
    </div>
  </div>
}

function HomePage({ snapshot, language, setLanguage, onOpenMenu, onOpenAdmin, notice }: {
  snapshot: MenuSnapshot | null; language: Language; setLanguage: (v: Language) => void;
  onOpenMenu: () => void; onOpenAdmin: () => void;
  notice: { type: 'success' | 'error' | 'info'; text: string } | null;
}) {
  const rtl = language === 'fa'
  const settings = mergeMenuSettings(snapshot?.settings || defaultSettings)
  const design = mergeDesign(settings.design)
  const { theme, toggle: toggleTheme } = usePublicTheme(design)
  usePageCanvas(design, theme)

  const title = textByLang(settings.cafe_name_fa, settings.cafe_name_en, language) || (rtl ? 'کافه گالری حیاط حیات' : 'Hayat Gallery Café')
  const tagline = textByLang(settings.tagline_fa, settings.tagline_en, language)
  const home = design.homepage
  const heroTitle = textByLang(home.heroTitleFa, home.heroTitleEn, language)
  const heroDescription = textByLang(home.heroDescriptionFa, home.heroDescriptionEn, language) || tagline
  const heroImage = settings.hero_image_url || defaultSettings.hero_image_url
  const galleryImage1 = settings.gallery_image_1_url || '/brand/gallery-coffee.webp'
  const galleryImage2 = settings.gallery_image_2_url || '/brand/gallery-interior.webp'
  const courtyardImage = '/brand/gallery-courtyard.webp'
  const videoUrl = settings.hero_video_url?.trim() || ''
  const youtubeId = videoUrl.match(/(?:youtube\.com\/(?:watch\?v=|embed\/|shorts\/)|youtu\.be\/)([A-Za-z0-9_-]{6,})/)?.[1]
  const vimeoId = videoUrl.match(/vimeo\.com\/(?:video\/)?(\d+)/)?.[1]
  const mediaIsVideo = Boolean(videoUrl)
  const [heroIndex, setHeroIndex] = useState(0)
  const [galleryIndex, setGalleryIndex] = useState<number | null>(null)
  const [galleryTouchStartX, setGalleryTouchStartX] = useState<number | null>(null)
  const heroSlides = [heroImage, galleryImage1, galleryImage2]
  const galleryItems = [
    { src: courtyardImage, altFa: 'فضای حیاط کافه', altEn: 'The cafe courtyard' },
    { src: galleryImage1, altFa: 'قهوه و نوشیدنی', altEn: 'Coffee and drinks' },
    { src: galleryImage2, altFa: 'فضای گالری', altEn: 'Gallery space' },
  ]
  const openGallery = (index = 0) => setGalleryIndex(Math.max(0, Math.min(index, galleryItems.length - 1)))
  const moveGallery = (direction: -1 | 1) => setGalleryIndex((current) => current === null ? null : (current + direction + galleryItems.length) % galleryItems.length)
  const handleGalleryTouchEnd = (endX: number) => {
    if (galleryTouchStartX === null) return
    const delta = endX - galleryTouchStartX
    if (Math.abs(delta) > 48) moveGallery(delta < 0 ? 1 : -1)
    setGalleryTouchStartX(null)
  }
  const homeProducts = (snapshot?.products || []).filter((product) => product.is_active && product.is_available).sort((a, b) => Number(b.is_featured) - Number(a.is_featured) || a.sort_order - b.sort_order).slice(0, 4)
  const fallbackImages = ['/brand/editorial/espresso.webp', '/brand/editorial/iced-latte.webp', '/brand/editorial/cheesecake.webp', '/brand/editorial/breakfast.webp']
  const fallbackNamesFa = ['اسپرسو', 'آیس لاته', 'چیزکیک روز', 'صبحانه حیاط']
  const fallbackNamesEn = ['Espresso', 'Iced Latte', 'Cheesecake', 'Courtyard Breakfast']
  const scrollTo = (id: string) => document.getElementById(id)?.scrollIntoView({ behavior: 'smooth', block: 'start' })

  useEffect(() => {
    const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false
    if (mediaIsVideo || reduceMotion) return
    const timer = window.setInterval(() => setHeroIndex((current) => (current + 1) % heroSlides.length), 6500)
    return () => window.clearInterval(timer)
  }, [mediaIsVideo, heroSlides.length])

  useEffect(() => {
    if (galleryIndex === null) return
    const closeOrNavigate = (event: KeyboardEvent) => {
      if (event.key === 'Escape') setGalleryIndex(null)
      if (event.key === 'ArrowLeft') moveGallery(-1)
      if (event.key === 'ArrowRight') moveGallery(1)
    }
    const previousOverflow = document.body.style.overflow
    document.body.style.overflow = 'hidden'
    window.addEventListener('keydown', closeOrNavigate)
    return () => {
      document.body.style.overflow = previousOverflow
      window.removeEventListener('keydown', closeOrNavigate)
    }
  }, [galleryIndex])

  useScrollReveal('.home-v2', `${heroIndex}:${homeProducts.map((item) => item.id).join(',')}`)

  const teaserImage = (product: Product, index: number) => {
    if (product.image_url) return product.image_url
    const key = `${product.name_fa} ${product.name_en}`.toLowerCase()
    if (/سرد|آیس|cold|iced/.test(key)) return fallbackImages[1]
    if (/کیک|دسر|شیرین|cake|dessert/.test(key)) return fallbackImages[2]
    if (/صبحانه|croissant|breakfast|نان/.test(key)) return fallbackImages[3]
    return fallbackImages[index % fallbackImages.length]
  }

  return <main className={`home-v2 ${rtl ? 'rtl' : 'ltr'} theme-${theme}`} dir={rtl ? 'rtl' : 'ltr'} style={getDesignStyle(settings, theme)}>
    {getFontFaceCss(settings) && <style>{getFontFaceCss(settings)}</style>}
    {notice && <div className={`toast toast-${notice.type}`}><span>{notice.text}</span></div>}

    <header className="hv-header">
      <button className="hv-brand" onClick={() => scrollTo('home-top')} aria-label={title}>
        <img src={settings.logo_url || defaultSettings.logo_url} alt="لوگوی کافه"/>
        <span><strong>{title}</strong><small>CAFÉ · GALLERY · COURTYARD</small></span>
      </button>
      <nav className="hv-nav" aria-label={rtl ? 'ناوبری اصلی' : 'Main navigation'}>
        <button onClick={() => scrollTo('home-top')}>{rtl ? 'خانه' : 'Home'}</button>
        {home.showIntro && <button onClick={() => scrollTo('hv-story')}>{rtl ? 'داستان' : 'Story'}</button>}
        {home.showGallery && <button onClick={() => scrollTo('hv-gallery')}>{rtl ? 'گالری' : 'Gallery'}</button>}
        <button onClick={onOpenMenu}>{rtl ? 'منو' : 'Menu'}</button>
      </nav>
      <div className="hv-actions">
        <div className="language-switch" aria-label="Language selector">
          <button className={language === 'fa' ? 'selected' : ''} onClick={() => setLanguage('fa')}>فا</button><span/><button className={language === 'en' ? 'selected' : ''} onClick={() => setLanguage('en')}>EN</button>
        </div>
        <ThemeButton theme={theme} onToggle={toggleTheme} enabled={design.allowThemeToggle} language={language}/>
        <button className="hv-admin" onClick={onOpenAdmin} title={rtl ? 'مدیریت' : 'Admin'} aria-label="Admin"><Settings size={15}/></button>
      </div>
    </header>

    <section className="hv-hero" id="home-top">
      <div className="hv-hero-media" aria-hidden="true">
        {youtubeId && heroIndex === 0 ? <iframe src={`https://www.youtube-nocookie.com/embed/${youtubeId}?autoplay=1&mute=1&loop=1&playlist=${youtubeId}&controls=0&rel=0`} title="Hayat Gallery Cafe video" allow="autoplay; encrypted-media; picture-in-picture"/> : vimeoId && heroIndex === 0 ? <iframe src={`https://player.vimeo.com/video/${vimeoId}?autoplay=1&muted=1&loop=1&background=1`} title="Hayat Gallery Cafe video" allow="autoplay; fullscreen; picture-in-picture"/> : mediaIsVideo && heroIndex === 0 ? <video src={videoUrl} poster={heroImage} autoPlay muted loop playsInline/> : heroSlides.map((src, index) => <img key={`${src}-${index}`} className={`hv-hero-slide ${heroIndex === index ? 'is-active' : ''}`} src={src} alt="" fetchPriority={index === 0 ? 'high' : 'auto'}/>)}
      </div>
      <div className="hv-hero-overlay"/>
      <div className="hv-hero-grid" aria-hidden="true">{Array.from({ length: 24 }, (_, i) => <i key={i} className={[2, 7, 13, 18].includes(i) ? 'is-lit' : ''}/>)}</div>
      <div className="hv-hero-topline"><span>{rtl ? 'یک فضای متفاوت در شهر' : 'A DIFFERENT KIND OF PLACE'}</span><span>HAYAT / 001</span></div>
      <div className="hv-hero-copy" data-reveal="fade">
        <span className="hv-kicker"><i/>{rtl ? 'کافه گالری حیاط حیات' : 'HAYAT GALLERY CAFÉ'}</span>
        <h1><TextWithBreaks text={heroTitle || (rtl ? 'حیاط؛ جایی برای مکث.' : 'A courtyard to pause.')}/></h1>
        <p>{heroDescription || (rtl ? 'قهوه، هنر و لحظه‌هایی برای ماندن.' : 'Coffee, art and moments worth staying for.')}</p>
        <div className="hv-hero-buttons">
          <button type="button" className="hv-primary-cta" onClick={onOpenMenu}>{rtl ? 'دیدن منو' : 'Explore the menu'}</button>
          <button type="button" className="hv-text-cta" onClick={() => scrollTo(home.showIntro ? 'hv-story' : home.showGallery ? 'hv-gallery' : 'hv-menu')}>{rtl ? 'گشتن در حیاط' : 'Explore Hayat'}</button>
        </div>
      </div>
      <div className="hv-hero-bottom">
        <div className="hv-slide-controls" aria-label={rtl ? 'اسلایدهای تصویر اصلی' : 'Hero slides'}>{heroSlides.map((_, index) => <button key={index} className={heroIndex === index ? 'active' : ''} onClick={() => setHeroIndex(index)} aria-label={`${rtl ? 'تصویر' : 'Slide'} ${index + 1}`}/>)}</div>
        <span>{rtl ? 'قهوه / هنر / زندگی' : 'COFFEE / ART / LIVING'}</span>
        <span className="hv-hero-counter">0{heroIndex + 1} <i/> 03</span>
      </div>
    </section>

    <div className="hv-ticker" aria-label="Brand statement">
      <span>HAYAT GALLERY CAFÉ</span><i/><span>{rtl ? 'قهوه • هنر • حیاط' : 'COFFEE • ART • COURTYARD'}</span><i/><span>EST. HAYAT</span>
    </div>

    {(home.showIntro || home.showGallery) && <section className="hv-story hv-story-experience" id={home.showIntro ? 'hv-story' : undefined}>
      <div className="hv-section-number" data-reveal><span>01</span><i/>{rtl ? 'داستان و فضای حیاط' : 'THE HAYAT STORY'}</div>
      <div className={`hv-story-layout ${(home.showIntro && home.showGallery) ? '' : 'is-single'}`}>
        {home.showGallery && <div className="hv-story-gallery" id="hv-gallery" data-reveal>
          <button type="button" className="hv-story-gallery-main" onClick={() => openGallery(0)} aria-label={rtl ? 'نمایش تصویر حیاط' : 'View courtyard image'}>
            <img src={courtyardImage} alt={rtl ? 'فضای حیاط کافه' : 'The cafe courtyard'} loading="lazy"/>
            <span className="hv-gallery-image-shade"/>
            <span className="hv-image-index">H / 01</span>
            <span className="hv-gallery-tile-caption">{rtl ? 'حیاط؛ برای ماندن' : 'THE COURTYARD'}</span>
            <span className="hv-gallery-grid" aria-hidden="true">{Array.from({ length: 16 }, (_, i) => <i key={i}/>)}</span>
          </button>
          <div className="hv-story-gallery-pair">
            <button type="button" className="hv-story-gallery-small" onClick={() => openGallery(1)} aria-label={rtl ? 'نمایش تصویر قهوه' : 'View coffee image'}>
              <img src={galleryImage1} alt={rtl ? 'قهوه و نوشیدنی' : 'Coffee and drinks'} loading="lazy"/>
              <span className="hv-gallery-tile-caption">{rtl ? 'قهوه و مکث' : 'COFFEE & PAUSE'}</span>
            </button>
            <button type="button" className="hv-story-gallery-small" onClick={() => openGallery(2)} aria-label={rtl ? 'نمایش تصویر گالری' : 'View gallery image'}>
              <img src={galleryImage2} alt={rtl ? 'فضای گالری' : 'Gallery space'} loading="lazy"/>
              <span className="hv-gallery-tile-caption">{rtl ? 'هنر در جزئیات' : 'ART IN DETAILS'}</span>
            </button>
          </div>
        </div>}
        {home.showIntro && <div className="hv-story-copy" data-reveal>
          <div className="hv-label">{rtl ? 'فراتر از یک کافه' : 'MORE THAN A CAFÉ'}</div>
          <h2>{rtl ? <>برای طعم،<br/><em>هنر و زندگی.</em></> : <>A place for<br/><em>taste & living.</em></>}</h2>
          <p>{textByLang(home.introTextFa, home.introTextEn, language) || (rtl ? 'جایی برای مکث میان روزمرگی؛ برای قهوه‌ای خوب و لحظه‌ای تازه.' : 'A pause in the everyday. Good coffee, art and a fresh moment.')}</p>
          <button type="button" className="hv-inline-link" onClick={() => openGallery(2)}>{rtl ? 'دیدن گالری حیاط' : 'View the gallery'}</button>
        </div>}
      </div>
    </section>}

    {home.showMenuFeature && <section className="hv-menu-section" id="hv-menu">
      <div className="hv-menu-grid-bg" aria-hidden="true">{Array.from({ length: 60 }, (_, index) => <i key={index} className={(index % 11 === 3 || index % 13 === 5 || index % 17 === 9) ? 'is-highlighted' : ''} style={{ '--grid-delay': `${(index * 0.73) % 17}s` } as CSSProperties}/>)}</div>
      <div className="hv-menu-heading" data-reveal>
        <div className="hv-label">03 — {textByLang(home.featureEyebrowFa, home.featureEyebrowEn, language) || (rtl ? 'منوی حیاط' : 'THE MENU')}</div>
        <h2><TextWithBreaks text={textByLang(home.featureTitleFa, home.featureTitleEn, language) || (rtl ? 'طعم‌های حیاط.' : 'The Hayat menu.')}/></h2>
        <p>{textByLang(home.featureDescriptionFa, home.featureDescriptionEn, language) || (rtl ? 'قهوه، خوراکی و انتخاب‌های روز.' : 'Coffee, bites and daily favourites.')}</p>
        <button type="button" className="hv-menu-cta" onClick={onOpenMenu}>{rtl ? 'مشاهده منو' : 'View menu'}</button>
        <span className="hv-menu-index">H / 03</span>
      </div>
      <div className="hv-menu-mosaic">
        {homeProducts.length > 0 ? homeProducts.map((product, index) => <button key={product.id} className={`hv-menu-product hv-menu-product--${index + 1}`} data-reveal style={{ '--delay': `${index * 80}ms` } as CSSProperties} onClick={onOpenMenu}>
          <img src={teaserImage(product, index)} alt={textByLang(product.name_fa, product.name_en, language)} loading="lazy"/>
          <span className="hv-product-overlay"/><span className="hv-product-name">{textByLang(product.name_fa, product.name_en, language)}</span>
          <span className="hv-product-arrow"><ArrowUpRight size={17}/></span>
        </button>) : <>
          {fallbackImages.map((src, index) => <button key={src} className={`hv-menu-product hv-menu-product--${index + 1}`} onClick={onOpenMenu}><img src={src} alt=""/><span className="hv-product-overlay"/><span className="hv-product-name">{rtl ? fallbackNamesFa[index] : fallbackNamesEn[index]}</span><span className="hv-product-arrow"><ArrowUpRight size={17}/></span></button>)}
        </>}
      </div>
    </section>}

    <footer className="hv-footer">
      <div className="hv-footer-main">
        <div className="hv-footer-brand"><img src={settings.logo_url || defaultSettings.logo_url} alt=""/><span><strong>{title}</strong><small>CAFÉ · GALLERY · COURTYARD</small></span></div>
        <p>{rtl ? 'قهوه بهانه است؛ حیاط، مقصد.' : 'Coffee is the reason. Hayat is the place.'}</p>
        <div className="hv-footer-links"><button onClick={() => scrollTo('home-top')}>{rtl ? 'خانه' : 'Home'}</button>{home.showGallery && <button onClick={() => scrollTo('hv-gallery')}>{rtl ? 'گالری' : 'Gallery'}</button>}<button onClick={onOpenMenu}>{rtl ? 'منو' : 'Menu'}</button></div>
      </div>
      <div className="hv-footer-bottom"><span>© {new Date().getFullYear()} HAYAT GALLERY CAFÉ</span><span>{rtl ? 'با عشق، برای لحظه‌های خوب.' : 'MADE FOR GOOD MOMENTS.'}</span><button onClick={() => scrollTo('home-top')}>{rtl ? 'بازگشت به بالا' : 'BACK TO TOP'} ↑</button></div>
    </footer>

    <nav className="hv-mobile-dock" aria-label={rtl ? 'ناوبری سریع' : 'Quick navigation'}>
      <button onClick={() => scrollTo('home-top')}><Home size={17}/><span>{rtl ? 'خانه' : 'Home'}</span></button>
      {home.showGallery && <button onClick={() => scrollTo('hv-gallery')}><Images size={17}/><span>{rtl ? 'گالری' : 'Gallery'}</span></button>}
      <button className="is-menu" onClick={onOpenMenu}><Coffee size={18}/><span>{rtl ? 'منو' : 'Menu'}</span></button>
    </nav>

    {galleryIndex !== null && <div className="hv-lightbox" role="dialog" aria-modal="true" aria-label={rtl ? 'گالری تصاویر حیاط' : 'Hayat photo gallery'} onClick={(event) => { if (event.target === event.currentTarget) setGalleryIndex(null) }} onTouchStart={(event) => setGalleryTouchStartX(event.changedTouches[0]?.clientX ?? null)} onTouchEnd={(event) => handleGalleryTouchEnd(event.changedTouches[0]?.clientX ?? galleryTouchStartX ?? 0)}>
      <button type="button" className="hv-lightbox-close" onClick={() => setGalleryIndex(null)} aria-label={rtl ? 'بستن گالری' : 'Close gallery'}><X size={20}/></button>
      <button type="button" className="hv-lightbox-nav hv-lightbox-prev" onClick={() => moveGallery(-1)} aria-label={rtl ? 'تصویر قبلی' : 'Previous image'}><ChevronLeft size={25}/></button>
      <figure className="hv-lightbox-figure"><img src={galleryItems[galleryIndex].src} alt={rtl ? galleryItems[galleryIndex].altFa : galleryItems[galleryIndex].altEn}/><figcaption>{rtl ? galleryItems[galleryIndex].altFa : galleryItems[galleryIndex].altEn}<span>{String(galleryIndex + 1).padStart(2, '0')} / {String(galleryItems.length).padStart(2, '0')}</span></figcaption></figure>
      <button type="button" className="hv-lightbox-nav hv-lightbox-next" onClick={() => moveGallery(1)} aria-label={rtl ? 'تصویر بعدی' : 'Next image'}><ChevronRight size={25}/></button>
      <div className="hv-lightbox-thumbs">{galleryItems.map((item, index) => <button type="button" key={item.src} className={index === galleryIndex ? 'active' : ''} onClick={() => setGalleryIndex(index)} aria-label={`${rtl ? 'تصویر' : 'Image'} ${index + 1}`}><img src={item.src} alt=""/></button>)}</div>
    </div>}
  </main>
}


function PublicMenu({ snapshot, language, setLanguage, selectedCategory, setSelectedCategory, onOpenAdmin, onOpenHome, preview, onExitPreview, selectedProduct, setSelectedProduct, notice }: {
  snapshot: MenuSnapshot | null; language: Language; setLanguage: (v: Language) => void;
  selectedCategory: string; setSelectedCategory: (v: string) => void; onOpenAdmin: () => void; onOpenHome: () => void; preview: boolean;
  onExitPreview: () => void; selectedProduct: Product | null; setSelectedProduct: (v: Product | null) => void;
  notice: { type: 'success' | 'error' | 'info'; text: string } | null;
}) {
  const rtl = language === 'fa'
  const settings = mergeMenuSettings(snapshot?.settings || defaultSettings)
  const design = mergeDesign(settings.design)
  const { theme, toggle: toggleTheme } = usePublicTheme(design)
  usePageCanvas(design, theme)
  const categories = (snapshot?.categories || []).filter((category) => category.is_active).sort((a, b) => a.sort_order - b.sort_order)
  const products = (snapshot?.products || []).filter((product) => product.is_active)
  const filteredProducts = useMemo(() => products.filter((product) => selectedCategory === 'all' || product.category_id === selectedCategory), [products, selectedCategory])
  const displayTitle = textByLang(settings.cafe_name_fa, settings.cafe_name_en, language) || (language === 'fa' ? 'نام کافه' : 'CAFE NAME')
  const displayTagline = textByLang(settings.tagline_fa, settings.tagline_en, language)
  useScrollReveal('.public-shell', `${selectedCategory}:${filteredProducts.map((product) => product.id).join(',')}`)

  const pickCategory = (id: string) => {
    setSelectedCategory(id)
    const element = document.getElementById('menu-products')
    const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false
    element?.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'start' })
  }

  return <main className={`public-shell menu-v2 ${rtl ? 'rtl' : 'ltr'} theme-${theme} layout-${design.layout.menuLayout} card-${design.layout.productCardStyle}`} dir={rtl ? 'rtl' : 'ltr'} style={getDesignStyle(settings, theme)}>
    {getFontFaceCss(settings) && <style>{getFontFaceCss(settings)}</style>}
    {preview && <div className="preview-bar"><Eye size={15}/><span>{rtl ? 'پیش‌نمایش تغییرات منتشرنشده' : 'Unpublished draft preview'}</span><button onClick={onExitPreview}>{rtl ? 'بازگشت به مدیریت' : 'Back to admin'} <X size={14}/></button></div>}
    {notice && !preview && <div className={`toast toast-${notice.type}`}><span>{notice.text}</span></div>}
    <header className="menu-header" data-reveal="fade">
      <div className="brand-lockup">
        {settings.logo_url ? <img className="brand-logo" src={settings.logo_url} alt="Cafe logo"/> : <div className="brand-monogram"><Coffee size={21}/></div>}
        <div>
          <div className="brand-name">{displayTitle}</div>
          {displayTagline && <div className="brand-tagline">{displayTagline}</div>}
        </div>
      </div>
      <div className="menu-header-actions">
        <button type="button" className="menu-home-link" aria-label={rtl ? 'خانه' : 'Home'} onClick={onOpenHome}><Home size={15}/><span>{rtl ? 'خانه' : 'Home'}</span></button>
        <div className="language-switch" aria-label="Language selector">
          <button className={language === 'fa' ? 'selected' : ''} onClick={() => setLanguage('fa')}>فا</button>
          <span/>
          <button className={language === 'en' ? 'selected' : ''} onClick={() => setLanguage('en')}>EN</button>
        </div>
        <ThemeButton theme={theme} onToggle={toggleTheme} enabled={design.allowThemeToggle} language={language}/>
        <button className="admin-link" onClick={onOpenAdmin} title={rtl ? 'مدیریت' : 'Admin'}><Settings size={17}/></button>
      </div>
    </header>

    <section className="menu-intro">
      <div className="menu-intro-layout">
        <div className="menu-intro-grid" data-reveal="fade">
          <div className="menu-intro-cells" aria-hidden="true">
            {Array.from({ length: 48 }, (_, index) => <i key={index} className={[2, 6, 9, 14, 18, 25, 31, 38, 44].includes(index) ? 'is-highlighted' : ''} style={{ '--cell-delay': `${(index * 0.37) % 8}s` } as CSSProperties}/>)}
          </div>
          <div className="intro-index">MENU<br/><strong>01 — {String(categories.length).padStart(2, '0')}</strong></div>
        </div>
        <div className="menu-intro-content" data-reveal>
          <div className="eyebrow">{rtl ? 'منوی کافه' : 'THE MENU'}</div>
          <div className="intro-row">
            <div>
              <h1>{rtl ? 'منوی ما' : 'Our Menu'}<span className="period">.</span></h1>
              <p>{rtl ? 'انتخابی از طعم‌ها و نوشیدنی‌های کافه.' : 'A considered selection of coffee, food and more.'}</p>
            </div>
          </div>
          {settings.address_fa || settings.address_en ? <div className="menu-address">{textByLang(settings.address_fa, settings.address_en, language)}</div> : null}
        </div>
      </div>
    </section>

    <section className="category-section menu-category-nav" data-reveal aria-label="Menu categories">
      <div className="category-section-heading"><span>{rtl ? 'دسته‌بندی‌ها' : 'CATEGORIES'}</span><span>{rtl ? 'برای کشف، اسکرول کن' : 'SCROLL TO EXPLORE'} · {String(categories.length).padStart(2, '0')}</span></div>
      <div className="category-strip" role="group" aria-label={rtl ? 'انتخاب دسته‌بندی منو' : 'Choose a menu category'}>
        <button type="button" aria-pressed={selectedCategory === 'all'} className={`category-chip ${selectedCategory === 'all' ? 'active' : ''}`} onClick={() => pickCategory('all')}>
          <span className="category-symbol"><CategoryIcon name="all"/></span><span>{rtl ? 'همه منو' : 'All menu'}</span>
        </button>
        {categories.map((category) => <button type="button" aria-pressed={selectedCategory === category.id} key={category.id} className={`category-chip ${selectedCategory === category.id ? 'active' : ''}`} onClick={() => pickCategory(category.id)}>
          <span className="category-symbol"><CategoryIcon name={`${category.name_fa} ${category.name_en}`} /></span><span>{textByLang(category.name_fa, category.name_en, language)}</span>
        </button>)}
      </div>
    </section>

    <section id="menu-products" className="products-section">
      <div className="section-heading" data-reveal>
        <div>
          <div className="eyebrow">{rtl ? 'از انتخاب‌های حیاط' : 'FROM HAYAT’S SELECTION'}</div>
          <h2>{selectedCategory === 'all' ? (rtl ? 'تمام محصولات' : 'All items') : textByLang(categories.find((c) => c.id === selectedCategory)?.name_fa, categories.find((c) => c.id === selectedCategory)?.name_en, language)}<span className="period">.</span></h2>
        </div>
        <div className="result-count">{String(filteredProducts.length).padStart(2, '0')} {rtl ? 'محصول' : 'ITEMS'}</div>
      </div>
      {!snapshot ? <div className="empty-state"><CircleAlert size={25}/><h3>{rtl ? 'منو هنوز منتشر نشده است' : 'The menu is not published yet'}</h3><p>{rtl ? 'پس از تکمیل اطلاعات، از پنل مدیریت منو را منتشر کن.' : 'Complete the menu and publish it from the admin panel.'}</p></div> : filteredProducts.length === 0 ? <div className="empty-state"><Coffee size={25}/><h3>{rtl ? 'هنوز محصولی در این دسته نیست' : 'No items in this category yet'}</h3><p>{rtl ? 'برای این دسته هنوز محصولی در منو ثبت نشده است.' : 'There are no published items in this category yet.'}</p><button className="text-button" onClick={() => setSelectedCategory('all')}>{rtl ? 'نمایش همه منو' : 'Show all menu'}</button></div> : <div className={`product-grid menu-product-grid ${filteredProducts.length >= 4 ? 'has-feature' : ''}`}>
        {filteredProducts.map((product, index) => <button className={`product-card menu-product-card ${!product.is_available ? 'unavailable' : ''}`} data-slot={index} data-reveal style={{ '--reveal-delay': `${Math.min(index, 8) * 45}ms` } as CSSProperties} key={product.id} onClick={() => setSelectedProduct(product)}>
          <div className="product-image-wrap">
            {product.image_url ? <img src={product.image_url} alt={textByLang(product.name_fa, product.name_en, language)} loading="lazy"/> : <img src={defaultProductImage(product)} alt={textByLang(product.name_fa, product.name_en, language)} loading="lazy"/>}
            {product.is_featured && <span className="featured-mark">{rtl ? 'پیشنهاد کافه' : 'HOUSE PICK'}</span>}
            {!product.is_available && <span className="unavailable-mark">{rtl ? 'ناموجود' : 'SOLD OUT'}</span>}
          </div>
          <div className="product-card-copy">
            <div className="product-card-top"><h3>{textByLang(product.name_fa, product.name_en, language)}</h3><span className="product-arrow">↗</span></div>
            <p>{textByLang(product.description_fa, product.description_en, language)}</p>
            <div className="product-price">{settings.show_prices && (product.variants?.length ? (rtl ? 'از ' : 'From ') + money(Math.min(...product.variants.map((v) => v.price)), settings.currency, language) : product.price !== null ? money(product.price, settings.currency, language) : '')}</div>
          </div>
        </button>)}
      </div>}
    </section>

    <footer className="menu-footer" data-reveal><div className="footer-rule"/><div className="footer-inner"><span>{displayTitle}</span><span>{rtl ? 'با عشق آماده شده' : 'MADE WITH CARE'}</span><span>© {new Date().getFullYear()}</span></div></footer>

    {selectedProduct && <ProductDetailModal product={selectedProduct} settings={settings} language={language} onClose={() => setSelectedProduct(null)}/>}
  </main>
}

function CategoryIcon({ name }: { name: string }) {
  const value = name.toLocaleLowerCase()
  if (/cold|سرد|آیس|یخ/.test(value)) return <GlassWater strokeWidth={1.6}/>
  if (/breakfast|صبحانه|croissant|نان/.test(value)) return <Croissant strokeWidth={1.6}/>
  if (/dessert|cake|sweet|کیک|شیرین|دسر|کوکی/.test(value)) return <CakeSlice strokeWidth={1.6}/>
  if (/salad|غذا|سالاد/.test(value)) return <Salad strokeWidth={1.6}/>
  if (/tea|چای|دمنوش/.test(value)) return <CupSoda strokeWidth={1.6}/>
  if (/all|همه/.test(value)) return <Utensils strokeWidth={1.6}/>
  return <Coffee strokeWidth={1.6}/>
}

function defaultProductImage(product: Product) {
  const key = `${product.name_fa || ''} ${product.name_en || ''} ${product.category_id || ''}`.toLocaleLowerCase()
  if (/dessert|cake|sweet|کیک|شیرین|دسر|کوکی/.test(key)) return '/brand/editorial/cheesecake.webp'
  if (/cold|iced|سرد|آیس|یخ/.test(key)) return '/brand/editorial/iced-latte.webp'
  if (/breakfast|صبحانه|croissant|نان/.test(key)) return '/brand/editorial/breakfast.webp'
  return '/brand/editorial/espresso.webp'
}

function ProductArtwork({ product, language, large = false }: { product: Product; language: Language; large?: boolean }) {
  const category = product.category_id || ''
  const combined = `${category} ${product.name_fa} ${product.name_en}`.toLowerCase()
  const kind = /dessert|cake|sweet|کیک|شیرین|دسر|کوکی/.test(combined) ? 'dessert'
    : /cold|iced|سرد|آیس|یخ/.test(combined) ? 'cold'
    : /breakfast|صبحانه|croissant|نان/.test(combined) ? 'breakfast'
    : /tea|چای|دمنوش/.test(combined) ? 'tea' : 'coffee'
  const label = textByLang(product.name_fa, product.name_en, language)
  return <div className={`product-placeholder product-art-${kind} ${large ? 'large' : ''}`} aria-label={label}>
    <div className="product-art-grid"><i/><i/><i/><i/></div>
    <svg viewBox="0 0 100 82" role="img" aria-label={label} fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round">
      {kind === 'coffee' && <><path d="M23 27h48l-5 36H28z"/><path d="M71 34h9a9 9 0 010 18h-12"/><path d="M19 69h62"/><path d="M40 17c-6-7 6-7 0-14M55 17c-6-7 6-7 0-14"/></>}
      {kind === 'cold' && <><path d="M31 17h37l-6 55H37z"/><path d="M48 18l12-12M47 36l8 9M58 48l-7 8M29 73h43"/><path d="M38 27h24"/></>}
      {kind === 'dessert' && <><path d="M19 60l30-39 33 39z"/><path d="M27 50h47M36 40h35"/><path d="M49 21c-6-8 7-11 12-3"/><path d="M18 68h66"/></>}
      {kind === 'breakfast' && <><path d="M17 57c5-23 23-39 43-38 17 1 25 15 23 30-2 16-18 25-35 24-16-1-26-6-31-16z"/><path d="M36 35l8 30M50 25l8 40M64 31l6 30"/></>}
      {kind === 'tea' && <><path d="M21 31h52l-5 34H27z"/><path d="M73 36h7a8 8 0 010 16h-9"/><path d="M19 70h58"/><path d="M42 20c-5-7 6-8 1-14M55 20c-4-7 6-8 1-14"/><path d="M39 44h19"/></>}
    </svg>
  </div>
}

function ProductDetailModal({ product, settings, language, onClose }: { product: Product; settings: MenuSettings; language: Language; onClose: () => void }) {
  const rtl = language === 'fa'
  useEffect(() => {
    const close = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose() }
    window.addEventListener('keydown', close)
    return () => window.removeEventListener('keydown', close)
  }, [onClose])
  return <div className="modal-backdrop" onMouseDown={(e) => { if (e.target === e.currentTarget) onClose() }}>
    <div className="product-detail-modal" dir={rtl ? 'rtl' : 'ltr'}>
      <button className="modal-close" onClick={onClose}><X size={18}/></button>
      <div className="detail-image">{product.image_url ? <img src={product.image_url} alt=""/> : <img src={defaultProductImage(product)} alt={textByLang(product.name_fa, product.name_en, language)}/>}</div>
      <div className="detail-copy">
        <div className="eyebrow">{product.is_available ? (rtl ? 'در منو' : 'ON THE MENU') : (rtl ? 'در حال حاضر ناموجود' : 'CURRENTLY UNAVAILABLE')}</div>
        <h2>{textByLang(product.name_fa, product.name_en, language)}</h2>
        <p>{textByLang(product.description_fa, product.description_en, language)}</p>
        {product.variants?.length ? <div className="variant-list">{product.variants.map((variant, index) => <div className="variant-row" key={`${variant.name_en}-${index}`}><span>{textByLang(variant.name_fa, variant.name_en, language)}</span><strong>{money(variant.price, settings.currency, language)}</strong></div>)}</div> : settings.show_prices && product.price !== null && <div className="detail-price">{money(product.price, settings.currency, language)}</div>}
      </div>
    </div>
  </div>
}

type AdminProps = {
  categories: Category[]; products: Product[]; settings: MenuSettings; settingsDraft: MenuSettings; setSettingsDraft: (v: MenuSettings) => void; revisions: Revision[];
  activeTab: 'overview' | 'products' | 'categories' | 'design' | 'settings' | 'history';
  setActiveTab: (v: AdminProps['activeTab']) => void; onOpenMenu: () => void; onOpenHome: () => void; onPreview: (draftSettings?: MenuSettings) => void;
  onPublish: () => void; publishBusy: boolean; isDemo: boolean; onAddProduct: () => void;
  onEditProduct: (v: Product | null) => void; editingProduct: Product | null; onMoveProduct: (product: Product, direction: -1 | 1) => void; onMoveCategory: (category: Category, direction: -1 | 1) => void; onRestoreRevision: (revision: Revision) => void; onDeleteProduct: (id: string) => void; onSaveProduct: (v: Product) => Promise<boolean>;
  onAddCategory: () => void; onEditCategory: (v: Category | null) => void; editingCategory: Category | null; onDeleteCategory: (id: string) => void;
  onSaveCategory: (v: Category) => Promise<boolean>; onSaveSettings: (v: MenuSettings) => Promise<boolean>;
  query: string; setQuery: (v: string) => void; categoryFilter: string; setCategoryFilter: (v: string) => void;
  bulkPercent: string; setBulkPercent: (v: string) => void; showBulk: boolean; setShowBulk: (v: boolean) => void;
  onBulkAdjust: () => void; onExport: () => void; onImport: (e: ChangeEvent<HTMLInputElement>) => void;
  importBusy: boolean; onSignOut: () => void; uploadImage: (file: File) => Promise<string>; uploadVideo: (file: File) => Promise<string>; uploadFont: (file: File) => Promise<string>;
  notice: { type: 'success' | 'error' | 'info'; text: string } | null; onDismissNotice: () => void;
}

function AdminScreen(props: AdminProps) {
  const {
    categories, products, settings, settingsDraft, setSettingsDraft, revisions, activeTab, setActiveTab, onOpenMenu, onOpenHome, onPreview, onPublish,
    publishBusy, isDemo, onAddProduct, onEditProduct, onDeleteProduct, onAddCategory, onEditCategory, onMoveCategory, onRestoreRevision,
    onDeleteCategory, onSaveSettings, query, setQuery, categoryFilter, setCategoryFilter, bulkPercent,
    setBulkPercent, showBulk, setShowBulk, onBulkAdjust, onExport, onImport, importBusy, onSignOut,
    notice, onDismissNotice,
  } = props
  const [categoryBusyId, setCategoryBusyId] = useState('')

  const visibleProducts = products.filter((product) => {
    const matchesCategory = categoryFilter === 'all' || product.category_id === categoryFilter
    const q = query.trim().toLocaleLowerCase()
    const matchesQuery = !q || [product.name_fa, product.name_en, product.description_fa, product.description_en]
      .some((value) => (value || '').toLocaleLowerCase().includes(q))
    return matchesCategory && matchesQuery
  }).sort((a, b) => a.sort_order - b.sort_order)
  const titleMap = {
    overview: ['نمای کلی', 'OVERVIEW'], products: ['مدیریت محصولات', 'PRODUCTS'],
    categories: ['دسته‌بندی‌ها', 'CATEGORIES'], design: ['طراحی و ظاهر سایت', 'DESIGN STUDIO'], settings: ['تنظیمات کافه', 'SETTINGS'], history: ['تاریخچه انتشار', 'PUBLISH HISTORY'],
  } as const
  const nav = [
    { id: 'overview' as const, label: 'داشبورد', icon: LayoutDashboard },
    { id: 'products' as const, label: 'محصولات', icon: Package },
    { id: 'categories' as const, label: 'دسته‌بندی‌ها', icon: Tag },
    { id: 'design' as const, label: 'طراحی و ظاهر', icon: Paintbrush },
    { id: 'settings' as const, label: 'تنظیمات', icon: Settings },
    { id: 'history' as const, label: 'تاریخچه', icon: History },
  ]

  const moveCategory = (item: Category, direction: -1 | 1) => onMoveCategory(item, direction)

  const updateCategoryVisibility = (item: Category) => props.onSaveCategory({ ...item, is_active: !item.is_active })

  return <div className="admin-shell" dir="rtl">
    {notice && <div className={`toast admin-toast toast-${notice.type}`}><span>{notice.text}</span><button onClick={onDismissNotice}><X size={14}/></button></div>}
    <aside className="admin-sidebar">
      <div className="admin-brand"><div className="admin-brand-icon"><img src={settings.logo_url || defaultSettings.logo_url} alt=""/></div><div><strong>حیاط حیات</strong><small>HAYAT CONTROL PANEL</small></div></div>
      <div className="sidebar-label">فضای کاری</div>
      <nav className="admin-nav">
        {nav.map((item) => <button key={item.id} title={item.label} className={activeTab === item.id ? 'active' : ''} onClick={() => setActiveTab(item.id)}><item.icon size={17}/><span>{item.label}</span>{activeTab === item.id && <i/>}</button>)}
      </nav>
      <div className="sidebar-bottom">
        <div className="sidebar-status"><span className="status-dot"/><div><strong>{isDemo ? 'حالت آزمایشی' : 'اتصال ابری'}</strong><small>{isDemo ? 'ذخیره در همین مرورگر' : 'Supabase connected'}</small></div></div>
        <button className="sidebar-back" onClick={onOpenHome}><ExternalLink size={16}/> مشاهده صفحه اصلی</button>
        <button className="sidebar-back" onClick={onOpenMenu}><Coffee size={16}/> مشاهده منو</button>
        <button className="sidebar-back" onClick={onSignOut}><LogOut size={16}/> خروج از پنل</button>
      </div>
    </aside>

    <main className="admin-main">
      <header className="admin-topbar">
        <div className="admin-breadcrumb"><span>پنل مدیریت</span><ChevronLeft size={14}/><strong>{titleMap[activeTab][0]}</strong></div>
        <div className="admin-top-actions">
          {isDemo && <span className="demo-chip"><span/> DEMO MODE</span>}
          <button className="btn btn-light btn-small" onClick={() => onPreview(settingsDraft)}><Eye size={15}/> پیش‌نمایش</button>
          <button className="icon-button top-logout" onClick={onSignOut} title="خروج از پنل"><LogOut size={15}/></button>
          <button className="btn btn-dark btn-small" onClick={onPublish} disabled={publishBusy}>{publishBusy ? <span className="spinner small"/> : <Upload size={15}/>} انتشار منو</button>
        </div>
      </header>

      <div className="admin-content">
        <div className="page-title-row"><div><div className="eyebrow">{titleMap[activeTab][1]}</div><h1>{titleMap[activeTab][0]}</h1></div><div className="page-date"><Clock3 size={14}/> {new Intl.DateTimeFormat('fa-IR', { dateStyle: 'medium' }).format(new Date())}</div></div>

        {isDemo && <div className="demo-banner"><Sparkles size={17}/><div><strong>نسخه نمایشی فعال است</strong><span>تغییرات فعلاً فقط در همین مرورگر ذخیره می‌شوند. برای استفاده واقعی، پروژه را به Supabase متصل کن.</span></div></div>}

        {activeTab === 'overview' && <>
          <div className="stats-grid">
            <StatCard label="کل محصولات" value={products.length} icon={<Package size={18}/>} note="همه آیتم‌های ثبت‌شده"/>
            <StatCard label="دسته‌بندی‌ها" value={categories.length} icon={<Tag size={18}/>} note="گروه‌های منو"/>
            <StatCard label="محصولات فعال" value={products.filter((p) => p.is_active && p.is_available).length} icon={<CheckCircle2 size={18}/>} note="قابل نمایش و موجود"/>
            <StatCard label="ناموجود / مخفی" value={products.filter((p) => !p.is_available || !p.is_active).length} icon={<CircleAlert size={18}/>} note="نیازمند بررسی"/>
          </div>
          <div className="dashboard-grid">
            <section className="panel-card recent-panel">
              <div className="panel-heading"><div><h2>محصولات اخیر</h2><p>آخرین آیتم‌های منوی شما</p></div><button className="text-button" onClick={() => setActiveTab('products')}>همه محصولات <ArrowLeft size={14}/></button></div>
              {products.slice(0, 5).map((product) => <div className="recent-row" key={product.id}><div className="recent-thumb">{product.image_url ? <img src={product.image_url} alt=""/> : <Coffee size={17}/>}</div><div className="recent-name"><strong>{product.name_fa || product.name_en || 'بدون نام'}</strong><small>{categories.find((c) => c.id === product.category_id)?.name_fa || 'بدون دسته'}</small></div><div className="recent-price">{money(product.price, settings.currency, 'fa')}</div><span className={`mini-status ${product.is_active && product.is_available ? 'on' : 'off'}`}>{product.is_active && product.is_available ? 'فعال' : 'غیرفعال'}</span></div>)}
              {products.length === 0 && <div className="empty-inline">هنوز محصولی اضافه نشده است.</div>}
            </section>
            <section className="panel-card quick-panel">
              <div className="panel-heading"><div><h2>دسترسی سریع</h2><p>کارهای پرکاربرد</p></div><MoreHorizontal size={19}/></div>
              <button className="quick-action" onClick={onAddProduct}><span className="quick-icon"><Plus size={18}/></span><span><strong>افزودن محصول جدید</strong><small>ثبت نام، قیمت و تصویر محصول</small></span><ChevronLeft size={16}/></button>
              <button className="quick-action" onClick={onAddCategory}><span className="quick-icon"><Tag size={18}/></span><span><strong>ساخت دسته‌بندی</strong><small>ایجاد گروه جدید برای منو</small></span><ChevronLeft size={16}/></button>
              <button className="quick-action" onClick={() => setActiveTab('settings')}><span className="quick-icon"><Settings size={18}/></span><span><strong>تنظیمات کافه</strong><small>نام، زبان و واحد پول</small></span><ChevronLeft size={16}/></button>
              <button className="quick-action" onClick={onExport}><span className="quick-icon"><Download size={18}/></span><span><strong>پشتیبان‌گیری</strong><small>دریافت فایل JSON از منو</small></span><ChevronLeft size={16}/></button>
            </section>
          </div>
          <section className="panel-card publish-card"><div className="publish-icon"><Upload size={20}/></div><div className="publish-copy"><strong>تغییراتت آماده انتشار است؟</strong><p>اطلاعات جدید را بررسی کن و با یک کلیک به مشتری‌ها نمایش بده.</p></div><button className="btn btn-dark" onClick={onPublish} disabled={publishBusy}>{publishBusy ? 'در حال انتشار...' : 'انتشار منو'} <ArrowLeft size={15}/></button></section>
        </>}

        {activeTab === 'products' && <>
          <div className="toolbar-row"><div className="toolbar-search"><Search size={16}/><input value={query} onChange={(e) => setQuery(e.target.value)} placeholder="جست‌وجوی نام یا توضیحات محصول..."/></div><select className="select-control" value={categoryFilter} onChange={(e) => setCategoryFilter(e.target.value)}><option value="all">همه دسته‌بندی‌ها</option>{categories.map((category) => <option value={category.id} key={category.id}>{category.name_fa || category.name_en}</option>)}</select><button className="btn btn-light" onClick={() => setShowBulk(!showBulk)}><SlidersHorizontal size={15}/> تغییر گروهی قیمت</button><button className="btn btn-dark" onClick={onAddProduct}><Plus size={16}/> محصول جدید</button></div>
          {showBulk && <div className="bulk-panel"><div><strong>تغییر گروهی قیمت‌ها</strong><small>درصد مثبت برای افزایش و درصد منفی برای کاهش</small></div><div className="bulk-controls"><input type="number" value={bulkPercent} onChange={(e) => setBulkPercent(e.target.value)} placeholder="مثلاً ۱۰ یا ۵-"/><span>٪</span><button className="btn btn-dark btn-small" onClick={onBulkAdjust}>اعمال روی همه محصولات</button></div></div>}
          <section className="panel-card table-panel"><div className="table-panel-heading"><div><h2>فهرست محصولات</h2><p>{visibleProducts.length} محصول از {products.length} محصول</p></div><div className="table-tools"><label className="upload-json"><Upload size={14}/>{importBusy ? 'در حال ورود...' : 'ورود از فایل'}<input type="file" accept="application/json,.json" onChange={onImport} disabled={importBusy}/></label><button className="icon-button" onClick={onExport} title="خروجی JSON"><Download size={16}/></button></div></div>
            <div className="table-wrap"><table className="admin-table"><thead><tr><th>محصول</th><th>دسته‌بندی</th><th>قیمت</th><th>وضعیت</th><th>ترتیب</th><th>عملیات</th></tr></thead><tbody>
              {visibleProducts.map((product) => <tr key={product.id}><td><div className="table-product"><div className="table-thumb">{product.image_url ? <img src={product.image_url} alt=""/> : <Coffee size={17}/>}</div><div><strong>{product.name_fa || '—'}</strong><small>{product.name_en || 'No English name'}</small></div></div></td><td>{categories.find((c) => c.id === product.category_id)?.name_fa || '—'}</td><td className="price-cell">{money(product.price, settings.currency, 'fa')}</td><td><span className={`status-pill ${product.is_active && product.is_available ? 'active' : 'inactive'}`}><i/>{product.is_active ? (product.is_available ? 'فعال' : 'ناموجود') : 'مخفی'}</span></td><td><div className="order-actions"><button onClick={() => props.onMoveProduct?.(product, -1)} title="بالا" disabled={!props.onMoveProduct}><ArrowUp size={13}/></button><button onClick={() => props.onMoveProduct?.(product, 1)} title="پایین" disabled={!props.onMoveProduct}><ArrowDown size={13}/></button></div></td><td><div className="row-actions"><button className="icon-button" onClick={() => onEditProduct(product)} title="ویرایش"><Pencil size={15}/></button><button className="icon-button danger" onClick={() => onDeleteProduct(product.id)} title="حذف"><Trash2 size={15}/></button></div></td></tr>)}
            </tbody></table></div>
            {visibleProducts.length === 0 && <div className="empty-inline">محصولی با این مشخصات پیدا نشد.</div>}
          </section>
        </>}

        {activeTab === 'categories' && <>
          <div className="toolbar-row categories-toolbar"><div className="toolbar-note">دسته‌بندی‌ها ترتیب نمایش محصولات در منوی عمومی را مشخص می‌کنند.</div><button className="btn btn-dark" onClick={onAddCategory}><Plus size={16}/> دسته‌بندی جدید</button></div>
          <div className="category-admin-grid">{[...categories].sort((a, b) => a.sort_order - b.sort_order).map((category, index) => <section className="category-admin-card" key={category.id}>
            <div className="category-admin-art">{category.image_url ? <img src={category.image_url} alt=""/> : <span>{['◉','◌','◒','✳','⌁'][index % 5]}</span>}<small>{String(index + 1).padStart(2, '0')}</small></div>
            <div className="category-admin-copy"><div><strong>{category.name_fa || 'بدون نام'}</strong><small>{category.name_en || 'No English name'}</small></div><span className={`mini-status ${category.is_active ? 'on' : 'off'}`}>{category.is_active ? 'فعال' : 'مخفی'}</span></div>
            <div className="category-admin-meta"><span>{products.filter((p) => p.category_id === category.id).length} محصول</span><div className="row-actions"><button className="icon-button" onClick={() => moveCategory(category, -1)} disabled={index === 0 || categoryBusyId === category.id}><ArrowUp size={14}/></button><button className="icon-button" onClick={() => moveCategory(category, 1)} disabled={index === categories.length - 1 || categoryBusyId === category.id}><ArrowDown size={14}/></button><button className="icon-button" onClick={() => updateCategoryVisibility(category)} title="تغییر وضعیت"><Power size={14}/></button><button className="icon-button" onClick={() => onEditCategory(category)} title="ویرایش"><Pencil size={14}/></button><button className="icon-button danger" onClick={() => onDeleteCategory(category.id)} title="حذف"><Trash2 size={14}/></button></div></div>
          </section>)}</div>
          {categories.length === 0 && <div className="empty-state compact"><Tag/><h3>هنوز دسته‌بندی ندارید</h3><button className="btn btn-dark" onClick={onAddCategory}><Plus size={15}/> ساخت دسته‌بندی</button></div>}
        </>}

        {activeTab === 'design' && <DesignPanel settings={settingsDraft} setSettings={setSettingsDraft} onSave={() => onSaveSettings(settingsDraft)} onPreview={() => onPreview(settingsDraft)} uploadFont={props.uploadFont}/>}

        {activeTab === 'settings' && <SettingsPanel settings={settingsDraft} setSettings={setSettingsDraft} onSave={() => onSaveSettings(settingsDraft)} uploadImage={props.uploadImage} uploadVideo={props.uploadVideo}/ >}

        {activeTab === 'history' && <section className="panel-card history-panel"><div className="panel-heading"><div><h2>نسخه‌های منتشرشده</h2><p>تاریخچه انتشار منو برای بررسی تغییرات</p></div><History size={19}/></div>{revisions.length === 0 ? <div className="empty-inline">هنوز نسخه‌ای منتشر نشده است.</div> : <div className="history-list">{revisions.map((revision, index) => <div className="history-item" key={revision.id}><div className="history-marker">{index === 0 ? <Check size={15}/> : <Clock3 size={15}/>}</div><div className="history-details"><strong>نسخه {revision.version}</strong><span>{revision.summary || 'انتشار منو'}</span><small>{new Date(revision.published_at).toLocaleString('fa-IR')}</small></div>{index === 0 && <span className="current-version">نسخه فعلی</span>}<button className="btn btn-light btn-small" onClick={() => onRestoreRevision(revision)}><RotateCcw size={13}/> بارگذاری پیش‌نویس</button></div>)}</div>}</section>}
      </div>
    </main>

    {props.editingProduct && <ProductEditor product={props.editingProduct} categories={categories} currency={settings.currency} onClose={() => props.onEditProduct(null as any)} onSave={props.onSaveProduct} uploadImage={props.uploadImage}/>}
    {props.editingCategory && <CategoryEditor category={props.editingCategory} onClose={() => props.onEditCategory(null as any)} onSave={props.onSaveCategory} uploadImage={props.uploadImage}/>}
  </div>
}

function StatCard({ label, value, icon, note }: { label: string; value: number; icon: ReactNode; note: string }) {
  return <div className="stat-card"><div className="stat-top"><span>{label}</span><i>{icon}</i></div><strong>{value.toLocaleString('fa-IR')}</strong><small>{note}</small></div>
}

function ProductEditor({ product, categories, currency, onClose, onSave, uploadImage }: {
  product: Product; categories: Category[]; currency: string; onClose: () => void;
  onSave: (v: Product) => Promise<boolean>; uploadImage: (file: File) => Promise<string>;
}) {
  const [draft, setDraft] = useState<Product>({ ...product, variants: product.variants || [] })
  const [variantsText, setVariantsText] = useState((product.variants || []).map((v) => `${v.name_fa} | ${v.name_en} | ${v.price}`).join('\n'))
  const [busy, setBusy] = useState(false)
  const [uploading, setUploading] = useState(false)
  const [error, setError] = useState('')
  const update = (key: keyof Product, value: any) => setDraft((current) => ({ ...current, [key]: value }))
  const handleImage = async (file?: File) => {
    if (!file) return
    setUploading(true); setError('')
    try { update('image_url', await uploadImage(file)) } catch (e: any) { setError(e?.message || 'بارگذاری تصویر ناموفق بود.') }
    finally { setUploading(false) }
  }
  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!draft.name_fa.trim() && !draft.name_en.trim()) { setError('حداقل یکی از نام‌های فارسی یا انگلیسی را وارد کن.'); return }
    if (!draft.category_id) { setError('یک دسته‌بندی انتخاب کن.'); return }
    const rawPrice = draft.price === null || draft.price === ('' as any) ? null : Number(draft.price)
    if (rawPrice !== null && (!Number.isFinite(rawPrice) || rawPrice < 0)) { setError('قیمت باید عدد معتبر و صفر یا بزرگ‌تر باشد.'); return }
    const variants: Variant[] = []
    for (const [index, rawLine] of variantsText.split('\n').entries()) {
      const line = rawLine.trim()
      if (!line) continue
      const parts = line.split('|').map((part) => part.trim())
      if (parts.length !== 3 || (!parts[0] && !parts[1]) || parts[2] === '') { setError(`ساختار تنوع در خط ${index + 1} معتبر نیست؛ نام فارسی | نام انگلیسی | قیمت را وارد کن.`); return }
      const variantPrice = Number(parts[2])
      if (!Number.isFinite(variantPrice) || variantPrice < 0) { setError(`قیمت تنوع در خط ${index + 1} معتبر نیست.`); return }
      variants.push({ name_fa: parts[0], name_en: parts[1], price: variantPrice })
    }
    setBusy(true); setError('')
    try {
      const ok = await onSave({ ...draft, variants, price: rawPrice })
      if (!ok) setError('ذخیره محصول انجام نشد. پیام خطا را بررسی کن.')
    } catch (error: any) {
      setError(error?.message || 'ذخیره محصول انجام نشد.')
    } finally { setBusy(false) }
  }
  return <div className="modal-backdrop" onMouseDown={(e) => { if (e.target === e.currentTarget) onClose() }}>
    <div className="editor-modal" dir="rtl">
      <div className="modal-header"><div><div className="eyebrow">PRODUCT EDITOR</div><h2>{product.name_fa ? 'ویرایش محصول' : 'افزودن محصول'}</h2></div><button className="icon-button" onClick={onClose}><X size={18}/></button></div>
      <form className="editor-form" onSubmit={submit}>
        <div className="form-two"><label>نام فارسی<input value={draft.name_fa} onChange={(e) => update('name_fa', e.target.value)} placeholder="مثلاً کاپوچینو"/></label><label>نام انگلیسی<input dir="ltr" value={draft.name_en} onChange={(e) => update('name_en', e.target.value)} placeholder="e.g. Cappuccino"/></label></div>
        <label>دسته‌بندی<select value={draft.category_id || ''} onChange={(e) => update('category_id', e.target.value || null)} required><option value="">انتخاب دسته‌بندی</option>{categories.map((category) => <option key={category.id} value={category.id}>{category.name_fa || category.name_en}</option>)}</select></label>
        <div className="form-two"><label>توضیحات فارسی<textarea value={draft.description_fa} onChange={(e) => update('description_fa', e.target.value)} placeholder="ترکیبات و توضیحات محصول..." rows={3}/></label><label>توضیحات انگلیسی<textarea dir="ltr" value={draft.description_en} onChange={(e) => update('description_en', e.target.value)} placeholder="Ingredients and description..." rows={3}/></label></div>
        <div className="form-two"><label>قیمت پایه<input type="number" min="0" step="0.01" value={draft.price ?? ''} onChange={(e) => update('price', e.target.value === '' ? null : Number(e.target.value))} placeholder="قیمت"/></label><div className="currency-hint"><span>واحد پول فعلی</span><strong>{currency || 'تعریف نشده'}</strong></div></div>
        <label>تنوع و اندازه (اختیاری)<textarea dir="auto" value={variantsText} onChange={(e) => setVariantsText(e.target.value)} rows={3} placeholder={'هر خط: نام فارسی | نام انگلیسی | قیمت\nمثلاً کوچک | Small | 85000'}/><small className="field-help">برای محصول بدون تنوع، این قسمت را خالی بگذار.</small></label>
        <div className="image-upload-block"><div className="image-upload-preview">{draft.image_url ? <img src={draft.image_url} alt="پیش‌نمایش"/> : <ImagePlus size={23}/>}</div><div><strong>تصویر محصول</strong><small>JPG، PNG یا WEBP · حداکثر ۵ مگابایت</small><label className="btn btn-light btn-small upload-trigger"><Upload size={14}/>{uploading ? 'در حال بارگذاری...' : 'انتخاب تصویر'}<input type="file" accept="image/jpeg,image/png,image/webp,image/avif" onChange={(e) => handleImage(e.target.files?.[0])} disabled={uploading}/></label></div>{draft.image_url && <button type="button" className="text-button remove-image" onClick={() => update('image_url', '')}>حذف تصویر</button>}</div>
        <div className="toggle-row"><label><input type="checkbox" checked={draft.is_active} onChange={(e) => update('is_active', e.target.checked)}/> نمایش در منو</label><label><input type="checkbox" checked={draft.is_available} onChange={(e) => update('is_available', e.target.checked)}/> موجود است</label><label><input type="checkbox" checked={draft.is_featured} onChange={(e) => update('is_featured', e.target.checked)}/> پیشنهاد کافه</label></div>
        {error && <div className="error-box">{error}</div>}
        <div className="modal-footer"><button type="button" className="btn btn-light" onClick={onClose}>انصراف</button><button type="submit" className="btn btn-dark" disabled={busy || uploading}>{busy ? 'در حال ذخیره...' : 'ذخیره محصول'} <Check size={16}/></button></div>
      </form>
    </div>
  </div>
}

function CategoryEditor({ category, onClose, onSave, uploadImage }: {
  category: Category; onClose: () => void; onSave: (v: Category) => Promise<boolean>; uploadImage: (file: File) => Promise<string>;
}) {
  const [draft, setDraft] = useState<Category>({ ...category })
  const [busy, setBusy] = useState(false)
  const [uploading, setUploading] = useState(false)
  const [error, setError] = useState('')
  const update = (key: keyof Category, value: any) => setDraft((current) => ({ ...current, [key]: value }))
  const handleImage = async (file?: File) => {
    if (!file) return
    setUploading(true); setError('')
    try { update('image_url', await uploadImage(file)) } catch (e: any) { setError(e?.message || 'بارگذاری تصویر ناموفق بود.') }
    finally { setUploading(false) }
  }
  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!draft.name_fa.trim() && !draft.name_en.trim()) { setError('حداقل یکی از نام‌های فارسی یا انگلیسی را وارد کن.'); return }
    setBusy(true); setError('')
    try {
      const ok = await onSave(draft)
      if (!ok) setError('ذخیره دسته‌بندی انجام نشد.')
    } catch (error: any) {
      setError(error?.message || 'ذخیره دسته‌بندی انجام نشد.')
    } finally { setBusy(false) }
  }
  return <div className="modal-backdrop" onMouseDown={(e) => { if (e.target === e.currentTarget) onClose() }}>
    <div className="editor-modal category-editor-modal" dir="rtl">
      <div className="modal-header"><div><div className="eyebrow">CATEGORY EDITOR</div><h2>{category.name_fa || category.name_en ? 'ویرایش دسته‌بندی' : 'دسته‌بندی جدید'}</h2></div><button className="icon-button" onClick={onClose}><X size={18}/></button></div>
      <form className="editor-form" onSubmit={submit}>
        <div className="form-two"><label>نام فارسی<input value={draft.name_fa} onChange={(e) => update('name_fa', e.target.value)} placeholder="مثلاً نوشیدنی سرد"/></label><label>نام انگلیسی<input dir="ltr" value={draft.name_en} onChange={(e) => update('name_en', e.target.value)} placeholder="e.g. Cold Drinks"/></label></div>
        <div className="image-upload-block"><div className="image-upload-preview">{draft.image_url ? <img src={draft.image_url} alt=""/> : <ImagePlus size={23}/>}</div><div><strong>تصویر دسته‌بندی (اختیاری)</strong><small>تصویر مربعی یا افقی</small><label className="btn btn-light btn-small upload-trigger"><Upload size={14}/>{uploading ? 'در حال بارگذاری...' : 'انتخاب تصویر'}<input type="file" accept="image/jpeg,image/png,image/webp,image/avif" onChange={(e) => handleImage(e.target.files?.[0])} disabled={uploading}/></label></div>{draft.image_url && <button type="button" className="text-button remove-image" onClick={() => update('image_url', '')}>حذف تصویر</button>}</div>
        <label className="checkbox-line"><input type="checkbox" checked={draft.is_active} onChange={(e) => update('is_active', e.target.checked)}/> این دسته در منوی عمومی نمایش داده شود</label>
        {error && <div className="error-box">{error}</div>}
        <div className="modal-footer"><button type="button" className="btn btn-light" onClick={onClose}>انصراف</button><button type="submit" className="btn btn-dark" disabled={busy || uploading}>{busy ? 'در حال ذخیره...' : 'ذخیره دسته‌بندی'} <Check size={16}/></button></div>
      </form>
    </div>
  </div>
}

function downloadQrSvg() {
  const svg = document.querySelector('.qr-settings svg')
  if (!svg) return
  const serializer = new XMLSerializer()
  const source = serializer.serializeToString(svg)
  const blob = new Blob([source], { type: 'image/svg+xml;charset=utf-8' })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = 'cafe-menu-qr.svg'
  link.click()
  URL.revokeObjectURL(url)
}

function DesignPanel({ settings, setSettings, onSave, onPreview, uploadFont }: {
  settings: MenuSettings
  setSettings: (value: MenuSettings) => void
  onSave: () => Promise<boolean>
  onPreview: () => void
  uploadFont: (file: File) => Promise<string>
}) {
  const design = mergeDesign(settings.design)
  const [busy, setBusy] = useState(false)
  const [fontBusy, setFontBusy] = useState<'fa' | 'en' | ''>('')
  const [error, setError] = useState('')
  const [saved, setSaved] = useState(false)
  const [previewTheme, setPreviewTheme] = useState<'light' | 'dark'>(design.defaultTheme)
  useEffect(() => setPreviewTheme(design.defaultTheme), [design.defaultTheme])

  const patchDesign = (group: 'colors' | 'fonts' | 'typography' | 'layout' | 'homepage', field: string, value: any) => {
    const current = mergeDesign(settings.design)
    const next = { ...current, [group]: { ...current[group], [field]: value } } as DesignSettings
    setSettings({ ...settings, design: next })
    setSaved(false)
  }
  const patchTop = (field: 'defaultTheme' | 'allowThemeToggle', value: any) => {
    setSettings({ ...settings, design: { ...mergeDesign(settings.design), [field]: value } })
    setSaved(false)
  }
  const save = async () => {
    setBusy(true); setError('')
    try {
      const ok = await onSave()
      if (ok) setSaved(true)
      else setError('تنظیمات ذخیره نشد. پیام خطای اتصال را بررسی کن.')
    } catch (e: any) { setError(e?.message || 'ذخیره تنظیمات انجام نشد.') }
    finally { setBusy(false) }
  }
  const reset = () => {
    if (!window.confirm('تمام تنظیمات طراحی به هویت بصری پیش‌فرض حیاط حیات برگردد؟')) return
    setSettings({ ...settings, design: defaultDesign })
    setPreviewTheme(defaultDesign.defaultTheme)
    setSaved(false)
  }
  const handleFont = async (target: 'fa' | 'en', file?: File) => {
    if (!file) return
    setFontBusy(target); setError('')
    try {
      const url = await uploadFont(file)
      patchDesign('fonts', target === 'fa' ? 'faCustomUrl' : 'enCustomUrl', url)
    } catch (e: any) { setError(e?.message || 'بارگذاری فونت انجام نشد.') }
    finally { setFontBusy('') }
  }
  const colorFields: Array<{ key: keyof DesignSettings['colors']; label: string; tone: 'light' | 'dark' }> = [
    { key: 'lightBackground', label: 'پس‌زمینه', tone: 'light' }, { key: 'lightSurface', label: 'سطح و کارت', tone: 'light' },
    { key: 'lightText', label: 'متن اصلی', tone: 'light' }, { key: 'lightMuted', label: 'متن کم‌رنگ', tone: 'light' },
    { key: 'lightAccent', label: 'رنگ تأکیدی', tone: 'light' }, { key: 'lightAccentStrong', label: 'تأکید قوی', tone: 'light' },
    { key: 'lightGrid', label: 'خطوط گرید', tone: 'light' }, { key: 'lightBorder', label: 'خطوط جداکننده', tone: 'light' },
    { key: 'lightHeroTitle', label: 'رنگ تیتر اصلی', tone: 'light' }, { key: 'lightSectionTitle', label: 'رنگ تیتر بخش‌ها', tone: 'light' },
    { key: 'lightProductName', label: 'رنگ نام محصول', tone: 'light' }, { key: 'lightProductDescription', label: 'رنگ توضیحات محصول', tone: 'light' },
    { key: 'lightPrice', label: 'رنگ قیمت', tone: 'light' }, { key: 'lightCategoryName', label: 'رنگ نام دسته', tone: 'light' },
    { key: 'lightFeatureBackground', label: 'پس‌زمینه باکس دعوت به منو', tone: 'light' }, { key: 'lightFeatureForeground', label: 'متن باکس دعوت به منو', tone: 'light' },
    { key: 'lightHeroOverlayColor', label: 'رنگ لایه روی تصویر اصلی', tone: 'light' },
    { key: 'lightHeaderBackground', label: 'پس‌زمینه هدر', tone: 'light' }, { key: 'lightHeaderForeground', label: 'متن هدر', tone: 'light' },
    { key: 'lightButtonBackground', label: 'پس‌زمینه دکمه‌ها', tone: 'light' }, { key: 'lightButtonForeground', label: 'متن دکمه‌ها', tone: 'light' }, { key: 'lightButtonBorder', label: 'خط دور دکمه‌ها', tone: 'light' },
    { key: 'lightCategoryBackground', label: 'پس‌زمینه دسته‌بندی', tone: 'light' }, { key: 'lightCategoryActiveBackground', label: 'پس‌زمینه دسته فعال', tone: 'light' }, { key: 'lightCategoryActiveBorder', label: 'خط دور دسته فعال', tone: 'light' },
    { key: 'lightFooterBackground', label: 'پس‌زمینه فوتر', tone: 'light' }, { key: 'lightFooterForeground', label: 'متن فوتر', tone: 'light' }, { key: 'lightGridHighlight', label: 'رنگ خانه‌های هایلایت گرید', tone: 'light' },
    { key: 'darkBackground', label: 'پس‌زمینه', tone: 'dark' }, { key: 'darkSurface', label: 'سطح و کارت', tone: 'dark' },
    { key: 'darkText', label: 'متن اصلی', tone: 'dark' }, { key: 'darkMuted', label: 'متن کم‌رنگ', tone: 'dark' },
    { key: 'darkAccent', label: 'رنگ تأکیدی', tone: 'dark' }, { key: 'darkAccentStrong', label: 'تأکید قوی', tone: 'dark' },
    { key: 'darkGrid', label: 'خطوط گرید', tone: 'dark' }, { key: 'darkBorder', label: 'خطوط جداکننده', tone: 'dark' },
    { key: 'darkHeroTitle', label: 'رنگ تیتر اصلی', tone: 'dark' }, { key: 'darkSectionTitle', label: 'رنگ تیتر بخش‌ها', tone: 'dark' },
    { key: 'darkProductName', label: 'رنگ نام محصول', tone: 'dark' }, { key: 'darkProductDescription', label: 'رنگ توضیحات محصول', tone: 'dark' },
    { key: 'darkPrice', label: 'رنگ قیمت', tone: 'dark' }, { key: 'darkCategoryName', label: 'رنگ نام دسته', tone: 'dark' },
    { key: 'darkFeatureBackground', label: 'پس‌زمینه باکس دعوت به منو', tone: 'dark' }, { key: 'darkFeatureForeground', label: 'متن باکس دعوت به منو', tone: 'dark' },
    { key: 'darkHeroOverlayColor', label: 'رنگ لایه روی تصویر اصلی', tone: 'dark' },
    { key: 'darkHeaderBackground', label: 'پس‌زمینه هدر', tone: 'dark' }, { key: 'darkHeaderForeground', label: 'متن هدر', tone: 'dark' },
    { key: 'darkButtonBackground', label: 'پس‌زمینه دکمه‌ها', tone: 'dark' }, { key: 'darkButtonForeground', label: 'متن دکمه‌ها', tone: 'dark' }, { key: 'darkButtonBorder', label: 'خط دور دکمه‌ها', tone: 'dark' },
    { key: 'darkCategoryBackground', label: 'پس‌زمینه دسته‌بندی', tone: 'dark' }, { key: 'darkCategoryActiveBackground', label: 'پس‌زمینه دسته فعال', tone: 'dark' }, { key: 'darkCategoryActiveBorder', label: 'خط دور دسته فعال', tone: 'dark' },
    { key: 'darkFooterBackground', label: 'پس‌زمینه فوتر', tone: 'dark' }, { key: 'darkFooterForeground', label: 'متن فوتر', tone: 'dark' }, { key: 'darkGridHighlight', label: 'رنگ خانه‌های هایلایت گرید', tone: 'dark' },
  ]
  const faFontOptions = ['Vazirmatn', 'Noto Sans Arabic', 'IBM Plex Sans Arabic', 'Tahoma', 'Arial', 'Georgia']
  const enFontOptions = ['DM Sans', 'Inter', 'Lato', 'Georgia', 'Arial', 'Tahoma']
  const previewSettings = { ...settings, design }
  const previewStyle = getDesignStyle(previewSettings, previewTheme)

  return <div className="design-studio">
    {getFontFaceCss(previewSettings) && <style>{getFontFaceCss(previewSettings)}</style>}
    <div className="design-studio-intro">
      <div><span className="eyebrow">HAYAT / CREATIVE CONTROL</span><h2>استودیوی طراحی سایت</h2><p>رنگ، فونت، اندازه‌ها، گرید، چیدمان و تمام جزئیات بصری را از این قسمت کنترل کن. تغییرات ابتدا ذخیره می‌شوند و بعد با انتشار منو برای همه نمایش داده خواهند شد.</p></div>
      <div className="design-actions"><button className="btn btn-light" onClick={reset}><RotateCcw size={14}/> بازگردانی هویت اصلی</button><button className="btn btn-dark" onClick={save} disabled={busy}>{busy ? 'در حال ذخیره...' : 'ذخیره تنظیمات طراحی'} <Check size={15}/></button></div>
    </div>

    <section className="design-section-card">
      <div className="design-section-heading"><span className="design-section-icon"><Moon size={18}/></span><div><h3>حالت نمایش و دارک مود</h3><p>حالت پیش‌فرض سایت و امکان تغییر تم توسط بازدیدکننده</p></div></div>
      <div className="design-control-grid two">
        <label className="design-control"><span>حالت پیش‌فرض سایت</span><select value={design.defaultTheme} onChange={(e) => { patchTop('defaultTheme', e.target.value); setPreviewTheme(e.target.value as 'light' | 'dark') }}><option value="light">روشن</option><option value="dark">تیره</option></select></label>
        <label className="design-check-card"><input type="checkbox" checked={design.allowThemeToggle} onChange={(e) => patchTop('allowThemeToggle', e.target.checked)}/><span><strong>نمایش دکمه تغییر حالت</strong><small>بازدیدکننده بتواند بین حالت روشن و تیره جابه‌جا شود.</small></span></label>
      </div>
      <div className="design-mode-preview"><button className={previewTheme === 'light' ? 'active' : ''} onClick={() => setPreviewTheme('light')}><Sun size={15}/> پیش‌نمایش روشن</button><button className={previewTheme === 'dark' ? 'active' : ''} onClick={() => setPreviewTheme('dark')}><Moon size={15}/> پیش‌نمایش تیره</button></div>
    </section>

    <section className="design-section-card">
      <div className="design-section-heading"><span className="design-section-icon"><Palette size={18}/></span><div><h3>رنگ‌بندی کامل</h3><p>رنگ پس‌زمینه، سطوح، متن، تأکیدها و خطوط را جداگانه تنظیم کن.</p></div></div>
      {(['light', 'dark'] as const).map((tone) => <div className="design-color-group" key={tone}><div className="design-subheading">{tone === 'light' ? 'پالت حالت روشن' : 'پالت حالت تیره'}</div><div className="design-color-grid">{colorFields.filter((item) => item.tone === tone).map((item) => <label className="design-color-field" key={item.key}><span>{item.label}</span><div><input type="color" value={design.colors[item.key]} onChange={(e) => patchDesign('colors', item.key, e.target.value)}/><code>{design.colors[item.key].toUpperCase()}</code></div></label>)}</div></div>)}
    </section>

    <section className="design-section-card">
      <div className="design-section-heading"><span className="design-section-icon"><Type size={18}/></span><div><h3>فونت و تایپوگرافی</h3><p>فونت فارسی و انگلیسی مستقل، فونت اختصاصی، رنگ متن و اندازه تمام سطوح نوشتاری.</p></div></div>
      <div className="design-control-grid two">
        <label className="design-control"><span>فونت فارسی</span><select value={design.fonts.faFamily} onChange={(e) => patchDesign('fonts', 'faFamily', e.target.value)}>{faFontOptions.map((font) => <option key={font} value={font}>{font}</option>)}</select></label>
        <label className="design-control"><span>فونت انگلیسی</span><select value={design.fonts.enFamily} onChange={(e) => patchDesign('fonts', 'enFamily', e.target.value)}>{enFontOptions.map((font) => <option key={font} value={font}>{font}</option>)}</select></label>
        <div className="design-font-upload"><strong>فونت اختصاصی فارسی</strong><small>{design.fonts.faCustomUrl ? 'فونت اختصاصی بارگذاری شده است.' : 'فایل WOFF2، WOFF، TTF یا OTF'}</small><label className="btn btn-light btn-small upload-trigger">{fontBusy === 'fa' ? 'در حال بارگذاری...' : 'بارگذاری فونت فارسی'}<input type="file" accept=".woff2,.woff,.ttf,.otf,font/woff2,font/woff,font/ttf" onChange={(e) => { void handleFont('fa', e.currentTarget.files?.[0]); e.currentTarget.value = '' }} disabled={!!fontBusy}/></label>{design.fonts.faCustomUrl && <button className="text-button" onClick={() => patchDesign('fonts', 'faCustomUrl', '')}>حذف فونت اختصاصی</button>}</div>
        <div className="design-font-upload"><strong>فونت اختصاصی انگلیسی</strong><small>{design.fonts.enCustomUrl ? 'فونت اختصاصی بارگذاری شده است.' : 'فایل WOFF2، WOFF، TTF یا OTF'}</small><label className="btn btn-light btn-small upload-trigger">{fontBusy === 'en' ? 'در حال بارگذاری...' : 'بارگذاری فونت انگلیسی'}<input type="file" accept=".woff2,.woff,.ttf,.otf,font/woff2,font/woff,font/ttf" onChange={(e) => { void handleFont('en', e.currentTarget.files?.[0]); e.currentTarget.value = '' }} disabled={!!fontBusy}/></label>{design.fonts.enCustomUrl && <button className="text-button" onClick={() => patchDesign('fonts', 'enCustomUrl', '')}>حذف فونت اختصاصی</button>}</div>
      </div>
      <div className="design-subheading">اندازه و وزن نوشته‌ها</div>
      <div className="design-range-grid">
        <RangeField label="تیتر اصلی صفحه" value={design.typography.heroTitle} min={28} max={112} suffix="px" onChange={(v) => patchDesign('typography', 'heroTitle', v)}/>
        <RangeField label="عنوان بخش‌ها" value={design.typography.sectionTitle} min={20} max={64} suffix="px" onChange={(v) => patchDesign('typography', 'sectionTitle', v)}/>
        <RangeField label="نام محصول" value={design.typography.productName} min={10} max={28} suffix="px" onChange={(v) => patchDesign('typography', 'productName', v)}/>
        <RangeField label="توضیحات محصول" value={design.typography.productDescription} min={9} max={22} suffix="px" onChange={(v) => patchDesign('typography', 'productDescription', v)}/>
        <RangeField label="قیمت" value={design.typography.price} min={9} max={24} suffix="px" onChange={(v) => patchDesign('typography', 'price', v)}/>
        <RangeField label="نام دسته‌بندی" value={design.typography.categoryName} min={10} max={26} suffix="px" onChange={(v) => patchDesign('typography', 'categoryName', v)}/>
        <RangeField label="نام برند در هدر" value={design.typography.brandName} min={10} max={30} suffix="px" onChange={(v) => patchDesign('typography', 'brandName', v)}/>
        <RangeField label="زیرعنوان برند" value={design.typography.brandTagline} min={7} max={18} suffix="px" onChange={(v) => patchDesign('typography', 'brandTagline', v)}/>
        <RangeField label="برچسب‌های کوچک و Eyebrow" value={design.typography.eyebrow} min={7} max={16} suffix="px" onChange={(v) => patchDesign('typography', 'eyebrow', v)}/>
        <RangeField label="متن دکمه‌ها" value={design.typography.buttonText} min={9} max={20} suffix="px" onChange={(v) => patchDesign('typography', 'buttonText', v)}/>
        <RangeField label="متن فوتر" value={design.typography.footerText} min={7} max={16} suffix="px" onChange={(v) => patchDesign('typography', 'footerText', v)}/>
        <RangeField label="متن عمومی" value={design.typography.bodyText} min={10} max={22} suffix="px" onChange={(v) => patchDesign('typography', 'bodyText', v)}/>
        <RangeField label="متن معرفی صفحه اصلی" value={design.typography.introText} min={12} max={28} suffix="px" onChange={(v) => patchDesign('typography', 'introText', v)}/>
        <RangeField label="متن منو و ناوبری" value={design.typography.navigationText} min={9} max={18} suffix="px" onChange={(v) => patchDesign('typography', 'navigationText', v)}/>
        <RangeField label="عنوان تصاویر گالری" value={design.typography.galleryCaption} min={10} max={22} suffix="px" onChange={(v) => patchDesign('typography', 'galleryCaption', v)}/>
        <RangeField label="فاصله خطوط متن" value={design.typography.bodyLineHeight} min={1.2} max={2.6} step={0.05} suffix="" onChange={(v) => patchDesign('typography', 'bodyLineHeight', v)}/>
        <RangeField label="وزن تیترها" value={design.typography.headingWeight} min={400} max={800} step={100} suffix="" onChange={(v) => patchDesign('typography', 'headingWeight', v)}/>
      </div>
    </section>

    <section className="design-section-card">
      <div className="design-section-heading"><span className="design-section-icon"><LayoutGrid size={18}/></span><div><h3>چیدمان منو و گرید</h3><p>نوع نمایش محصولات، تعداد ستون‌ها در هر دستگاه، نسبت تصویرها، فاصله‌ها و ظاهر کارت‌ها.</p></div></div>
      <div className="design-control-grid two">
        <label className="design-control"><span>مدل چیدمان محصولات</span><select value={design.layout.menuLayout} onChange={(e) => patchDesign('layout', 'menuLayout', e.target.value)}><option value="grid">Grid – شبکه‌ای</option><option value="list">List – فهرستی</option><option value="hybrid">Hybrid – ترکیبی</option></select></label>
        <label className="design-control"><span>ظاهر کارت محصول</span><select value={design.layout.productCardStyle} onChange={(e) => patchDesign('layout', 'productCardStyle', e.target.value)}><option value="plain">مینیمال و بدون قاب</option><option value="bordered">با خط دور</option><option value="filled">با پس‌زمینه</option></select></label>
        <label className="design-control"><span>نسبت تصویر محصول</span><select value={design.layout.productImageRatio} onChange={(e) => patchDesign('layout', 'productImageRatio', e.target.value)}><option value="1 / 1">مربع ۱:۱</option><option value="4 / 3">افقی ۴:۳</option><option value="3 / 4">عمودی ۳:۴</option><option value="16 / 9">عریض ۱۶:۹</option></select></label>
        <label className="design-control"><span>نسبت تصویر گالری</span><select value={design.layout.galleryImageRatio} onChange={(e) => patchDesign('layout', 'galleryImageRatio', e.target.value)}><option value="1 / 1">مربع ۱:۱</option><option value="4 / 3">افقی ۴:۳</option><option value="3 / 4">عمودی ۳:۴</option><option value="16 / 9">عریض ۱۶:۹</option></select></label>
        <label className="design-control"><span>نحوه پر شدن قاب عکس</span><select value={design.layout.imageFit} onChange={(e) => patchDesign('layout', 'imageFit', e.target.value)}><option value="cover">پر کردن قاب (Cover)</option><option value="contain">نمایش کامل (Contain)</option></select></label>
      </div>
      <div className="design-subheading">تعداد ستون‌ها</div>
      <div className="design-range-grid">
        <RangeField label="محصولات دسکتاپ" value={design.layout.productColumnsDesktop} min={1} max={6} onChange={(v) => patchDesign('layout', 'productColumnsDesktop', v)}/>
        <RangeField label="محصولات تبلت" value={design.layout.productColumnsTablet} min={1} max={4} onChange={(v) => patchDesign('layout', 'productColumnsTablet', v)}/>
        <RangeField label="محصولات موبایل" value={design.layout.productColumnsMobile} min={1} max={3} onChange={(v) => patchDesign('layout', 'productColumnsMobile', v)}/>
        <RangeField label="دسته‌بندی دسکتاپ" value={design.layout.categoryColumnsDesktop} min={2} max={7} onChange={(v) => patchDesign('layout', 'categoryColumnsDesktop', v)}/>
        <RangeField label="دسته‌بندی موبایل" value={design.layout.categoryColumnsMobile} min={1} max={3} onChange={(v) => patchDesign('layout', 'categoryColumnsMobile', v)}/>
      </div>
      <div className="design-subheading">ابعاد، فاصله و گرید</div>
      <div className="design-range-grid">
        <RangeField label="عرض کل صفحه" value={design.layout.pageWidth} min={760} max={1600} step={10} suffix="px" onChange={(v) => patchDesign('layout', 'pageWidth', v)}/>
        <RangeField label="حاشیه کناری دسکتاپ" value={design.layout.pageGutter} min={8} max={90} suffix="px" onChange={(v) => patchDesign('layout', 'pageGutter', v)}/>
        <RangeField label="حاشیه کناری موبایل" value={design.layout.pageGutterMobile} min={6} max={32} suffix="px" onChange={(v) => patchDesign('layout', 'pageGutterMobile', v)}/>
        <RangeField label="ارتفاع هدر" value={design.layout.headerHeight} min={54} max={150} suffix="px" onChange={(v) => patchDesign('layout', 'headerHeight', v)}/>
        <RangeField label="اندازه لوگوی دسکتاپ" value={design.layout.brandLogoSize} min={24} max={100} suffix="px" onChange={(v) => patchDesign('layout', 'brandLogoSize', v)}/>
        <RangeField label="اندازه لوگوی موبایل" value={design.layout.brandLogoSizeMobile} min={22} max={72} suffix="px" onChange={(v) => patchDesign('layout', 'brandLogoSizeMobile', v)}/>
        <RangeField label="اندازه آیکون دسته‌ها" value={design.layout.categoryIconSize} min={16} max={56} suffix="px" onChange={(v) => patchDesign('layout', 'categoryIconSize', v)}/>
        <RangeField label="اندازه لوگوی بخش دعوت به منو" value={design.layout.featureLogoSize} min={36} max={220} suffix="px" onChange={(v) => patchDesign('layout', 'featureLogoSize', v)}/>
        <RangeField label="فاصله بالای منو" value={design.layout.menuIntroPadding} min={24} max={140} suffix="px" onChange={(v) => patchDesign('layout', 'menuIntroPadding', v)}/>
        <RangeField label="فاصله محصولات" value={design.layout.productGap} min={4} max={48} suffix="px" onChange={(v) => patchDesign('layout', 'productGap', v)}/>
        <RangeField label="فاصله دسته‌بندی‌ها" value={design.layout.categoryGap} min={0} max={24} suffix="px" onChange={(v) => patchDesign('layout', 'categoryGap', v)}/>
        <RangeField label="گردی گوشه‌ها" value={design.layout.cardRadius} min={0} max={28} suffix="px" onChange={(v) => patchDesign('layout', 'cardRadius', v)}/>
        <RangeField label="ارتفاع خانه دسته‌بندی" value={design.layout.categoryMinHeight} min={70} max={210} suffix="px" onChange={(v) => patchDesign('layout', 'categoryMinHeight', v)}/>
        <RangeField label="اندازه خانه‌های گرید" value={design.layout.gridCellSize} min={18} max={100} suffix="px" onChange={(v) => patchDesign('layout', 'gridCellSize', v)}/>
        <label className="design-control"><span>تراز متن کارت محصول</span><select value={design.layout.productContentAlign} onChange={(e) => patchDesign('layout', 'productContentAlign', e.target.value)}><option value="start">ابتدای کارت</option><option value="center">وسط‌چین</option></select></label>
      </div>
      <label className="design-check-card inline"><input type="checkbox" checked={design.layout.showGridLines} onChange={(e) => patchDesign('layout', 'showGridLines', e.target.checked)}/><span><strong>نمایش خطوط گرید برند</strong><small>خطوط چهارخانه ظریف در بخش‌های گرافیکی سایت</small></span></label>
    </section>

    <section className="design-section-card">
      <div className="design-section-heading"><span className="design-section-icon"><Monitor size={18}/></span><div><h3>چیدمان و محتوای صفحه اصلی</h3><p>بخش‌های صفحه نخست را روشن یا خاموش کن و ارتفاع، فاصله‌ها و متن‌های هر بخش را تغییر بده.</p></div></div>
      <div className="design-check-grid">
        <CheckField label="نمایش نوار معرفی" checked={design.homepage.showIntro} onChange={(v) => patchDesign('homepage', 'showIntro', v)}/>
        <CheckField label="نمایش گالری تصاویر" checked={design.homepage.showGallery} onChange={(v) => patchDesign('homepage', 'showGallery', v)}/>
        <CheckField label="نمایش بخش ورود به منو" checked={design.homepage.showMenuFeature} onChange={(v) => patchDesign('homepage', 'showMenuFeature', v)}/>
        <CheckField label="نمایش آدرس کافه" checked={design.homepage.showAddress} onChange={(v) => patchDesign('homepage', 'showAddress', v)}/>
      </div>
      <div className="design-range-grid">
        <RangeField label="ارتفاع بخش اصلی" value={design.homepage.heroHeight} min={300} max={900} step={10} suffix="px" onChange={(v) => patchDesign('homepage', 'heroHeight', v)}/>
        <RangeField label="تعداد ستون گالری" value={design.homepage.galleryColumns} min={1} max={3} onChange={(v) => patchDesign('homepage', 'galleryColumns', v)}/>
        <RangeField label="فاصله میان بخش‌ها" value={design.homepage.sectionSpacing} min={24} max={150} step={2} suffix="px" onChange={(v) => patchDesign('homepage', 'sectionSpacing', v)}/>
        <RangeField label="تیرگی لایه روی تصویر اصلی" value={design.homepage.heroImageOverlay} min={0} max={90} suffix="٪" onChange={(v) => patchDesign('homepage', 'heroImageOverlay', v)}/>
      </div>
      <div className="design-control-grid two"><label className="design-control"><span>تراز متن معرفی</span><select value={design.homepage.heroTextAlign} onChange={(e) => patchDesign('homepage', 'heroTextAlign', e.target.value)}><option value="start">ابتدای بخش</option><option value="center">وسط‌چین</option></select></label><label className="design-control"><span>جایگاه تصویر اصلی</span><select value={design.homepage.heroImagePosition} onChange={(e) => patchDesign('homepage', 'heroImagePosition', e.target.value)}><option value="center">مرکز</option><option value="top">بالا</option><option value="bottom">پایین</option></select></label></div>
      <div className="design-subheading">متن‌های قابل ویرایش صفحه اصلی</div>
      <div className="design-copy-grid">
        {([
          ['heroTitleFa', 'تیتر اصلی فارسی'], ['heroTitleEn', 'تیتر اصلی انگلیسی'],
          ['heroDescriptionFa', 'توضیح اصلی فارسی'], ['heroDescriptionEn', 'توضیح اصلی انگلیسی'],
          ['introTextFa', 'متن معرفی فارسی'], ['introTextEn', 'متن معرفی انگلیسی'],
          ['galleryHeadingFa', 'عنوان گالری فارسی'], ['galleryHeadingEn', 'عنوان گالری انگلیسی'],
          ['featureEyebrowFa', 'پیش‌عنوان دعوت به منو فارسی'], ['featureEyebrowEn', 'پیش‌عنوان دعوت به منو انگلیسی'],
          ['featureTitleFa', 'عنوان دعوت به منو فارسی'], ['featureTitleEn', 'عنوان دعوت به منو انگلیسی'],
          ['featureDescriptionFa', 'توضیح دعوت به منو فارسی'], ['featureDescriptionEn', 'توضیح دعوت به منو انگلیسی'],
        ] as Array<[keyof DesignSettings['homepage'], string]>).map(([field, label]) => <label className="design-control" key={field}><span>{label}</span><textarea rows={field.toString().includes('Description') || field.toString().includes('introText') ? 3 : 2} value={String(design.homepage[field] ?? '')} dir={field.toString().endsWith('En') ? 'ltr' : 'rtl'} onChange={(e) => patchDesign('homepage', field, e.target.value)}/></label>)}
      </div>
    </section>

    <section className="design-section-card design-live-preview">
      <div className="design-section-heading"><span className="design-section-icon"><Eye size={18}/></span><div><h3>پیش‌نمایش تنظیمات</h3><p>نمونه‌ای از رنگ‌ها، فونت، عنوان و کارت محصول با تنظیمات فعلی.</p></div></div>
      <div className={`design-preview-surface theme-${previewTheme}`} style={previewStyle}>
        <div className="design-preview-top"><strong>{settings.cafe_name_fa || 'کافه گالری حیاط حیات'}</strong><span>FA / EN</span></div>
        <div className="design-preview-hero"><span>HAYAT GALLERY CAFE</span><h2>{design.homepage.heroTitleFa.split('\n')[0]}</h2><p>{design.homepage.heroDescriptionFa}</p></div>
        <div className="design-preview-products"><div><strong>قهوه گرم</strong><small>دسته‌بندی</small></div><div><strong>اسپرسو</strong><small>قهوه تخصصی</small><b>۳.۵۰ €</b></div><div><strong>کاپوچینو</strong><small>اسپرسو و شیر</small><b>۴.۲۰ €</b></div></div>
      </div>
      <div className="design-preview-actions"><button className="btn btn-light" onClick={() => setPreviewTheme(previewTheme === 'dark' ? 'light' : 'dark')}>{previewTheme === 'dark' ? <Sun size={15}/> : <Moon size={15}/>} تغییر تم پیش‌نمایش</button><button className="btn btn-dark" onClick={onPreview}><Eye size={15}/> پیش‌نمایش منو</button></div>
    </section>

    {error && <div className="error-box">{error}</div>}
    {saved && <div className="success-box"><CheckCircle2 size={16}/> تنظیمات طراحی ذخیره شد؛ برای اعمال روی سایت عمومی، «انتشار منو» را هم بزن.</div>}
    <div className="design-sticky-save"><div><strong>تنظیمات طراحی</strong><small>پس از ذخیره، برای نمایش به مشتری‌ها باید منو را منتشر کنی.</small></div><div><button className="btn btn-light" onClick={onPreview}><Eye size={14}/> پیش‌نمایش</button><button className="btn btn-dark" onClick={save} disabled={busy}>{busy ? 'در حال ذخیره...' : 'ذخیره طراحی'} <Check size={15}/></button></div></div>
  </div>
}

function RangeField({ label, value, min, max, step = 1, suffix = '', onChange }: { label: string; value: number; min: number; max: number; step?: number; suffix?: string; onChange: (value: number) => void }) {
  return <label className="design-range-field"><span>{label}<strong>{value}{suffix}</strong></span><input type="range" min={min} max={max} step={step} value={value} onChange={(e) => onChange(Number(e.target.value))}/></label>
}

function CheckField({ label, checked, onChange }: { label: string; checked: boolean; onChange: (value: boolean) => void }) {
  return <label className="design-check-card"><input type="checkbox" checked={checked} onChange={(e) => onChange(e.target.checked)}/><span><strong>{label}</strong></span></label>
}

function SettingsPanel({ settings, setSettings, onSave, uploadImage, uploadVideo }: {
  settings: MenuSettings; setSettings: (v: MenuSettings) => void; onSave: () => Promise<boolean>; uploadImage: (file: File) => Promise<string>; uploadVideo: (file: File) => Promise<string>;
}) {
  const [busy, setBusy] = useState(false)
  const [uploading, setUploading] = useState(false)
  const [uploadingVideo, setUploadingVideo] = useState(false)
  const [error, setError] = useState('')
  const update = (key: keyof MenuSettings, value: any) => setSettings({ ...settings, [key]: value })
  const save = async () => {
    setBusy(true); setError('')
    try { const ok = await onSave(); if (!ok) setError('ذخیره تنظیمات انجام نشد.') }
    catch (e: any) { setError(e?.message || 'ذخیره تنظیمات انجام نشد.') }
    finally { setBusy(false) }
  }
  const handleLogo = async (file?: File) => {
    if (!file) return
    setUploading(true); setError('')
    try { update('logo_url', await uploadImage(file)) } catch (e: any) { setError(e?.message || 'بارگذاری لوگو ناموفق بود.') }
    finally { setUploading(false) }
  }
  const handleHomeImage = async (key: 'hero_image_url' | 'gallery_image_1_url' | 'gallery_image_2_url', file?: File) => {
    if (!file) return
    setUploading(true); setError('')
    try { update(key, await uploadImage(file)) } catch (e: any) { setError(e?.message || 'بارگذاری تصویر ناموفق بود.') }
    finally { setUploading(false) }
  }
  const handleHomeVideo = async (file?: File) => {
    if (!file) return
    setUploadingVideo(true); setError('')
    try { update('hero_video_url', await uploadVideo(file)) } catch (e: any) { setError(e?.message || 'بارگذاری ویدیو ناموفق بود.') }
    finally { setUploadingVideo(false) }
  }
  return <div className="settings-layout">
    <section className="panel-card settings-form-card"><div className="panel-heading"><div><h2>اطلاعات کافه</h2><p>این اطلاعات در سربرگ منوی عمومی نمایش داده می‌شوند.</p></div><Globe2 size={19}/></div>
      <div className="settings-section"><div className="settings-section-title">هویت و اطلاعات</div><div className="form-two"><label>نام کافه – فارسی<input value={settings.cafe_name_fa} onChange={(e) => update('cafe_name_fa', e.target.value)} placeholder="نام کافه"/></label><label>نام کافه – انگلیسی<input dir="ltr" value={settings.cafe_name_en} onChange={(e) => update('cafe_name_en', e.target.value)} placeholder="Cafe name"/></label></div><div className="form-two"><label>شعار فارسی<input value={settings.tagline_fa} onChange={(e) => update('tagline_fa', e.target.value)} placeholder="شعار کوتاه کافه"/></label><label>شعار انگلیسی<input dir="ltr" value={settings.tagline_en} onChange={(e) => update('tagline_en', e.target.value)} placeholder="Short tagline"/></label></div><div className="form-two"><label>آدرس فارسی<input value={settings.address_fa} onChange={(e) => update('address_fa', e.target.value)} placeholder="آدرس یا محدوده کافه"/></label><label>آدرس انگلیسی<input dir="ltr" value={settings.address_en} onChange={(e) => update('address_en', e.target.value)} placeholder="Cafe address"/></label></div>
        <div className="logo-setting"><div className="logo-setting-preview">{settings.logo_url ? <img src={settings.logo_url} alt="لوگو"/> : <Coffee size={22}/>}</div><div><strong>لوگوی کافه</strong><small>تصویر لوگو با پس‌زمینه شفاف بهتر است.</small><label className="btn btn-light btn-small upload-trigger">{uploading ? 'در حال بارگذاری...' : 'بارگذاری لوگو'}<input type="file" accept="image/jpeg,image/png,image/webp,image/avif" onChange={(e) => { void handleLogo(e.currentTarget.files?.[0]); e.currentTarget.value = '' }} disabled={uploading}/></label></div></div>
      </div>
      <div className="settings-section home-media-settings"><div className="settings-section-title">رسانه‌های صفحه اصلی</div><p className="settings-help">این تصاویر در صفحه نخست سایت نمایش داده می‌شوند. نمونه‌های آماده فعلی را می‌توانی با عکس‌های واقعی کافه جایگزین کنی.</p>
        <div className="home-media-upload-grid">
          <div className="home-media-upload-card"><img src={settings.hero_image_url || defaultSettings.hero_image_url} alt="تصویر اصلی"/><div><strong>تصویر اصلی صفحه</strong><label className="btn btn-light btn-small upload-trigger">{uploading ? 'در حال بارگذاری...' : 'جایگزینی تصویر'}<input type="file" accept="image/jpeg,image/png,image/webp,image/avif" onChange={(e) => { void handleHomeImage('hero_image_url', e.currentTarget.files?.[0]); e.currentTarget.value = '' }} disabled={uploading}/></label></div></div>
          <div className="home-media-upload-card"><img src={settings.gallery_image_1_url || defaultSettings.gallery_image_1_url} alt="تصویر گالری یک"/><div><strong>تصویر گالری ۱</strong><label className="btn btn-light btn-small upload-trigger">{uploading ? 'در حال بارگذاری...' : 'جایگزینی تصویر'}<input type="file" accept="image/jpeg,image/png,image/webp,image/avif" onChange={(e) => { void handleHomeImage('gallery_image_1_url', e.currentTarget.files?.[0]); e.currentTarget.value = '' }} disabled={uploading}/></label></div></div>
          <div className="home-media-upload-card"><img src={settings.gallery_image_2_url || defaultSettings.gallery_image_2_url} alt="تصویر گالری دو"/><div><strong>تصویر گالری ۲</strong><label className="btn btn-light btn-small upload-trigger">{uploading ? 'در حال بارگذاری...' : 'جایگزینی تصویر'}<input type="file" accept="image/jpeg,image/png,image/webp,image/avif" onChange={(e) => { void handleHomeImage('gallery_image_2_url', e.currentTarget.files?.[0]); e.currentTarget.value = '' }} disabled={uploading}/></label></div></div>
        </div>
        <div className="form-two home-video-fields"><label>لینک ویدیو (اختیاری)<input dir="ltr" value={settings.hero_video_url} onChange={(e) => update('hero_video_url', e.target.value)} placeholder="MP4 / WebM / YouTube / Vimeo URL"/></label><div className="video-upload-field"><span>یا بارگذاری فایل ویدیو</span><label className="btn btn-light btn-small upload-trigger"><Video size={14}/>{uploadingVideo ? 'در حال بارگذاری...' : 'انتخاب ویدیو'}<input type="file" accept="video/mp4,video/webm" onChange={(e) => { void handleHomeVideo(e.currentTarget.files?.[0]); e.currentTarget.value = '' }} disabled={uploadingVideo}/></label></div></div>
        <small className="settings-help">ویدیو در صورت ثبت لینک یا بارگذاری، جایگزین تصویر اصلی می‌شود. در حالت متصل به Supabase، فایل ویدیو تا ۵۰ مگابایت پشتیبانی می‌شود.</small>
      </div>
      <div className="settings-section"><div className="settings-section-title">تنظیمات منو</div><div className="form-two"><label>واحد پول<select value={settings.currency} onChange={(e) => update('currency', e.target.value)}><option value="تومان">تومان</option><option value="ریال">ریال</option><option value="EUR">EUR (€)</option><option value="USD">USD ($)</option><option value="GBP">GBP (£)</option><option value="AED">AED</option><option value="TRY">TRY (₺)</option></select></label><label>زبان پیش‌فرض<select value={settings.default_language} onChange={(e) => update('default_language', e.target.value)}><option value="fa">فارسی</option><option value="en">English</option></select></label></div><label className="checkbox-line"><input type="checkbox" checked={settings.show_prices} onChange={(e) => update('show_prices', e.target.checked)}/> نمایش قیمت محصولات در منوی عمومی</label></div>
      {error && <div className="error-box">{error}</div>}
      <div className="settings-save-row"><span>تغییرات پس از ذخیره و انتشار در سایت نمایش داده می‌شوند.</span><button className="btn btn-dark" onClick={save} disabled={busy || uploading || uploadingVideo}>{busy ? 'در حال ذخیره...' : 'ذخیره تنظیمات'} <Check size={16}/></button></div>
    </section>
    <aside className="panel-card settings-side-card"><div className="settings-side-icon"><Languages size={21}/></div><h3>منوی دوزبانه</h3><p>برای هر محصول و دسته‌بندی، نام و توضیحات فارسی و انگلیسی تعریف کن. مشتری می‌تواند زبان منو را تغییر دهد.</p><div className="language-preview"><span>فارسی</span><span className="language-line"/><span>ENGLISH</span></div><div className="qr-settings"><QRCodeSVG value={`${window.location.origin}${window.location.pathname}#/menu`} size={126} bgColor="#faf9f6" fgColor="#292923" includeMargin/><div><strong>QR Code منو</strong><small>این کد را چاپ کن و روی میزها قرار بده.</small><button type="button" className="text-button" onClick={() => downloadQrSvg()}><Download size={13}/> دریافت QR</button></div></div><div className="settings-side-icon second"><ShieldCheck size={21}/></div><h3>مدیریت امن</h3><p>در نسخه متصل به Supabase، ورود مدیر و مجوز ویرایش از طریق احراز هویت و سیاست‌های دسترسی پایگاه داده کنترل می‌شود.</p></aside>
  </div>
}

export default App
