<?php
declare(strict_types=1);

namespace Dwoberland\CloudCRMConnect\WordPress;

use Dwoberland\CloudCRMConnect\Protocol;

if (!defined('ABSPATH')) exit;

/** Links the independently rendered shop pages through the existing guest session. */
final class Checkout
{
    private static function connection(): string
    {
        return (string) (get_option('dwoccrm_connection', [])['id'] ?? '');
    }

    public static function connectCart(Guest $guest): void
    {
        $connection = self::connection();
        if (($guest->state['cart_connection'] ?? '') === $connection) return;

        $guest->state['cart_connection'] = $connection;
        $guest->state['cart'] = [];
        unset($guest->state['quote'], $guest->state['checkout'], $guest->state['last_order']);
        $guest->save();
    }

    public static function action(Guest $guest, array $input): array
    {
        return match ($input['mode'] ?? '') {
            'read' => self::read($guest),
            'prepare' => self::prepare($guest, $input),
            'confirm' => self::confirm($guest, $input),
            default => throw new ApiFailure('action', 'Ungültiger Bestellschritt.', 422),
        };
    }

    public static function receipt(Guest $guest, string $operation): array
    {
        if (!in_array($operation, $guest->state['operations'], true)) {
            throw new ApiFailure('not_found', 'Bestellung nicht gefunden.', 404);
        }
        $receipt = Queue::status($operation, self::connection(), 'order');
        if ($receipt['status'] === 'processed') self::complete($guest, $operation);
        return $receipt;
    }

    private static function read(Guest $guest): array
    {
        $draft = $guest->state['checkout'] ?? null;
        if (!$draft) return ['checkout' => null];

        $receipt = self::existingReceipt($guest, $draft['id']);
        if ($receipt && $receipt['status'] !== 'needs_confirmation') {
            if ($receipt['status'] === 'processed') self::complete($guest, $draft['id']);
            return ['receipt' => $receipt];
        }

        $quote = null;
        if (!$receipt && $draft['cart_hash'] === self::cartHash($guest)
            && $draft['quote']['expires_at'] > time()) {
            $quote = $draft['quote']['summary'];
        }
        return ['checkout' => [
            'id' => $draft['id'],
            'buyer' => $draft['buyer'],
            'shipping_address' => $draft['shipping_address'],
            'delivery' => $draft['delivery'],
            'payment' => $draft['payment'],
            'summary' => $quote,
        ]];
    }

    private static function prepare(Guest $guest, array $input): array
    {
        $operation = $guest->state['checkout']['id'] ?? '';
        if ($operation && in_array($operation, $guest->state['operations'], true)) {
            $receipt = self::existingReceipt($guest, $operation);
            if ($receipt && $receipt['status'] !== 'needs_confirmation') return ['receipt' => $receipt];
            if (!$receipt) {
                throw new ApiFailure('order_pending', 'Bitte die ursprüngliche Bestellung auf der Bestellübersicht erneut prüfen.', 409);
            }
        }
        if (!$guest->state['cart']) throw new ApiFailure('cart_empty', 'Ihr Warenkorb ist leer.', 422);

        $buyer = self::address($input['buyer'] ?? null);
        $delivery = $input['delivery'] ?? '';
        $payment = $input['payment'] ?? '';
        if (!in_array($delivery, ['pickup', 'shipping', 'service'], true) || !in_array($payment, ['prepay', 'invoice', 'stripe'], true)) {
            throw new ApiFailure('delivery_payment', 'Bitte prüfen Sie die Abwicklung und wählen Sie eine Zahlungsart.', 422);
        }
        $shipping = $delivery === 'shipping' && isset($input['shipping_address'])
            ? self::address($input['shipping_address'])
            : null;
        $cart = array_values($guest->state['cart']);
        $quote = Transport::call('price', [
            'items' => array_map(static fn (array $item): array => ['id' => $item['id'], 'quantity' => $item['quantity']], $cart),
            'session_id' => $guest->state['id'],
            'delivery' => $delivery,
            'payment' => $payment,
        ]);

        $delivery = $quote['summary']['delivery'] ?? $delivery;
        if ($delivery !== 'shipping') $shipping = null;
        $guest->state['checkout'] = [
            'id' => bin2hex(random_bytes(16)),
            'buyer' => $buyer,
            'shipping_address' => $shipping,
            'delivery' => $delivery,
            'payment' => $payment,
            'cart_hash' => self::cartHash($guest),
            'quote' => $quote,
        ];
        $guest->save();
        return [];
    }

    private static function confirm(Guest $guest, array $input): array
    {
        Guest::limit('submit', 20, 3600);
        if (($input['website_check'] ?? '') !== '' || time() - (int) $guest->state['created'] < 2) {
            throw new ApiFailure('form_check', 'Bitte das Formular prüfen und erneut absenden.', 422);
        }
        if (($input['accepted_terms'] ?? null) !== true || ($input['privacy_acknowledged'] ?? null) !== true) {
            throw new ApiFailure('terms_required', 'Bitte bestätigen Sie die Geschäftsbedingungen und die Datenschutzhinweise.', 422);
        }

        $operation = Protocol::id($input['checkout_id'] ?? null);
        $receipt = self::existingReceipt($guest, $operation);
        if ($receipt) return ['receipt' => $receipt];
        $draft = $guest->state['checkout'] ?? null;
        if (!$draft || $draft['id'] !== $operation || $draft['cart_hash'] !== self::cartHash($guest)
            || $draft['quote']['expires_at'] <= time()) {
            throw new ApiFailure('price_confirmation', 'Bitte öffnen Sie die Kontaktdaten und prüfen Sie die Bestellübersicht erneut.', 409);
        }
        // Persist ownership before sending so a reload can recover the same operation.
        $guest->own($operation);
        $receipt = Queue::submit('order', [
            'operation_id' => $operation,
            'quote_id' => $draft['quote']['quote_id'],
            'price_hash' => $draft['quote']['price_hash'],
            'session_id' => $guest->state['id'],
            'buyer' => $draft['buyer'],
            'shipping_address' => $draft['shipping_address'],
            'accepted_terms' => true,
            'privacy_acknowledged' => true,
        ], $guest->state['cart_connection'], $guest);
        if ($receipt['status'] === 'processed') self::complete($guest, $operation);
        return ['receipt' => $receipt];
    }

    private static function existingReceipt(Guest $guest, string $operation): ?array
    {
        if (!in_array($operation, $guest->state['operations'], true)) return null;
        try {
            return Queue::status($operation, self::connection(), 'order');
        } catch (ApiFailure $error) {
            if ($error->http !== 404) throw $error;
            return null;
        }
    }

    private static function complete(Guest $guest, string $operation): void
    {
        $draft = $guest->state['checkout'] ?? null;
        if (!$draft || $draft['id'] !== $operation) return;
        if ($draft['cart_hash'] === self::cartHash($guest)) {
            $guest->state['cart'] = [];
            unset($guest->state['quote']);
        }
        unset($guest->state['checkout']);
        try {
            $guest->save();
        } catch (ApiFailure $error) {
            // Another request changed the session. The queue receipt is still authoritative.
            if ($error->reason !== 'session_changed') throw $error;
        }
    }

    private static function cartHash(Guest $guest): string
    {
        $cart = $guest->state['cart'];
        ksort($cart);
        return hash('sha256', Protocol::json($cart));
    }

    private static function address(mixed $address): array
    {
        if (!is_array($address)) throw new ApiFailure('address', 'Bitte prüfen Sie die Adresse.', 422);
        $limits = ['first_name' => 100, 'last_name' => 100, 'company' => 190, 'email' => 190,
            'phone' => 80, 'street' => 190, 'zip' => 5, 'city' => 100, 'country' => 2];
        $clean = [];
        foreach ($limits as $key => $limit) {
            $value = $address[$key] ?? '';
            if (!is_string($value) || mb_strlen($value) > $limit) {
                throw new ApiFailure('address', 'Bitte prüfen Sie die Adresse und die Länge der Angaben.', 422);
            }
            $clean[$key] = sanitize_text_field($value);
        }
        foreach (['first_name', 'last_name', 'street', 'city'] as $key) {
            if ($clean[$key] === '') throw new ApiFailure('address', 'Bitte füllen Sie die Pflichtfelder der Adresse aus.', 422);
        }
        if (!filter_var($clean['email'], FILTER_VALIDATE_EMAIL) || !preg_match('/^[0-9]{5}$/D', $clean['zip'])
            || $clean['country'] !== 'DE') {
            throw new ApiFailure('address', 'Bitte geben Sie eine gültige E-Mail-Adresse und eine deutsche Adresse an.', 422);
        }
        return $clean;
    }
}
