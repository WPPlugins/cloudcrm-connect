<?php
declare(strict_types=1);

namespace Dwoberland\CloudCRMConnect\WordPress;

if (!defined('ABSPATH')) exit;

final class LegacyUpgrade
{
    private const OLD_PREFIX = 'dwo_';

    public static function apply(): bool
    {
        if (!self::renameTables()) {
            return false;
        }

        $settings = [
            'connection', 'modules', 'forms', 'contact_fields', 'display', 'events', 'health_last_run',
            'endpoint_protection_rest', 'endpoint_protection_render',
            'secret_keys', 'secret_rotation', 'secret_pairing', 'secret_api', 'secret_api_pending',
        ];
        $missing = new \stdClass();
        foreach ($settings as $suffix) {
            $old = self::OLD_PREFIX . 'cc_' . $suffix;
            $new = 'dwoccrm_' . $suffix;
            $value = get_option($old, $missing);
            if ($value === $missing) {
                continue;
            }
            if (get_option($new, $missing) === $missing
                && !add_option($new, $value, '', false)
                && get_option($new, $missing) === $missing
            ) {
                return false;
            }
            delete_option($old);
        }

        return self::clearSchedule();
    }

    public static function clearSchedule(): bool
    {
        $queue = wp_clear_scheduled_hook(self::OLD_PREFIX . 'connect_queue');
        $health = wp_clear_scheduled_hook(self::OLD_PREFIX . 'connect_health');
        return $queue !== false && $health !== false;
    }

    private static function renameTables(): bool
    {
        global $wpdb;
        $identifiers = [];
        foreach (['queue' => Queue::table(), 'sessions' => Guest::table(), 'limits' => Guest::limitsTable()] as $suffix => $new) {
            $old = $wpdb->prefix . self::OLD_PREFIX . 'connect_' . $suffix;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inspect legacy schema once before an atomic rename.
            $oldExists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($old))) === $old;
            if (!$oldExists) {
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Never overwrite an existing table.
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($new))) === $new) {
                return false;
            }
            $identifiers[] = $old;
            $identifiers[] = $new;
        }
        if (!$identifiers) {
            return true;
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rename all legacy tables atomically without rewriting rows.
        $result = match (count($identifiers)) {
            2 => $wpdb->query($wpdb->prepare('RENAME TABLE %i TO %i', $identifiers[0], $identifiers[1])),
            4 => $wpdb->query($wpdb->prepare(
                'RENAME TABLE %i TO %i, %i TO %i',
                $identifiers[0], $identifiers[1], $identifiers[2], $identifiers[3]
            )),
            6 => $wpdb->query($wpdb->prepare(
                'RENAME TABLE %i TO %i, %i TO %i, %i TO %i',
                $identifiers[0], $identifiers[1], $identifiers[2], $identifiers[3], $identifiers[4], $identifiers[5]
            )),
        };
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $result !== false;
    }
}
