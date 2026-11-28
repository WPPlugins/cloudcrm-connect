<?php
declare(strict_types=1);

namespace Dwoberland\CloudCRMConnect\WordPress;

if (!defined('ABSPATH')) exit;

final class ConnectionHealth
{
    public const CRON_HOOK = 'dwoccrm_connect_health';
    private const SCHEDULE = 'dwoccrm_connect_five_minutes';
    private const INTERVAL = 300;
    private const LAST_RUN_OPTION = 'dwoccrm_health_last_run';
    private const LAST_WP_CRON_OPTION = 'dwoccrm_wp_cron_last_started';

    public static function recordCronInvocation(): void
    {
        if (wp_doing_cron()) {
            update_option(self::LAST_WP_CRON_OPTION, time(), false);
        }
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        delete_option(self::LAST_RUN_OPTION);
        delete_option(self::LAST_WP_CRON_OPTION);
    }

    public static function schedules(array $schedules): array
    {
        $schedules[self::SCHEDULE] = [
            'interval' => self::INTERVAL,
            'display' => __('CloudCRM Connect: alle fünf Minuten', 'cloudcrm-connect'),
        ];
        return $schedules;
    }

    public static function schedule(): void
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, self::SCHEDULE, self::CRON_HOOK);
        }
    }

    public static function run(): void
    {
        if (!Plugin::ready()) {
            return;
        }
        $connection = get_option('dwoccrm_connection', []);
        if (!empty($connection['id']) && Environment::ownsConnection($connection)) {
            try {
                Transport::refresh(false);
            } catch (\Throwable) {
                // The refresh records the outcome for the WordPress administrator.
            }
        }
        update_option(self::LAST_RUN_OPTION, time(), false);
    }

    public static function cronStatus(int $now): array
    {
        $last = (int) get_option(self::LAST_RUN_OPTION, 0);
        $next = (int) wp_next_scheduled(self::CRON_HOOK);
        $state = match (true) {
            !$next => 'missing',
            $now - $next >= self::INTERVAL || ($last && $now - $last >= 3 * self::INTERVAL) => 'delayed',
            !$last => 'waiting',
            default => 'running',
        };

        return [
            'last_wp_cron' => (int) get_option(self::LAST_WP_CRON_OPTION, 0),
            'last' => $last,
            'next' => $next,
            'state' => $state,
            'label' => match ($state) {
                'missing' => __('Hintergrundprüfung nicht eingeplant', 'cloudcrm-connect'),
                'delayed' => __('WP-Cron führt die Prüfung verspätet aus', 'cloudcrm-connect'),
                'waiting' => __('Erster Lauf ausstehend', 'cloudcrm-connect'),
                'running' => __('Hintergrundprüfung aktiv', 'cloudcrm-connect'),
            },
        ];
    }

    public static function dashboardNotice(): void
    {
        if (!Plugin::ready() || !current_user_can('manage_options') || get_current_screen()?->id !== 'dashboard') {
            return;
        }

        $connection = get_option('dwoccrm_connection', []);
        $now = time();
        $page = 'connection';
        $error = $connection['last_check_error'] ?? '';
        if (empty($connection['id'])) {
            $message = __('Diese WordPress-Installation ist noch nicht mit CloudCRM verbunden.', 'cloudcrm-connect');
        } elseif (!Environment::ownsConnection($connection)) {
            $message = AdminData::error('environment_changed');
        } elseif ($error !== '') {
            $message = AdminData::error($error);
            if ($error === 'protection_unavailable') {
                $page = 'security';
            }
        } elseif (($connection['status'] ?? '') !== 'active') {
            $message = Admin::connectionStatus($connection);
        } else {
            $page = 'security';
            $cron = self::cronStatus($now);
            $ingress = AdminData::ingress($connection, $now);
            $message = match (true) {
                in_array($cron['state'], ['missing', 'delayed'], true) => $cron['label'],
                !$ingress['enforced'] && (!empty($connection['last_attempt']) || $cron['state'] === 'running')
                    => __('Für den CloudCRM-Eingang fehlt ein aktueller Nachweis der Sentinel-Durchsetzung.', 'cloudcrm-connect'),
                default => '',
            };
        }

        if ($message !== '') {
            echo '<div class="notice notice-warning"><p><strong>CloudCRM Connect</strong> · '
                . esc_html($message) . ' <a href="' . esc_url(Admin::url($page)) . '">'
                . esc_html__('Details anzeigen', 'cloudcrm-connect') . '</a></p></div>';
        }
    }
}
