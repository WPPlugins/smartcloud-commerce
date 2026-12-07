<?php
namespace SmartCloud\WPSuite\Commerce;

use SmartCloud\WPSuite\Hub\BackendProfiles;
use SmartCloud\WPSuite\Hub\SiteSettings;
use WP_Error;

if (!defined('ABSPATH')) exit;

final class EntitlementDiscovery {
    private static function connection(?array $profile): SiteSettings|WP_Error|null {
        try {
            $connection = class_exists(BackendProfiles::class) ? BackendProfiles::settings() : null;
            if ($connection === null && $profile === null && class_exists(SiteSettings::class)) {
                $stored = get_option('smartcloud-wpsuite/site-settings', null) ?? get_option('hub-for-wpsuiteio/site-settings', []);
                $connection = SiteSettings::fromArray(is_object($stored) ? get_object_vars($stored) : (array) $stored);
            }
        } catch (\RuntimeException | \InvalidArgumentException) {
            return new WP_Error('commerce_site_settings_unavailable', __('The WP Suite site settings could not be read.', 'smartcloud-commerce'), ['status' => 503]);
        }
        if (!$connection || $connection->workspaceApiMode !== 'workspace' || !$connection->siteKey ||
            !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,127}$/D', $connection->workspaceId) ||
            !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,127}$/D', $connection->siteId) ||
            !str_starts_with($connection->platformApiBaseUrl, 'https://')) {
            return null;
        }
        $relay = defined('WPSUITE_MCP_RELAY') ? WPSUITE_MCP_RELAY : null;
        if ($relay !== null && (!is_array($relay) || ($relay['site'] ?? null) !== $connection->workspaceId . '/' . $connection->siteId)) {
            return new WP_Error('commerce_site_connection_mismatch', __('The WP Suite connection does not match this MCP site.', 'smartcloud-commerce'), ['status' => 403]);
        }
        return $connection;
    }

    private static function notConfigured(string $reason, string $message): array {
        return ['status' => 'not_configured', 'reasonCode' => $reason, 'message' => $message];
    }

    private static function siteConnectionRequired(): array {
        return self::notConfigured('SITE_CONNECTION_REQUIRED', __('Connect this WordPress site to its WP Suite site record in the active backend profile.', 'smartcloud-commerce'));
    }

    private static function upstreamError(int $status, WP_Error $unavailable): WP_Error {
        if ($status === 401 || $status === 403) {
            return new WP_Error('commerce_upstream_forbidden', __('The WP Suite service denied this site’s request.', 'smartcloud-commerce'), ['status' => 403]);
        }
        return $unavailable;
    }

    private static function sitePath(SiteSettings $connection): string {
        return '/workspace/' . rawurlencode($connection->workspaceId) . '/site/' . rawurlencode($connection->siteId);
    }

    private static function getResponse(string $endpoint, float $timeout, ?SiteSettings $connection = null): array {
        $response = wp_safe_remote_get($endpoint, [
            'headers' => ['Accept' => 'application/json'] + ($connection ? ['X-Site-Key' => $connection->siteKey, 'X-Plugin' => 'commerce'] : []),
            'timeout' => $timeout, 'redirection' => 0, 'limit_response_size' => 262144,
        ]);
        if (is_wp_error($response)) return [0, null];
        $data = json_decode(wp_remote_retrieve_body($response), true);
        return [wp_remote_retrieve_response_code($response), is_array($data) ? $data : null];
    }

    private static function getJson(string $endpoint, float $timeout, ?SiteSettings $connection = null): ?array {
        [$status, $data] = self::getResponse($endpoint, $timeout, $connection);
        return $status === 200 ? $data : null;
    }

    public static function catalog(array $input): array|WP_Error {
        $resource = $input['resource'] ?? null;
        $cursor = $input['cursor'] ?? '';
        if (array_diff(array_keys($input), ['resource', 'cursor']) || !in_array($resource, ['products', 'prices', 'features'], true) ||
            !is_string($cursor) || ($cursor !== '' && !preg_match('/^[A-Za-z0-9_]{1,128}$/D', $cursor))) {
            return new WP_Error('commerce_catalog_invalid_request', __('Supply a catalog resource and a valid page cursor.', 'smartcloud-commerce'), ['status' => 400]);
        }
        $unavailable = new WP_Error('commerce_catalog_unavailable', __('The connected site’s Stripe catalog is unavailable.', 'smartcloud-commerce'), ['status' => 503]);
        $connection = self::connection(Plugin::profileContext());
        if (is_wp_error($connection)) return $connection;
        if ($connection === null) return self::siteConnectionRequired();
        if (!$connection->platformConfigUrl) return $unavailable;
        $service = self::serviceUrl($connection);
        if ($service === null) return $unavailable;
        $siteUrl = $service . self::sitePath($connection);
        $url = $siteUrl . '/stripe-catalog?resource=' . $resource;
        if ($cursor !== '') $url .= '&cursor=' . rawurlencode($cursor);
        [$status, $page] = self::getResponse($url, 5, $connection);
        if ($status === 409 && ($page['error'] ?? null) === 'stripe_additional_permission_required') {
            return new WP_Error('stripe_additional_permission_required', __('The connected Stripe account does not grant access to this catalog resource.', 'smartcloud-commerce'), ['status' => 409]);
        }
        if ($status === 409 && ($page['error'] ?? null) === 'commerce_connection_changed') {
            [$bindingStatus, $binding] = self::getResponse($siteUrl . '/stripe-connection', 5, $connection);
            if ($bindingStatus !== 200) return self::upstreamError($bindingStatus, $unavailable);
            if (($binding['connected'] ?? null) === false) {
                return self::notConfigured('STRIPE_NOT_CONNECTED', __('Connect Stripe under Commerce → Stripe connection to read this site’s catalog.', 'smartcloud-commerce'));
            }
            return new WP_Error('commerce_connection_changed', __('The site’s Stripe connection changed. Reload the Commerce connection and retry.', 'smartcloud-commerce'), ['status' => 409]);
        }
        if ($status !== 200) return self::upstreamError($status, $unavailable);
        if (($page['resource'] ?? null) !== $resource || !is_array($page['items'] ?? null) ||
            !array_is_list($page['items']) || count($page['items']) > 50) return $unavailable;
        $fields = match ($resource) {
            'products' => ['id', 'active', 'name', 'marketingFeatures'],
            'prices' => ['id', 'active', 'name', 'amount', 'currency', 'productId', 'interval', 'intervalCount', 'taxBehavior'],
            'features' => ['id', 'active', 'name', 'lookupKey'],
        };
        $items = [];
        foreach ($page['items'] as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null) || !preg_match('/^[A-Za-z0-9_]{1,128}$/D', $item['id'])) return $unavailable;
            $items[] = array_intersect_key($item, array_flip($fields));
        }
        $next = $page['nextCursor'] ?? null;
        if ($next !== null && (!is_string($next) || !preg_match('/^[A-Za-z0-9_]{1,128}$/D', $next))) return $unavailable;
        return ['resource' => $resource, 'items' => $items, 'nextCursor' => $next];
    }

    private static function serviceUrl(SiteSettings $connection): ?string {
        $api = rtrim($connection->platformApiBaseUrl, '/');
        $config = self::getJson($connection->platformConfigUrl, 1.5);
        if (!is_string($config['foundationApiBaseUrl'] ?? null) || rtrim($config['foundationApiBaseUrl'], '/') !== $api) return null;
        $service = $config['commerceServiceBaseUrl'] ?? ($api . '/commerce');
        $parts = is_string($service) ? wp_parse_url($service) : null;
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) ||
            !str_ends_with(rtrim($parts['path'] ?? '', '/'), '/commerce') ||
            array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts)) ||
            str_contains($service, '\\') || preg_match('/[\s\x00-\x1f\x7f]/', $service)) return null;
        return rtrim($service, '/');
    }

    public static function subscriptionFamilies(string $stage): array|WP_Error {
        if (!in_array($stage, ['draft', 'published'], true)) {
            return new WP_Error('commerce_experience_invalid_stage', __('Choose draft or published subscription configuration.', 'smartcloud-commerce'), ['status' => 400]);
        }
        $unavailable = new WP_Error('commerce_experience_unavailable', __('The connected site’s subscription configuration is unavailable.', 'smartcloud-commerce'), ['status' => 503]);
        $connection = self::connection(Plugin::profileContext());
        if (is_wp_error($connection)) return $connection;
        if ($connection === null) return self::siteConnectionRequired();
        $service = $connection->platformConfigUrl ? self::serviceUrl($connection) : null;
        if ($service === null) return $unavailable;
        [$status, $data] = self::getResponse($service . self::sitePath($connection) . '/experience', 5, $connection);
        if ($status !== 200) return self::upstreamError($status, $unavailable);
        $revision = $data[$stage . 'Revision'] ?? null;
        if (!is_int($revision) || $revision < 0) return $unavailable;
        $model = $stage === 'published' ? ($data['published']['definition'] ?? null) : ($data['draft'] ?? null);
        if ($revision === 0 && $model === null) return ['stage' => $stage, 'revision' => 0, 'families' => [], 'offers' => []];
        if (!is_array($model) || !is_array($model['families'] ?? null) || !is_array($model['offers'] ?? null)) return $unavailable;
        $families = [];
        $transitionFields = array_flip(['fromOfferId', 'toOfferId', 'timing', 'proration']);
        foreach ($model['families'] as $family) {
            if (!is_array($family) || !is_string($family['id'] ?? null) || !is_array($family['transitions'] ?? null)) return $unavailable;
            $transitions = [];
            foreach ($family['transitions'] as $edge) {
                if (!is_array($edge)) return $unavailable;
                $transitions[] = array_intersect_key($edge, $transitionFields);
            }
            $families[] = array_intersect_key($family, array_flip(['id', 'name', 'purchasePolicy', 'automaticTax'])) + [
                'transitions' => $transitions,
            ];
        }
        $offers = [];
        $offerFields = array_flip(['id', 'name', 'familyId', 'productId', 'features']);
        foreach ($model['offers'] as $offer) {
            if (!is_array($offer) || !is_array($offer['prices'] ?? null)) return $unavailable;
            $offers[] = array_intersect_key($offer, $offerFields) + [
                'priceIds' => array_values(array_filter(array_column($offer['prices'], 'id'), 'is_string')),
            ];
        }
        return ['stage' => $stage, 'revision' => $revision, 'families' => $families, 'offers' => $offers];
    }

    public static function read(): array|WP_Error {
        $unavailable = new WP_Error('commerce_entitlement_configuration_unavailable', __('The connected site’s Commerce configuration is unavailable.', 'smartcloud-commerce'), ['status' => 503]);
        $profile = Plugin::profileContext();
        $connection = self::connection($profile);
        if (is_wp_error($connection)) return $connection;
        if ($connection === null) return self::siteConnectionRequired();
        $endpoint = rtrim($connection->platformApiBaseUrl, '/') . self::sitePath($connection) . '/settings?pluginKey=commerce';
        [$status, $data] = self::getResponse($endpoint, 4, $connection);
        if ($status !== 200) return self::upstreamError($status, $unavailable);
        if (!is_array($data) || ($data['site']['workspaceId'] ?? null) !== $connection->workspaceId ||
            ($data['site']['siteId'] ?? null) !== $connection->siteId || !array_key_exists('configuration', $data)) {
            return $unavailable;
        }
        $configuration = $data['configuration'];
        $settings = $configuration['settings'] ?? null;
        if ($configuration !== null && (($configuration['pluginKey'] ?? null) !== 'commerce' ||
            !is_int($configuration['revision'] ?? null) || !is_array($settings))) {
            return $unavailable;
        }
        $mappings = $settings['mappings'] ?? [];
        if (!is_array($mappings) || !array_is_list($mappings) || count($mappings) > 100) {
            return $unavailable;
        }
        $pairs = [];
        foreach ($mappings as $mapping) {
            $feature = $mapping['feature'] ?? null;
            $group = $mapping['group'] ?? null;
            if (!is_string($feature) || !preg_match('/^[a-z0-9][a-z0-9._-]{0,127}$/D', $feature) ||
                !is_string($group) || !preg_match('/^commerce-[a-z0-9][a-z0-9-]{0,118}$/D', $group)) {
                return $unavailable;
            }
            $pairs[] = ['feature' => $feature, 'group' => $group];
        }
        $protection = WordPressProtection::entitlementSummary($profile);
        $missing = [];
        foreach ($protection['featureGroups'] as $route) {
            if (!in_array($route, $pairs, true)) {
                $missing[] = $route;
            }
        }
        $mode = $settings['stripe']['mode'] ?? null;
        $apiUrl = $settings['apiUrl'] ?? null;
        $backend = $configuration === null || $apiUrl === '' ? 'not_linked' :
            (is_string($apiUrl) && str_starts_with($apiUrl, 'https://') ? 'linked' : 'unknown');
        $state = match (true) {
            $configuration === null => self::notConfigured('COMMERCE_SETTINGS_MISSING', __('This site has no saved Commerce configuration. Check its linked Cloud Deployment and Commerce settings.', 'smartcloud-commerce')),
            $backend === 'not_linked' => self::notConfigured('BACKEND_NOT_LINKED', __('No Commerce runtime endpoint is linked in this site’s saved settings. Check the Cloud Deployment association.', 'smartcloud-commerce')),
            default => [],
        };
        return $state + [
            'backendStatus' => $backend,
            'configured' => ($settings['schemaVersion'] ?? null) === 1,
            'revision' => $configuration['revision'] ?? null,
            'stripeMode' => in_array($mode, ['test', 'live'], true) ? $mode : null,
            'mappings' => $pairs,
            'wordpressProtection' => $protection,
            'unmappedWordPressFeatureGroups' => $missing,
        ];
    }
}
