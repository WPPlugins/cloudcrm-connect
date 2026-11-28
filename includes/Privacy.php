<?php
declare(strict_types=1);

namespace Dwoberland\CloudCRMConnect\WordPress;

use Dwoberland\CloudCRMConnect\Protocol;

if (!defined('ABSPATH')) exit;

/** WordPress invokes these callbacks after confirmation of the data subject's request. */
final class Privacy
{
    private const PAGE_SIZE = 50;
    private const ADDRESS_FIELDS = [
        'first_name'=>'Vorname', 'last_name'=>'Nachname', 'name'=>'Name', 'company'=>'Firma',
        'email'=>'E-Mail-Adresse', 'phone'=>'Telefon', 'street'=>'Straße',
        'zip'=>'Postleitzahl', 'city'=>'Ort', 'country'=>'Land',
    ];
    private const ADDRESS_ROLES = ['buyer'=>'Rechnungsadresse', 'shipping_address'=>'Lieferadresse', 'person'=>'Kontakt'];

    public static function register(): void
    {
        add_action('admin_init', static function (): void {
            if (!function_exists('wp_add_privacy_policy_content')) return;
            wp_add_privacy_policy_content('CloudCRM Connect',
                '<p>CloudCRM Connect übermittelt abgesendete Kontakt-, Angebots- und Bestelldaten an die für diese Website freigegebene Firma in CloudCRM. ' .
                'CloudCRM wird von Digitalwerk Oberland bereitgestellt. Ein erforderliches Sitzungscookie verweist auf einen serverseitigen Warenkorb und einen gegebenenfalls vorbereiteten Checkout. ' .
                'Dort können Rechnungs- und abweichende Lieferanschrift bereits vor dem Absenden für höchstens 24 Stunden verfügbar sein. ' .
                'Abgelaufene Sitzungen werden durch WordPress-Cron bereinigt. Nach bestätigter Übertragung bleiben vor Ort Vorgangsnummer und technische Bestätigung ohne Formularinhalt erhalten. ' .
                'Fehlgeschlagene oder noch unbestätigte Übertragungsinhalte werden durch Cron nach 30 Tagen bereinigt. Laufende Übertragungen können bis zu ihrem Abschluss zurückbehalten werden. ' .
                'Die WordPress-Datenschutzfunktionen berücksichtigen diese lokalen Inhalte. Bereits in CloudCRM gespeicherte Daten werden dort gesondert bearbeitet. ' .
                'Ergänzen Sie die zuständige Firma, Zwecke, Rechtsgrundlagen, Empfänger und tatsächlich geltenden Fristen.</p>');
        });
        add_filter('wp_privacy_personal_data_exporters', static function (array $items): array {
            $items['cloudcrm-connect'] = ['exporter_friendly_name'=>'CloudCRM Connect', 'callback'=>[self::class,'export']];
            return $items;
        });
        add_filter('wp_privacy_personal_data_erasers', static function (array $items): array {
            $items['cloudcrm-connect'] = ['eraser_friendly_name'=>'CloudCRM Connect', 'callback'=>[self::class,'erase']];
            return $items;
        });
    }

    private static function matching(array $data, string $email): array
    {
        $found = [];
        foreach (self::ADDRESS_ROLES as $key => $label) {
            $address = $data[$key] ?? null;
            if (is_array($address) && is_string($address['email'] ?? null)
                && strcasecmp(trim($address['email']), $email) === 0) $found[$key] = $address;
        }
        return $found;
    }

    private static function page(string $mode, string $email, int $page): array
    {
        global $wpdb;
        $key = 'dwoccrm_privacy_' . hash_hmac('sha256', $mode . '|' . strtolower($email), wp_salt('nonce'));
        $position = $page <= 1 ? ['queue'=>0,'session'=>''] : get_transient($key . '_' . $page);
        if (!is_array($position)) {
            throw new \RuntimeException('Die Datenschutzabfrage ist abgelaufen. Bitte starten Sie die Anfrage erneut.');
        }
        $q = Queue::table();
        $g = Guest::table();
        $limit = self::PAGE_SIZE + 1;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current transfer records for paginated privacy processing.
        $queue = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE id>%d ORDER BY id LIMIT %d", $q, $position['queue'], $limit
        ), ARRAY_A);
        if ($wpdb->last_error) throw new \RuntimeException('Die lokalen Übertragungen konnten nicht geprüft werden.');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current guest sessions for paginated privacy processing.
        $sessions = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE session_hash>%s ORDER BY session_hash LIMIT %d", $g, $position['session'], $limit
        ), ARRAY_A);
        if ($wpdb->last_error) throw new \RuntimeException('Die lokalen Sitzungen konnten nicht geprüft werden.');
        $done = count($queue) < $limit && count($sessions) < $limit;
        $queue = array_slice($queue, 0, self::PAGE_SIZE);
        $sessions = array_slice($sessions, 0, self::PAGE_SIZE);
        if (!$done) {
            set_transient($key . '_' . ($page + 1), [
                'queue'=>(int)(end($queue)['id'] ?? $position['queue']),
                'session'=>end($sessions)['session_hash'] ?? $position['session'],
            ], HOUR_IN_SECONDS);
        }
        return [$queue, $sessions, $done];
    }

    private static function sessionRecords(array $state): array
    {
        $out = [];
        if (is_array($state['checkout'] ?? null)) {
            $out['checkout'] = ['id'=>$state['checkout']['id'] ?? '', 'data'=>$state['checkout']];
        }
        if (is_array($state['last_order']['payload'] ?? null)) {
            $out['last_order'] = ['id'=>$state['last_order']['operation_id'] ?? '', 'data'=>$state['last_order']['payload']];
        }
        foreach ($state['privacy_remaining'] ?? [] as $id => $remaining) {
            if (is_array($remaining)) $out['remaining-' . $id] = ['id'=>$id, 'data'=>$remaining];
        }
        return $out;
    }

    private static function exportFields(array $data, string $email): array
    {
        $fields = [];
        foreach (self::matching($data, $email) as $role => $address) {
            foreach (self::ADDRESS_FIELDS as $key => $label) {
                if (is_string($address[$key] ?? null) && $address[$key] !== '') {
                    $fields[] = ['name'=>self::ADDRESS_ROLES[$role] . ' · ' . $label, 'value'=>$address[$key]];
                }
            }
            if ($role === 'person') {
                foreach (['subject'=>'Betreff','message'=>'Nachricht'] as $key => $label) {
                    if (is_string($data[$key] ?? null)) $fields[] = ['name'=>$label, 'value'=>$data[$key]];
                }
            }
        }
        return $fields;
    }

    public static function export(string $email, int $page = 1): array
    {
        $email = trim($email);
        if (!is_email($email)) return ['data'=>[], 'done'=>true];
        [$queue, $sessions, $done] = self::page('export', $email, $page);
        $data = [];
        foreach ($queue as $row) {
            $fields = self::exportFields(json_decode($row['payload'], true) ?: [], $email);
            if ($fields) $data[] = ['group_id'=>'dwoccrm-transfers', 'group_label'=>'CloudCRM Connect · Lokale Übertragungen',
                'item_id'=>'dwoccrm-transfer-' . $row['operation_id'], 'data'=>[
                    ['name'=>'Vorgang','value'=>$row['operation_id']], ['name'=>'Status','value'=>$row['status']], ...$fields,
                ]];
        }
        foreach ($sessions as $row) {
            foreach (self::sessionRecords(json_decode($row['state'], true, 32, JSON_THROW_ON_ERROR)) as $use => $record) {
                $fields = self::exportFields($record['data'], $email);
                if ($fields) $data[] = ['group_id'=>'dwoccrm-checkouts', 'group_label'=>'CloudCRM Connect · Lokale Checkout-Daten',
                    'item_id'=>'dwoccrm-checkout-' . hash('sha256', $row['session_hash'] . '|' . $use),
                    'data'=>[['name'=>'Lokal verfügbar bis','value'=>wp_date('d.m.Y H:i', (int)$row['expires_at'])], ...$fields]];
            }
        }
        return ['data'=>$data, 'done'=>$done];
    }

    private static function eraseQueue(array $row, string $email): array
    {
        global $wpdb;
        $data = json_decode($row['payload'], true) ?: [];
        $matches = self::matching($data, $email);
        if (!$matches) return [false,false];
        $table = Queue::table();
        $now = time();
        $remaining = array_intersect_key(array_diff_key($data, $matches), self::ADDRESS_ROLES);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Erase the verified payload only if its content and lease are still current.
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET payload=%s,status='failed',error_code='privacy_erased',locked_until=0,lock_token='',updated_at=%d
             WHERE id=%d AND BINARY payload=BINARY %s AND locked_until<%d",
            $table, $remaining ? Protocol::json($remaining) : '', $now, $row['id'], $row['payload'], $now
        ));
        if ($changed === 1) return [true,false];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- After a concurrent update, re-read the payload to determine the erasure result.
        $current = $wpdb->get_var($wpdb->prepare("SELECT payload FROM %i WHERE id=%d", $table, $row['id']));
        return [false, $changed === false || (bool)self::matching(json_decode((string)$current, true) ?: [], $email)];
    }

    private static function eraseSession(array $row, string $email): array
    {
        global $wpdb;
        $table = Guest::table();
        for ($attempt=0; $attempt<3; $attempt++) {
            $state = json_decode($row['state'], true, 32, JSON_THROW_ON_ERROR);
            $operations = [];
            $modified = false;
            foreach (self::sessionRecords($state) as $use => $record) {
                $matches = self::matching($record['data'], $email);
                if (!$matches) continue;
                $modified = true;
                $id = $record['id'];
                if (preg_match('/^[a-f0-9]{32}$/D', $id)) $operations[$id] = true;
                if (in_array($use, ['checkout', 'last_order'], true)) unset($state[$use]);
                else unset($state['privacy_remaining'][$id]);
                $remaining = array_intersect_key(array_diff_key($record['data'], $matches), self::ADDRESS_ROLES);
                if ($remaining) $state['privacy_remaining'][$id] = $remaining;
            }
            if (!$modified) return [false,false];
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare the current session revision when removing personal data.
            $changed = $wpdb->query($wpdb->prepare(
                "UPDATE %i SET state=%s,revision=revision+1 WHERE session_hash=%s AND revision=%d",
                $table, Protocol::json($state), $row['session_hash'], $row['revision']
            ));
            if ($changed === 1) {
                $retained = false;
                $queue = Queue::table();
                foreach (array_keys($operations) as $id) {
                    // A submitter holding the earlier revision either committed the queue row
                    // before our update or can no longer insert it.
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check whether a concurrent submission committed before the session update.
                    $queued = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE operation_id=%s", $queue, $id), ARRAY_A);
                    if ($queued) [, $blocked] = self::eraseQueue($queued, $email);
                    $retained = $retained || $wpdb->last_error !== '' || ($queued && $blocked);
                }
                return [true,$retained];
            }
            if ($changed === false) return [false,true];
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Re-read the session after a concurrent update before retrying erasure.
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE session_hash=%s", $table, $row['session_hash']), ARRAY_A);
            if (!$row) return [false,$wpdb->last_error !== ''];
        }
        return [false,true];
    }

    public static function erase(string $email, int $page = 1): array
    {
        $email = trim($email);
        if (!is_email($email)) return ['items_removed'=>false,'items_retained'=>false,'messages'=>[], 'done'=>true];
        [$queue,$sessions,$done] = self::page('erase', $email, $page);
        $removed = false;
        $retained = false;
        foreach ($sessions as $row) {
            [$changed,$blocked] = self::eraseSession($row,$email);
            $removed = $removed || $changed;
            $retained = $retained || $blocked;
        }
        foreach ($queue as $row) {
            [$changed,$blocked] = self::eraseQueue($row,$email);
            $removed = $removed || $changed;
            $retained = $retained || $blocked;
        }
        $messages = ['Bereits in CloudCRM gespeicherte Daten werden dort gesondert bearbeitet.'];
        if ($retained) $messages[] = 'Einige lokale Daten wurden wegen einer laufenden Übertragung oder gleichzeitigen Änderung zurückbehalten. Bitte nach Abschluss erneut prüfen.';
        return ['items_removed'=>$removed,'items_retained'=>$retained,'messages'=>$messages,'done'=>$done];
    }
}
