export type Language = 'fa' | 'en'

export type Category = {
  id: string
  name_fa: string
  name_en: string
  image_url?: string | null
  image_media_id?: string | null
  sort_order: number
  is_active: boolean
  created_at?: string
}

export type Variant = {
  name_fa: string
  name_en: string
  price: number
}

export type Product = {
  id: string
  category_id: string | null
  name_fa: string
  name_en: string
  description_fa: string
  description_en: string
  price: number | null
  image_url?: string | null
  image_media_id?: string | null
  variants: Variant[]
  is_available: boolean
  is_active: boolean
  is_featured: boolean
  sort_order: number
  created_at?: string
}

export type DesignSettings = {
  defaultTheme: 'light' | 'dark'
  allowThemeToggle: boolean
  colors: {
    lightBackground: string
    lightSurface: string
    lightText: string
    lightMuted: string
    lightAccent: string
    lightAccentStrong: string
    lightGrid: string
    lightBorder: string
    lightHeroTitle: string
    lightSectionTitle: string
    lightProductName: string
    lightProductDescription: string
    lightPrice: string
    lightCategoryName: string
    lightFeatureBackground: string
    lightFeatureForeground: string
    lightHeroOverlayColor: string
    lightHeaderBackground: string
    lightHeaderForeground: string
    lightButtonBackground: string
    lightButtonForeground: string
    lightButtonBorder: string
    lightCategoryBackground: string
    lightCategoryActiveBackground: string
    lightCategoryActiveBorder: string
    lightFooterBackground: string
    lightFooterForeground: string
    lightGridHighlight: string
    darkBackground: string
    darkSurface: string
    darkText: string
    darkMuted: string
    darkAccent: string
    darkAccentStrong: string
    darkGrid: string
    darkBorder: string
    darkHeroTitle: string
    darkSectionTitle: string
    darkProductName: string
    darkProductDescription: string
    darkPrice: string
    darkCategoryName: string
    darkFeatureBackground: string
    darkFeatureForeground: string
    darkHeroOverlayColor: string
    darkHeaderBackground: string
    darkHeaderForeground: string
    darkButtonBackground: string
    darkButtonForeground: string
    darkButtonBorder: string
    darkCategoryBackground: string
    darkCategoryActiveBackground: string
    darkCategoryActiveBorder: string
    darkFooterBackground: string
    darkFooterForeground: string
    darkGridHighlight: string
  }
  fonts: {
    faFamily: string
    enFamily: string
    faCustomUrl: string
    enCustomUrl: string
  }
  typography: {
    heroTitle: number
    sectionTitle: number
    productName: number
    productDescription: number
    price: number
    categoryName: number
    brandName: number
    brandTagline: number
    eyebrow: number
    buttonText: number
    footerText: number
    bodyText: number
    introText: number
    navigationText: number
    galleryCaption: number
    bodyLineHeight: number
    headingWeight: number
  }
  layout: {
    menuLayout: 'grid' | 'list' | 'hybrid'
    productColumnsDesktop: number
    productColumnsTablet: number
    productColumnsMobile: number
    categoryColumnsDesktop: number
    categoryColumnsMobile: number
    productImageRatio: '1 / 1' | '4 / 3' | '3 / 4' | '16 / 9'
    galleryImageRatio: '1 / 1' | '4 / 3' | '3 / 4' | '16 / 9'
    imageFit: 'cover' | 'contain'
    productGap: number
    categoryGap: number
    pageWidth: number
    pageGutter: number
    pageGutterMobile: number
    headerHeight: number
    brandLogoSize: number
    brandLogoSizeMobile: number
    categoryIconSize: number
    featureLogoSize: number
    menuIntroPadding: number
    productContentAlign: 'start' | 'center'
    cardRadius: number
    categoryMinHeight: number
    showGridLines: boolean
    gridCellSize: number
    productCardStyle: 'plain' | 'bordered' | 'filled'
  }
  homepage: {
    showIntro: boolean
    showGallery: boolean
    showMenuFeature: boolean
    showAddress: boolean
    heroHeight: number
    galleryColumns: number
    heroTextAlign: 'start' | 'center'
    sectionSpacing: number
    heroImagePosition: 'center' | 'top' | 'bottom'
    heroImageOverlay: number
    heroTitleFa: string
    heroTitleEn: string
    heroDescriptionFa: string
    heroDescriptionEn: string
    introTextFa: string
    introTextEn: string
    galleryHeadingFa: string
    galleryHeadingEn: string
    featureEyebrowFa: string
    featureEyebrowEn: string
    featureTitleFa: string
    featureTitleEn: string
    featureDescriptionFa: string
    featureDescriptionEn: string
  }
}

export type MenuSettings = {
  design: DesignSettings
  id: number
  cafe_name_fa: string
  cafe_name_en: string
  tagline_fa: string
  tagline_en: string
  address_fa: string
  address_en: string
  logo_url: string
  logo_media_id: string | null
  hero_image_url: string
  hero_image_media_id: string | null
  hero_video_url: string
  hero_video_media_id: string | null
  gallery_image_1_url: string
  gallery_image_1_media_id: string | null
  gallery_image_2_url: string
  gallery_image_2_media_id: string | null
  currency: string
  default_language: Language
  show_prices: boolean
}

export type MenuSnapshot = {
  settings: MenuSettings
  categories: Category[]
  products: Product[]
  revision_id?: number
  published_at?: string
  draft_version?: number
}

export type Revision = {
  id: number
  version_label: string
  summary: string
  published_at: string
  published_by: string
  publisher_name?: string
  snapshot_sha256: string
  draft_version: number
  schema_version: number
  snapshot?: Pick<MenuSnapshot, 'settings' | 'categories' | 'products' | 'draft_version'>
}

export type AdminUser = {
  id: string
  email: string
  display_name: string | null
}

export type UploadedMedia = {
  id: string
  original_name: string
  public_url: string
  media_type: 'image' | 'video' | 'font'
  mime_type: string
  extension: string
  file_size: number
  sha256: string
  width: number | null
  height: number | null
  created_at: string
}

export type SystemStatus = {
  application: string
  version: string
  schema_version: number
  draft_version: number
  php_version: string
  database_engine: 'mariadb' | 'mysql'
  database_version: string
  release_channel: string
  update_installation_ready: boolean
  update_installation_note: string
}

export type BackupRecord = {
  id: number
  backup_uuid: string
  file_name: string
  backup_type: 'manual' | 'pre_update' | 'pre_restore' | 'rollback'
  encryption_mode: 'passphrase' | 'machine'
  app_version: string
  schema_version: number
  archive_sha256: string
  file_count: number
  table_count: number
  total_bytes: number
  status: 'creating' | 'ready' | 'restoring' | 'restored' | 'failed'
  created_at: string
  completed_at: string | null
  restored_at: string | null
  error_code: string | null
}

export type UpdateCheck = {
  update_id: number
  current_version: string
  target_version: string
  current_schema: number
  target_schema: number
  php_version: string
  min_php: string
  database_engine: 'mariadb' | 'mysql'
  database_version: string
  min_mariadb: string
  min_mysql: string | null
  update_available: boolean
  compatible: boolean
  reasons: string[]
  commit: string
  release_notes_url: string | null
  update_archive: { file: string; size: number; sha256: string }
}

export type StagedUpdate = {
  update_id: number
  version: string
  status: string
  archive_path: string
  archive_sha256: string
  archive_size: number
  installation_ready: boolean
  installation_note: string
}

export type UpdateHistoryItem = {
  id: number
  from_version: string
  target_version: string
  commit_sha: string | null
  status: string
  stage: string | null
  archive_sha256: string | null
  started_by: string | null
  error_code: string | null
  created_at: string
  updated_at: string
  completed_at: string | null
}

export type ReleaseHistoryItem = {
  id: number
  version: string
  commit_sha: string | null
  schema_version: number
  source: string
  installed_at: string
  installed_by_name: string | null
  rollback_available: boolean
}
