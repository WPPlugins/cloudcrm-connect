<?php
declare(strict_types=1);
namespace Dwoberland\CloudCRMConnect\WordPress;
if(!defined('ABSPATH'))exit;
final class FormSettings
{
 public const FIELDS=['name'=>'Name','company'=>'Firma','email'=>'E-Mail','phone'=>'Telefon','subject'=>'Betreff','message'=>'Nachricht'];
 public static function read(string $kind):array{
  $kind=$kind==='quote'?'quote':'contact';$all=get_option('dwoccrm_forms',[]);$old=get_option('dwoccrm_contact_fields',[]);$saved=$all[$kind]??[];$fields=[];
  foreach(self::FIELDS as$key=>$label)$fields[$key]=['label'=>$label,'mode'=>in_array($key,['name','email','message'],true)?'required':($old[$key]??'optional')];
  return array_replace_recursive(['name'=>$kind==='quote'?'Angebotsanfrage':'Kontaktformular','success'=>'Vielen Dank. Ihre Anfrage wurde in CloudCRM angenommen.','fields'=>$fields],$saved);
 }
 public static function save(string $kind,array $input):void{
  if(!in_array($kind,['contact','quote'],true))throw new \InvalidArgumentException('Ungültiger Formulartyp.');
  $name=sanitize_text_field($input['form_name']??'');$success=sanitize_text_field($input['success']??'');
  if($name===''||mb_strlen($name)>100||$success===''||mb_strlen($success)>300)throw new \InvalidArgumentException('Bitte Formularname (bis 100 Zeichen) und Bestätigungstext (bis 300 Zeichen) angeben.');
  $out=['name'=>$name,'success'=>$success,'fields'=>[]];
  foreach(self::FIELDS as$key=>$label){$mode=sanitize_key($input['mode'][$key]??'optional');$text=sanitize_text_field($input['label'][$key]??$label);
   if(!in_array($mode,['hidden','optional','required'],true)||$text===''||mb_strlen($text)>100)throw new \InvalidArgumentException('Bitte Feldbeschriftungen und Pflichtfelder prüfen.');
   if(in_array($key,['name','email','message'],true))$mode='required';$out['fields'][$key]=['mode'=>$mode,'label'=>$text];
  }
  $all=get_option('dwoccrm_forms',[]);$all[$kind]=$out;update_option('dwoccrm_forms',$all,false);
 }
}
