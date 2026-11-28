<?php
declare(strict_types=1);

namespace Dwoberland\CloudCRMConnect\WordPress;

if (!defined('ABSPATH')) exit;

final class EndpointProtection
{
    private const EVIDENCE_OPTION = 'dwoccrm_endpoint_protection';
    private const EVIDENCE_VERSION = 2;
    private const MAX_AGE = 900;

    public static function authorize(\WP_REST_Request $request): bool|\WP_Error
    {
        $route = strtolower($request->get_route());
        $method = $request->get_method();
        if (in_array($method, ['GET', 'HEAD'], true)) {
            if ($route === '/cloudcrm-connect/v1/session') {
                return self::check('rest', 'session', 120);
            }
            if (preg_match('~^/cloudcrm-connect/v1/image/[a-f0-9]{32}$~D', $route)) {
                return self::check('rest', 'image', 240);
            }
        }
        if ($method === 'POST' && preg_match('~^/cloudcrm-connect/v1/action/(cart|price|checkout|checkout_status|submit|status|order_status|payment)$~D', $route)) {
            if (strlen($request->get_body()) > 65536) {
                return new \WP_Error('size', 'Die Anfrage ist zu groß.', ['status' => 413]);
            }
            return self::check('rest', 'action', 120);
        }
        return new \WP_Error('connect_route', 'Diese Connect-Funktion ist nicht verfügbar.', ['status' => 404]);
    }

    public static function authorizeRender(string $module): bool|\WP_Error
    {
        if (!in_array($module, ['contact', 'catalog', 'quote', 'shop'], true)) {
            return new \WP_Error('connect_route', 'Diese Connect-Funktion ist nicht verfügbar.', ['status' => 404]);
        }
        return self::check('render', 'render', 120);
    }

    private static function check(string $scope, string $bucket, int $limit): bool|\WP_Error
    {
        if (!is_ssl()) {
            return new \WP_Error('https_required', 'CloudCRM Connect benötigt eine HTTPS-Verbindung.', ['status' => 503]);
        }
        $ip = Guest::requestAddress();
        if ($ip === null) {
            self::record($scope, false);
            return self::unavailable();
        }
        $address = inet_pton($ip);
        if (strlen($address) === 16 && str_starts_with($address, str_repeat("\0", 10) . "\xff\xff")) {
            $address = substr($address, 12);
        }
        try {
            Guest::limit('endpoint-' . $bucket, $limit, 60, inet_ntop($address));
        } catch (ApiFailure $error) {
            if ($error->http === 429) {
                self::record($scope, true);
                return new \WP_Error('rate_limited', $error->getMessage(), ['status' => 429]);
            }
            self::record($scope, false);
            return self::unavailable();
        }
        self::record($scope, true);
        return true;
    }

    private static function unavailable(): \WP_Error
    {
        return new \WP_Error('connect_protection_unavailable', 'Die Schutzprüfung für CloudCRM Connect ist vorübergehend nicht verfügbar.', ['status' => 503]);
    }

    private static function proof(string $scope): array
    {
        $proof = get_option(self::EVIDENCE_OPTION . '_' . $scope, []);
        return is_array($proof) && ($proof['version'] ?? 0) === self::EVIDENCE_VERSION ? $proof : [];
    }

    private static function record(string $scope, bool $verified): void
    {
        $now = time();
        $proof = self::proof($scope);
        if (($proof['verified'] ?? null) === $verified && $now - ($proof['attempt'] ?? 0) < 30) {
            return;
        }
        update_option(self::EVIDENCE_OPTION . '_' . $scope, [
            'version' => self::EVIDENCE_VERSION,
            'attempt' => $now,
            'checked_at' => $verified ? $now : (int)($proof['checked_at'] ?? 0),
            'verified' => $verified,
        ], false);
    }

    public static function status(string $scope, int $now): array
    {
        $proof = self::proof($scope);
        $at = (int)($proof['checked_at'] ?? 0);
        $label = match (true) {
            ($proof['verified'] ?? null) === false => 'Derzeit nicht verfügbar',
            $at < 1 || $at > $now => 'Noch nicht geprüft',
            $now - $at > self::MAX_AGE => 'Nachweis veraltet',
            default => 'Durchsetzung bestätigt',
        };
        return ['label' => $label, 'checked_at' => $at];
    }
}
