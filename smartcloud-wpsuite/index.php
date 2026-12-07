<?php
/**
 * Admin class to create settings page and  REST API endpoint to handle parameter updates coming from the settings front-end,
 * and load the settings.
 *
 */

namespace SmartCloud\WPSuite\Hub;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}
if (file_exists(filename: SMARTCLOUD_WPSUITE_PATH . 'model.php')) {
    require_once SMARTCLOUD_WPSUITE_PATH . 'model.php';
}
if (file_exists(filename: SMARTCLOUD_WPSUITE_PATH . 'custom-translations.php')) {
    require_once SMARTCLOUD_WPSUITE_PATH . 'custom-translations.php';
}
require_once SMARTCLOUD_WPSUITE_PATH . 'navigation.php';
require_once SMARTCLOUD_WPSUITE_PATH . 'backend-profiles.php';
require_once SMARTCLOUD_WPSUITE_PATH . 'deployment-review.php';
if (!class_exists(McpAdminPermissions::class, false)) {
    require_once __DIR__ . '/mcp-admin-permissions.php';
}
BackendProfiles::boot();
if (
    !class_exists('\\SmartCloud\\WPSuite\\Hub\\Abilities\\Product_Provider_Base', false)
    && file_exists(filename: SMARTCLOUD_WPSUITE_PATH . 'abilities.php')
) {
    require_once SMARTCLOUD_WPSUITE_PATH . 'abilities.php';
}

const VERSION_WEBCRYPTO = '1.1.8';
const VERSION_AMPLIFY = '1.1.20';
const VERSION_MANTINE = '1.0.8';
const WPSUITE_CUSTOM_CSS_STYLESHEET = 'smartcloud-wpsuiteio-theme';
const WPSUITE_CUSTOM_CSS_SECTION = 'smartcloud_wpsuiteio_theme_css';
const WPSUITE_VIRTUAL_ASSET_PATH = 'smartcloud-wpsuiteio';
const WPSUITE_VIRTUAL_ASSET_QUERY_VAR = 'smartcloud_wpsuiteio_asset';
const WPSUITE_VIRTUAL_ASSET_REWRITE_VERSION = '2';
const WPSUITE_LICENSE_OPTION = 'smartcloud-wpsuiteio/license-jws';
const WPSUITE_CONFIG_OPTION = 'smartcloud-wpsuiteio/config-encrypted';
const WPSUITE_LICENSE_BINDING_OPTION = 'smartcloud-wpsuiteio/license-binding';
const WPSUITE_LICENSE_REFRESH_OPTION = 'smartcloud-wpsuiteio/license-last-refresh';
const WPSUITE_LICENSE_REFRESH_LOCK = 'smartcloud-wpsuiteio/license-refresh-lock';
const WPSUITE_NAMESPACE_MIGRATION_OPTION = 'smartcloud-wpsuite/namespace-migration-version';
const WPSUITE_NAMESPACE_MIGRATION_VERSION = '1';

/** Return the build-time digest, falling back for older or invalid installations. */
function amplifyVendorDigest(string $assetPath): string
{
    $manifestPath = dirname($assetPath) . '/amplify-vendor.sha256.php';
    // Parse the generated data without executing a potentially malformed PHP file.
    $manifest = @file_get_contents($manifestPath, false, null, 0, 256);
    if (is_string($manifest) && preg_match("/\A<\?php\nreturn '([0-9a-f]{64})';\n\z/D", $manifest, $matches)) {
        return $matches[1];
    }
    return hash_file('sha256', $assetPath);
}

function amplifyFrontendUiUrl(): ?string
{
    $ui = 'assets/js/amplify-ui.min.js';
    if (!is_file(SMARTCLOUD_WPSUITE_PATH . $ui) || !is_file(SMARTCLOUD_WPSUITE_PATH . 'assets/js/amplify-sdk.min.js')) {
        return null;
    }
    return add_query_arg('ver', VERSION_AMPLIFY, SMARTCLOUD_WPSUITE_URL . $ui);
}

class HubAdmin
{
    private SiteSettings $siteSettings;
    private CustomTranslationsCatalog $customTranslations;
    private string $legacyThemeCss = '';
    private bool $bootstrapEnqueued = false;
    private ?AdminNavigation $navigation = null;
    private string $mcpEditorHook = '';

    public function __construct()
    {
        SiteKeyStorage::registerFilters();
        add_action('admin_notices', array(SiteKeyStorage::class, 'notice'));
        $this->customTranslations = new CustomTranslationsCatalog(
            fn(string $revision): string => $this->getCustomTranslationsAssetUrl($revision)
        );
        $this->migrateLegacyNamespaceOptions();
        $defaultSiteSettings = new SiteSettings(
            accountId: '',
            siteId: '',
            lastUpdate: 0,
            subscriber: false,
            siteKey: '',
            reCaptchaPublicKey: '',
            useRecaptchaNet: false,
            useRecaptchaEnterprise: false,
            renderRecaptchaProvider: true,
        );
        $stored = get_option(SMARTCLOUD_WPSUITE_CANONICAL_SLUG . '/site-settings', null);
        if ($stored === null) $stored = get_option(SMARTCLOUD_WPSUITE_LEGACY_SLUG . '/site-settings', $defaultSiteSettings);
        $values = is_object($stored) ? get_object_vars($stored) : (is_array($stored) ? $stored : array());
        $this->legacyThemeCss = $this->normalizeThemeCssValue($values['wpsuiteThemeCss'] ?? '');
        $this->siteSettings = SiteSettings::fromArray($values);
        // Persist the alias addition without replacing unknown settings or changing IDs.
        if (!array_key_exists('workspaceId', $values) && $this->siteSettings->workspaceId !== '') {
            $migrated = is_array($stored) ? get_object_vars($this->siteSettings) : $this->siteSettings;
            try { $this->writeSiteSettingsOptions($migrated); } catch (\RuntimeException $error) { /* Preserve existing options if encryption is unavailable. */ }
        }
        SiteKeyStorage::migratePlaintextOptions();
        // Re-read after migration: a failed seal must never leave a plaintext runtime fallback.
        $current = get_option(SMARTCLOUD_WPSUITE_CANONICAL_SLUG . '/site-settings', null);
        if ($current === null) $current = get_option(SMARTCLOUD_WPSUITE_LEGACY_SLUG . '/site-settings', $defaultSiteSettings);
        $this->siteSettings = SiteSettings::fromArray(is_object($current) ? get_object_vars($current) : (is_array($current) ? $current : array()));
        BackendProfiles::setValidator(fn(SiteSettings $settings) => $this->readConnectionConfig($settings, $settings->workspaceId, $settings->siteId, $settings->siteKey));
        add_filter('smartcloud_wpsuite_replace_theme_css_fragment', array($this, 'replaceThemeCssFragment'), 10, 3);
        add_filter('smartcloud_wpsuite_custom_translations_url', array($this, 'filterCustomTranslationsUrl'));
        add_filter('smartcloud_wpsuite_apply_platform_deployment_candidate', array($this, 'applyPlatformDeploymentCandidate'), 10, 2);
        $this->registerRestRoutes();
    }

    /**
     * Replace one owner-delimited fragment of the WordPress-managed WP Suite stylesheet.
     *
     * @param mixed  $previous_result Value supplied by an earlier filter callback.
     * @param string $owner           Stable lowercase owner slug.
     * @param string $css             CSS declarations owned by the caller.
     * @return array<string, mixed>|WP_Error
     */
    public function replaceThemeCssFragment(mixed $previous_result, string $owner, string $css): array|WP_Error
    {
        if (!current_user_can('edit_css')) {
            return new WP_Error(
                'wpsuite_theme_css_forbidden',
                __('You are not allowed to update WP Suite Theme CSS.', 'smartcloud-commerce')
            );
        }

        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,62}$/', $owner)) {
            return new WP_Error(
                'wpsuite_theme_css_owner_invalid',
                __('The WP Suite Theme CSS owner is invalid.', 'smartcloud-commerce')
            );
        }

        $css = $this->normalizeThemeCssValue($css);
        if (strlen($css) > 100000 || str_contains($css, 'WPSuite managed CSS:')) {
            return new WP_Error(
                'wpsuite_theme_css_fragment_invalid',
                __('The WP Suite Theme CSS fragment is invalid.', 'smartcloud-commerce')
            );
        }

        $begin = '/* WPSuite managed CSS: ' . $owner . ' begin */';
        $end = '/* WPSuite managed CSS: ' . $owner . ' end */';
        $current = $this->normalizeThemeCssValue(wp_get_custom_css(WPSUITE_CUSTOM_CSS_STYLESHEET));
        $pattern = '/(?:\n{0,2})?' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '(?:\n{0,2})?/s';
        $current = preg_replace($pattern, "\n", $current);
        if (!is_string($current)) {
            return new WP_Error(
                'wpsuite_theme_css_replace_failed',
                __('The WP Suite Theme CSS fragment could not be replaced.', 'smartcloud-commerce')
            );
        }

        $current = trim($current);
        if ($css !== '') {
            $fragment = $begin . "\n" . $css . "\n" . $end;
            $current = $current === '' ? $fragment : $current . "\n\n" . $fragment;
        }

        $result = wp_update_custom_css_post(
            $current,
            array('stylesheet' => WPSUITE_CUSTOM_CSS_STYLESHEET)
        );
        if (is_wp_error($result)) {
            return $result;
        }

        return array(
            'success' => true,
            'owner' => $owner,
            'fragment_removed' => $css === '',
        );
    }

    public function init(): void
    {
        // HubAdmin::init() itself runs on WordPress' init hook. Registering a
        // second init callback here would be too late for the current request,
        // so install the rule immediately before request parsing begins.
        $this->registerVirtualAssetRewrite();
        add_filter('query_vars', array($this, 'registerVirtualAssetQueryVar'));
        // Serve file-like virtual URLs before redirect_canonical() can append
        // the site's trailing slash and turn every asset load into two requests.
        add_action('template_redirect', array($this, 'serveVirtualAsset'), 0);
        add_action('customize_register', array($this, 'registerThemeCssCustomizer'));
        add_action('admin_init', array($this, 'migrateLegacyStorage'));
        add_action('admin_menu', array($this, 'mergeLegacyAdminMenu'), PHP_INT_MAX);
        (new DeploymentReview())->boot();
        $this->navigation = new AdminNavigation($this);
        add_action('admin_menu', array($this->navigation, 'registerMenus'), PHP_INT_MAX);
        add_action('admin_menu', array($this, 'registerDelegatedMcpPage'));
        add_filter('smartcloud_wpsuite_theme_css_url', array($this, 'filterThemeCssUrl'));
        add_filter('smartcloud_wpsuite_theme_css_urls', array($this, 'filterThemeCssUrls'));
        add_action('wp_enqueue_scripts', array($this, 'addMainScript'), PHP_INT_MAX);
        add_action('admin_enqueue_scripts', array($this, 'addMainScript'), PHP_INT_MAX);
        add_action('wp_head', array($this, 'printBootstrap'), 1);
        add_action('admin_head', array($this, 'printBootstrap'), 1);

        // Front‑end assets + shortcodes
        add_action('wp_enqueue_scripts', array($this, 'enqueueScripts', ), 10);
        add_action('admin_init', array($this, 'enqueueScripts'), 10);
        add_action('elementor/preview/after_enqueue_scripts', array($this, 'enqueueScripts'), 10);

    }

    public function registerVirtualAssetRewrite(): void
    {
        if (BackendProfiles::eligible()) {
            add_rewrite_rule('^' . WPSUITE_VIRTUAL_ASSET_PATH . '/(profile/(?:production|development)/[1-9][0-9]*/(?:theme\\.css|lic\\.jws|config\\.enc|custom-translations\\.json))/?$',
                'index.php?' . WPSUITE_VIRTUAL_ASSET_QUERY_VAR . '=$matches[1]', 'top');
            if (get_option('smartcloud-wpsuite/backend-profile-asset-rewrite', '') !== '1') {
                flush_rewrite_rules(false);
                update_option('smartcloud-wpsuite/backend-profile-asset-rewrite', '1', false);
            }
        }
        add_rewrite_rule(
            '^' . WPSUITE_VIRTUAL_ASSET_PATH . '/(theme\.css|lic\.jws|config\.enc|custom-translations\.json)/?$',
            'index.php?' . WPSUITE_VIRTUAL_ASSET_QUERY_VAR . '=$matches[1]',
            'top'
        );

        $rewrite_option = 'smartcloud-wpsuiteio/asset-rewrite-version';
        if (get_option($rewrite_option) !== WPSUITE_VIRTUAL_ASSET_REWRITE_VERSION) {
            flush_rewrite_rules(false);
            update_option($rewrite_option, WPSUITE_VIRTUAL_ASSET_REWRITE_VERSION, false);
        }
    }

    /**
     * @param string[] $query_vars Public WordPress query variables.
     * @return string[]
     */
    public function registerVirtualAssetQueryVar(array $query_vars): array
    {
        $query_vars[] = WPSUITE_VIRTUAL_ASSET_QUERY_VAR;
        return $query_vars;
    }

    public function registerThemeCssCustomizer(\WP_Customize_Manager $wp_customize): void
    {
        $wp_customize->add_section(
            WPSUITE_CUSTOM_CSS_SECTION,
            array(
                'title' => __('WP Suite Theme CSS', 'smartcloud-commerce'),
                'description' => __('CSS saved by WordPress and loaded inside WP Suite component style scopes.', 'smartcloud-commerce'),
                'priority' => 200,
            )
        );

        $setting_id = 'custom_css[' . WPSUITE_CUSTOM_CSS_STYLESHEET . ']';
        $setting = new \WP_Customize_Custom_CSS_Setting(
            $wp_customize,
            $setting_id,
            array(
                'capability' => 'edit_css',
                'transport' => 'refresh',
            )
        );
        $wp_customize->add_setting($setting);
        $wp_customize->add_control(
            new \WP_Customize_Code_Editor_Control(
                $wp_customize,
                $setting_id,
                array(
                    'label' => __('WP Suite Theme CSS', 'smartcloud-commerce'),
                    'description' => __('Shared CSS for WP Suite components. WordPress validates the stylesheet before it is saved.', 'smartcloud-commerce'),
                    'section' => WPSUITE_CUSTOM_CSS_SECTION,
                    'settings' => $setting_id,
                    'code_type' => 'text/css',
                )
            )
        );
    }

    public function migrateLegacyStorage(): void
    {
        if (!current_user_can('edit_css')) {
            return;
        }

        $current_css = wp_get_custom_css(WPSUITE_CUSTOM_CSS_STYLESHEET);
        $migration_css = $this->getLegacyThemeCssForMigration();
        if ($current_css === '' && $migration_css !== '') {
            $result = wp_update_custom_css_post(
                $migration_css,
                array('stylesheet' => WPSUITE_CUSTOM_CSS_STYLESHEET)
            );
            if (is_wp_error($result)) {
                return;
            }
        }

        $stored = get_option(SMARTCLOUD_WPSUITE_CANONICAL_SLUG . '/site-settings');
        $values = is_object($stored) ? get_object_vars($stored) : (is_array($stored) ? $stored : array());
        if (array_key_exists('wpsuiteThemeCss', $values)) {
            $this->writeSiteSettingsOptions($this->siteSettings);
        }

        if ($this->siteSettings->subscriber) {
            $this->migrateLegacyLicenseFiles();
        }
    }

    private function getLegacyThemeCssForMigration(): string
    {
        $upload_dir = wp_upload_dir();
        if (empty($upload_dir['error'])) {
            $legacy_file = trailingslashit($upload_dir['basedir'])
                . SMARTCLOUD_WPSUITE_LEGACY_SLUG
                . '/wpsuite-theme.css';
            if (is_readable($legacy_file)) {
                $file_css = $this->normalizeThemeCssValue(file_get_contents($legacy_file));
                if ($file_css !== '') {
                    return $file_css;
                }
            }
        }

        // The old option retained the unsanitized editor value. Reject markup
        // during the one-time fallback migration instead of bypassing the core
        // CSS setting's normal save validation.
        if (str_contains($this->legacyThemeCss, '<')) {
            return '';
        }

        return $this->legacyThemeCss;
    }

    public function serveVirtualAsset(): void
    {
        $asset = (string) get_query_var(WPSUITE_VIRTUAL_ASSET_QUERY_VAR, '');
        $asset = strtok($asset, '?') ?: '';
        if (preg_match('~^profile/(production|development)/([1-9][0-9]*)/(theme\\.css|lic\\.jws|config\\.enc|custom-translations\\.json)$~D', $asset, $match)) {
            try {
                BackendProfiles::runWithContext(['id' => $match[1], 'bindingRevision' => (int) $match[2]], function () use ($match): void {
                    $this->siteSettings = BackendProfiles::settings();
                    $this->serveVirtualAssetContent($match[3]);
                });
            } catch (\Throwable $error) { status_header(404); nocache_headers(); exit; }
            return;
        }
        $this->serveVirtualAssetContent($asset);
    }

    private function serveVirtualAssetContent(string $asset): void
    {
        if (!in_array($asset, array('theme.css', 'lic.jws', 'config.enc', 'custom-translations.json'), true)) {
            return;
        }

        $modified_at = null;
        if ($asset === 'theme.css') {
            $content = wp_get_custom_css(WPSUITE_CUSTOM_CSS_STYLESHEET);
            $content_type = 'text/css; charset=UTF-8';
            $cache_control = 'public, max-age=300, must-revalidate';
        } elseif ($asset === 'custom-translations.json') {
            $state = $this->customTranslations->getState();
            $modified_at = $this->customTranslations->modifiedAt();
            $content = $state['json'];
            $content_type = 'application/json; charset=UTF-8';
            $requested_revision = isset($_GET['ver']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only cache selector for a virtual asset; no state is changed.
                ? sanitize_text_field(wp_unslash($_GET['ver'])) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- See the read-only cache selector above.
                : '';
            $cache_control = hash_equals($state['revision'], $requested_revision)
                ? 'public, max-age=31536000, immutable'
                : 'public, max-age=300, must-revalidate';
        } elseif ($asset === 'lic.jws') {
            $content = get_option(BackendProfiles::optionName(WPSUITE_LICENSE_OPTION), '');
            $content_type = 'application/jose';
            $cache_control = 'private, no-cache, must-revalidate';
        } else {
            $content = get_option(BackendProfiles::optionName(WPSUITE_CONFIG_OPTION), '');
            $content_type = 'text/plain; charset=UTF-8';
            $cache_control = 'private, no-cache, must-revalidate';
        }

        if (in_array($asset, array('lic.jws', 'config.enc'), true)) {
            $refreshed = (int) get_option(BackendProfiles::optionName(WPSUITE_LICENSE_REFRESH_OPTION), 0);
            if ($refreshed > 0) $modified_at = $refreshed;
        }

        if (in_array($asset, array('lic.jws', 'config.enc'), true) && !$this->hasCurrentConfigBinding()) {
            $content = '';
        }

        if (!is_string($content)
            || (in_array($asset, array('lic.jws', 'config.enc'), true) && $content === '')
        ) {
            status_header(404);
            nocache_headers();
            exit;
        }

        $etag = '"' . hash('sha256', $content) . '"';
        // This is the saved source's timestamp, never the current request time.
        if ($modified_at !== null) header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $modified_at) . ' GMT');
        $request_etag = isset($_SERVER['HTTP_IF_NONE_MATCH'])
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_IF_NONE_MATCH']))
            : '';
        if (hash_equals($etag, $request_etag)) {
            status_header(304);
            header('Cache-Control: ' . $cache_control);
            header('ETag: ' . $etag);
            header('X-Content-Type-Options: nosniff');
            exit;
        }

        status_header(200);
        header('Content-Type: ' . $content_type);
        header('Content-Length: ' . strlen($content));
        header('Content-Disposition: inline; filename="' . $asset . '"');
        header('Cache-Control: ' . $cache_control);
        header('ETag: ' . $etag);
        header('X-Content-Type-Options: nosniff');
        echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw virtual asset response.
        exit;
    }

    /**
     * Add inline scripts that expose PHP constants to JS.
     */
    public function addMainScript(): void
    {
        if ($this->bootstrapEnqueued) {
            return;
        }
        $data = array(
            'restUrl' => rest_url(SMARTCLOUD_WPSUITE_CANONICAL_SLUG . '/v1'),
            'uploadUrl' => $this->getVirtualAssetBaseUrl(),
            'nonce' => wp_create_nonce('wp_rest'),
            'mcpAccessLinks' => is_admin() ? ($this->navigation?->mcpAccessLinks() ?? array()) : array(),
            'themeCssEditorUrl' => current_user_can('edit_css')
                ? add_query_arg('autofocus[section]', WPSUITE_CUSTOM_CSS_SECTION, admin_url('customize.php'))
                : '',
            'siteSettings' => array(
                'workspaceId' => $this->siteSettings->workspaceId,
                'accountId' => $this->siteSettings->accountId,
                'workspaceApiMode' => $this->siteSettings->workspaceApiMode,
                'platformApiBaseUrl' => $this->siteSettings->platformApiBaseUrl,
                'platformConfigUrl' => $this->siteSettings->platformConfigUrl,
                'siteId' => $this->siteSettings->siteId,
                'siteKey' => is_admin() && current_user_can('manage_options') ? $this->siteSettings->siteKey : '',
                'lastUpdate' => $this->siteSettings->lastUpdate,
                'subscriber' => $this->siteSettings->subscriber,
                'reCaptchaPublicKey' => $this->siteSettings->reCaptchaPublicKey,
                'useRecaptchaNet' => $this->siteSettings->useRecaptchaNet,
                'useRecaptchaEnterprise' => $this->siteSettings->useRecaptchaEnterprise,
                'renderRecaptchaProvider' => $this->siteSettings->renderRecaptchaProvider,
                'themeCssUrls' => $this->siteSettings->themeCssUrls,
                'customTranslationsUrl' => $this->customTranslations->hasTranslations()
                    ? $this->customTranslations->getAssetUrl()
                    : '',
                'customTranslationsDefaultLocale' => $this->customTranslations->getState()['defaultLocale'] ?? '',
                'hubInstalled' => true,
            ),
        );
        if (BackendProfiles::eligible()) {
            $data['backendProfilesAvailable'] = true;
            $data['backendProfile'] = BackendProfiles::captureContext();
        }
        $encoded_data = wp_json_encode(
            $data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        if (!is_string($encoded_data)) {
            $encoded_data = '{}';
        }

        $js = 'const __wpsuiteGlobal = (typeof globalThis !== "undefined") ? globalThis : window;
__wpsuiteGlobal.WpSuite = __wpsuiteGlobal.WpSuite ?? {};
__wpsuiteGlobal.WpSuite.plugins = __wpsuiteGlobal.WpSuite.plugins ?? {};
__wpsuiteGlobal.WpSuite.events = __wpsuiteGlobal.WpSuite.events ?? {
  emit: function (type, detail) { window.dispatchEvent(new CustomEvent(type, { detail })); },
  on: function (type, cb, opts) { window.addEventListener(type, cb, opts); },
};
Object.assign(__wpsuiteGlobal.WpSuite, ' . $encoded_data . ');
// backward compatibility
var WpSuite = __wpsuiteGlobal.WpSuite;
';
        // The data is JSON-encoded with HTML-significant characters escaped.
        // KSES must not process JavaScript because it corrupts valid CSS selectors
        // embedded in the site settings and can turn this whole bootstrap invalid.
        wp_register_script('smartcloud-wpsuite-bootstrap', false, array(), SMARTCLOUD_WPSUITE_VERSION, false);
        wp_enqueue_script('smartcloud-wpsuite-bootstrap');
        $this->bootstrapEnqueued = true;
        wp_add_inline_script('smartcloud-wpsuite-bootstrap', $js, 'before');
    }

    /** Print the queued bootstrap before other head callbacks use the global. */
    public function printBootstrap(): void
    {
        $this->addMainScript();
        wp_print_scripts(array('smartcloud-wpsuite-bootstrap'));
    }

    /**
     * Enqueue inline scripts that expose PHP constants to JS.
     */
    public function enqueueScripts(): void
    {
        wp_register_script('smartcloud-wpsuite-bootstrap', false, array(), SMARTCLOUD_WPSUITE_VERSION, false);
        $scriptArgs = array('in_footer' => true, 'strategy' => 'defer');
        wp_register_script(
            'smartcloud-wpsuite-webcrypto-vendor',
            SMARTCLOUD_WPSUITE_URL . 'assets/js/webcrypto-vendor.min.js',
            array(),
            VERSION_WEBCRYPTO,
            $scriptArgs
        );
        // The frontend configuration reader returns before importing JOSE
        // on sites without a subscription. Keep the full handle available
        // for callers that explicitly need the crypto runtime.
        wp_register_script(
            'smartcloud-wpsuite-config-crypto',
            false,
            $this->siteSettings->subscriber ? array('smartcloud-wpsuite-webcrypto-vendor') : array(),
            VERSION_WEBCRYPTO,
            true
        );

        $react = array('react', 'react-dom', 'react-jsx-runtime');
        if (!is_admin() && amplifyFrontendUiUrl() !== null) {
            wp_register_script(
                'smartcloud-wpsuite-amplify-sdk',
                SMARTCLOUD_WPSUITE_URL . 'assets/js/amplify-sdk.min.js',
                $react,
                VERSION_AMPLIFY,
                $scriptArgs
            );
            wp_register_script(
                'smartcloud-wpsuite-amplify-vendor',
                SMARTCLOUD_WPSUITE_URL . 'assets/js/amplify-ui.min.js',
                array('smartcloud-wpsuite-amplify-sdk'),
                VERSION_AMPLIFY,
                $scriptArgs
            );
        } else {
            wp_register_script(
                'smartcloud-wpsuite-amplify-vendor',
                SMARTCLOUD_WPSUITE_URL . 'assets/js/amplify-vendor.min.js',
                $react,
                VERSION_AMPLIFY . '-' . substr(amplifyVendorDigest(SMARTCLOUD_WPSUITE_PATH . 'assets/js/amplify-vendor.min.js'), 0, 16),
                $scriptArgs
            );
        }

        wp_register_script(
            'smartcloud-wpsuite-mantine-vendor',
            SMARTCLOUD_WPSUITE_URL . 'assets/js/mantine-vendor.min.js',
            array("react", "react-dom", "react-jsx-runtime"),
            \SmartCloud\WPSuite\Hub\VERSION_MANTINE . '-' . substr((string) hash_file('sha256', SMARTCLOUD_WPSUITE_PATH . 'assets/js/mantine-vendor.min.js'), 0, 16),
            array('in_footer' => true, 'strategy' => 'defer')
        );

        // The shared main bundle mounts the site-wide reCAPTCHA provider only when configured.
        if ($this->siteSettings->renderRecaptchaProvider && trim($this->siteSettings->reCaptchaPublicKey) !== '') {
            $main_script_dependencies = array_values(array_unique(array_merge(array('smartcloud-wpsuite-bootstrap'), $this->getAssetDependencies(SMARTCLOUD_WPSUITE_PATH . 'main.asset.php'))));
            wp_enqueue_script('smartcloud-wpsuite-main-script', SMARTCLOUD_WPSUITE_URL . 'main.js', $main_script_dependencies, SMARTCLOUD_WPSUITE_VERSION, array('in_footer' => true, 'strategy' => 'defer'));
        }
    }

    private function getAssetDependencies(string $asset_path): array
    {
        if (!file_exists($asset_path)) {
            return array();
        }

        $asset = require($asset_path);
        if (!is_array($asset)) {
            return array();
        }

        return is_array($asset['dependencies'] ?? null) ? $asset['dependencies'] : array();
    }

    public function getIconUrl()
    {
        return 'data:image/svg+xml;base64,PD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiIHN0YW5kYWxvbmU9Im5vIj8+CjxzdmcgeG1sbnM9Imh0dHA6Ly93d3cudzMub3JnLzIwMDAvc3ZnIiB2ZXJzaW9uPSIxLjAiIHdpZHRoPSIyMHB4IiBoZWlnaHQ9IjIwcHgiIHZpZXdCb3g9IjAgMCAyNzguMDAwMDAwIDI1NC4wMDAwMDAiIHByZXNlcnZlQXNwZWN0UmF0aW89InhNaWRZTWlkIG1lZXQiPgogIDxkZWZzPgogICAgPGxpbmVhckdyYWRpZW50IGlkPSJncmVlbiIgZ3JhZGllbnRUcmFuc2Zvcm09InJvdGF0ZSg0NSkiPgogICAgICA8c3RvcCBvZmZzZXQ9IjUwJSIgc3RvcC1jb2xvcj0iIzJBQ0Q0RSI+PC9zdG9wPgogICAgICA8c3RvcCBvZmZzZXQ9IjEwMCUiIHN0b3AtY29sb3I9IiM0RUZGQUEiPjwvc3RvcD4KICAgIDwvbGluZWFyR3JhZGllbnQ+CiAgPC9kZWZzPgogIDxzdHlsZSB0eXBlPSJ0ZXh0L2NzcyI+CgkJLnBhdGh7ZmlsbDp1cmwoJyNncmVlbicpO30KCTwvc3R5bGU+CiAgPGcgY2xhc3M9InBhdGgiIHRyYW5zZm9ybT0idHJhbnNsYXRlKDAuMDAwMDAwLDI1NC4wMDAwMDApIHNjYWxlKDAuMTAwMDAwLC0wLjEwMDAwMCkiIGZpbGw9IiMwMDAwMDAiIHN0cm9rZT0ibm9uZSI+CiAgICA8cGF0aCBkPSJNNDk1IDI1MDQgYy0xODQgLTY1IC0zMzEgLTE4NyAtNDA0IC0zMzUgLTUyIC0xMDUgLTcyIC0yMDMgLTczIC0zNDQgIDAgLTg4IDQgLTEyMyAyMiAtMTc1IDQxIC0xMjIgODkgLTIwMCAxODAgLTI5MSA3MSAtNzIgMTAxIC05NCAxODQgLTEzNSBsOTggIC00OSAxNTIgLTYgYzgzIC00IDQ1OSAtMTEgODM2IC0xNCA2NDMgLTcgNjg5IC05IDc0NSAtMjcgNzkgLTI2IDEzMyAtNTkgMTg4ICAtMTE0IDU4IC02MCA5NCAtMTMxIDExNSAtMjMyIDE5IC05MSAxMCAtMTcyIC0yOSAtMjc2IC00MCAtMTEwIC0xNjkgLTIxNyAgLTMwMyAtMjUyIC00MSAtMTEgLTIxNCAtMTQgLTg5NyAtMTQgbC04NDYgMCAtNjEgMzEgYy05MCA0NCAtMTQwIDExNCAtMTU3ICAyMTUgLTUgMzEgLTIgNDUgMTIgNjIgbDE4IDIxIDkxOSA3IDkxOSA3IDM5IDM1IGMyMSAxOSA0MSA0NSA0NCA1NyA3IDI3IC0xNCAgNzEgLTQ4IDEwMSAtMjMgMjEgLTMxIDIyIC01NDkgMjcgLTI5MCAzIC03NjUgMyAtMTA1OCAwIGwtNTMxIC02IDAgLTE1NyBjMCAgLTE4OSA5IC0yNDIgNTcgLTM0MCA2NCAtMTMyIDE4MyAtMjMwIDMzMiAtMjc0IDQ4IC0xNCAxNTIgLTE2IDkxNSAtMTYgOTY0IDAgIDkzOCAtMSAxMDg0IDcxIDY1IDMyIDEwMiA1OSAxNjUgMTIyIDE0NyAxNDcgMTk3IDI2MyAyMDUgNDc0IDQgMTE3IDIgMTM5IC0xOCAgMjAwIC04NCAyNTQgLTI1MiA0MTYgLTUwMCA0ODIgLTcwIDE4IC0xMjMgMjAgLTczMCAyNiAtMzYwIDQgLTcyNSAxMCAtODEwIDE0ICAtMTQ5IDYgLTE1OSA4IC0yMjEgMzggLTE0OSA3NCAtMjQ5IDIzNyAtMjQ5IDQwNiAwIDE4NSA5MSAzMzYgMjQ4IDQxMyA1NCAyNiAgNjcgMjggMjUyIDM1IDEwNyA0IDUwNiA4IDg4NSA4IGw2OTAgMSA2MCAtMjkgYzcxIC0zNCAxMTYgLTc5IDE0NCAtMTQxIDMwICAtNjkgMzQgLTExMSAxNCAtMTM3IGwtMTggLTIyIC05MTUgLTcgYy0xMDE3IC03IC05NTcgLTMgLTk5MCAtNzYgLTIxIC00OCAtMTMgIC04OSAyNSAtMTI4IGwyNSAtMjUgMTA0NCAwIGM1NzUgMCAxMDQ4IDQgMTA1MyA4IDQgNSA5IDg4IDExIDE4NSA0IDE3MSAzIDE3OSAgLTIyIDI0NyAtMzUgOTAgLTc0IDE1MSAtMTM5IDIxMiAtNjQgNjAgLTEyMiA5NSAtMjA2IDEyMiAtNjMgMjEgLTc5IDIxIC05NTAgIDIxIGwtODg2IC0xIC03MCAtMjV6Ij48L3BhdGg+CiAgPC9nPgo8L3N2Zz4K';
    }

    public function registerDelegatedMcpPage(): void
    {
        if (current_user_can('manage_options') || !current_user_can('smartcloud_composer_edit_config') ||
            !has_filter('smartcloud_wpsuite_mcp_admin_endpoint')) {
            return;
        }
        $title = __('Admin MCP access', 'smartcloud-commerce');
        $this->mcpEditorHook = (string) add_submenu_page('index.php', $title, $title, 'smartcloud_composer_edit_config',
            SMARTCLOUD_WPSUITE_CANONICAL_SLUG . '-mcp-access', static function () {
                echo '<div id="smartcloud-wpsuite-admin" data-mcp-access></div>';
            });
    }

    public function enqueueAdminScripts($connect_suffix, $settings_suffix = null)
    {
        $GLOBALS['smartcloud_wpsuite_menu_parent'] = SMARTCLOUD_WPSUITE_CANONICAL_SLUG;
        do_action(SMARTCLOUD_WPSUITE_READY_HOOK, SMARTCLOUD_WPSUITE_CANONICAL_SLUG);
        do_action(SMARTCLOUD_WPSUITE_LEGACY_SLUG . '/ready', SMARTCLOUD_WPSUITE_CANONICAL_SLUG);

        add_action('admin_enqueue_scripts', function ($hook) use ($connect_suffix, $settings_suffix) {
            // Native product pages also mount the shared configuration-reset control.
            if ($hook !== $connect_suffix && $hook !== $settings_suffix && $hook !== $this->mcpEditorHook && !($this->navigation?->hasHook($hook) ?? false)) {
                return;
            }

            wp_register_script(
                'smartcloud-wpsuite-webcrypto-vendor',
                SMARTCLOUD_WPSUITE_URL . 'assets/js/webcrypto-vendor.min.js',
                array(),
                \SmartCloud\WPSuite\Hub\VERSION_WEBCRYPTO,
                array('in_footer' => true, 'strategy' => 'defer')
            );

            wp_register_script(
                'smartcloud-wpsuite-mantine-vendor',
                SMARTCLOUD_WPSUITE_URL . 'assets/js/mantine-vendor.min.js',
                array('react', 'react-dom', 'react-jsx-runtime'),
                VERSION_MANTINE . '-' . substr((string) hash_file('sha256', SMARTCLOUD_WPSUITE_PATH . 'assets/js/mantine-vendor.min.js'), 0, 16),
                array('in_footer' => true, 'strategy' => 'defer')
            );

            $script_dependencies = array_merge(
                $this->getAssetDependencies(SMARTCLOUD_WPSUITE_PATH . 'admin.asset.php'),
                array(
                    'smartcloud-wpsuite-bootstrap',
                    'smartcloud-wpsuite-webcrypto-vendor',
                    'smartcloud-wpsuite-mantine-vendor',
                )
            );
            if ($hook === $connect_suffix) {
                $page = 'connect';
            } elseif ($hook === $settings_suffix || (isset($_GET['page']) && is_string($_GET['page']) && sanitize_key(wp_unslash($_GET['page'])) === SMARTCLOUD_WPSUITE_CANONICAL_SLUG . '-advanced' && current_user_can('manage_options'))) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin navigation selector.
                $page = 'settings';
            } else {
                $page = '';
            }
            $editors = null;
            if ($page === 'settings' || $hook === $this->mcpEditorHook) {
                $answers = $page === 'settings' && current_user_can('manage_options')
                    ? apply_filters('smartcloud_wpsuite_mcp_answers_script', null) : '';
                if (is_string($answers) && $answers !== '') {
                    $script_dependencies[] = $answers;
                }
                $editors = array(
                    'adminEndpoint' => apply_filters('smartcloud_wpsuite_mcp_admin_endpoint', null),
                    'answersAvailable' => $answers === null ? null : (bool) $answers,
                    'missingProducts' => $page === 'settings' ? ($this->navigation?->mcpMissingProducts() ?? array()) : array(),
                    'commerceActive' => class_exists('SmartCloud\WPSuite\Commerce\Plugin', false),
                );
            }
            $adminAsset = is_readable(SMARTCLOUD_WPSUITE_PATH . 'admin.asset.php') ? require SMARTCLOUD_WPSUITE_PATH . 'admin.asset.php' : array();
            $adminVersion = (string) ($adminAsset['version'] ?? SMARTCLOUD_WPSUITE_VERSION);
            wp_enqueue_script('smartcloud-wpsuite-admin-script', SMARTCLOUD_WPSUITE_URL . 'admin.js', array_values(array_unique($script_dependencies)), $adminVersion, array('in_footer' => true, 'strategy' => 'defer'));

            $js = '__wpsuiteGlobal.WpSuite.view = ' . wp_json_encode($page) . ';';
            if ($editors !== null) {
                $js .= 'window.smartcloudMcpEditors = ' . wp_json_encode($editors, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';';
            }
            wp_add_inline_script('smartcloud-wpsuite-admin-script', $js, 'before');

            $adminStylePath = SMARTCLOUD_WPSUITE_PATH . 'admin.css';
            $adminStyleHash = is_readable($adminStylePath) ? hash_file('sha256', $adminStylePath) : false;
            $adminStyleVersion = $adminStyleHash ? $adminVersion . '-' . substr($adminStyleHash, 0, 16) : $adminVersion;
            wp_enqueue_style('smartcloud-wpsuite-admin-style', SMARTCLOUD_WPSUITE_URL . 'admin.css', array(), $adminStyleVersion);
            wp_enqueue_style('smartcloud-wpsuite-mantine-vendor-style', SMARTCLOUD_WPSUITE_URL . 'assets/css/mantine-vendor.css', array(), VERSION_MANTINE);
        });
    }

    /**
     * Check configuration and license.
     */
    public function check(): void
    {
        if ($this->siteSettings->subscriber) {
            // If the site is a subscriber, we need to check if the configuration and the license exist.

            /* ---- 1.  handling race-conditions (5-minute lock) ---- */
            if (get_transient(BackendProfiles::optionName(WPSUITE_LICENSE_REFRESH_LOCK))) {
                return;
            }
            set_transient(BackendProfiles::optionName(WPSUITE_LICENSE_REFRESH_LOCK), 1, 5 * MINUTE_IN_SECONDS);

            /* ---- 2.  do we need to refresh? ---- */
            $need_refresh = false;

            $stored_config = get_option(BackendProfiles::optionName(WPSUITE_CONFIG_OPTION), false);
            $stored_license = get_option(BackendProfiles::optionName(WPSUITE_LICENSE_OPTION), false);
            $exists = is_string($stored_config) && $stored_config !== ''
                && is_string($stored_license) && $stored_license !== '';

            if (!$exists || !$this->hasCurrentConfigBinding()) {
                $need_refresh = true;
            }

            // 2/b) was the last successful refresh more than a week ago?
            $last = (int) get_option(BackendProfiles::optionName(WPSUITE_LICENSE_REFRESH_OPTION), 0);
            if (time() - $last >= WEEK_IN_SECONDS) {
                $need_refresh = true;
            }

            /* ---- 3.  refresh if we need to ---- */
            if ($need_refresh) {
                $this->reloadConfig(
                    $this->siteSettings->accountId,
                    $this->siteSettings->siteId,
                    $this->siteSettings->siteKey
                );
            }
            /* ---- 4.  unlock ---- */
            delete_transient(BackendProfiles::optionName(WPSUITE_LICENSE_REFRESH_LOCK));
        }
    }

    public function renderAdminPage()
    {
        $page = isset($_GET['page']) && is_string($_GET['page']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin navigation selector.
            ? sanitize_key(wp_unslash($_GET['page'])) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin navigation selector.
            : SMARTCLOUD_WPSUITE_CANONICAL_SLUG;
        $navigation = $this->navigation?->bootstrap($page);
        if ($navigation !== null) {
            echo '<div id="smartcloud-wpsuite-admin" data-navigation="' . esc_attr(wp_json_encode($navigation)) . '"></div>';
            return;
        }
        // Preserve the legacy settings mount; direct page permissions stay with WordPress.
        echo '<div id="smartcloud-wpsuite-admin"></div>';
    }

    public function renderLegacyAdminPage(): void
    {
        wp_safe_redirect(admin_url('admin.php?page=' . SMARTCLOUD_WPSUITE_CANONICAL_SLUG));
        exit;
    }

    public function mergeLegacyAdminMenu(): void
    {
        global $submenu;

        if (isset($submenu[SMARTCLOUD_WPSUITE_LEGACY_SLUG]) && is_array($submenu[SMARTCLOUD_WPSUITE_LEGACY_SLUG])) {
            $canonical = is_array($submenu[SMARTCLOUD_WPSUITE_CANONICAL_SLUG] ?? null)
                ? $submenu[SMARTCLOUD_WPSUITE_CANONICAL_SLUG]
                : array();
            foreach ($submenu[SMARTCLOUD_WPSUITE_LEGACY_SLUG] as $item) {
                if (!in_array($item, $canonical, true)) {
                    $canonical[] = $item;
                }
            }
            $submenu[SMARTCLOUD_WPSUITE_CANONICAL_SLUG] = $canonical;
            unset($submenu[SMARTCLOUD_WPSUITE_LEGACY_SLUG]);
        }

        remove_menu_page(SMARTCLOUD_WPSUITE_LEGACY_SLUG);
    }

    public function initRestApi()
    {
        $route = array(
            'methods' => 'POST',
            'callback' => array($this, 'updateSiteSettings'),
            'permission_callback' => function () {
                if (!current_user_can('manage_options')) {
                    return new WP_Error('rest_forbidden', 'Forbidden', array('status' => 403));
                }
                return true;
            },
        );
        register_rest_route(SMARTCLOUD_WPSUITE_CANONICAL_SLUG . '/v1', '/update-site-settings', $route);
        register_rest_route(SMARTCLOUD_WPSUITE_LEGACY_SLUG . '/v1', '/update-site-settings', $route);

        $translation_routes = array(
            array(
                'methods' => 'GET',
                'callback' => array($this->customTranslations, 'getRestResponse'),
                'permission_callback' => array($this->customTranslations, 'checkPermission'),
            ),
            array(
                'methods' => 'PUT',
                'callback' => array($this->customTranslations, 'putRestResponse'),
                'permission_callback' => array($this->customTranslations, 'checkPermission'),
            ),
            array(
                'methods' => 'DELETE',
                'callback' => array($this->customTranslations, 'deleteRestResponse'),
                'permission_callback' => array($this->customTranslations, 'checkPermission'),
            ),
        );
        register_rest_route(SMARTCLOUD_WPSUITE_CANONICAL_SLUG . '/v1', '/custom-translations', $translation_routes);
        register_rest_route(SMARTCLOUD_WPSUITE_LEGACY_SLUG . '/v1', '/custom-translations', $translation_routes);
    }

    /** Apply only reviewed reCAPTCHA fields through the normal site-settings validator. */
    public function applyPlatformDeploymentCandidate(mixed $previous, array $values): bool|WP_Error
    {
        if (!current_user_can('manage_options')) return new WP_Error('forbidden', 'Forbidden.');
        $allowed = array_intersect_key($values, array_flip(array('reCaptchaPublicKey', 'useRecaptchaEnterprise')));
        if (count($allowed) !== 2 || (isset($allowed['reCaptchaPublicKey']) && !is_string($allowed['reCaptchaPublicKey']))
            || (isset($allowed['useRecaptchaEnterprise']) && !is_bool($allowed['useRecaptchaEnterprise']))) {
            return new WP_Error('invalid_platform_candidate', 'Invalid reCAPTCHA recommendation.');
        }
        $raw = get_option(SMARTCLOUD_WPSUITE_CANONICAL_SLUG . '/site-settings', null);
        if ($raw === null) $raw = get_option(SMARTCLOUD_WPSUITE_LEGACY_SLUG . '/site-settings', array());
        $this->siteSettings = BackendProfiles::settings() ?? SiteSettings::fromArray(is_object($raw) ? get_object_vars($raw) : (is_array($raw) ? $raw : array()));
        $payload = array_replace(get_object_vars($this->siteSettings), $allowed);
        $request = new WP_REST_Request('POST');
        $request->set_body(wp_json_encode($payload));
        $result = $this->updateSiteSettings($request);
        if (is_wp_error($result)) return $result;
        return $result instanceof WP_REST_Response && $result->get_status() === 200 && !empty($result->get_data()['success']) ? true : new WP_Error('platform_save_failed', 'Platform settings could not be saved.');
    }

    public function updateSiteSettings(WP_REST_Request $request)
    {
        $settings_param = json_decode($request->get_body());
        if (!is_object($settings_param)) {
            return new WP_Error('wpsuite_invalid_settings', 'The settings payload must be a JSON object.', array('status' => 400));
        }

        $theme_css_urls = $this->normalizeThemeCssUrls(
            $settings_param->themeCssUrls ?? $this->siteSettings->themeCssUrls
        );
        if (is_wp_error($theme_css_urls)) {
            return $theme_css_urls;
        }

        try {
            $identity = SiteSettings::normalizeIdentity(get_object_vars($settings_param));
            $values = array_replace(get_object_vars($this->siteSettings), get_object_vars($settings_param), $identity);
            $values['themeCssUrls'] = $theme_css_urls;
            if ($identity['workspaceId'] !== '' && (!SiteSettings::usableSiteKey($values['siteKey'] ?? null)
                || !is_string($values['siteId'] ?? null) || trim($values['siteId']) === '')) {
                throw new \InvalidArgumentException('A site and valid connection key are required. Reconnect this site.');
            }
            foreach (array('siteId', 'reCaptchaPublicKey') as $field) {
                if (isset($values[$field])) $values[$field] = sanitize_text_field((string) $values[$field]);
            }
            // A disconnect clears connection data while preserving unrelated future settings.
            if ($identity['workspaceId'] === '') {
                $values = array_replace($values, array('siteId' => '', 'siteKey' => '', 'lastUpdate' => 0, 'subscriber' => false));
            }
            $candidate = SiteSettings::fromArray($values);
        } catch (\InvalidArgumentException $error) {
            return new WP_Error('wpsuite_invalid_workspace_identity', $error->getMessage(), array('status' => 400));
        }
        if (BackendProfiles::enabled() && $candidate->connectionFingerprint() !== $this->siteSettings->connectionFingerprint()) {
            return new WP_Error('backend_profile_rebind_requires_migration', 'This connection belongs to a backend profile. Configure a new profile or complete its migration before replacing its binding.', array('status' => 409));
        }
        try { $stored = SiteKeyStorage::encode($candidate); }
        catch (\RuntimeException $error) {
            return new WP_Error('wpsuite_site_key_storage_unavailable', 'The site connection could not be encrypted. Restore strong wp-config auth keys/salts or reconnect explicitly; the previous connection was preserved.', array('status' => 503, 'connectionUpdated' => false));
        }
        // Validate a paid connection before persisting its identity or replacing any prior assets.
        $assets = $candidate->subscriber
            ? $this->readConnectionConfig($candidate, $candidate->workspaceId, $candidate->siteId, $candidate->siteKey)
            : null;
        if ($candidate->subscriber && $assets === null) {
            return new WP_Error('wpsuite_connection_refresh_failed',
                'The new connection could not be verified. The previous connection was preserved. Retry before connecting.',
                array('status' => 502, 'connectionUpdated' => false));
        }
        if (!$candidate->subscriber || $candidate->connectionFingerprint() !== $this->siteSettings->connectionFingerprint()) {
            $this->deleteConfig();
        }
        $this->siteSettings = $candidate;
        try { $this->writeSiteSettingsOptions($candidate, $stored); }
        catch (\RuntimeException $error) { return new WP_Error('backend_profile_save_failed', 'The backend profile changed or could not be saved. Reload this page.', array('status' => 409)); }
        if ($assets !== null) $this->storeConnectionConfig($candidate, $assets);

        return new WP_REST_Response(array('success' => true, 'message' => 'Site settings updated successfully.'), 200);
    }

    private function registerRestRoutes()
    {
        if (!class_exists('WP_REST_Controller')) {
            return;
        }

        add_action('rest_api_init', array($this, 'initRestApi'));
    }

    private function migrateLegacyNamespaceOptions(): void
    {
        if (BackendProfiles::enabled()) return;
        $canonical_key = SMARTCLOUD_WPSUITE_CANONICAL_SLUG . '/site-settings';
        $legacy_key = SMARTCLOUD_WPSUITE_LEGACY_SLUG . '/site-settings';
        $canonical = get_option($canonical_key, null);
        $legacy = get_option($legacy_key, null);

        if ($canonical === null && $legacy !== null) {
            try { update_option($canonical_key, SiteKeyStorage::encode($legacy), false); }
            catch (\RuntimeException $error) { /* Never copy a plaintext credential when encryption is unavailable. */ }
        }
        update_option(WPSUITE_NAMESPACE_MIGRATION_OPTION, WPSUITE_NAMESPACE_MIGRATION_VERSION, false);
    }

    private function writeSiteSettingsOptions(SiteSettings|array $settings, mixed $stored = null): void
    {
        if (BackendProfiles::enabled()) {
            BackendProfiles::saveConnection($settings instanceof SiteSettings ? $settings : SiteSettings::fromArray($settings));
            return;
        }
        $stored = $stored ?? SiteKeyStorage::encode($settings);
        update_option(SMARTCLOUD_WPSUITE_CANONICAL_SLUG . '/site-settings', $stored, false);
        update_option(SMARTCLOUD_WPSUITE_LEGACY_SLUG . '/site-settings', $stored, false);
    }

    private function getVirtualAssetBaseUrl(): string
    {
        $profileUrl = BackendProfiles::assetBaseUrl();
        if ($profileUrl !== null) return $profileUrl;
        if ((string) get_option('permalink_structure', '') !== '') {
            return trailingslashit(home_url('/' . WPSUITE_VIRTUAL_ASSET_PATH));
        }

        return home_url('/?' . WPSUITE_VIRTUAL_ASSET_QUERY_VAR . '=');
    }

    public function getCustomTranslationsAssetUrl(?string $revision = null): string
    {
        $revision = $revision ?? $this->customTranslations->getState()['revision'];
        return add_query_arg(
            'ver',
            $revision,
            wp_make_link_relative($this->getVirtualAssetBaseUrl() . 'custom-translations.json')
        );
    }

    public function filterCustomTranslationsUrl(mixed $url): ?string
    {
        unset($url);
        return $this->customTranslations->hasTranslations()
            ? $this->customTranslations->getAssetUrl()
            : null;
    }

    public function getThemeCssUrl(): ?string
    {
        $css = wp_get_custom_css(WPSUITE_CUSTOM_CSS_STYLESHEET);
        if ($css === '') {
            return null;
        }

        return add_query_arg(
            'ver',
            substr(hash('sha256', $css), 0, 12),
            $this->getVirtualAssetBaseUrl() . 'theme.css'
        );
    }

    public function filterThemeCssUrl(mixed $url): ?string
    {
        return $this->getThemeCssUrl();
    }

    /** @return string[] */
    public function filterThemeCssUrls(mixed $urls): array
    {
        unset($urls);
        $urls = $this->siteSettings->themeCssUrls;
        $theme_url = $this->getThemeCssUrl();
        return $theme_url === null ? $urls : array_values(array_unique(array_merge(array($theme_url), $urls)));
    }

    /**
     * Resolve relative stylesheets against the current site's root, so deep links
     * and subdirectory multisite pages receive the same stylesheet URLs.
     *
     * @return string[]|WP_Error
     */
    private function normalizeThemeCssUrls(mixed $input): array|WP_Error
    {
        if (!is_array($input) || count($input) > 20) {
            return new WP_Error('wpsuite_invalid_theme_css_urls', 'Provide at most 20 stylesheet URLs.', array('status' => 400));
        }

        $result = array();
        foreach ($input as $value) {
            if (!is_string($value)) {
                return new WP_Error('wpsuite_invalid_theme_css_urls', 'Every stylesheet URL must be a string.', array('status' => 400));
            }
            $url = trim($value);
            if ($url === '') {
                continue;
            }
            if (strlen($url) > 2048 || preg_match('/[\\x00-\\x20\\x7f<>`\\\\]/', $url) || str_starts_with($url, '//')) {
                return new WP_Error('wpsuite_invalid_theme_css_urls', 'A stylesheet URL is invalid.', array('status' => 400));
            }
            if (!preg_match('~^https?://~i', $url)) {
                $path = explode('?', $url, 2)[0];
                if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $url)
                    || preg_match('~(?:^|/)\.\.(?:/|$)~', rawurldecode($path))
                ) {
                    return new WP_Error('wpsuite_invalid_theme_css_urls', 'A relative stylesheet URL is invalid.', array('status' => 400));
                }
                $url = home_url('/' . ltrim($url, '/'));
            }
            $parts = wp_parse_url($url);
            if (!is_array($parts)
                || !in_array(strtolower((string) ($parts['scheme'] ?? '')), array('http', 'https'), true)
                || empty($parts['host'])
                || isset($parts['user'])
                || isset($parts['pass'])
            ) {
                return new WP_Error('wpsuite_invalid_theme_css_urls', 'Only HTTP(S) stylesheet URLs without credentials are allowed.', array('status' => 400));
            }
            $result[] = esc_url_raw($url, array('http', 'https'));
        }
        return array_values(array_unique($result));
    }

    private function normalizeThemeCssValue(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }

        return str_replace(array("\r\n", "\r"), "\n", trim($value));
    }

    private function reloadConfig(string $workspaceId, string $siteId, string $siteKey): bool
    {
        $assets = $this->readConnectionConfig($this->siteSettings, $workspaceId, $siteId, $siteKey);
        if ($assets === null) return false;
        $this->storeConnectionConfig($this->siteSettings, $assets);
        return true;
    }

    private function readConnectionConfig(SiteSettings $settings, string $workspaceId, string $siteId, string $siteKey): ?array
    {
        if ($workspaceId === '' || $siteId === '' || !SiteSettings::usableSiteKey($siteKey)
            || $settings->workspaceId !== $workspaceId || $settings->siteId !== $siteId
            || $settings->siteKey !== $siteKey) return null;
        $api_base = $settings->platformApiBaseUrl;
        if ($api_base === '') {
            $api_base = strtolower((string) wp_parse_url(get_site_url(), PHP_URL_HOST)) === 'dev.wpsuite.io'
                ? 'https://api-dev.wpsuite.io'
                : 'https://api.wpsuite.io';
            $api_base = BackendProfiles::legacyApiBase($api_base);
        }

        $endpoint = sprintf(
            '%s/%s/%s/site/%s/license',
            $api_base,
            $settings->workspaceApiMode === 'workspace' ? 'workspace' : 'account',
            rawurlencode($workspaceId),
            rawurlencode($siteId)
        );
        // Existing paid runtimes retain their pinned v1 verifier until a separate trust-key migration.
        if ($settings->workspaceApiMode === 'workspace') {
            $endpoint .= '?licenseVersion=1';
        }

        $args = [
            'headers' => [
                'Accept' => 'application/json',
                'X-Site-Key' => $siteKey,
            ],
            'timeout' => 10,
            'redirection' => 0,
        ];

        $response = wp_remote_get($endpoint, $args);

        if (is_wp_error($response) || 200 !== wp_remote_retrieve_response_code($response)) {
            return null;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        $config = is_array($data) ? trim((string) ($data['config'] ?? '')) : '';
        $jws = is_array($data) ? trim((string) ($data['jws'] ?? '')) : '';
        if (!$this->isValidEncryptedConfig($config) || !$this->isValidCompactJws($jws)) {
            return null;
        }

        // Profile validation precedes its local compare-and-swap. Do not publish
        // retention state until the binding is actually committed; ordinary
        // licence refreshes retain the same key through the normal path.
        if (!BackendProfiles::validatingConnection()) $this->retainConnectionKey($settings);
        return array('config' => $config, 'jws' => $jws);
    }

    /** A healthy licence refresh may retain this same key; retention never rotates or blocks Pro. */
    private function retainConnectionKey(SiteSettings $settings): void
    {
        if ($settings->workspaceApiMode !== 'workspace' || $settings->platformApiBaseUrl === ''
            || $settings->platformConfigUrl === '' || !SiteSettings::usableSiteKey($settings->siteKey)) return;
        try {
            wp_remote_post(sprintf('%s/workspace/%s/site/%s/site-key/retain', $settings->platformApiBaseUrl,
                rawurlencode($settings->workspaceId), rawurlencode($settings->siteId)), array(
                'headers' => array('Accept' => 'application/json', 'X-Site-Key' => $settings->siteKey),
                'timeout' => 5, 'redirection' => 0, 'cookies' => array(),
            ));
        } catch (\Throwable $error) { /* Retention is additive; existing licence/config remains usable. */ }
    }

    private function storeConnectionConfig(SiteSettings $settings, array $assets): void
    {
        if (BackendProfiles::saveAssets($settings, $assets)) return;
        // Write the binding last: partially updated assets must never appear valid.
        delete_option(BackendProfiles::optionName(WPSUITE_LICENSE_BINDING_OPTION));
        update_option(BackendProfiles::optionName(WPSUITE_CONFIG_OPTION), $assets['config'], false);
        update_option(BackendProfiles::optionName(WPSUITE_LICENSE_OPTION), $assets['jws'], false);
        update_option(BackendProfiles::optionName(WPSUITE_LICENSE_REFRESH_OPTION), time(), false);
        update_option(BackendProfiles::optionName(WPSUITE_LICENSE_BINDING_OPTION), $settings->connectionFingerprint(), false);
    }

    private function hasCurrentConfigBinding(): bool
    {
        $binding = get_option(BackendProfiles::optionName(WPSUITE_LICENSE_BINDING_OPTION), '');
        return $this->siteSettings->subscriber && SiteSettings::usableSiteKey($this->siteSettings->siteKey)
            && $this->siteSettings->workspaceId !== '' && $this->siteSettings->siteId !== ''
            && is_string($binding) && hash_equals($this->siteSettings->connectionFingerprint(), $binding);
    }

    private function deleteConfig(): void
    {
        if (BackendProfiles::clearAssets()) return;
        delete_option(BackendProfiles::optionName(WPSUITE_LICENSE_BINDING_OPTION));
        delete_option(BackendProfiles::optionName(WPSUITE_CONFIG_OPTION));
        delete_option(BackendProfiles::optionName(WPSUITE_LICENSE_OPTION));
        delete_option(BackendProfiles::optionName(WPSUITE_LICENSE_REFRESH_OPTION));
    }

    private function isValidCompactJws(string $value): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $value);
    }

    private function isValidEncryptedConfig(string $value): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]+:[A-Za-z0-9_-]+$/', $value);
    }

    private function migrateLegacyLicenseFiles(): void
    {
        if (BackendProfiles::enabled()) return;
        if (get_option(BackendProfiles::optionName(WPSUITE_CONFIG_OPTION), '') !== '' && get_option(BackendProfiles::optionName(WPSUITE_LICENSE_OPTION), '') !== '') {
            return;
        }

        $upload_dir = wp_upload_dir();
        if (!empty($upload_dir['error'])) {
            return;
        }

        $legacy_dir = trailingslashit($upload_dir['basedir']) . SMARTCLOUD_WPSUITE_LEGACY_SLUG . '/';
        $config = is_readable($legacy_dir . 'config.enc')
            ? trim((string) file_get_contents($legacy_dir . 'config.enc'))
            : '';
        $jws = is_readable($legacy_dir . 'lic.jws')
            ? trim((string) file_get_contents($legacy_dir . 'lic.jws'))
            : '';
        if (!$this->isValidEncryptedConfig($config) || !$this->isValidCompactJws($jws)) {
            return;
        }

        update_option(BackendProfiles::optionName(WPSUITE_CONFIG_OPTION), $config, false);
        update_option(BackendProfiles::optionName(WPSUITE_LICENSE_OPTION), $jws, false);
        $legacy_refresh = (int) get_option(SMARTCLOUD_WPSUITE_LEGACY_SLUG . '/license-last-refresh', time());
        update_option(BackendProfiles::optionName(WPSUITE_LICENSE_REFRESH_OPTION), $legacy_refresh, false);
    }

}
