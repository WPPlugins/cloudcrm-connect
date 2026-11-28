<?php
namespace Dwoberland\CloudCRMConnect\WordPress;
if (!defined('ABSPATH')) exit;
$dwoccrm_now = time();
$dwoccrm_ingress = AdminData::ingress($c, $dwoccrm_now);
$dwoccrm_cron = ConnectionHealth::cronStatus($dwoccrm_now);
$dwoccrm_time_format = 'd.m.Y H:i:s';
$dwoccrm_pluginProof = [
    'Sitzung, Formularaktionen und Produktbilder' => EndpointProtection::status('rest', $dwoccrm_now),
    'Einbettungen für Kontakt, Katalog, Angebot und Shop' => EndpointProtection::status('render', $dwoccrm_now),
];
?>
<div class="cc-columns">
    <section class="cc-panel">
        <h3>Verbindung zu CloudCRM</h3>
        <dl class="cc-facts">
            <dt>Verbindungsstatus</dt>
            <dd><?php echo  esc_html(empty($c['last_check_error']) ? Admin::connectionStatus($c) : 'Letzte Prüfung fehlgeschlagen'); ?></dd>
            <dt>Letzter Prüfversuch</dt>
            <dd><?php echo  esc_html(Admin::time($c['last_attempt'] ?? 0, $dwoccrm_time_format)); ?></dd>
            <dt>Letzte erfolgreiche Prüfung</dt>
            <dd><?php echo  esc_html(Admin::time($c['last_checked'] ?? 0, $dwoccrm_time_format)); ?></dd>
        </dl>
        <?php if (!empty($c['last_check_error'])): ?>
            <p class="cc-notice is-error" role="alert"><?php echo  esc_html(AdminData::error($c['last_check_error'])); ?></p>
        <?php endif; ?>
        <?php if (!empty($c['last_check_correlation'])): ?>
            <p>Fehlerreferenz <code><?php echo esc_html($c['last_check_correlation']); ?></code></p>
        <?php endif; ?>
        <a href="<?php echo  esc_url(Admin::url('connection')); ?>">Zur Verbindungsprüfung</a>
    </section>
    <section class="cc-panel">
        <h3>Hintergrundprüfung</h3>
        <dl class="cc-facts">
            <dt>Letzter WP-Cron-Aufruf</dt>
            <dd><?php echo esc_html($dwoccrm_cron['last_wp_cron'] ? Admin::time($dwoccrm_cron['last_wp_cron'], $dwoccrm_time_format) : 'Seit dem Update noch nicht erfasst'); ?></dd>
            <dt>Status der Sicherheitsprüfung</dt><dd><?php echo esc_html($dwoccrm_cron['label']); ?></dd>
            <dt>Letzte automatische Connect-Prüfung</dt>
            <dd><?php echo esc_html(Admin::time($dwoccrm_cron['last'], $dwoccrm_time_format)); ?></dd>
            <dt>Nächste geplante Connect-Prüfung</dt>
            <dd><?php echo esc_html($dwoccrm_cron['next'] ? Admin::time($dwoccrm_cron['next'], $dwoccrm_time_format) : 'Kein Termin'); ?></dd>
        </dl>
        <p>WordPress plant alle fünf Minuten eine signierte Prüfung der Verbindung und des Sentinel-Nachweises am CloudCRM-Eingang.</p>
        <?php if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON): ?>
            <p>Der automatische Aufruf durch Seitenbesuche ist deaktiviert. Der Server muss WP-Cron ausführen.</p>
        <?php endif; ?>
    </section>
    <section class="cc-panel">
        <h3>Sentinel am CloudCRM-Eingang</h3>
        <dl class="cc-facts">
            <dt>Schutzstatus</dt><dd><?php echo  esc_html($dwoccrm_ingress['label']); ?></dd>
            <dt>Letzter Nachweis</dt><dd><?php echo  esc_html(Admin::time($dwoccrm_ingress['checked_at'], $dwoccrm_time_format)); ?></dd>
        </dl>
        <p>Der Nachweis gilt für den Eingang der Connect-API.</p>
    </section>
    <section class="cc-panel">
        <h3>Integrierter Schutz der Plugin-Endpunkte</h3>
        <p>HTTPS, Anfragegrenzen und Formularschutz werden bei tatsächlichen Aufrufen direkt in WordPress geprüft.</p>
        <dl class="cc-facts">
            <?php foreach ($dwoccrm_pluginProof as $dwoccrm_scope => $dwoccrm_proof): ?>
                <dt><?php echo  esc_html($dwoccrm_scope); ?></dt>
                <dd><?php echo  esc_html($dwoccrm_proof['label']); ?> · Letzter Nachweis <?php echo  esc_html(Admin::time($dwoccrm_proof['checked_at'])); ?></dd>
            <?php endforeach; ?>
        </dl>
    </section>
</div>
