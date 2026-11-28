<?php
declare(strict_types=1);
namespace Dwoberland\CloudCRMConnect\WordPress;
if(!defined('ABSPATH'))exit;
final class ConnectionFailure extends \RuntimeException {}
final class Secrets
{
    /** DB-at-rest hardening only. Other PHP plugins can read the salts and execute in this process. */
    public static function set(string $name,array $value): void
    {
        $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);$key=hash('sha256',wp_salt('auth').'cloudcrm-connect:'.get_current_blog_id(),true);
        $json=json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $encoded=base64_encode($nonce.sodium_crypto_secretbox($json,$nonce,$key));update_option('dwoccrm_secret_'.$name,$encoded,false);
        if(get_option('dwoccrm_secret_'.$name,'')!==$encoded)throw new ConnectionFailure('Die Verbindungsschlüssel konnten nicht sicher gespeichert werden. Bitte erneut versuchen.');
    }
    public static function get(string $name): array
    {
        $encoded=get_option('dwoccrm_secret_'.$name,'');if(!is_string($encoded)||$encoded==='')return [];
        $bytes=base64_decode($encoded,true);if(!is_string($bytes)||strlen($bytes)<SODIUM_CRYPTO_SECRETBOX_NONCEBYTES+SODIUM_CRYPTO_SECRETBOX_MACBYTES)throw new ConnectionFailure('Verbindungsschlüssel nicht lesbar. Bitte die Verbindung neu einrichten.');
        $key=hash('sha256',wp_salt('auth').'cloudcrm-connect:'.get_current_blog_id(),true);$nonce=substr($bytes,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);$json=sodium_crypto_secretbox_open(substr($bytes,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$nonce,$key);
        if($json===false)throw new ConnectionFailure('Verbindungsschlüssel nicht lesbar. Wurden die WordPress-Sicherheitsschlüssel geändert? Bitte die Verbindung neu einrichten.');
        return json_decode($json,true,16,JSON_THROW_ON_ERROR);
    }
    public static function remove(string $name): void {delete_option('dwoccrm_secret_'.$name);}
    public static function keys(): array
    {
        $keys=self::get('keys');if($keys)return $keys;
        $keys = self::generateSigningKeys();
        self::set('keys', $keys);
        return $keys;
    }

    public static function generateSigningKeys(): array
    {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            throw new ConnectionFailure('Die PHP-Erweiterung Sodium wird für sichere Websiteverbindungen benötigt.');
        }
        $pair = sodium_crypto_sign_keypair();
        return [
            'private' => base64_encode(sodium_crypto_sign_secretkey($pair)),
            'public' => base64_encode(sodium_crypto_sign_publickey($pair)),
        ];
    }
}
