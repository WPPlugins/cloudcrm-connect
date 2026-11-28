<?php
declare(strict_types=1);
namespace Dwoberland\CloudCRMConnect\WordPress;
if(!defined('ABSPATH'))exit;
final class AdminData
{
 public static function ingress(array $connection, int $now): array
 {
  $proof = $connection['ingress_evidence'] ?? [];
  $mode = $proof['mode'] ?? '';
  $at = (int)($proof['checked_at'] ?? 0);
  $age = $now - $at;
  $status = match (true) {
      $at < 1 || $age < -60 => 'unknown',
      $age > 900 => 'stale',
      empty($connection['ingress_current']) => 'unconfirmed',
      $mode === 'enforce' => 'enforced',
      $mode === 'observe' => 'observed',
      default => 'unknown',
  };
  $label = match ($status) {
      'stale' => 'Nachweis veraltet',
      'unconfirmed' => 'Derzeit nicht nachgewiesen',
      'enforced' => 'Durchsetzung bestätigt',
      'observed' => 'Beobachtungsmodus · Prüfung nicht durchgesetzt',
      default => 'Nicht nachgewiesen',
  };
  return ['label'=>$label, 'checked_at'=>$at, 'enforced'=>$status === 'enforced'];
 }
 public static function record(string $action,string $state):void{
  $rows=get_option('dwoccrm_events',[]);array_unshift($rows,['at'=>time(),'user'=>get_current_user_id(),'action'=>$action,'state'=>$state]);update_option('dwoccrm_events',array_slice($rows,0,50),false);
 }
 // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Show current transfer rows from the plugin queue, including worker changes.
 public static function rows(int $limit=50):array{global $wpdb;$t=Queue::table();return $wpdb->get_results($wpdb->prepare("SELECT id,operation_id,kind,status,attempts,error_code,correlation,created_at,updated_at,result FROM %i ORDER BY id DESC LIMIT %d",$t,$limit),ARRAY_A)?:[];}
 // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Count current queue states for the operator’s next action.
 public static function attention():int{global $wpdb;$t=Queue::table();return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status IN ('failed','retry','needs_confirmation')",$t));}
 public static function error(string $code):string{return match($code){
 'api_key_invalid','api_key_required'=>'Website-API-Key fehlt, ist ungültig oder wurde ersetzt.',
 'credentials_missing','keys'=>'Die Kopplungsdaten fehlen oder sind nicht lesbar. Erneuern Sie den Website-API-Key für diese Website in CloudCRM.',
 'website_changed'=>'Die WordPress-Adresse hat sich geändert. Prüfen Sie die für diese Website in CloudCRM hinterlegte Adresse.',
 'rotation_pending'=>'Ein Schlüsselwechsel ist offen. Prüfen Sie die Verbindung manuell.',
 'connection_disabled'=>'CloudCRM hat diese Website gesperrt oder die Verbindung getrennt. Prüfen Sie den Website-Eintrag in CloudCRM.',
 'protection_unavailable'=>'CloudCRM konnte die Durchsetzung von DWO Sentinel am API-Eingang nicht bestätigen.',
 'protocol','redirect_rejected'=>'CloudCRM hat die gekoppelte Website nicht eindeutig bestätigt. Prüfen Sie die Verbindung.',
 'approval_required'=>'Freigabe der Website in CloudCRM fehlt.',
 'scope_denied','module_disabled'=>'Dieses Modul ist für die Verbindung nicht freigegeben.',
 'connection_changed'=>'Gehört zur ursprünglichen Verbindung. Nicht an eine andere Firma übertragen.',
 'environment_changed'=>'Für diese CloudCRM-Umgebung ist ein neuer Website-API-Key erforderlich.',
 'network'=>'CloudCRM ist vorübergehend nicht erreichbar.',
 'clock_skew'=>'Serverzeit des Webservers prüfen.',
 'price_changed','quote_expired','quote_invalid'=>'Bestellstand muss vom Kunden neu bestätigt werden.',
 'business_review'=>'Fachliche Prüfung in CloudCRM erforderlich.',
 'attempts_exhausted'=>'Acht Übertragungsversuche ausgeschöpft. Ursache prüfen und gezielt wiederholen.',
 'retention_expired','privacy_erased'=>'Lokaler Nachrichteninhalt wurde entfernt; keine Wiederholung möglich.',
 'signature_invalid','key_bound'=>'Verbindungsschlüssel passen nicht zur Installation. Verbindung prüfen.',
 ''=>'—',default=>'Übertragung nicht bestätigt. Bitte Verbindung und Vorgangskennung prüfen.'};}
 public static function state(string $value):string{return ['pending'=>'Lokal angenommen · Übertragung ausstehend','sending'=>'Übertragung läuft','retry'=>'Übertragung ausstehend · Wiederholung geplant','transferred'=>'An CloudCRM übertragen · Verarbeitung ausstehend','processed'=>'In CloudCRM verarbeitet','failed'=>'Fehlgeschlagen · manuell prüfen','needs_confirmation'=>'Manuell prüfen · neue Preisbestätigung erforderlich'][$value]??'Status unbekannt';}
 public static function catalog():array{
  $cache=get_transient('dwoccrm_catalog_admin');$c=get_option('dwoccrm_connection',[]);
  if(Environment::ownsConnection($c)&&is_array($cache)&&($cache['connection']??'')===($c['id']??''))return $cache;
  return ['products'=>[],'at'=>0,'error'=>'Noch kein Katalog abgerufen.'];
 }
 public static function sync(int $page=1):void{
  $data=Transport::call('catalog',['page'=>max(1,min(1000,$page))]);$c=get_option('dwoccrm_connection',[]);
  set_transient('dwoccrm_catalog_admin',['connection'=>$c['id'],'at'=>time(),'page'=>$page]+$data,600);
 }
}
