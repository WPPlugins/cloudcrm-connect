<?php
// Removing the plugin is not a CRM revocation and must not silently delete business receipts.
if(!defined('WP_UNINSTALL_PLUGIN'))exit;
wp_clear_scheduled_hook('dwoccrm_connect_queue');
wp_clear_scheduled_hook('dwoccrm_connect_health');
delete_option('dwoccrm_health_last_run');
delete_option('dwoccrm_wp_cron_last_started');
foreach(['keys','rotation','pairing','api','api_pending']as$dwoccrm_name)delete_option('dwoccrm_secret_'.$dwoccrm_name);
delete_option('dwoccrm_endpoint_protection_rest');
delete_option('dwoccrm_endpoint_protection_render');
delete_option('dwoccrm_connection');delete_option('dwoccrm_modules');
// Queue receipts remain for reconciliation; local session data can contain unconfirmed orders.
// Purge these tables only after documented reconciliation, not during an accidental uninstall.
