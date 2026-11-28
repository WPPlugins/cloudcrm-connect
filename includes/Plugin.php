<?php
declare(strict_types=1);
namespace Dwoberland\CloudCRMConnect\WordPress;
if(!defined('ABSPATH'))exit;
final class Plugin
{
    public static function activate(): void
    {
        if(PHP_VERSION_ID<80100||(!function_exists('sodium_crypto_sign_keypair')||!function_exists('mb_strlen')))wp_die(esc_html__('CloudCRM Connect benötigt PHP ab 8.1 und die PHP-Erweiterungen Sodium und Mbstring.','cloudcrm-connect'));
        if (!self::install()) {
            wp_die(esc_html__('CloudCRM Connect konnte die gespeicherten Einstellungen und Übertragungen nicht übernehmen.', 'cloudcrm-connect'));
        }
        self::schedule();
    }
    public static function deactivate(): void
    {
        wp_clear_scheduled_hook('dwoccrm_connect_queue');
        ConnectionHealth::unschedule();
    }
    public static function boot(): void
    {
        ConnectionHealth::recordCronInvocation();
        add_action(ConnectionHealth::CRON_HOOK, [ConnectionHealth::class, 'run']);
        add_action('admin_notices', [ConnectionHealth::class, 'dashboardNotice']);
        add_action('dwoccrm_connect_queue',static function(){if(!self::ready()||!function_exists('sodium_crypto_sign_keypair'))return;Queue::work();Guest::cleanup();});
        Privacy::register();
        add_action('admin_enqueue_scripts',[Admin::class,'assets']);add_action('admin_menu',[Admin::class,'menu']);add_action('admin_post_dwoccrm_connect',[Admin::class,'post']);
        add_action('rest_api_init',static function(){if(self::ready())Storefront::routes();});
        add_action('init',static function(){
            if (!self::install()) {
                add_action('admin_notices', [self::class, 'upgradeNotice']);
                return;
            }
            self::schedule();
            Storefront::register();
            wp_register_style('dwoccrm-connect',plugins_url('assets/connect.css',DWOCCRM_PLUGIN_FILE),[],Environment::VERSION);
            wp_register_script('dwoccrm-connect',plugins_url('assets/connect.js',DWOCCRM_PLUGIN_FILE),[],Environment::VERSION,true);
            wp_register_script('dwoccrm-connect-blocks',plugins_url('assets/blocks.js',DWOCCRM_PLUGIN_FILE),['wp-blocks','wp-element','wp-server-side-render'],Environment::VERSION,true);
            foreach(['contact'=>'Kontakt','catalog'=>'Produkte & Leistungen','quote'=>'Angebotsanfrage','shop'=>'Shop']as$module=>$title)register_block_type('cloudcrm-connect/'.$module,['api_version'=>3,'editor_script'=>'dwoccrm-connect-blocks','supports'=>['align'=>['wide','full']],'render_callback'=>static fn()=>Storefront::render($module)]);
        });
        add_filter('plugin_action_links_'.plugin_basename(DWOCCRM_PLUGIN_FILE),static fn($links)=>['<a href="'.esc_url(admin_url('admin.php?page=cloudcrm-connect')).'">Einrichten</a>',...$links]);
        add_filter('plugin_row_meta', static function (array $meta, string $file, array $pluginData): array {
            if ($file !== plugin_basename(DWOCCRM_PLUGIN_FILE)) {
                return $meta;
            }

            $links = [
                'Hilfe' => 'https://www.digitalwerk-oberland.de/helpcrm',
                'Datenschutz' => 'https://www.digitalwerk-oberland.de/datenschutz.php',
                'Lizenz (GPL-2.0-or-later)' => 'https://www.gnu.org/licenses/old-licenses/gpl-2.0.html',
            ];
            if (current_user_can('manage_options')) {
                $links = ['Plugin-Informationen' => Admin::url('information')] + $links;
            }
            foreach ($links as $label => $url) {
                $meta[] = '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
            }
            if (!empty($pluginData['RequiresWP']) && !empty($pluginData['RequiresPHP'])) {
                $meta[] = esc_html(sprintf('WordPress ab %s · PHP ab %s', $pluginData['RequiresWP'], $pluginData['RequiresPHP']));
            }
            return $meta;
        }, 10, 3);
    }
    public static function ready(): bool
    {
        return (int) get_option('dwoccrm_schema', 0) === 2;
    }

    public static function install(): bool
    {
        if (self::ready()) {
            return true;
        }
        if (!LegacyUpgrade::apply()) {
            return false;
        }
        Queue::install();
        Guest::install();
        update_option('dwoccrm_schema', 2, false);
        return self::ready();
    }

    private static function schedule(): void
    {
        if (!wp_next_scheduled('dwoccrm_connect_queue')) {
            wp_schedule_event(time() + 60, 'dwoccrm_connect_minute', 'dwoccrm_connect_queue');
        }
        ConnectionHealth::schedule();
    }

    public static function upgradeNotice(): void
    {
        if (current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>' . esc_html__('CloudCRM Connect konnte die lokalen Einstellungen und Übertragungen nicht übernehmen. Bitte prüfen Sie das Datenbankprotokoll.', 'cloudcrm-connect') . '</p></div>';
        }
    }

    public static function enabled(string $module): bool
    {
        $dependencies=Modules::ITEMS[$module][3]??[];foreach($dependencies as$dependency)if(!self::enabled($dependency))return false;$c=get_option('dwoccrm_connection',[]);$enabled=get_option('dwoccrm_modules',[]);return Environment::ownsConnection($c)&&($c['status']??'')==='active'&&in_array($module,$c['modules']??[],true)&&in_array($module,is_array($enabled)?$enabled:[],true);
    }
}
