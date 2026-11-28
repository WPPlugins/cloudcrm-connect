<?php
/**
 * Plugin Name: CloudCRM Connect
 * Description: Verbindet WordPress mit CloudCRM. Zeigt den freigegebenen Produkt- und Leistungskatalog und überträgt Kontaktanfragen, Angebotsanfragen und Shopbestellungen an CloudCRM.
 * Version: 1.0.5
 * Requires at least: 6.8
 * Requires PHP: 8.1
 * Author: Digitalwerk Oberland
 * Author URI: https://www.digitalwerk-oberland.de/
 * Plugin URI: https://www.digitalwerk-oberland.de/cloudcrm
 * Text Domain: cloudcrm-connect
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 */
declare(strict_types=1);
if(!defined('ABSPATH'))exit;
define('DWOCCRM_PLUGIN_FILE',__FILE__);
require_once __DIR__.'/includes/Protocol.php';
require_once __DIR__.'/includes/Environment.php';
require_once __DIR__.'/includes/Secrets.php';
require_once __DIR__.'/includes/Transport.php';
require_once __DIR__.'/includes/Queue.php';
require_once __DIR__.'/includes/Guest.php';
require_once __DIR__.'/includes/ShopView.php';
require_once __DIR__.'/includes/Checkout.php';
require_once __DIR__.'/includes/EndpointProtection.php';
require_once __DIR__.'/includes/Storefront.php';
require_once __DIR__.'/includes/Modules.php';
require_once __DIR__.'/includes/FormSettings.php';
require_once __DIR__.'/includes/AdminData.php';
require_once __DIR__.'/includes/Admin.php';
require_once __DIR__.'/includes/ConnectionHealth.php';
require_once __DIR__.'/includes/LegacyUpgrade.php';
require_once __DIR__.'/includes/Plugin.php';
require_once __DIR__.'/includes/Privacy.php';
add_filter('cron_schedules',static function($s){$s['dwoccrm_connect_minute']=['interval'=>60,'display'=>'CloudCRM Connect: jede Minute'];return $s;});
add_filter('cron_schedules', ['Dwoberland\\CloudCRMConnect\\WordPress\\ConnectionHealth', 'schedules']);
register_activation_hook(__FILE__,['Dwoberland\\CloudCRMConnect\\WordPress\\Plugin','activate']);
register_deactivation_hook(__FILE__,['Dwoberland\\CloudCRMConnect\\WordPress\\Plugin','deactivate']);
add_action('plugins_loaded',['Dwoberland\\CloudCRMConnect\\WordPress\\Plugin','boot']);
