<?php
namespace Dwoberland\CloudCRMConnect\WordPress;

if (!defined('ABSPATH')) exit;
?>
<div class="cc-columns">
    <section class="cc-panel">
        <h3>Hilfeartikel in helpCRM</h3>
        <ul class="ul-disc">
            <?php foreach (array_keys(Admin::HELP_ARTICLES) as $dwoccrm_topic): ?>
                <li><?php Admin::helpLink($dwoccrm_topic); ?></li>
            <?php endforeach; ?>
        </ul>
    </section>
    <section class="cc-panel">
        <h3>Supportanfragen</h3>
        <p>Bitte erstellen Sie Supportanfragen zu CloudCRM Connect direkt im CloudCRM-Ticketsystem.</p>
    </section>
</div>
