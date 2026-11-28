<?php
declare(strict_types=1);
namespace Dwoberland\CloudCRMConnect\WordPress;
if(!defined('ABSPATH'))exit;
final class Admin
{
 public const PAGES=['overview'=>'Übersicht','modules'=>'Module','forms'=>'Formulare','products'=>'Produkte & Shop','transfers'=>'Übertragungen','security'=>'Sicherheit','connection'=>'Verbindung','support'=>'Support','information'=>'Informationen'];

 public const HELP_ARTICLES = [
  'overview' => ['DWO-HLP-BSAPIS-014', 'Was kann CloudCRM Connect?'],
  'connection' => ['DWO-HLP-BSAPIS-015', 'WordPress mit CloudCRM verbinden'],
  'products' => ['DWO-HLP-BSAPIS-016', 'Shop, Lieferarten und Zahlungen einrichten'],
  'contact' => ['DWO-HLP-BSAPIS-017', 'Kontaktformular einbinden und testen'],
  'quote' => ['DWO-HLP-BSAPIS-018', 'Angebotsformular mit Produktauswahl einbinden'],
  'quote_transfer' => ['DWO-HLP-BSAPIS-019', 'Angebotsanfrage in CloudCRM weiterbearbeiten'],
 ];

 public static function helpLink(string $topic): void
 {
  [$code, $label] = self::HELP_ARTICLES[$topic];
  echo '<a href="' . esc_url('https://dwohelpcrm.dwoberland.de/article/' . $code) . '" target="_blank" rel="noopener noreferrer">'
      . esc_html($label) . '<span class="screen-reader-text">'
      . esc_html__(' (öffnet in einem neuen Tab)', 'cloudcrm-connect') . '</span></a>';
 }

 public static function slug(string $page):string{return 'cloudcrm-connect'.($page==='overview'?'':'-'.$page);}
 public static function url(string $page='overview'):string{return admin_url('admin.php?page='.self::slug($page));}
 private static function requestedPage(): string {
  // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only menu routing. Admin writes use a separate nonce-protected POST.
  return sanitize_key(wp_unslash($_GET['page'] ?? ''));
 }
 public static function isPage():bool{return in_array(self::requestedPage(),array_map([self::class,'slug'],array_keys(self::PAGES)),true);}
 public static function assets():void{
  if(!self::isPage()||!current_user_can('manage_options'))return;
  wp_enqueue_style('dwoccrm-connect-admin',plugins_url('assets/admin.css',DWOCCRM_PLUGIN_FILE),[],Environment::VERSION);
  wp_enqueue_script('dwoccrm-connect-admin',plugins_url('assets/admin.js',DWOCCRM_PLUGIN_FILE),[],Environment::VERSION,true);
 }
 public static function menu():void{
  $icon='data:image/svg+xml;base64,'.base64_encode(file_get_contents(dirname(__DIR__).'/assets/menu-icon.svg'));
  add_menu_page('CloudCRM Connect','Connect','manage_options',self::slug('overview'),[self::class,'page'],$icon,58);
  foreach(self::PAGES as$page=>$label)add_submenu_page(self::slug('overview'),$label.' · CloudCRM Connect',$label,'manage_options',self::slug($page),[self::class,'page']);
 }
 private static function authorize():void{if(!current_user_can('manage_options'))wp_die('Keine Berechtigung.','',['response'=>403]);}
 public static function post():never{
  self::authorize();check_admin_referer('dwoccrm_connect_admin');
  if(!Plugin::ready())wp_die(esc_html__('Das CloudCRM-Connect-Update konnte noch nicht abgeschlossen werden.', 'cloudcrm-connect'), '', ['response'=>503]);$task=sanitize_key($_POST['task']??'');$page=sanitize_key($_POST['return_page']??'overview');if(!isset(self::PAGES[$page]))$page='overview';$error=false;
  try{
   switch($task){
    case 'connect':
     // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Transport validates the exact opaque key after unslashing.
     $key = wp_unslash($_POST['api_key'] ?? '');
     Transport::connectKey(is_string($key) ? trim($key) : '');$message='Website-API-Key gespeichert und Verbindung geprüft. Falls erforderlich, geben Sie die Website und Module jetzt in CloudCRM frei.';break;
    case 'refresh':Transport::refresh();$message='Der aktuelle Verbindungsstatus wurde geprüft.';break;
    case 'modules':$asked=isset($_POST['modules'])&&is_array($_POST['modules'])?array_map('sanitize_key',wp_unslash($_POST['modules'])):[];Modules::save($asked);$message='Modulauswahl gespeichert. Vorhandene und ausstehende Vorgänge bleiben erhalten.';break;
    case 'form':FormSettings::save(sanitize_key($_POST['kind']??''),wp_unslash($_POST));$message='Formular und Bestätigungstext gespeichert.';break;
    case 'display':$columns=sanitize_text_field(wp_unslash($_POST['columns']??'2'));if(!in_array($columns,['1','2','3'],true))throw new \InvalidArgumentException('Bitte eine bis drei Spalten wählen.');update_option('dwoccrm_display',['columns'=>(int)$columns,'images'=>isset($_POST['images'])],false);$message='Darstellungsoptionen gespeichert.';break;
    case 'sync':AdminData::sync(absint($_POST['catalog_page']??1));$message='Veröffentlichter Katalog aus CloudCRM geladen.';break;
    case 'retry':Queue::retry(absint($_POST['queue_id']??0));$message='Übertragung erneut vorgemerkt. Die ursprüngliche Vorgangskennung bleibt erhalten.';break;
    case 'disconnect':
     Transport::call('disconnect');self::clear();$message='Verbindung in CloudCRM widerrufen und lokal getrennt. Bestehende Vorgänge bleiben erhalten.';break;
    case 'local_disconnect':self::clear();$message='Lokal getrennt. Bitte den Website-API-Key zusätzlich in CloudCRM widerrufen. Ausstehende Vorgänge bleiben ihrer ursprünglichen Verbindung zugeordnet.';break;
    default:throw new \InvalidArgumentException('Ungültige Aktion.');
   }
   AdminData::record($task,'Gespeichert');
  }catch(\Throwable $e){$error=true;$message=$e instanceof ApiFailure||$e instanceof \InvalidArgumentException||$e instanceof ConnectionFailure?mb_substr(wp_strip_all_tags($e->getMessage(), true),0,500):'Der Vorgang konnte nicht abgeschlossen werden. Ihre bisherigen Einstellungen bleiben erhalten.';AdminData::record($task,$e instanceof ApiFailure?$e->reason:'Nicht bestätigt');}
  set_transient('dwoccrm_flash_'.get_current_user_id(),['message'=>$message,'error'=>$error],120);wp_safe_redirect(self::url($page));exit;
 }
 private static function clear():void{foreach(['api','api_pending','keys','rotation','pairing']as$key)Secrets::remove($key);delete_option('dwoccrm_connection');delete_option('dwoccrm_modules');delete_transient('dwoccrm_catalog_admin');}
 public static function form(string $task):void{echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" data-cc-admin-form>';wp_nonce_field('dwoccrm_connect_admin');echo '<input type="hidden" name="action" value="dwoccrm_connect"><input type="hidden" name="task" value="'.esc_attr($task).'"><input type="hidden" name="return_page" value="'.esc_attr(self::$current).'">';}
 private static string $current='overview';
 public static function button(string $text,bool $primary=false):void{echo '<button type="submit" class="cc-button'.($primary?' cc-button--primary':'').'">'.esc_html($text).'</button>';}
 public static function time(mixed $time,string $format='d.m.Y H:i'):string{return $time?wp_date($format,(int)$time):'Noch nicht geprüft';}
 public static function connectionStatus(array $c):string{return ['active'=>'Verbunden','pending'=>'Freigabe in CloudCRM ausstehend','blocked'=>'In CloudCRM gesperrt','revoked'=>'Widerrufen','credentials_invalid'=>'Zugangsdaten nicht bestätigt','unpaired'=>'Plugin noch nicht verbunden'][$c['status']??'']??'Noch nicht verbunden';}
 public static function page():void{
  self::authorize();
  if(!Plugin::ready()){Plugin::upgradeNotice();return;}
  $slug=self::requestedPage();$page='overview';foreach(self::PAGES as$key=>$label)if(self::slug($key)===$slug)$page=$key;self::$current=$page;
  $c=get_option('dwoccrm_connection',[]);$enabled=(array)get_option('dwoccrm_modules',[]);$flash=get_transient('dwoccrm_flash_'.get_current_user_id());delete_transient('dwoccrm_flash_'.get_current_user_id());
  $needsConnection = !empty($c['id']) && !Environment::ownsConnection($c);
  if ($needsConnection) { $c=[]; $enabled=[]; }
  echo '<div class="wrap dwo-cc-admin"><h1 class="screen-reader-text">CloudCRM Connect</h1><header class="cc-brand"><img src="'.esc_url(plugins_url('assets/icon-128.png',DWOCCRM_PLUGIN_FILE)).'" width="48" height="48" alt=""><div><p class="cc-brand-title">CloudCRM Connect</p><p>Digitalwerk Oberland</p></div></header><nav class="cc-nav" aria-label="CloudCRM Connect">';
  foreach(self::PAGES as$key=>$label)echo '<a href="'.esc_url(self::url($key)).'"'.($page===$key?' aria-current="page"':'').'>'.esc_html($label).'</a>';echo '</nav><h2 class="cc-page-title">'.esc_html(self::PAGES[$page]).'</h2>';
  if(is_array($flash))echo '<div class="cc-notice'.(!empty($flash['error'])?' is-error':'').'" role="'.(!empty($flash['error'])?'alert':'status').'">'.esc_html($flash['message']).'</div>';
  if ($needsConnection) echo '<div class="cc-notice" role="status">Richten Sie einen neuen Website-API-Key für diese CloudCRM-Umgebung ein. Bestehende Übertragungen bleiben gespeichert. <a href="'.esc_url(self::url('connection')).'">Verbindung einrichten</a></div>';
  require __DIR__.'/admin/'.$page.'.php';echo '<footer class="cc-footer">CloudCRM Connect '.esc_html(Environment::VERSION).'</footer></div>';
 }
 public static function transfers(int $limit=50):void{
  $rows=AdminData::rows($limit);echo '<div class="cc-table-scroll" tabindex="0" aria-label="Übertragungen"><table class="cc-table'.(!$rows?' is-empty':'').'"><thead><tr><th>Zeitpunkt / Referenz</th><th>Art</th><th>Status</th><th>Hinweis</th><th>Aktion</th></tr></thead><tbody>';
  foreach($rows as$row){$receipt=json_decode($row['result'],true);$ref=is_array($receipt)?($receipt['reference']??''):'';echo '<tr><td>'.esc_html(self::time($row['created_at'])).'<br><code>'.esc_html($ref?:substr($row['operation_id'],0,12)).'</code></td><td>'.esc_html(['contact'=>'Kontakt','quote_request'=>'Angebotsanfrage','order'=>'Bestellung'][$row['kind']]??'Vorgang');
   if (self::$current === 'transfers' && $row['kind'] === 'quote_request') {
    echo '<small>';
    self::helpLink('quote_transfer');
    echo '</small>';
   }
   echo '</td><td><span class="cc-status">'.esc_html(AdminData::state($row['status'])).'</span><small>'.(int)$row['attempts'].' / 8 Versuche</small></td><td>'.esc_html(AdminData::error($row['error_code']));if($row['correlation'])echo '<small>Fehlerreferenz: '.esc_html($row['correlation']).'</small>';echo '</td><td>';if(in_array($row['status'],['failed','retry'],true)&&!in_array($row['error_code'],['privacy_erased','retention_expired','connection_changed'],true)){self::form('retry');echo '<input type="hidden" name="queue_id" value="'.(int)$row['id'].'">';self::button('Erneut übertragen');echo '</form>';}else echo '—';echo '</td></tr>';}
  if(!$rows)echo '<tr><td colspan="5" class="cc-empty">Noch keine Übertragungen vorhanden.</td></tr>';echo '</tbody></table></div>';
 }
}
