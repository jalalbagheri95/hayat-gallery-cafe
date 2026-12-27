import type { Category, DesignSettings, MenuSettings, Product, Revision } from './types'

export const DEMO_KEY = 'cafe-menu-demo-v4'
const LEGACY_DEMO_KEY = 'cafe-menu-demo-v3'

export const defaultDesign: DesignSettings = {
  defaultTheme: 'light',
  allowThemeToggle: true,
  colors: {
    // Light theme keeps the original printed-menu mood: warm off-white, quiet sage tints and deep green text.
    lightBackground: '#F7F7F1', lightSurface: '#FFFFFF', lightText: '#223727', lightMuted: '#626E62',
    lightAccent: '#CAE2CE', lightAccentStrong: '#65A471', lightGrid: '#D8D8D0', lightBorder: '#D8D8D0',
    lightHeroTitle: '#223727', lightSectionTitle: '#223727', lightProductName: '#223727', lightProductDescription: '#667568', lightPrice: '#3F5F45', lightCategoryName: '#223727', lightFeatureBackground: '#223727', lightFeatureForeground: '#F7F7F1',
    lightHeroOverlayColor: '#223727', lightHeaderBackground: '#F7F7F1', lightHeaderForeground: '#223727', lightButtonBackground: '#223727', lightButtonForeground: '#F7F7F1', lightButtonBorder: '#D0D6CE', lightCategoryBackground: '#F7F7F1', lightCategoryActiveBackground: '#E4EBE2', lightCategoryActiveBorder: '#CBD5C9', lightFooterBackground: '#142219', lightFooterForeground: '#F7F7F1', lightGridHighlight: '#E2E9DF',
    // Dark theme mirrors the same restrained palette rather than introducing a bright accent color.
    darkBackground: '#18211A', darkSurface: '#202A22', darkText: '#EEF2EB', darkMuted: '#AEB9AD',
    darkAccent: '#2A382D', darkAccentStrong: '#8EA391', darkGrid: '#354138', darkBorder: '#465449',
    darkHeroTitle: '#EEF2EB', darkSectionTitle: '#EEF2EB', darkProductName: '#EEF2EB', darkProductDescription: '#AEB9AD', darkPrice: '#9BB09D', darkCategoryName: '#EEF2EB', darkFeatureBackground: '#223127', darkFeatureForeground: '#EEF2EB',
    darkHeroOverlayColor: '#101711', darkHeaderBackground: '#18211A', darkHeaderForeground: '#EEF2EB', darkButtonBackground: '#8EA391', darkButtonForeground: '#18211A', darkButtonBorder: '#607364', darkCategoryBackground: '#202A22', darkCategoryActiveBackground: '#2A382D', darkCategoryActiveBorder: '#667B68', darkFooterBackground: '#101A13', darkFooterForeground: '#EEF2EB', darkGridHighlight: '#354638',
  },
  fonts: { faFamily: 'Vazirmatn', enFamily: 'DM Sans', faCustomUrl: '', enCustomUrl: '' },
  typography: {
    heroTitle: 76, sectionTitle: 48, productName: 15, productDescription: 12, price: 12,
    categoryName: 14, brandName: 16, brandTagline: 10, eyebrow: 10, buttonText: 12, footerText: 10,
    bodyText: 13, introText: 18, navigationText: 11, galleryCaption: 13, bodyLineHeight: 1.85, headingWeight: 700,
  },
  layout: {
    menuLayout: 'grid', productColumnsDesktop: 4, productColumnsTablet: 2, productColumnsMobile: 2,
    categoryColumnsDesktop: 5, categoryColumnsMobile: 2, productImageRatio: '1 / 1', galleryImageRatio: '4 / 3', imageFit: 'cover',
    productGap: 14, categoryGap: 0, pageWidth: 1440, pageGutter: 18, pageGutterMobile: 14,
    headerHeight: 78, brandLogoSize: 42, brandLogoSizeMobile: 42, categoryIconSize: 26,
    featureLogoSize: 90, menuIntroPadding: 70, productContentAlign: 'start', cardRadius: 0,
    categoryMinHeight: 112, showGridLines: true, gridCellSize: 42, productCardStyle: 'plain',
  },
  homepage: {
    showIntro: true, showGallery: true, showMenuFeature: true, showAddress: true,
    heroHeight: 760, galleryColumns: 2, heroTextAlign: 'start', sectionSpacing: 72, heroImagePosition: 'center', heroImageOverlay: 45,
    heroTitleFa: 'حیاط؛\nجایی برای مکث.', heroTitleEn: 'A courtyard\nto pause.',
    heroDescriptionFa: 'قهوه، هنر و لحظه‌هایی برای ماندن.',
    heroDescriptionEn: 'Coffee, art and moments worth staying for.',
    introTextFa: 'قهوه، هنر و لحظه‌ای دور از هیاهو.',
    introTextEn: 'Coffee, art and a moment away from the noise.',
    galleryHeadingFa: 'گوشه‌هایی از حیاط', galleryHeadingEn: 'A glimpse of Hayat',
    featureEyebrowFa: 'منوی حیاط', featureEyebrowEn: 'THE MENU',
    featureTitleFa: 'طعم‌های حیاط.', featureTitleEn: 'The Hayat menu.',
    featureDescriptionFa: 'قهوه، خوراکی و انتخاب‌های روز.',
    featureDescriptionEn: 'Coffee, bites and daily favourites.',
  },
}

function clampNumber(value: unknown, min: number, max: number, fallback: number): number {
  const parsed = typeof value === 'number' ? value : Number(value)
  return Number.isFinite(parsed) ? Math.min(max, Math.max(min, parsed)) : fallback
}

function safeText(value: unknown, fallback: string, maxLength = 2000): string {
  return typeof value === 'string' ? value.slice(0, maxLength) : fallback
}

function safeBoolean(value: unknown, fallback: boolean): boolean {
  return typeof value === 'boolean' ? value : fallback
}

function safeChoice<T extends string>(value: unknown, choices: readonly T[], fallback: T): T {
  return choices.includes(value as T) ? value as T : fallback
}

function safeColor(value: unknown, fallback: string): string {
  return typeof value === 'string' && /^#[0-9a-f]{6}$/i.test(value) ? value.toUpperCase() : fallback
}

function safeFontFamily(value: unknown, fallback: string): string {
  if (typeof value !== 'string') return fallback
  const trimmed = value.trim().slice(0, 48)
  return /^[a-zA-Z0-9 _-]+$/.test(trimmed) ? trimmed : fallback
}

function safeFontUrl(value: unknown): string {
  if (typeof value !== 'string') return ''
  const trimmed = value.trim()
  if (/^https:\/\/[a-z0-9.-]+(?::\d+)?\/[a-z0-9/._~%!$&'()*+,;=:@-]*$/i.test(trimmed)) return trimmed
  if (/^data:font\/(?:woff2?|ttf|otf);base64,[a-z0-9+/=]+$/i.test(trimmed)) return trimmed
  return ''
}

function safeMediaUrl(value: unknown, fallback: string, kind: 'image' | 'video'): string {
  if (typeof value !== 'string') return fallback
  const trimmed = value.trim()
  if (!trimmed || trimmed.length > 2048 || trimmed.includes('\\')) return fallback
  // Local public assets may use query strings or fragments for cache busting.
  if (trimmed.startsWith('/') && !trimmed.startsWith('//')) {
    try {
      const parsed = new URL(trimmed, 'https://hayat.local')
      if (parsed.origin === 'https://hayat.local' && !parsed.pathname.split('/').includes('..')) {
        return `${parsed.pathname}${parsed.search}${parsed.hash}`
      }
    } catch { return fallback }
  }
  // Use URL parsing rather than a path-only regex so YouTube/Vimeo links with
  // query parameters (for example ?v=...) survive loading and saving settings.
  try {
    const parsed = new URL(trimmed)
    if ((parsed.protocol === 'https:' || parsed.protocol === 'http:') && !parsed.username && !parsed.password) {
      return parsed.href
    }
  } catch { /* not an absolute web URL */ }
  if (kind === 'image' && /^data:image\/(?:jpeg|png|webp|avif);base64,[a-z0-9+/=]+$/i.test(trimmed)) return trimmed
  if (kind === 'video' && /^data:video\/(?:mp4|webm);base64,[a-z0-9+/=]+$/i.test(trimmed)) return trimmed
  return fallback
}

export function mergeDesign(value?: Partial<DesignSettings> | null): DesignSettings {
  const source = value || {}
  const colors = { ...defaultDesign.colors }
  for (const key of Object.keys(defaultDesign.colors) as Array<keyof DesignSettings['colors']>) {
    colors[key] = safeColor(source.colors?.[key], defaultDesign.colors[key])
  }
  const typography = {
    heroTitle: clampNumber(source.typography?.heroTitle, 28, 112, defaultDesign.typography.heroTitle),
    sectionTitle: clampNumber(source.typography?.sectionTitle, 20, 64, defaultDesign.typography.sectionTitle),
    productName: clampNumber(source.typography?.productName, 10, 28, defaultDesign.typography.productName),
    productDescription: clampNumber(source.typography?.productDescription, 9, 22, defaultDesign.typography.productDescription),
    price: clampNumber(source.typography?.price, 9, 24, defaultDesign.typography.price),
    categoryName: clampNumber(source.typography?.categoryName, 10, 26, defaultDesign.typography.categoryName),
    brandName: clampNumber(source.typography?.brandName, 10, 30, defaultDesign.typography.brandName),
    brandTagline: clampNumber(source.typography?.brandTagline, 7, 18, defaultDesign.typography.brandTagline),
    eyebrow: clampNumber(source.typography?.eyebrow, 7, 16, defaultDesign.typography.eyebrow),
    buttonText: clampNumber(source.typography?.buttonText, 9, 20, defaultDesign.typography.buttonText),
    footerText: clampNumber(source.typography?.footerText, 7, 16, defaultDesign.typography.footerText),
    bodyText: clampNumber(source.typography?.bodyText, 10, 22, defaultDesign.typography.bodyText),
    introText: clampNumber(source.typography?.introText, 12, 28, defaultDesign.typography.introText),
    navigationText: clampNumber(source.typography?.navigationText, 9, 18, defaultDesign.typography.navigationText),
    galleryCaption: clampNumber(source.typography?.galleryCaption, 10, 22, defaultDesign.typography.galleryCaption),
    bodyLineHeight: clampNumber(source.typography?.bodyLineHeight, 1.2, 2.6, defaultDesign.typography.bodyLineHeight),
    headingWeight: clampNumber(source.typography?.headingWeight, 400, 800, defaultDesign.typography.headingWeight),
  }
  const layout = {
    menuLayout: safeChoice(source.layout?.menuLayout, ['grid', 'list', 'hybrid'] as const, defaultDesign.layout.menuLayout),
    productColumnsDesktop: Math.round(clampNumber(source.layout?.productColumnsDesktop, 1, 6, defaultDesign.layout.productColumnsDesktop)),
    productColumnsTablet: Math.round(clampNumber(source.layout?.productColumnsTablet, 1, 4, defaultDesign.layout.productColumnsTablet)),
    productColumnsMobile: Math.round(clampNumber(source.layout?.productColumnsMobile, 1, 3, defaultDesign.layout.productColumnsMobile)),
    categoryColumnsDesktop: Math.round(clampNumber(source.layout?.categoryColumnsDesktop, 2, 7, defaultDesign.layout.categoryColumnsDesktop)),
    categoryColumnsMobile: Math.round(clampNumber(source.layout?.categoryColumnsMobile, 1, 3, defaultDesign.layout.categoryColumnsMobile)),
    productImageRatio: safeChoice(source.layout?.productImageRatio, ['1 / 1', '4 / 3', '3 / 4', '16 / 9'] as const, defaultDesign.layout.productImageRatio),
    galleryImageRatio: safeChoice(source.layout?.galleryImageRatio, ['1 / 1', '4 / 3', '3 / 4', '16 / 9'] as const, defaultDesign.layout.galleryImageRatio),
    imageFit: safeChoice(source.layout?.imageFit, ['cover', 'contain'] as const, defaultDesign.layout.imageFit),
    productGap: clampNumber(source.layout?.productGap, 4, 48, defaultDesign.layout.productGap),
    categoryGap: clampNumber(source.layout?.categoryGap, 0, 24, defaultDesign.layout.categoryGap),
    pageWidth: clampNumber(source.layout?.pageWidth, 760, 1600, defaultDesign.layout.pageWidth),
    pageGutter: clampNumber(source.layout?.pageGutter, 8, 90, defaultDesign.layout.pageGutter),
    pageGutterMobile: clampNumber(source.layout?.pageGutterMobile, 6, 32, defaultDesign.layout.pageGutterMobile),
    headerHeight: clampNumber(source.layout?.headerHeight, 54, 150, defaultDesign.layout.headerHeight),
    brandLogoSize: clampNumber(source.layout?.brandLogoSize, 24, 100, defaultDesign.layout.brandLogoSize),
    brandLogoSizeMobile: clampNumber(source.layout?.brandLogoSizeMobile, 22, 72, defaultDesign.layout.brandLogoSizeMobile),
    categoryIconSize: clampNumber(source.layout?.categoryIconSize, 16, 56, defaultDesign.layout.categoryIconSize),
    featureLogoSize: clampNumber(source.layout?.featureLogoSize, 36, 220, defaultDesign.layout.featureLogoSize),
    menuIntroPadding: clampNumber(source.layout?.menuIntroPadding, 24, 140, defaultDesign.layout.menuIntroPadding),
    productContentAlign: safeChoice(source.layout?.productContentAlign, ['start', 'center'] as const, defaultDesign.layout.productContentAlign),
    cardRadius: clampNumber(source.layout?.cardRadius, 0, 28, defaultDesign.layout.cardRadius),
    categoryMinHeight: clampNumber(source.layout?.categoryMinHeight, 70, 210, defaultDesign.layout.categoryMinHeight),
    showGridLines: safeBoolean(source.layout?.showGridLines, defaultDesign.layout.showGridLines),
    gridCellSize: clampNumber(source.layout?.gridCellSize, 18, 100, defaultDesign.layout.gridCellSize),
    productCardStyle: safeChoice(source.layout?.productCardStyle, ['plain', 'bordered', 'filled'] as const, defaultDesign.layout.productCardStyle),
  }
  const homepage = {
    showIntro: safeBoolean(source.homepage?.showIntro, defaultDesign.homepage.showIntro),
    showGallery: safeBoolean(source.homepage?.showGallery, defaultDesign.homepage.showGallery),
    showMenuFeature: safeBoolean(source.homepage?.showMenuFeature, defaultDesign.homepage.showMenuFeature),
    showAddress: safeBoolean(source.homepage?.showAddress, defaultDesign.homepage.showAddress),
    heroHeight: clampNumber(source.homepage?.heroHeight, 300, 900, defaultDesign.homepage.heroHeight),
    galleryColumns: Math.round(clampNumber(source.homepage?.galleryColumns, 1, 3, defaultDesign.homepage.galleryColumns)),
    heroTextAlign: safeChoice(source.homepage?.heroTextAlign, ['start', 'center'] as const, defaultDesign.homepage.heroTextAlign),
    sectionSpacing: clampNumber(source.homepage?.sectionSpacing, 24, 150, defaultDesign.homepage.sectionSpacing),
    heroImagePosition: safeChoice(source.homepage?.heroImagePosition, ['center', 'top', 'bottom'] as const, defaultDesign.homepage.heroImagePosition),
    heroImageOverlay: clampNumber(source.homepage?.heroImageOverlay, 0, 90, defaultDesign.homepage.heroImageOverlay),
    heroTitleFa: safeText(source.homepage?.heroTitleFa, defaultDesign.homepage.heroTitleFa, 180),
    heroTitleEn: safeText(source.homepage?.heroTitleEn, defaultDesign.homepage.heroTitleEn, 180),
    heroDescriptionFa: safeText(source.homepage?.heroDescriptionFa, defaultDesign.homepage.heroDescriptionFa, 500),
    heroDescriptionEn: safeText(source.homepage?.heroDescriptionEn, defaultDesign.homepage.heroDescriptionEn, 500),
    introTextFa: safeText(source.homepage?.introTextFa, defaultDesign.homepage.introTextFa, 500),
    introTextEn: safeText(source.homepage?.introTextEn, defaultDesign.homepage.introTextEn, 500),
    galleryHeadingFa: safeText(source.homepage?.galleryHeadingFa, defaultDesign.homepage.galleryHeadingFa, 100),
    galleryHeadingEn: safeText(source.homepage?.galleryHeadingEn, defaultDesign.homepage.galleryHeadingEn, 100),
    featureEyebrowFa: safeText(source.homepage?.featureEyebrowFa, defaultDesign.homepage.featureEyebrowFa, 100),
    featureEyebrowEn: safeText(source.homepage?.featureEyebrowEn, defaultDesign.homepage.featureEyebrowEn, 100),
    featureTitleFa: safeText(source.homepage?.featureTitleFa, defaultDesign.homepage.featureTitleFa, 180),
    featureTitleEn: safeText(source.homepage?.featureTitleEn, defaultDesign.homepage.featureTitleEn, 180),
    featureDescriptionFa: safeText(source.homepage?.featureDescriptionFa, defaultDesign.homepage.featureDescriptionFa, 500),
    featureDescriptionEn: safeText(source.homepage?.featureDescriptionEn, defaultDesign.homepage.featureDescriptionEn, 500),
  }
  return {
    defaultTheme: safeChoice(source.defaultTheme, ['light', 'dark'] as const, defaultDesign.defaultTheme),
    allowThemeToggle: safeBoolean(source.allowThemeToggle, defaultDesign.allowThemeToggle),
    colors,
    fonts: {
      faFamily: safeFontFamily(source.fonts?.faFamily, defaultDesign.fonts.faFamily),
      enFamily: safeFontFamily(source.fonts?.enFamily, defaultDesign.fonts.enFamily),
      faCustomUrl: safeFontUrl(source.fonts?.faCustomUrl),
      enCustomUrl: safeFontUrl(source.fonts?.enCustomUrl),
    },
    typography,
    layout,
    homepage,
  }
}

export function mergeMenuSettings(value?: Partial<MenuSettings> | null): MenuSettings {
  const source = value || {}
  return {
    ...defaultSettings,
    ...source,
    id: 1,
    cafe_name_fa: safeText(source.cafe_name_fa, defaultSettings.cafe_name_fa, 160),
    cafe_name_en: safeText(source.cafe_name_en, defaultSettings.cafe_name_en, 160),
    tagline_fa: safeText(source.tagline_fa, defaultSettings.tagline_fa, 240),
    tagline_en: safeText(source.tagline_en, defaultSettings.tagline_en, 240),
    address_fa: safeText(source.address_fa, defaultSettings.address_fa, 400),
    address_en: safeText(source.address_en, defaultSettings.address_en, 400),
    logo_url: safeMediaUrl(source.logo_url, defaultSettings.logo_url, 'image'),
    hero_image_url: safeMediaUrl(source.hero_image_url, defaultSettings.hero_image_url, 'image'),
    hero_video_url: safeMediaUrl(source.hero_video_url, '', 'video'),
    gallery_image_1_url: safeMediaUrl(source.gallery_image_1_url, defaultSettings.gallery_image_1_url, 'image'),
    gallery_image_2_url: safeMediaUrl(source.gallery_image_2_url, defaultSettings.gallery_image_2_url, 'image'),
    currency: safeText(source.currency, defaultSettings.currency, 16),
    default_language: safeChoice(source.default_language, ['fa', 'en'] as const, defaultSettings.default_language),
    show_prices: safeBoolean(source.show_prices, defaultSettings.show_prices),
    design: migrateLegacyDesign(source.design),
  }
}

export const defaultSettings: MenuSettings = {
  id: 1,
  cafe_name_fa: 'کافه گالری حیاط حیات',
  cafe_name_en: 'Hayat Gallery Café',
  tagline_fa: 'جایی برای طعم، هنر و زندگی',
  tagline_en: 'A place for coffee, art & life',
  address_fa: '',
  address_en: '',
  logo_url: '/brand/logo.webp',
  hero_image_url: '/brand/courtyard-hero.webp',
  hero_video_url: '',
  gallery_image_1_url: '/brand/gallery-coffee.webp',
  gallery_image_2_url: '/brand/gallery-interior.webp',
  currency: 'تومان',
  default_language: 'fa',
  show_prices: true,
  design: defaultDesign,
}

export const sampleCategories: Category[] = [
  { id: 'cat-coffee', name_fa: 'قهوه گرم', name_en: 'Hot Coffee', sort_order: 0, is_active: true },
  { id: 'cat-cold', name_fa: 'نوشیدنی سرد', name_en: 'Cold Drinks', sort_order: 1, is_active: true },
  { id: 'cat-breakfast', name_fa: 'صبحانه', name_en: 'Breakfast', sort_order: 2, is_active: true },
  { id: 'cat-dessert', name_fa: 'کیک و دسر', name_en: 'Desserts', sort_order: 3, is_active: true },
]

export const sampleProducts: Product[] = [
  { id: 'p-espresso', category_id: 'cat-coffee', name_fa: 'اسپرسو', name_en: 'Espresso', description_fa: 'اسپرسو دبل با دانه قهوه تخصصی.', description_en: 'Double shot of specialty coffee.', price: null, variants: [], is_available: true, is_active: true, is_featured: false, sort_order: 0 },
  { id: 'p-americano', category_id: 'cat-coffee', name_fa: 'آمریکانو', name_en: 'Americano', description_fa: 'اسپرسو و آب داغ.', description_en: 'Espresso topped with hot water.', price: null, variants: [], is_available: true, is_active: true, is_featured: false, sort_order: 1 },
  { id: 'p-cappuccino', category_id: 'cat-coffee', name_fa: 'کاپوچینو', name_en: 'Cappuccino', description_fa: 'اسپرسو، شیر بخار داده‌شده و فوم شیر.', description_en: 'Espresso, steamed milk and milk foam.', price: null, variants: [], is_available: true, is_active: true, is_featured: true, sort_order: 2 },
  { id: 'p-flatwhite', category_id: 'cat-coffee', name_fa: 'فلت وایت', name_en: 'Flat White', description_fa: 'اسپرسو با شیر بافت‌دار و فوم لطیف.', description_en: 'Espresso with silky textured milk.', price: null, variants: [], is_available: true, is_active: true, is_featured: false, sort_order: 3 },
  { id: 'p-iced-latte', category_id: 'cat-cold', name_fa: 'آیس لاته', name_en: 'Iced Latte', description_fa: 'اسپرسو، شیر سرد و یخ.', description_en: 'Espresso, cold milk and ice.', price: null, variants: [], is_available: true, is_active: true, is_featured: false, sort_order: 0 },
  { id: 'p-coldbrew', category_id: 'cat-cold', name_fa: 'کلد برو', name_en: 'Cold Brew', description_fa: 'قهوه دم‌آوری سرد با طعمی ملایم.', description_en: 'Slow-steeped coffee with a smooth taste.', price: null, variants: [], is_available: true, is_active: true, is_featured: false, sort_order: 1 },
  { id: 'p-breakfast', category_id: 'cat-breakfast', name_fa: 'صبحانه مخصوص', name_en: 'House Breakfast', description_fa: 'ترکیب صبحانه روز کافه.', description_en: 'A selection from the café breakfast menu.', price: null, variants: [], is_available: true, is_active: true, is_featured: true, sort_order: 0 },
  { id: 'p-cheesecake', category_id: 'cat-dessert', name_fa: 'چیزکیک', name_en: 'Cheesecake', description_fa: 'چیزکیک روز بافت نرم و خامه‌ای.', description_en: 'A creamy, soft cheesecake of the day.', price: null, variants: [], is_available: true, is_active: true, is_featured: false, sort_order: 0 },
]

export type DemoState = {
  categories: Category[]
  products: Product[]
  settings: MenuSettings
  publication: any
  revisions: Revision[]
}

const legacyDefaultColors: Partial<Record<keyof DesignSettings['colors'], string>> = {
  lightBackground: '#F7F7F1', lightSurface: '#FFFFFF', lightMuted: '#667568',
  lightAccent: '#CAE2CE', lightAccentStrong: '#65A471', lightBorder: '#BCC8BD',
  lightProductDescription: '#667568', lightPrice: '#65A471',
  lightFeatureBackground: '#223727', lightFeatureForeground: '#F7F7F1',
  lightButtonBorder: '#223727', lightCategoryBackground: '#FFFFFF',
  lightCategoryActiveBackground: '#CAE2CE', lightCategoryActiveBorder: '#65A471',
  lightFooterForeground: '#667568', lightGridHighlight: '#65A471',
  darkBackground: '#17221A', darkSurface: '#202D23', darkMuted: '#B6C5B7',
  darkAccent: '#304A37', darkAccentStrong: '#8AB795', darkGrid: '#3A4A3C', darkBorder: '#536456',
  darkProductDescription: '#B6C5B7', darkPrice: '#8AB795',
  darkFeatureBackground: '#202D23', darkFeatureForeground: '#F0F4ED',
  darkButtonBackground: '#8AB795', darkButtonBorder: '#8AB795',
  darkCategoryBackground: '#202D23', darkCategoryActiveBackground: '#304A37',
  darkCategoryActiveBorder: '#8AB795', darkFooterForeground: '#B6C5B7', darkGridHighlight: '#8AB795',
}

function migrateLegacyDesign(value?: Partial<DesignSettings> | null): DesignSettings {
  const current = mergeDesign(value)
  const storedColors = value?.colors as Partial<DesignSettings['colors']> | undefined
  const colors = { ...current.colors }
  for (const [key, previousDefault] of Object.entries(legacyDefaultColors) as Array<[keyof DesignSettings['colors'], string]>) {
    // Replace only untouched v0.6 defaults. Custom colors remain exactly as the owner chose them.
    if (storedColors?.[key] === previousDefault) colors[key] = defaultDesign.colors[key]
  }
  const v11DefaultColors: Partial<Record<keyof DesignSettings['colors'], string>> = {
    lightMuted: '#788277', lightProductDescription: '#788277', lightPrice: '#536D58',
  }
  for (const [key, previousDefault] of Object.entries(v11DefaultColors) as Array<[keyof DesignSettings['colors'], string]>) {
    if (storedColors?.[key] === previousDefault) colors[key] = defaultDesign.colors[key]
  }
  const storedLayout = value?.layout as Partial<DesignSettings['layout']> | undefined
  // Migrate only the untouched v1.0 visual defaults to the new editorial palette.
  const v1VisualDefaults: Partial<Record<keyof DesignSettings['colors'], string>> = {
    lightBackground: '#F7F8F3', lightSurface: '#FAFBF7', lightAccent: '#E4EBE2',
    lightAccentStrong: '#829985', lightGrid: '#D9DDD5', lightBorder: '#D0D6CE',
    lightFeatureBackground: '#E8EEE6', lightFeatureForeground: '#223727',
    lightHeaderBackground: '#F7F8F3', lightButtonForeground: '#F7F8F3',
    lightCategoryBackground: '#F8F9F4', lightFooterBackground: '#F7F7F3', lightFooterForeground: '#788277',
    darkFeatureBackground: '#202A22', darkFeatureForeground: '#EEF2EB',
    darkFooterBackground: '#18211A', darkFooterForeground: '#AEB9AD',
  }
  for (const [key, previousDefault] of Object.entries(v1VisualDefaults) as Array<[keyof DesignSettings['colors'], string]>) {
    if (storedColors?.[key] === previousDefault) colors[key] = defaultDesign.colors[key]
  }
  const layout = { ...current.layout }
  if (storedLayout?.categoryColumnsDesktop === 4) layout.categoryColumnsDesktop = defaultDesign.layout.categoryColumnsDesktop
  if (storedLayout?.pageWidth === 1180) layout.pageWidth = defaultDesign.layout.pageWidth
  if (storedLayout?.pageGutter === 42) layout.pageGutter = defaultDesign.layout.pageGutter
  if (storedLayout?.pageGutterMobile === 16) layout.pageGutterMobile = defaultDesign.layout.pageGutterMobile
  if (storedLayout?.headerHeight === 96) layout.headerHeight = defaultDesign.layout.headerHeight
  if (storedLayout?.productColumnsDesktop === 3) layout.productColumnsDesktop = defaultDesign.layout.productColumnsDesktop
  if (storedLayout?.productGap === 22) layout.productGap = defaultDesign.layout.productGap
  const homepage = { ...current.homepage }
  const storedTypography = value?.typography as Partial<DesignSettings['typography']> | undefined
  const typography = { ...current.typography }
  if (storedTypography?.sectionTitle === 38) typography.sectionTitle = defaultDesign.typography.sectionTitle
  const oldHomepage = value?.homepage as Partial<DesignSettings['homepage']> | undefined
  if (oldHomepage?.heroTitleFa === 'حیاطی برای\nزندگی.') homepage.heroTitleFa = defaultDesign.homepage.heroTitleFa
  if (oldHomepage?.heroTitleEn === 'A courtyard\nfor living.') homepage.heroTitleEn = defaultDesign.homepage.heroTitleEn
  if (oldHomepage?.heroDescriptionFa === 'جایی برای قهوه، هنر و لحظه‌هایی که ارزش مکث دارند.') homepage.heroDescriptionFa = defaultDesign.homepage.heroDescriptionFa
  if (oldHomepage?.galleryHeadingFa === 'لحظه‌هایی از حیاط') homepage.galleryHeadingFa = defaultDesign.homepage.galleryHeadingFa
  if (oldHomepage?.introTextFa === 'گاهی کافی‌ست از شلوغی فاصله بگیری؛ یک فنجان قهوه، چند اثر هنری و گوشه‌ای برای خودت.') homepage.introTextFa = defaultDesign.homepage.introTextFa
  if (oldHomepage?.heroHeight === 570) homepage.heroHeight = defaultDesign.homepage.heroHeight
  if (oldHomepage?.featureTitleFa === 'منوی حیاط را\nکشف کن.') homepage.featureTitleFa = defaultDesign.homepage.featureTitleFa
  if (oldHomepage?.featureEyebrowFa === 'برای انتخاب بعدی‌ات') homepage.featureEyebrowFa = defaultDesign.homepage.featureEyebrowFa
  if (oldHomepage?.featureEyebrowEn === 'SOMETHING FOR YOUR NEXT PAUSE') homepage.featureEyebrowEn = defaultDesign.homepage.featureEyebrowEn
  if (oldHomepage?.featureTitleFa === 'طعم بعدی‌ات،\nاینجاست.') homepage.featureTitleFa = defaultDesign.homepage.featureTitleFa
  if (oldHomepage?.featureTitleEn === 'Find your next\nfavourite.') homepage.featureTitleEn = defaultDesign.homepage.featureTitleEn
  if (oldHomepage?.featureDescriptionFa === 'از قهوه روز تا چیزی شیرین برای کنار آن.') homepage.featureDescriptionFa = defaultDesign.homepage.featureDescriptionFa
  if (oldHomepage?.featureDescriptionEn === 'From your daily coffee to something sweet alongside.') homepage.featureDescriptionEn = defaultDesign.homepage.featureDescriptionEn
  return { ...current, colors, layout, typography, homepage }
}

export function loadDemoState(): DemoState {
  try {
    const currentStored = window.localStorage.getItem(DEMO_KEY)
    const legacyStored = currentStored ? null : window.localStorage.getItem(LEGACY_DEMO_KEY)
    const stored = currentStored || legacyStored
    if (stored) {
      const parsed = JSON.parse(stored) as Partial<DemoState>
      if (Array.isArray(parsed.categories) && Array.isArray(parsed.products) && parsed.settings) {
        // Migrate only known, untouched previous defaults. User-customized values remain intact.
        const settings = mergeMenuSettings({
          ...parsed.settings,
          design: migrateLegacyDesign(parsed.settings.design),
        })
        let publication = parsed.publication || null
        if (publication?.settings) {
          publication = {
            ...publication,
            settings: mergeMenuSettings({
              ...publication.settings,
              design: migrateLegacyDesign(publication.settings.design),
            }),
          }
        }
        const state: DemoState = {
          categories: parsed.categories,
          products: parsed.products,
          settings,
          publication,
          revisions: Array.isArray(parsed.revisions) ? parsed.revisions : [],
        }
        // Persist safe migrations to the active key; the legacy key remains as a safety copy.
        try { saveDemoState(state) } catch (error) { console.warn('Could not save migrated demo data:', error) }
        return state
      }
    }
  } catch (error) {
    console.warn('Could not read the local demo data:', error)
  }
  const initial: DemoState = {
    categories: sampleCategories,
    products: sampleProducts,
    settings: defaultSettings,
    publication: null,
    revisions: [],
  }
  initial.publication = makeSnapshot(initial.settings, initial.categories, initial.products)
  try { saveDemoState(initial) } catch (error) { console.warn('Could not initialize the local demo storage:', error) }
  return initial
}

export function saveDemoState(state: DemoState) {
  if (typeof window === 'undefined' || !window.localStorage) throw new Error('Local storage is not available in this browser.')
  localStorage.setItem(DEMO_KEY, JSON.stringify(state))
}

export function makeSnapshot(settings: MenuSettings, categories: Category[], products: Product[]) {
  const activeCategories = categories.filter((category) => category.is_active).sort((a, b) => a.sort_order - b.sort_order)
  const activeCategoryIds = new Set(activeCategories.map((category) => category.id))
  const activeProducts = products
    .filter((product) => product.is_active && product.category_id && activeCategoryIds.has(product.category_id))
    .sort((a, b) => a.sort_order - b.sort_order)
  return {
    settings: { ...settings },
    categories: activeCategories,
    products: activeProducts,
    published_at: new Date().toISOString(),
  }
}

export function makeId() {
  // Supabase columns use UUIDs. Keep the fallback UUID-shaped for older browsers.
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID()
  const bytes = new Uint8Array(16)
  if (typeof crypto !== 'undefined' && typeof crypto.getRandomValues === 'function') crypto.getRandomValues(bytes)
  else for (let index = 0; index < bytes.length; index += 1) bytes[index] = Math.floor(Math.random() * 256)
  bytes[6] = (bytes[6] & 0x0f) | 0x40
  bytes[8] = (bytes[8] & 0x3f) | 0x80
  const hex = [...bytes].map((value) => value.toString(16).padStart(2, '0')).join('')
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`
}
