<?php
declare(strict_types=1);
namespace Dwoberland\CloudCRMConnect;

/** Wire format 1. Shared byte-for-byte with the independently installed plugin. */
final class Protocol
{
    public const PATH = '/api/v1/connect/index.php';
    public const VERSION = 1;
    public const MAX_BODY = 262144;
    public static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    public static function id(mixed $id): string
    {
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) throw new \InvalidArgumentException('Ungültige Vorgangskennung.');
        return $id;
    }
    public static function canonical(string $origin, string $method, string $path, string $body, string $timestamp, string $nonce, string $site): string
    {
        self::id($nonce); self::id($site);
        if (!preg_match('/^[0-9]{10}$/D', $timestamp) || $method !== 'POST' || $path !== self::PATH || !preg_match('#^https://[a-z0-9.-]+$#D', $origin)) throw new \InvalidArgumentException('Ungültige Signaturparameter.');
        return "CloudCRM-Connect/1\n$origin\n$method\n$path\n".hash('sha256', $body)."\n$timestamp\n$nonce\n$site";
    }
    public static function publicKey(string $encoded): string
    {
        $key = base64_decode($encoded, true);
        if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || base64_encode($key) !== $encoded) throw new \InvalidArgumentException('Ungültiger Verbindungsschlüssel.');
        return $key;
    }
    public static function verify(string $signature, string $message, string $public): bool
    {
        $sig=base64_decode($signature,true);
        return is_string($sig) && strlen($sig)===SODIUM_CRYPTO_SIGN_BYTES && sodium_crypto_sign_verify_detached($sig,$message,self::publicKey($public));
    }
    public static function website(string $url): string
    {
        if (strlen($url)>250 || preg_match('/[\x00-\x20\\\\]/',$url)) throw new \InvalidArgumentException('Bitte eine gültige HTTPS-Websiteadresse verwenden.');
        $p=wp_parse_url($url);
        if (!$p || ($p['scheme']??'')!=='https' || empty($p['host']) || isset($p['user'],$p['pass']) || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment']) || isset($p['port']) && $p['port']!==443 || filter_var($p['host'],FILTER_VALIDATE_IP) || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/Di',$p['host'])) throw new \InvalidArgumentException('Bitte eine gültige HTTPS-Websiteadresse verwenden.');
        $path=rtrim($p['path']??'','/');
        if (str_contains($path,'..') || str_contains($path,'%')) throw new \InvalidArgumentException('Ungültiger Websitepfad.');
        return 'https://'.strtolower($p['host']).$path;
    }
}
