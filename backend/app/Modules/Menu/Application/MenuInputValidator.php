<?php

declare(strict_types=1);

namespace Hayat\Modules\Menu\Application;

use Hayat\Core\Http\HttpException;
use Hayat\Core\Support\Uuid;

final class MenuInputValidator
{
    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function category(array $input): array
    {
        $nameFa = $this->text($input, 'name_fa', 180);
        $nameEn = $this->text($input, 'name_en', 180);
        if ($nameFa === '' && $nameEn === '') {
            throw new HttpException(422, 'category_name_required', 'At least one category name is required.');
        }

        return [
            'name_fa' => $nameFa,
            'name_en' => $nameEn,
            'image_url' => $this->url($input['image_url'] ?? null, 'image_url'),
            'image_media_id' => $this->mediaId($input['image_media_id'] ?? null, 'image_media_id'),
            'sort_order' => $this->integer($input['sort_order'] ?? 0, 'sort_order', 0, 1_000_000),
            'is_active' => $this->boolean($input['is_active'] ?? true, 'is_active'),
        ];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function product(array $input): array
    {
        $nameFa = $this->text($input, 'name_fa', 180);
        $nameEn = $this->text($input, 'name_en', 180);
        if ($nameFa === '' && $nameEn === '') {
            throw new HttpException(422, 'product_name_required', 'At least one product name is required.');
        }

        $categoryId = $input['category_id'] ?? null;
        if ($categoryId !== null && $categoryId !== '') {
            if (!is_string($categoryId) || !Uuid::isValid($categoryId)) {
                throw new HttpException(422, 'invalid_category_id', 'Product category ID is invalid.');
            }
        } else {
            $categoryId = null;
        }

        $variantsInput = $input['variants'] ?? [];
        if (!is_array($variantsInput) || !array_is_list($variantsInput) || count($variantsInput) > 100) {
            throw new HttpException(422, 'invalid_variants', 'Product variants must be a list with no more than 100 entries.');
        }
        $variants = [];
        foreach ($variantsInput as $index => $variant) {
            if (!is_array($variant)) {
                throw new HttpException(422, 'invalid_variant', sprintf('Variant %d is invalid.', $index + 1));
            }
            $variantFa = $this->text($variant, 'name_fa', 120);
            $variantEn = $this->text($variant, 'name_en', 120);
            if ($variantFa === '' && $variantEn === '') {
                throw new HttpException(422, 'variant_name_required', sprintf('Variant %d needs a Persian or English name.', $index + 1));
            }
            $variants[] = [
                'name_fa' => $variantFa,
                'name_en' => $variantEn,
                'price' => $this->price($variant['price'] ?? null, 'variant price', false),
            ];
        }

        return [
            'category_id' => $categoryId,
            'name_fa' => $nameFa,
            'name_en' => $nameEn,
            'description_fa' => $this->text($input, 'description_fa', 5000),
            'description_en' => $this->text($input, 'description_en', 5000),
            'price' => $this->price($input['price'] ?? null, 'price', true),
            'image_url' => $this->url($input['image_url'] ?? null, 'image_url'),
            'image_media_id' => $this->mediaId($input['image_media_id'] ?? null, 'image_media_id'),
            'variants' => $variants,
            'is_available' => $this->boolean($input['is_available'] ?? true, 'is_available'),
            'is_active' => $this->boolean($input['is_active'] ?? true, 'is_active'),
            'is_featured' => $this->boolean($input['is_featured'] ?? false, 'is_featured'),
            'sort_order' => $this->integer($input['sort_order'] ?? 0, 'sort_order', 0, 1_000_000),
        ];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function settings(array $input): array
    {
        $language = $input['default_language'] ?? 'fa';
        if (!in_array($language, ['fa', 'en'], true)) {
            throw new HttpException(422, 'invalid_default_language', 'Default language must be fa or en.');
        }
        $design = $input['design'] ?? [];
        if (!is_array($design)) {
            throw new HttpException(422, 'invalid_design_settings', 'Design settings must be a JSON object under 128 KB.');
        }
        try {
            $designJson = json_encode($design, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpException(422, 'invalid_design_settings', 'Design settings must contain valid UTF-8 text.');
        }
        if (strlen($designJson) > 131_072) {
            throw new HttpException(422, 'invalid_design_settings', 'Design settings must be a JSON object under 128 KB.');
        }

        return [
            'cafe_name_fa' => $this->text($input, 'cafe_name_fa', 160),
            'cafe_name_en' => $this->text($input, 'cafe_name_en', 160),
            'tagline_fa' => $this->text($input, 'tagline_fa', 240),
            'tagline_en' => $this->text($input, 'tagline_en', 240),
            'address_fa' => $this->text($input, 'address_fa', 400),
            'address_en' => $this->text($input, 'address_en', 400),
            'logo_url' => $this->url($input['logo_url'] ?? '', 'logo_url') ?? '',
            'logo_media_id' => $this->mediaId($input['logo_media_id'] ?? null, 'logo_media_id'),
            'hero_image_url' => $this->url($input['hero_image_url'] ?? '', 'hero_image_url') ?? '',
            'hero_image_media_id' => $this->mediaId($input['hero_image_media_id'] ?? null, 'hero_image_media_id'),
            'hero_video_url' => $this->url($input['hero_video_url'] ?? '', 'hero_video_url') ?? '',
            'hero_video_media_id' => $this->mediaId($input['hero_video_media_id'] ?? null, 'hero_video_media_id'),
            'gallery_image_1_url' => $this->url($input['gallery_image_1_url'] ?? '', 'gallery_image_1_url') ?? '',
            'gallery_image_1_media_id' => $this->mediaId($input['gallery_image_1_media_id'] ?? null, 'gallery_image_1_media_id'),
            'gallery_image_2_url' => $this->url($input['gallery_image_2_url'] ?? '', 'gallery_image_2_url') ?? '',
            'gallery_image_2_media_id' => $this->mediaId($input['gallery_image_2_media_id'] ?? null, 'gallery_image_2_media_id'),
            'currency' => $this->text($input, 'currency', 16),
            'default_language' => $language,
            'show_prices' => $this->boolean($input['show_prices'] ?? true, 'show_prices'),
            'design' => $this->design($design),
        ];
    }

    /** @param array<string, mixed> $design @return array<string, mixed> */
    private function design(array $design): array
    {
        $allowedRoot = ['defaultTheme', 'allowThemeToggle', 'colors', 'fonts', 'typography', 'layout', 'homepage'];
        $this->rejectUnknownKeys($design, $allowedRoot, 'design');
        $result = [];

        if (array_key_exists('defaultTheme', $design)) {
            if (!in_array($design['defaultTheme'], ['light', 'dark'], true)) {
                throw new HttpException(422, 'invalid_design_theme', 'Design theme must be light or dark.');
            }
            $result['defaultTheme'] = $design['defaultTheme'];
        }
        if (array_key_exists('allowThemeToggle', $design)) {
            $result['allowThemeToggle'] = $this->boolean($design['allowThemeToggle'], 'allowThemeToggle');
        }

        if (isset($design['colors'])) {
            $colors = $this->object($design['colors'], 'colors');
            $colorKeys = [
                'lightBackground', 'lightSurface', 'lightText', 'lightMuted', 'lightAccent', 'lightAccentStrong', 'lightGrid', 'lightBorder', 'lightHeroTitle', 'lightSectionTitle', 'lightProductName', 'lightProductDescription', 'lightPrice', 'lightCategoryName', 'lightFeatureBackground', 'lightFeatureForeground', 'lightHeroOverlayColor', 'lightHeaderBackground', 'lightHeaderForeground', 'lightButtonBackground', 'lightButtonForeground', 'lightButtonBorder', 'lightCategoryBackground', 'lightCategoryActiveBackground', 'lightCategoryActiveBorder', 'lightFooterBackground', 'lightFooterForeground', 'lightGridHighlight',
                'darkBackground', 'darkSurface', 'darkText', 'darkMuted', 'darkAccent', 'darkAccentStrong', 'darkGrid', 'darkBorder', 'darkHeroTitle', 'darkSectionTitle', 'darkProductName', 'darkProductDescription', 'darkPrice', 'darkCategoryName', 'darkFeatureBackground', 'darkFeatureForeground', 'darkHeroOverlayColor', 'darkHeaderBackground', 'darkHeaderForeground', 'darkButtonBackground', 'darkButtonForeground', 'darkButtonBorder', 'darkCategoryBackground', 'darkCategoryActiveBackground', 'darkCategoryActiveBorder', 'darkFooterBackground', 'darkFooterForeground', 'darkGridHighlight',
            ];
            $this->rejectUnknownKeys($colors, $colorKeys, 'colors');
            foreach ($colors as $key => $value) {
                if (!is_string($value) || !preg_match('/^#[0-9a-f]{6}$/i', $value)) {
                    throw new HttpException(422, 'invalid_design_color', sprintf('Design color %s must be a six-digit hex color.', $key));
                }
            }
            $result['colors'] = $colors;
        }

        if (isset($design['fonts'])) {
            $fonts = $this->object($design['fonts'], 'fonts');
            $this->rejectUnknownKeys($fonts, ['faFamily', 'enFamily', 'faCustomUrl', 'enCustomUrl'], 'fonts');
            foreach (['faFamily', 'enFamily'] as $key) {
                if (isset($fonts[$key]) && (!is_string($fonts[$key]) || !preg_match('/^[a-zA-Z0-9 _-]{1,48}$/', $fonts[$key]))) {
                    throw new HttpException(422, 'invalid_font_family', sprintf('Font family %s contains unsupported characters.', $key));
                }
            }
            foreach (['faCustomUrl', 'enCustomUrl'] as $key) {
                if (array_key_exists($key, $fonts)) {
                    $fonts[$key] = $this->url($fonts[$key], $key) ?? '';
                }
            }
            $result['fonts'] = $fonts;
        }

        if (isset($design['typography'])) {
            $ranges = [
                'heroTitle' => [28, 112], 'sectionTitle' => [20, 64], 'productName' => [10, 28], 'productDescription' => [9, 22],
                'price' => [9, 24], 'categoryName' => [10, 26], 'brandName' => [10, 30], 'brandTagline' => [7, 18],
                'eyebrow' => [7, 16], 'buttonText' => [9, 20], 'footerText' => [7, 16], 'bodyText' => [10, 22],
                'introText' => [12, 28], 'navigationText' => [9, 18], 'galleryCaption' => [10, 22], 'bodyLineHeight' => [1.2, 2.6],
                'headingWeight' => [400, 800],
            ];
            $result['typography'] = $this->numericGroup($design['typography'], $ranges, 'typography');
        }

        if (isset($design['layout'])) {
            $layout = $this->object($design['layout'], 'layout');
            $numeric = [
                'productColumnsDesktop' => [1, 6], 'productColumnsTablet' => [1, 4], 'productColumnsMobile' => [1, 3],
                'categoryColumnsDesktop' => [2, 7], 'categoryColumnsMobile' => [1, 3], 'productGap' => [4, 48],
                'categoryGap' => [0, 24], 'pageWidth' => [760, 1600], 'pageGutter' => [8, 90],
                'pageGutterMobile' => [6, 32], 'headerHeight' => [54, 150], 'brandLogoSize' => [24, 100],
                'brandLogoSizeMobile' => [22, 72], 'categoryIconSize' => [16, 56], 'featureLogoSize' => [36, 220],
                'menuIntroPadding' => [24, 140], 'cardRadius' => [0, 28], 'categoryMinHeight' => [70, 210], 'gridCellSize' => [18, 100],
            ];
            $choices = [
                'menuLayout' => ['grid', 'list', 'hybrid'],
                'productImageRatio' => ['1 / 1', '4 / 3', '3 / 4', '16 / 9'],
                'galleryImageRatio' => ['1 / 1', '4 / 3', '3 / 4', '16 / 9'],
                'imageFit' => ['cover', 'contain'],
                'productContentAlign' => ['start', 'center'],
                'productCardStyle' => ['plain', 'bordered', 'filled'],
            ];
            $layoutAllowed = [...array_keys($numeric), ...array_keys($choices), 'showGridLines'];
            $this->rejectUnknownKeys($layout, $layoutAllowed, 'layout');
            $result['layout'] = $this->numericGroup(array_intersect_key($layout, $numeric), $numeric, 'layout');
            foreach ($choices as $key => $allowed) {
                if (array_key_exists($key, $layout)) {
                    if (!in_array($layout[$key], $allowed, true)) {
                        throw new HttpException(422, 'invalid_design_choice', sprintf('Layout setting %s is invalid.', $key));
                    }
                    $result['layout'][$key] = $layout[$key];
                }
            }
            if (array_key_exists('showGridLines', $layout)) {
                $result['layout']['showGridLines'] = $this->boolean($layout['showGridLines'], 'showGridLines');
            }
        }

        if (isset($design['homepage'])) {
            $homepage = $this->object($design['homepage'], 'homepage');
            $numeric = ['heroHeight' => [300, 900], 'galleryColumns' => [1, 3], 'sectionSpacing' => [24, 150], 'heroImageOverlay' => [0, 90]];
            $choices = [
                'heroTextAlign' => ['start', 'center'],
                'heroImagePosition' => ['center', 'top', 'bottom'],
            ];
            $textLimits = [
                'heroTitleFa' => 180, 'heroTitleEn' => 180, 'heroDescriptionFa' => 500, 'heroDescriptionEn' => 500,
                'introTextFa' => 500, 'introTextEn' => 500, 'galleryHeadingFa' => 100, 'galleryHeadingEn' => 100,
                'featureEyebrowFa' => 100, 'featureEyebrowEn' => 100, 'featureTitleFa' => 180, 'featureTitleEn' => 180,
                'featureDescriptionFa' => 500, 'featureDescriptionEn' => 500,
            ];
            $homepageAllowed = [...array_keys($numeric), ...array_keys($choices), 'showIntro', 'showGallery', 'showMenuFeature', 'showAddress', ...array_keys($textLimits)];
            $this->rejectUnknownKeys($homepage, $homepageAllowed, 'homepage');
            $result['homepage'] = $this->numericGroup(array_intersect_key($homepage, $numeric), $numeric, 'homepage');
            foreach ($choices as $key => $allowed) {
                if (array_key_exists($key, $homepage)) {
                    if (!in_array($homepage[$key], $allowed, true)) {
                        throw new HttpException(422, 'invalid_homepage_choice', sprintf('Homepage setting %s is invalid.', $key));
                    }
                    $result['homepage'][$key] = $homepage[$key];
                }
            }
            foreach (['showIntro', 'showGallery', 'showMenuFeature', 'showAddress'] as $key) {
                if (array_key_exists($key, $homepage)) {
                    $result['homepage'][$key] = $this->boolean($homepage[$key], $key);
                }
            }
            foreach ($textLimits as $key => $max) {
                if (array_key_exists($key, $homepage)) {
                    $result['homepage'][$key] = $this->stringValue($homepage[$key], $key, $max);
                }
            }
        }

        return $result;
    }

    /** @param mixed $group @param array<string, array{int|float, int|float}> $ranges @return array<string, int|float> */
    private function numericGroup(mixed $group, array $ranges, string $label): array
    {
        $values = $this->object($group, $label);
        $this->rejectUnknownKeys($values, array_keys($ranges), $label);
        $result = [];
        foreach ($values as $key => $value) {
            [$min, $max] = $ranges[$key];
            if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
                throw new HttpException(422, 'invalid_design_number', sprintf('Design setting %s must be numeric.', $key));
            }
            $number = (float) $value;
            if (!is_finite($number) || $number < $min || $number > $max) {
                throw new HttpException(422, 'design_number_out_of_range', sprintf('Design setting %s is outside its allowed range.', $key));
            }
            $result[$key] = in_array($key, ['productColumnsDesktop', 'productColumnsTablet', 'productColumnsMobile', 'categoryColumnsDesktop', 'categoryColumnsMobile', 'galleryColumns', 'headingWeight'], true)
                ? (int) round($number)
                : $number;
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function object(mixed $value, string $label): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new HttpException(422, 'invalid_design_group', sprintf('Design group %s must be an object.', $label));
        }
        return $value;
    }

    /** @param array<string, mixed> $values @param list<string> $allowed */
    private function rejectUnknownKeys(array $values, array $allowed, string $group): void
    {
        foreach (array_keys($values) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                throw new HttpException(422, 'unknown_design_setting', sprintf('Unknown setting in %s.', $group));
            }
        }
    }

    /** @param array<string, mixed> $input */
    private function text(array $input, string $key, int $max): string
    {
        return $this->stringValue($input[$key] ?? '', $key, $max);
    }

    private function stringValue(mixed $value, string $key, int $max): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $max) {
            throw new HttpException(422, 'invalid_text', sprintf('Field %s must be text no longer than %d characters.', $key, $max));
        }
        return trim($value);
    }

    private function integer(mixed $value, string $key, int $min, int $max): int
    {
        $validated = filter_var($value, FILTER_VALIDATE_INT);
        if ($validated === false || $validated < $min || $validated > $max) {
            throw new HttpException(422, 'invalid_integer', sprintf('Field %s is outside its allowed range.', $key));
        }
        return $validated;
    }

    private function boolean(mixed $value, string $key): bool
    {
        if (!is_bool($value)) {
            throw new HttpException(422, 'invalid_boolean', sprintf('Field %s must be a boolean.', $key));
        }
        return $value;
    }

    private function mediaId(mixed $value, string $key): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || !Uuid::isValid($value)) {
            throw new HttpException(422, 'invalid_media_id', sprintf('Field %s must be a valid media ID.', $key));
        }
        return $value;
    }

    private function price(mixed $value, string $key, bool $nullable): ?string
    {
        if ($nullable && ($value === null || $value === '')) {
            return null;
        }
        if (is_float($value)) {
            $raw = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } elseif (is_int($value) || is_string($value)) {
            $raw = (string) $value;
        } else {
            $raw = '';
        }
        if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $raw)) {
            throw new HttpException(422, 'invalid_price', sprintf('%s must be a non-negative amount with up to two decimals.', ucfirst($key)));
        }
        [$whole, $fraction] = array_pad(explode('.', $raw, 2), 2, '');
        return $whole . '.' . str_pad($fraction, 2, '0');
    }

    private function url(mixed $value, string $key): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || strlen($value) > 2048 || preg_match('/[\x00-\x20]/', $value) || str_contains($value, '\\')) {
            throw new HttpException(422, 'invalid_media_url', sprintf('Field %s contains an invalid URL.', $key));
        }
        if (str_starts_with($value, '/') && !str_starts_with($value, '//')) {
            $path = parse_url($value, PHP_URL_PATH);
            $decodedPath = is_string($path) ? rawurldecode($path) : '';
            if (is_string($path) && !str_contains($decodedPath, '\\') && !str_contains($decodedPath, "\0") && !in_array('..', explode('/', $decodedPath), true)) {
                return $value;
            }
            throw new HttpException(422, 'invalid_media_url', sprintf('Field %s contains an invalid local path.', $key));
        }
        $parts = parse_url($value);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new HttpException(422, 'invalid_media_url', sprintf('Field %s must be a local path or HTTPS URL.', $key));
        }
        return $value;
    }
}
