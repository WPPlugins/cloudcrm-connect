<?php
declare(strict_types=1);
namespace Dwoberland\CloudCRMConnect\WordPress;
use Dwoberland\CloudCRMConnect\Protocol;
if(!defined('ABSPATH'))exit;
/** Public presentation only; prices, availability, payment and receipts are verified by CloudCRM. */
final class ShopView
{
    private static function money(int $cents): string{return number_format($cents/100,2,',','.').' €';}
    public static function catalog(array $catalog, string $module, array $display): string
    {
        $shop = $module === 'shop';
        $out = $shop ? '<header class="dwo-cc-shop-heading"><h2>Produkte &amp; Leistungen</h2></header>'
            . '<div class="dwo-cc-shop-layout"><div class="dwo-cc-shop-catalog">' : '';
        $out .= '<div class="dwo-cc-products">';
        foreach ($catalog['products'] as $product) {
            $id = Protocol::id($product['id']);
            $name = esc_html($product['name']);
            $description = trim((string)($product['description'] ?? ''));
            $imageUrl = !empty($product['has_image']) && !empty($display['images'])
                ? esc_url(rest_url('cloudcrm-connect/v1/image/' . $id)) : '';
            $details = $shop && ($description !== '' || $imageUrl !== '');
            $sku = trim((string)($product['sku'] ?? ''));
            $category = trim((string)($product['category'] ?? ''));
            $meta = implode(' · ', array_filter([$category, $sku === '' ? '' : 'Artikel ' . $sku], 'strlen'));
            $metaHtml = $meta === '' ? '' : '<p class="dwo-cc-meta">' . esc_html($meta) . '</p>';
            $descriptionHtml = $description === '' ? '' : nl2br(esc_html($description));
            $price = '<div class="dwo-cc-product-price"><strong>' . esc_html(self::money((int)$product['gross_cents']))
                . '</strong><span> / ' . esc_html($product['unit']) . '</span><small>'
                . (!empty($product['small_business']) ? 'Kein Umsatzsteuerausweis gemäß § 19 UStG.'
                    : 'Inkl. ' . esc_html(number_format($product['tax_basis_points'] / 100, 2, ',', '.')) . ' % USt.')
                . '</small></div>';
            $out .= '<article class="dwo-cc-product">';
            if ($details) {
                $detailId = wp_unique_id('dwoccrm-details-');
                $out .= '<a class="dwo-cc-product-link" href="#' . esc_attr($detailId . '-info') . '" data-product-details="'
                    . esc_attr($detailId) . '" aria-label="' . esc_attr('Details ansehen – ' . $product['name']) . '">'
                    . self::image($imageUrl, '')
                    . '<h3>' . $name . '</h3><span class="dwo-cc-product-link-label">Details ansehen <span aria-hidden="true">↗</span></span></a>'
                    . '<div id="' . esc_attr($detailId . '-info') . '" class="dwo-cc-product-info">' . $metaHtml
                    . ($descriptionHtml === '' ? '' : '<p class="dwo-cc-description">' . $descriptionHtml . '</p>') . '</div>'
                    . self::productDetails($detailId, $name, $imageUrl, $metaHtml, $descriptionHtml, $price);
            } else {
                $out .= self::image($imageUrl, esc_attr($product['name'])) . '<h3>' . $name . '</h3>' . $metaHtml
                    . ($descriptionHtml === '' ? '' : '<p class="dwo-cc-description">' . $descriptionHtml . '</p>');
            }
            $out .= $price;
            if ($shop && $product['mode'] === 'order') {
                $out .= '<div class="dwo-cc-add"><label>Menge<input type="number" min="0.01" max="1000" step="0.01" value="1" aria-label="Menge für '
                    . esc_attr($product['name']) . '"></label><button type="button" data-add="' . esc_attr($id) . '"'
                    . ($product['available'] ? '>In den Warenkorb' : ' disabled>Derzeit nicht verfügbar') . '</button></div>';
            } elseif ($product['mode'] === 'quote') {
                $out .= '<p class="dwo-cc-meta dwo-cc-request">Auf Anfrage · Bitte nutzen Sie unser Angebotsformular.</p>';
            }
            $out .= '</article>';
        }
        $out .= '</div>';
        if (!$catalog['products']) $out .= '<p>Derzeit sind keine Produkte oder Leistungen veröffentlicht.</p>';
        if (!empty($catalog['next_page'])) $out .= '<p><a href="' . esc_url(add_query_arg('cc_page', (int)$catalog['next_page'])) . '">Weitere Produkte und Leistungen</a></p>';
        if ($shop) $out .= '</div><aside class="dwo-cc-cart" aria-label="Warenkorb"><h3>Ihr Warenkorb</h3><div data-cart aria-live="polite">Warenkorb wird geladen …</div><button type="button" data-checkout-start hidden>Zur Bestellung</button></aside></div>';
        return $out;
    }

    private static function image(string $url, string $alt): string
    {
        return $url === '' ? '' : '<img src="' . $url . '" loading="lazy" decoding="async" alt="' . $alt . '" width="480" height="360">';
    }

    private static function productDetails(string $id, string $name, string $imageUrl, string $meta, string $description, string $price): string
    {
        return '<dialog class="dwo-cc-product-dialog" id="' . esc_attr($id) . '" aria-labelledby="' . esc_attr($id . '-title') . '">'
            . '<div class="dwo-cc-product-dialog-head"><h2 id="' . esc_attr($id . '-title') . '">' . $name . '</h2>'
            . '<form method="dialog"><button type="submit" class="dwo-cc-secondary" autofocus>Schließen</button></form></div>'
            . '<div class="dwo-cc-product-dialog-body">' . self::image($imageUrl, '') . $meta
            . ($description === '' ? '' : '<p class="dwo-cc-product-full-description">' . $description . '</p>')
            . $price . '</div></dialog>';
    }

    public static function step(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This only selects the view. Receipt data requires the guest session in REST.
        if (isset($_GET['cc_order'])) return 'receipt';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only checkout navigation.
        $step = sanitize_text_field(wp_unslash($_GET['cc_step'] ?? ''));
        return in_array($step, ['details', 'review'], true) ? $step : 'shop';
    }

    private static function progress(string $step): string
    {
        $labels = ['shop' => 'Warenkorb', 'details' => 'Kontaktdaten', 'review' => 'Bestellübersicht'];
        $out = '<ol class="dwo-cc-steps" aria-label="Bestellschritte">';
        $number = 0;
        foreach ($labels as $key => $label) {
            $current = $key === $step ? ' class="is-active" aria-current="step"' : '';
            $out .= '<li'.$current.'><span aria-hidden="true">'.(++$number).'</span>'.esc_html($label).'</li>';
        }
        return $out.'</ol>';
    }

    public static function paymentOptions(array $merchant): array
    {
        return array_filter([
            'prepay' => ($merchant['allow_prepay'] ?? true) === true ? 'Vorkasse' : '',
            'invoice' => !empty($merchant['allow_invoice']) ? 'Kauf auf Rechnung' : '',
            'stripe' => !empty($merchant['stripe_available']) ? 'Sicher online bezahlen mit Stripe' : '',
        ]);
    }

    public static function details(array $merchant, string $buyer, string $shipping, string $shopUrl, bool $serviceCheckout = false): string
    {
        $paymentOptions = self::paymentOptions($merchant);
        if (!$paymentOptions) {
            return self::progress('details').'<h2>Zahlungsart fehlt</h2><p role="status">Der Anbieter hat derzeit keine Zahlungsart freigegeben.</p>'
                .'<a href="'.esc_url($shopUrl).'">Zurück zum Warenkorb</a>';
        }
        $out = self::progress('details').'<h2>Kontaktdaten und Lieferung</h2>'
            .'<form class="dwo-cc-form" data-checkout-details hidden method="post">'
            .'<section class="dwo-cc-section"><h3>Kontaktdaten und Rechnungsadresse</h3>'.$buyer.'</section>'
            .'<div class="dwo-cc-delivery-payment" data-service-checkout="'.($serviceCheckout?'1':'0').'"><section class="dwo-cc-section" data-delivery-section><h3>Lieferung</h3>'
            .'<label>Lieferart<select name="delivery" required>';
        if (!empty($merchant['allow_pickup'])) $out .= '<option value="pickup">Abholung</option>';
        if (!empty($merchant['allow_shipping'])) $out .= '<option value="shipping">Versand innerhalb Deutschlands</option>';
        if ($serviceCheckout) $out .= '<option value="service" hidden disabled>Dienstleistung</option>';
        $out .= '</select></label><label class="dwo-cc-check"><input type="checkbox" name="different_shipping" data-shipping-toggle> Abweichende Lieferadresse verwenden</label>'
            .'<fieldset data-shipping hidden disabled><legend>Lieferadresse</legend>'.$shipping.'</fieldset></section>'
            .'<section class="dwo-cc-section"><h3>Zahlung</h3><label>Zahlungsart<select name="payment" required>';
        foreach ($paymentOptions as $value => $label) {
            $out .= '<option value="'.esc_attr($value).'">'.esc_html($label).'</option>';
        }
        return $out.'</select></label></section></div><div class="dwo-cc-page-actions"><a href="'.esc_url($shopUrl).'">Zurück zum Warenkorb</a>'
            .'<button type="submit">Zur Bestellübersicht</button></div></form>'
            .'<p data-checkout-empty hidden>Ihr Warenkorb ist leer. <a href="'.esc_url($shopUrl).'">Zum Shop</a></p>';
    }

    public static function review(string $spam, string $shopUrl, string $privacyUrl): string
    {
        $detailsUrl = add_query_arg('cc_step', 'details', $shopUrl);
        return self::progress('review').'<h2>Ihre Bestellübersicht</h2><p data-stage-loading role="status">Bestellübersicht wird geladen …</p>'
            .'<div class="dwo-cc-review" data-review-panel hidden><div data-summary></div>'
            .'<form class="dwo-cc-form dwo-cc-confirm" data-checkout-confirm method="post">'.$spam
            .'<label class="dwo-cc-check"><input type="checkbox" name="accepted_terms" required> Ich akzeptiere die Geschäftsbedingungen.</label>'
            .'<label class="dwo-cc-check"><input type="checkbox" name="privacy_acknowledged" required> Ich habe die Datenschutzhinweise gelesen.</label>'
            .'<div data-checkout-privacy data-privacy-url="'.esc_url($privacyUrl).'"></div>'
            .'<div class="dwo-cc-page-actions"><a href="'.esc_url($detailsUrl).'">Kontaktdaten ändern</a>'
            .'<button type="submit" disabled>Zahlungspflichtig bestellen</button></div></form></div>'
            .'<p data-review-recovery hidden><a href="'.esc_url($detailsUrl).'">Zu den Kontaktdaten und neu prüfen</a></p>';
    }

    public static function receipt(string $shopUrl): string
    {
        return '<p data-stage-loading role="status">Bestellstatus wird geladen …</p>'
            .'<section class="dwo-cc-receipt" data-receipt hidden tabindex="-1" aria-label="Bestellbestätigung"></section>'
            .'<p data-receipt-return hidden><a href="'.esc_url($shopUrl).'">Zum Shop</a></p>';
    }

    public static function merchant(array $m): string
    {
        $out='<section class="dwo-cc-merchant"><h3>Händlerinformationen</h3><details><summary>Anbieter &amp; Kontakt</summary><p><strong>'.esc_html($m['merchant_name']??'').'</strong><br>'.nl2br(esc_html($m['merchant_address']??'')).'<br><a href="mailto:'.esc_attr($m['merchant_email']??'').'">'.esc_html($m['merchant_email']??'').'</a></p>';
        foreach(['merchant_registration','merchant_tax_info','legal_notice']as$key)if(!empty($m[$key]))$out.='<p>'.nl2br(esc_html($m[$key])).'</p>';
        $out.='</details>';
        foreach(['delivery'=>'Versand & Lieferung','payment_info'=>'Zahlungsinformationen','terms'=>'Geschäftsbedingungen','withdrawal'=>'Widerrufsinformation','withdrawal_form'=>'Widerrufsformular']as$key=>$title)if(!empty($m[$key]))$out.='<details><summary>'.esc_html($title).'</summary><p>'.nl2br(esc_html($m[$key])).'</p></details>';
        return $out.'</section>';
    }
}
