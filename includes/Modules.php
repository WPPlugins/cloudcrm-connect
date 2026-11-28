<?php
declare(strict_types=1);
namespace Dwoberland\CloudCRMConnect\WordPress;
if(!defined('ABSPATH'))exit;
final class Modules
{
 public const ITEMS=[
 'contact'=>['Kontakt','Kontaktformulare als Tickets an CloudCRM übergeben.','forms',[]],
 'catalog'=>['Produktkatalog','Ausdrücklich veröffentlichte Waren und Leistungen anzeigen.','products',[]],
 'quote'=>['Angebotsanfragen','Produkte, Mengen und Wünsche strukturiert anfragen.','forms',['catalog']],
 'shop'=>['Shop','Warenkorb und Bestellungen an die CloudCRM-Auftragsabläufe übergeben.','products',['catalog']],
 ];
 public static function save(array $asked):void{
  $c=get_option('dwoccrm_connection',[]);$allowed=$c['modules']??[];
  if(($c['status']??'')!=='active'&&$asked)throw new \InvalidArgumentException('Bitte die Website zuerst verbinden und in CloudCRM freigeben.');
  if(array_diff($asked,array_keys(self::ITEMS))||array_diff($asked,$allowed))throw new \InvalidArgumentException('Die Auswahl enthält nicht freigegebene Module. Bitte den Verbindungsstatus prüfen.');
  foreach($asked as$key)foreach(self::ITEMS[$key][3]as$dependency)if(!in_array($dependency,$asked,true))throw new \InvalidArgumentException(esc_html(self::ITEMS[$key][0]).' benötigt den Produktkatalog. Bitte beide Module aktivieren.');
  update_option('dwoccrm_modules',array_values(array_unique($asked)),false);
 }
}
