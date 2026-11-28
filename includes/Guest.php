<?php
declare(strict_types=1);
namespace Dwoberland\CloudCRMConnect\WordPress;
use Dwoberland\CloudCRMConnect\Protocol;
if(!defined('ABSPATH'))exit;
final class Guest
{
    private const COOKIE='__Host-dwoccrm_session';
    private const LEGACY_COOKIE='__Host-dwo_cloudcrm';
    public function __construct(public readonly string $hash,public array $state,private int $revision){}
    public static function table(): string{global $wpdb;return $wpdb->prefix.'dwoccrm_connect_sessions';}
    public static function limitsTable(): string{global $wpdb;return $wpdb->prefix.'dwoccrm_connect_limits';}
    public static function install(): void
    {
        global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$t=self::table();$collate=$wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $t (
            session_hash char(64) NOT NULL,
            state longtext NOT NULL,
            revision bigint NOT NULL DEFAULT 1,
            expires_at bigint NOT NULL,
            PRIMARY KEY  (session_hash),
            KEY expires_at (expires_at)
        ) $collate;");
        $t=self::limitsTable();dbDelta("CREATE TABLE $t (
            bucket_key char(64) NOT NULL,
            window_bucket bigint NOT NULL,
            hit_count bigint NOT NULL,
            expires_at bigint NOT NULL,
            PRIMARY KEY  (bucket_key,window_bucket),
            KEY expires_at (expires_at)
        ) $collate;");
    }
    public static function load(bool $create=false): self
    {
        global $wpdb;
        $t = self::table();
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The exact hexadecimal session token is validated below before any use.
        $cookie = wp_unslash($_COOKIE[self::COOKIE] ?? $_COOKIE[self::LEGACY_COOKIE] ?? '');
        $valid = is_string($cookie) && preg_match('/^[a-f0-9]{64}$/D', $cookie);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the current session and enforce expiry on every request.
        $row = $valid ? $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE session_hash=%s AND expires_at>%d",$t,hash('sha256',$cookie),time()),ARRAY_A):null;
        if($row)return new self($row['session_hash'],json_decode($row['state'],true,32,JSON_THROW_ON_ERROR),(int)$row['revision']);
        if(!$create)throw new ApiFailure('session','Bitte das Formular neu öffnen.',403);
        if(!is_ssl()||headers_sent())throw new ApiFailure('https_required','CloudCRM Connect benötigt eine sichere HTTPS-Website.',503);
        $cookie=bin2hex(random_bytes(32));$hash=hash('sha256',$cookie);$state=['csrf'=>bin2hex(random_bytes(32)),'id'=>bin2hex(random_bytes(16)),'cart'=>[],'operations'=>[],'created'=>time()];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Create a session row with its own expiry and revision.
        if(!$wpdb->insert($t,['session_hash'=>$hash,'state'=>Protocol::json($state),'expires_at'=>time()+86400]))throw new ApiFailure('storage','Die Sitzung konnte nicht gespeichert werden.',503);
        setcookie(self::COOKIE,$cookie,['expires'=>time()+86400,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);$_COOKIE[self::COOKIE]=$cookie;return new self($hash,$state,1);
    }
    public function save(): void
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare and increment the session revision in one atomic update.
        global $wpdb;$t=self::table();$ok=$wpdb->query($wpdb->prepare("UPDATE %i SET state=%s,revision=revision+1 WHERE session_hash=%s AND revision=%d AND expires_at>%d",$t,Protocol::json($this->state),$this->hash,$this->revision,time()));
        if($ok!==1)throw new ApiFailure('session_changed','Der Warenkorb wurde in einem anderen Fenster geändert. Bitte die Ansicht aktualisieren.',409);$this->revision++;
    }
    /** Compare within the transaction that persists a queued submission. */
    public function assertCurrent(): void
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock the current session revision in the caller’s transaction.
        $current = $wpdb->get_var($wpdb->prepare(
            "SELECT revision FROM %i WHERE session_hash=%s AND expires_at>%d FOR UPDATE",
            $table, $this->hash, time()
        ));
        if ((int)$current !== $this->revision) {
            throw new ApiFailure('session_changed', 'Die gespeicherten Formulardaten wurden geändert. Bitte öffnen Sie die Bestellübersicht erneut.', 409);
        }
    }
    public function verify(string $token): void
    {
        if(!hash_equals($this->state['csrf'],$token))throw new ApiFailure('csrf','Das Formular ist abgelaufen. Bitte neu öffnen.',403);
    }
    public function own(string $op): void
    {
        Protocol::id($op);if(!in_array($op,$this->state['operations'],true)){$this->state['operations'][]=$op;$this->state['operations']=array_slice($this->state['operations'],-30);$this->save();}
    }
    public static function requestAddress(): ?string
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Accept only a valid IPv4 or IPv6 address. Do not transform invalid input.
        $address = wp_unslash($_SERVER['REMOTE_ADDR'] ?? '');
        return is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : null;
    }
    public static function limit(string $scope,int $limit,int $window,?string $address=null): void
    {
        global $wpdb;$t=self::limitsTable();$ip=$address??self::requestAddress()??'unknown';$key=hash_hmac('sha256',$scope.'|'.$ip,wp_salt('nonce'));$bucket=intdiv(time(),$window);$expires=($bucket+2)*$window;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Increment the shared rate-limit bucket atomically across workers.
        $ok=$wpdb->query($wpdb->prepare("INSERT INTO %i (bucket_key,window_bucket,hit_count,expires_at) VALUES(%s,%d,1,%d) ON DUPLICATE KEY UPDATE hit_count=hit_count+1",$t,$key,$bucket,$expires));
        if($ok===false)throw new ApiFailure('rate_storage','Die Schutzprüfung ist derzeit nicht verfügbar.',503);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the shared rate counter immediately after incrementing it.
        $n=$wpdb->get_var($wpdb->prepare("SELECT hit_count FROM %i WHERE bucket_key=%s AND window_bucket=%d",$t,$key,$bucket));
        if($n===null)throw new ApiFailure('rate_storage','Die Schutzprüfung ist derzeit nicht verfügbar.',503);
        if((int)$n>$limit)throw new ApiFailure('rate_limited','Zu viele Anfragen. Bitte später erneut versuchen.',429,(int)$window);
    }
    public static function cleanup(): void
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Delete expired session and rate-limit rows in bounded batches.
        global $wpdb;$t=self::table();$wpdb->query($wpdb->prepare("DELETE FROM %i WHERE expires_at<%d LIMIT 500",$t,time()));$t=self::limitsTable();$wpdb->query($wpdb->prepare("DELETE FROM %i WHERE expires_at<%d LIMIT 1000",$t,time()));
    }
}
