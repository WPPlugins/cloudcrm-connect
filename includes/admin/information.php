<?php
namespace Dwoberland\CloudCRMConnect\WordPress;
if (!defined('ABSPATH')) exit;
$dwoccrm_ingress = AdminData::ingress((array) $c, time());
?>
<div class="cc-columns">
    <section class="cc-panel">
        <h3>Hersteller und Kontakt</h3>
        <p><strong>Digitalwerk Oberland</strong><br>
            Inhaber Alexander Paetzoldt<br>
            Marktstraße 28 · 83734 Hausham · Deutschland</p>
        <dl class="cc-facts">
            <dt>E-Mail</dt><dd><a href="mailto:kontakt@dwoberland.de">kontakt@dwoberland.de</a></dd>
            <dt>Telefon</dt><dd><a href="tel:+4980267809540">+49 8026 7809540</a></dd>
            <dt>Website</dt><dd><a href="https://www.digitalwerk-oberland.de/">www.digitalwerk-oberland.de</a></dd>
        </dl>
        <a href="https://www.digitalwerk-oberland.de/impressum">Impressum</a>
    </section>

    <section class="cc-panel">
        <h3>Plugin und Lizenz</h3>
        <dl class="cc-facts">
            <dt>Plugin</dt><dd>CloudCRM Connect</dd>
            <dt>Installierte Version</dt><dd><?php echo  esc_html(Environment::VERSION); ?></dd>
            <dt>Lizenz</dt><dd>GPL-2.0-or-later</dd>
        </dl>
        <p>Die GNU General Public License gilt für den Plugin-Quellcode. Für den CloudCRM-Dienst und DWO Sentinel gelten eigene Bedingungen.</p>
        <a href="https://www.gnu.org/licenses/old-licenses/gpl-2.0.html">GPL-Lizenztext lesen</a>
    </section>
</div>

<section class="cc-panel cc-information-security">
    <div>
        <h3>Schutz am CloudCRM-Eingang</h3>
        <p>Der Sentinel-Nachweis gilt für eingehende Connect-Anfragen am CloudCRM-Server. Die öffentlichen Connect-Endpunkte in WordPress haben einen integrierten Schutz.</p>
        <dl class="cc-facts">
            <dt>CloudCRM-Eingang</dt><dd><?php echo  esc_html($dwoccrm_ingress['label']); ?></dd>
            <?php if ($dwoccrm_ingress['checked_at'] > 0): ?>
                <dt>Letzter Nachweis</dt><dd><?php echo  esc_html(Admin::time($dwoccrm_ingress['checked_at'])); ?></dd>
            <?php endif; ?>
        </dl>
        <a class="cc-button" href="<?php echo  esc_url(Admin::url('security')); ?>">Sicherheitsdetails ansehen</a>
    </div>
    <figure class="cc-sentinel-brand">
        <?php if ($dwoccrm_ingress['enforced']): ?>
            <figcaption>Geschützt durch</figcaption>
        <?php endif; ?>
        <img src="<?php echo  esc_url(plugins_url('assets/dwo-sentinel.png', DWOCCRM_PLUGIN_FILE)); ?>"
             width="1983" height="793" alt="DWO Sentinel" class="cc-sentinel-logo">
    </figure>
</section>
