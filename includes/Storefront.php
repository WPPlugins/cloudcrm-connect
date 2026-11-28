<?php
declare(strict_types=1);
namespace Dwoberland\CloudCRMConnect\WordPress;
use Dwoberland\CloudCRMConnect\Protocol;
if(!defined('ABSPATH'))exit;
final class Storefront
{
    public static function register(): void
    {
        foreach(['contact','catalog','quote','shop']as$module)add_shortcode('cloudcrm_'.$module,static fn()=>self::render($module));
    }
    public static function routes(): void
    {
        register_rest_route('cloudcrm-connect/v1','/session',['methods'=>'GET','permission_callback'=>[EndpointProtection::class,'authorize'],'callback'=>[self::class,'session']]);
        register_rest_route('cloudcrm-connect/v1','/action/(?P<action>cart|price|checkout|checkout_status|submit|status|order_status|payment)',['methods'=>'POST','permission_callback'=>[EndpointProtection::class,'authorize'],'callback'=>[self::class,'action']]);
        register_rest_route('cloudcrm-connect/v1','/image/(?P<id>[a-f0-9]{32})',['methods'=>'GET','permission_callback'=>[EndpointProtection::class,'authorize'],'callback'=>[self::class,'image']]);
    }
    private static function response(array $value,int $status=200): \WP_REST_Response
    {
        $r=new \WP_REST_Response($value,$status);$r->header('Cache-Control','no-store, private');$r->header('X-Content-Type-Options','nosniff');return $r;
    }
    private static function failure(\Throwable $e): \WP_REST_Response
    {
        $known = $e instanceof ApiFailure;
        if (!$known) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Log only the exception class as a production fault signal.
            error_log('CLOUDCRM_CONNECT_FRONTEND_FAILED type=' . get_class($e));
        }
        $r=self::response(['ok'=>false,'code'=>$known?$e->reason:'service_unavailable','message'=>$known?$e->getMessage():'Dieser Bereich ist vorübergehend nicht verfügbar. Bitte versuchen Sie es erneut.'],$known?($e->http?:503):503);if($known&&$e->retryAfter)$r->header('Retry-After',(string)$e->retryAfter);return $r;
    }
    private static function sameOrigin(\WP_REST_Request $request): void
    {
        $origin=(string)($request->get_header('origin')??'');$expected=wp_parse_url(home_url());
        if (!isset($expected['scheme'], $expected['host'])) throw new ApiFailure('origin','Die Websiteadresse konnte nicht bestätigt werden.',503);
        $expectedOrigin=$expected['scheme'].'://'.$expected['host'].(isset($expected['port'])?':'.$expected['port']:'');
        if($origin!==''&&!hash_equals($expectedOrigin,$origin))throw new ApiFailure('origin','Diese Anfrage stammt von einer anderen Website.',403);
    }
    public static function session(\WP_REST_Request $request): \WP_REST_Response
    {
        try{self::sameOrigin($request);$g=Guest::load(true);if(Plugin::enabled('shop'))Checkout::connectCart($g);return self::response(['ok'=>true,'csrf'=>$g->state['csrf'],'cart'=>array_values($g->state['cart']),'created'=>$g->state['created'],'operations'=>$g->state['operations']]);}catch(\Throwable $e){return self::failure($e);}
    }
    private static function module(string $name): void
    {
        if(!Plugin::enabled($name))throw new ApiFailure('module_disabled','Diese Funktion ist momentan nicht verfügbar.',403);
    }
    private static function quantity(mixed $q): string
    {
        if(!is_string($q)||!preg_match('/^(?:0|[1-9][0-9]{0,3})(?:\.[0-9]{1,2})?$/D',$q)||((float)$q)<=0||((float)$q)>1000)throw new ApiFailure('quantity','Bitte eine Menge zwischen 0,01 und 1000 angeben.',422);return $q;
    }
    private static function person(array $p): array
    {
        $out=[];foreach(['first_name','last_name','name','company','email','phone','street','zip','city','country']as$key){$v=$p[$key]??'';if(!is_string($v)||mb_strlen($v)>200)throw new ApiFailure('field','Bitte die Kontaktdaten prüfen.',422);$out[$key]=sanitize_text_field($v);}return $out;
    }
    public static function action(\WP_REST_Request $request): \WP_REST_Response
    {
        try{
            self::sameOrigin($request);if(strlen($request->get_body())>65536)throw new ApiFailure('size','Die Anfrage ist zu groß.',413);
            $g=Guest::load();$g->verify((string)($request->get_header('x-dwoccrm-csrf') ?? $request->get_header('x-dwo-csrf') ?? ''));$input=$request->get_json_params();if(!is_array($input))throw new ApiFailure('json','Ungültige Angaben.',422);$action=$request['action'];
            if($action==='cart'){
                self::module('shop');Checkout::connectCart($g);$mode=$input['mode']??'read';if($mode==='read')return self::response(['ok'=>true,'cart'=>array_values($g->state['cart'])]);
                if($mode==='clear')$g->state['cart']=[];
                else{$id=Protocol::id($input['id']??null);if($mode==='remove')unset($g->state['cart'][$id]);elseif(in_array($mode,['add','update'],true)){$quantity=self::quantity($input['quantity']??'');if($mode==='add'&&isset($g->state['cart'][$id])){$units=static function(string $v):int{[$whole,$decimal]=array_pad(explode('.',$v,2),2,'');return (int)$whole*100+(int)str_pad($decimal,2,'0');};$quantity=self::quantity(number_format(($units($quantity)+$units($g->state['cart'][$id]['quantity']))/100,2,'.',''));}$product=Transport::call('product',['product_id'=>$id]);if(($product['mode']??'')!=='order')throw new ApiFailure('product','Dieser Artikel kann nur angefragt werden.',409);if(count($g->state['cart'])>=50&&!isset($g->state['cart'][$id]))throw new ApiFailure('cart_limit','Bitte höchstens 50 Artikel wählen.',422);$g->state['cart'][$id]=['id'=>$id,'name'=>sanitize_text_field($product['name']??''),'unit'=>sanitize_text_field($product['unit']??''),'quantity'=>$quantity,'unit_gross_cents'=>(int)($product['gross_cents']??0),'requires_delivery'=>($product['requires_delivery']??true)!==false];}else throw new ApiFailure('action','Ungültige Warenkorbaktion.',422);}
                unset($g->state['quote']);$g->save();return self::response(['ok'=>true,'cart'=>array_values($g->state['cart'])]);
            }
            if ($action === 'checkout') {
                self::module('shop');
                Checkout::connectCart($g);
                return self::response(['ok' => true] + Checkout::action($g, $input));
            }
            if($action==='price'){
                self::module('shop');Checkout::connectCart($g);$items=array_map(static fn($p)=>['id'=>$p['id'],'quantity'=>$p['quantity']],array_values($g->state['cart']));$quote=Transport::call('price',['items'=>$items,'session_id'=>$g->state['id'],'delivery'=>sanitize_key($input['delivery']??''),'payment'=>sanitize_key($input['payment']??'')]);$g->state['quote']=$quote;$g->save();return self::response(['ok'=>true,'quote'=>$quote]);
            }
            if(in_array($action,['order_status','payment'],true)){
                self::module('shop');$op=Protocol::id($input['operation_id']??null);if(!in_array($op,$g->state['operations'],true))throw new ApiFailure('not_found','Bestellung nicht gefunden.',404);
                $receipt=Checkout::receipt($g, $op);if($receipt['status']!=='processed')throw new ApiFailure('order_pending','Die Bestellung wird noch an CloudCRM übertragen. Bitte warten Sie auf die Eingangsbestätigung.',409);
                if($action==='order_status')return self::response(['ok'=>true,'order'=>Transport::call('order_status',['operation_id'=>$op])]);
                Guest::limit('payment',30,3600);$url=$input['return_url']??'';if(!is_string($url))throw new ApiFailure('return_invalid','Ungültige Rückkehradresse.',422);$p=wp_parse_url($url);$home=wp_parse_url(home_url());
                if(($p['scheme']??'')!=='https'||($p['host']??'')!==($home['host']??'')||($p['port']??443)!==($home['port']??443)||isset($p['user'])||isset($p['pass'])||(isset($p['query'])&&!preg_match('/^(?:page_id|p)=[1-9][0-9]{0,18}$/D',$p['query']))||isset($p['fragment']))throw new ApiFailure('return_invalid','Die Rückkehradresse gehört nicht zu dieser Website.',422);
                $payment=Transport::call('payment_start',['operation_id'=>$op,'return_url'=>$url]);$redirect=$payment['checkout_url']??null;
                if($redirect!==null){$target=wp_parse_url($redirect);if(($target['scheme']??'')!=='https'||($target['host']??'')!=='checkout.stripe.com'||isset($target['user'])||isset($target['pass'])||isset($target['port'])&&$target['port']!==443)throw new ApiFailure('payment_target','Die Zahlungsadresse konnte nicht bestätigt werden.',503);}
                return self::response(['ok'=>true,'payment'=>$payment]);
            }
            if ($action === 'checkout_status') {
                self::module('shop');
                return self::response(['ok' => true, 'receipt' => Checkout::receipt($g, Protocol::id($input['operation_id'] ?? null))]);
            }
            if($action==='status'){
                $op=Protocol::id($input['operation_id']??null);if(!in_array($op,$g->state['operations'],true))throw new ApiFailure('not_found','Vorgang nicht gefunden.',404);$receipt=Queue::status($op);if(($receipt['status']??'')==='processed'&&($g->state['last_order']['operation_id']??'')===$op){unset($g->state['last_order']['payload']);$g->save();}return self::response(['ok'=>true,'receipt'=>$receipt]);
            }
            if($action==='submit'){
                Guest::limit('submit',20,3600);$kind=$input['kind']??'';if(!in_array($kind,['contact','quote_request','order'],true))throw new ApiFailure('kind','Ungültiger Vorgang.',422);self::module(['contact'=>'contact','quote_request'=>'quote','order'=>'shop'][$kind]);if($kind==='order')Checkout::connectCart($g);
                if(($input['website_check']??'')!==''||time()-(int)$g->state['created']<2)throw new ApiFailure('form_check','Bitte das Formular prüfen und erneut absenden.',422);
                $op=Protocol::id($input['operation_id']??null);$payload=['operation_id'=>$op,'privacy_acknowledged'=>($input['privacy_acknowledged']??false)===true];
                if($kind==='order'){
                    $buyer=self::person(is_array($input['buyer']??null)?$input['buyer']:[]);$shipping=isset($input['shipping_address'])?self::person((array)$input['shipping_address']):null;
                    $intent=['buyer'=>$buyer,'shipping_address'=>$shipping,'accepted_terms'=>($input['accepted_terms']??false)===true,'privacy_acknowledged'=>$payload['privacy_acknowledged']];$hash=hash('sha256',Protocol::json($intent));$previous=$g->state['last_order']??null;
                    if($previous&&$previous['operation_id']===$op){if(!hash_equals($previous['intent_hash'],$hash))throw new ApiFailure('operation_conflict','Diese Kennung gehört zu anderen Bestellangaben.',409);try{$receipt=Queue::status($op);}catch(ApiFailure $e){if($e->http!==404||!is_array($previous['payload']??null))throw $e;$receipt=Queue::submit('order',$previous['payload'],$g->state['cart_connection'],$g);}return self::response(['ok'=>true,'receipt'=>$receipt]);}
                    $q=$g->state['quote']??null;if(!$q)throw new ApiFailure('price_confirmation','Bitte zuerst die Bestellübersicht prüfen.',409);
                    $payload+=['quote_id'=>$q['quote_id'],'price_hash'=>$q['price_hash'],'session_id'=>$g->state['id']]+$intent;
                    $g->state['last_order']=['operation_id'=>$op,'intent_hash'=>$hash,'payload'=>$payload];
                }else{
                    $payload['person']=self::person(is_array($input['person']??null)?$input['person']:[]);$payload['message']=sanitize_textarea_field(is_string($input['message']??null)?$input['message']:'');if(mb_strlen($payload['message'])>10000)throw new ApiFailure('message','Die Nachricht ist zu lang.',422);
                    $fields=FormSettings::read($kind==='quote_request'?'quote':'contact')['fields'];
                    foreach($fields as$field=>$setting)if($setting['mode']==='required'&&trim((string)($input[$field]??$payload['person'][$field]??''))==='')throw new ApiFailure('required','Bitte alle Pflichtfelder ausfüllen.',422);
                    $subject=sanitize_text_field($input['subject']??'');
                    if($kind==='contact')$payload['subject']=$subject?:'Kontaktanfrage';
                    else{if($subject!=='')$payload['message']='Betreff: '.$subject."\n\n".$payload['message'];$items=$input['items']??[];if(!is_array($items)||count($items)>50)throw new ApiFailure('items','Bitte die angefragten Artikel prüfen.',422);$payload['items']=[];foreach($items as$item)$payload['items'][]=['id'=>Protocol::id($item['id']??null),'quantity'=>self::quantity($item['quantity']??'')];}

                }
                $g->own($op);$g->save();$receipt=Queue::submit($kind,$payload,null,$g);
                if($kind==='order'&&in_array($receipt['status'],['processed','pending','retry','sending'],true)){$g->state['cart']=[];unset($g->state['quote']);unset($g->state['last_order']['payload']);$g->save();}
                return self::response(['ok'=>true,'receipt'=>$receipt]);
            }
            throw new ApiFailure('action','Ungültige Aktion.',422);
        }catch(\Throwable $e){return self::failure($e);}
    }
    public static function image(\WP_REST_Request $request): mixed
    {
        try{self::module('catalog');Guest::limit('image',240,60);$result=Transport::call('image',['product_id'=>Protocol::id($request['id'])]);$bytes=base64_decode($result['base64']??'',true);$info=is_string($bytes)&&strlen($bytes)<=2097152?getimagesizefromstring($bytes):false;
            if(!$info||!in_array($info['mime'],['image/jpeg','image/png','image/webp','image/gif'],true)||$info['mime']!==($result['mime']??'')||!hash_equals(hash('sha256',$bytes),(string)($result['sha256']??'')))throw new ApiFailure('image','Bild nicht verfügbar.',404);
            header('Content-Type: '.$info['mime']);header('Content-Length: '.strlen($bytes));header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
            // Binary image response with a checked MIME type, length limit, and digest.
            echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML escaping would corrupt the image bytes.
            exit;
        }catch(\Throwable $e){return self::failure($e);}
    }
    private static function privacy(array $merchant): string
    {
        $url=get_privacy_policy_url();if($url)return '<a href="'.esc_url($url).'" target="_blank" rel="noopener">Datenschutzhinweise</a>';
        if(trim((string)($merchant['privacy']??''))!=='')return '<details><summary>Datenschutzhinweise</summary><p>'.nl2br(esc_html($merchant['privacy'])).'</p></details>';
        return '';
    }
    private static function personFields(bool $address=false,string $prefix='person',string $kind='contact'): string
    {
        $fields=$address?['first_name'=>'Vorname','last_name'=>'Nachname','company'=>'Firma (freiwillig)','email'=>'E-Mail','phone'=>'Telefon (freiwillig)','street'=>'Straße und Hausnummer','zip'=>'Postleitzahl','city'=>'Ort']:['name'=>'Name','company'=>'Firma','email'=>'E-Mail','phone'=>'Telefon'];$out='<div class="dwo-cc-fields">';$config=FormSettings::read($kind)['fields'];
        foreach($fields as$key=>$label){$mode=$address?(!in_array($key,['company','phone'],true)?'required':'optional'):(in_array($key,['name','email'],true)?'required':($config[$key]['mode']??'optional'));if($mode==='hidden')continue;$required=$mode==='required';$type=$key==='email'?'email':($key==='phone'?'tel':'text');$out.='<label>'.esc_html($address?$label:($config[$key]['label']??$label)).($required?' *':'').'<input type="'.$type.'" name="'.esc_attr($prefix.'['.$key.']').'" maxlength="190" '.($required?'required':'').' autocomplete="'.esc_attr(['name'=>'name','first_name'=>'given-name','last_name'=>'family-name','company'=>'organization','email'=>'email','phone'=>'tel','street'=>'street-address','zip'=>'postal-code','city'=>'address-level2'][$key]??'off').'" '.($key==='zip'?'pattern="[0-9]{5}" inputmode="numeric"':'').'></label>';}
        if($address)$out.='<input type="hidden" name="'.esc_attr($prefix.'[country]').'" value="DE">';return $out.'</div>';
    }
    private static function inquiry(string $module, array $config, array $products, string $privacy): string
    {
        $quote = $module === 'quote';
        $title = $config['name'];
        $pageTitle = trim(wp_strip_all_tags(get_the_title()));
        $defaultTitle = $quote ? 'Angebotsanfrage' : 'Kontaktformular';
        $pageAlias = $quote ? 'Angebot anfragen' : 'Kontakt';
        $showTitle = strcasecmp($pageTitle, $title) !== 0
            && !($title === $defaultTitle && strcasecmp($pageTitle, $pageAlias) === 0);

        $out = '<form class="dwo-cc-form dwo-cc-inquiry-form" data-kind="' . ($quote ? 'quote_request' : 'contact')
            . '" aria-label="' . esc_attr($title) . '"><div class="dwo-cc-inquiry-grid">';
        if ($showTitle) $out .= '<h2 class="dwo-cc-inquiry-title">' . esc_html($title) . '</h2>';
        $out .= '<section class="dwo-cc-inquiry-contact"><h3>Kontaktdaten</h3>'
            . self::personFields(false, 'person', $module) . '</section>';
        if ($quote && $products !== []) $out .= self::quoteItems($products);
        $out .= '<section class="dwo-cc-inquiry-message"><h3>Ihr Anliegen</h3>';
        $subject = $config['fields']['subject'];
        if ($subject['mode'] !== 'hidden') {
            $required = $subject['mode'] === 'required';
            $out .= '<label>' . esc_html($subject['label']) . ($required ? ' *' : '')
                . '<input name="subject" maxlength="190"' . ($required ? ' required' : '') . '></label>';
        }

        return $out . '<label>' . esc_html($config['fields']['message']['label'])
            . ' *<textarea name="message" required maxlength="10000" rows="6"></textarea></label></section></div>'
            . self::spamField() . '<div class="dwo-cc-inquiry-footer">'
            . '<div class="dwo-cc-inquiry-privacy"><label class="dwo-cc-check"><input type="checkbox" name="privacy_acknowledged" required>'
            . ' Ich habe die Datenschutzhinweise gelesen. *</label>' . $privacy . '</div>'
            . '<div class="dwo-cc-feedback" role="status" aria-live="polite"></div>'
            . '<button type="submit">' . ($quote ? 'Angebot anfragen' : 'Nachricht senden') . '</button></div></form>';
    }

    private static function quoteItems(array $products): string
    {
        $out = '<fieldset class="dwo-cc-quote-picker"><legend>Produkte &amp; Leistungen</legend>'
            . '<p class="dwo-cc-meta">Wählen Sie mindestens eine Position aus.</p><div class="dwo-cc-quote-items">';
        foreach ($products as $product) {
            $name = $product['name'];
            $out .= '<div class="dwo-cc-quote-item"><label class="dwo-cc-quote-option"><input type="checkbox" name="items" value="'
                . esc_attr($product['id']) . '"><span>' . esc_html($name) . '</span></label>'
                . '<label class="dwo-cc-quote-amount">Menge<input type="number" min="0.01" max="1000" step="0.01" value="1" aria-label="'
                . esc_attr('Angefragte Menge für ' . $name) . '"></label></div>';
        }
        return $out . '</div></fieldset>';
    }

    public static function render(string $module): string
    {
        if(!Plugin::enabled($module))return '<div class="dwo-cc-message" role="status">Dieser Bereich ist momentan nicht verfügbar.</div>';
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Shared compatibility flag recognized by WordPress page-cache plugins.
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
        if (!headers_sent()) nocache_headers();
        $protection = EndpointProtection::authorizeRender($module);
        if (is_wp_error($protection)) {
            return '<p class="dwo-cc-message" role="status">' . esc_html($protection->get_error_message()) . '</p>';
        }
        wp_enqueue_style('dwoccrm-connect');wp_enqueue_script('dwoccrm-connect');$connection=get_option('dwoccrm_connection',[]);$merchant=$connection['merchant']??[];
        $display=get_option('dwoccrm_display',['columns'=>2,'images'=>true]);$columns=in_array((int)($display['columns']??2),[1,2,3],true)?(int)$display['columns']:2;$config=FormSettings::read($module==='quote'?'quote':'contact');
        $shopUrl = get_permalink() ?: home_url('/');
        $step = $module === 'shop' ? ShopView::step() : '';
        $inquiry = in_array($module, ['contact', 'quote'], true);
        $layout = match ($module) {
            'shop' => ' dwo-cc-shop alignwide',
            'contact', 'quote' => ' dwo-cc-inquiry alignwide',
            default => '',
        };
        $out = '<section class="dwo-cc' . $layout . '" data-columns="' . $columns . '" data-success="' . esc_attr($config['success'])
            . '" data-dwo-connect="' . esc_attr($module) . '" data-return="' . esc_url($shopUrl) . '" data-shop-step="' . esc_attr($step)
            . '" data-api="' . esc_url(rest_url('cloudcrm-connect/v1/')) . '">';
        if (!$inquiry) $out .= '<div class="dwo-cc-feedback" role="status" aria-live="polite"></div>';
        try{
            $catalog = null;
            if (in_array($module, ['catalog', 'quote'], true) || $step === 'shop' || $step === 'details') {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public catalog pagination only reads published products.
                $page = max(1, min(1000, (int) sanitize_text_field(wp_unslash($_GET['cc_page'] ?? '1'))));
                $catalog = Transport::call('catalog', ['page' => $page]);
                $merchant = $catalog['merchant'] ?? $merchant;
            }
            if($catalog && ($module==='catalog' || $step==='shop')){
                $out.=ShopView::catalog($catalog,$module,$display);
            }
            $privacy=self::privacy($merchant);
            if ($inquiry) {
                if ($privacy === '') return $out . '<p>Das Formular wird eingerichtet. Die Datenschutzhinweise fehlen noch.</p></section>';
                $products = $catalog['products'] ?? [];
                if ($module === 'quote' && $products === []) {
                    return $out . '<p role="status">Aktuell sind keine Produkte oder Leistungen zur Anfrage veröffentlicht.</p></section>';
                }
                $out .= self::inquiry($module, $config, $products, $privacy);
            }
            if ($step === 'shop') {
                $out .= ShopView::merchant($merchant);
            } elseif ($step === 'details') {
                if ($privacy === '') return $out.'<p>Der Shop wird eingerichtet. Die Datenschutzhinweise fehlen noch.</p></section>';
                $out .= ShopView::details($merchant, self::personFields(true, 'buyer'), self::personFields(true, 'shipping_address'), $shopUrl, !empty($catalog['service_checkout']));
            } elseif ($step === 'review') {
                $out .= ShopView::review(self::spamField(), $shopUrl, get_privacy_policy_url());
            } elseif ($step === 'receipt') {
                $out .= ShopView::receipt($shopUrl);
            }
        }catch(\Throwable $e){$out.='<p role="status">Dieser Bereich ist vorübergehend nicht verfügbar. Bitte versuchen Sie es später erneut.</p>';}
        return $out.'<noscript>Für Formulare und Warenkorb aktivieren Sie bitte JavaScript. Der Katalog ist auch ohne JavaScript lesbar.</noscript></section>';
    }
    private static function spamField(): string{return '<label class="dwo-cc-hp" aria-hidden="true">Website<input name="website_check" tabindex="-1" autocomplete="off"></label>';}
}
