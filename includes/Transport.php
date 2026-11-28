<?php
declare(strict_types=1);
namespace Dwoberland\CloudCRMConnect\WordPress;
use Dwoberland\CloudCRMConnect\Protocol;
if(!defined('ABSPATH'))exit;
final class ApiFailure extends \RuntimeException
{
    public function __construct(public readonly string $reason,string $message,public readonly int $http=0,public readonly int $retryAfter=0,public readonly string $correlation='',public readonly ?array $ingressProtection=null){parent::__construct($message,$http);}
    public function retryable(): bool{return $this->http===0||$this->http===429||$this->http>=500;}
}
final class Transport
{
    public static function call(string $action,array $data=[],bool $resolveRotation=true): array
    {
        $connection=get_option('dwoccrm_connection',[]);$id=$connection['id']??'';
        if($id==='')throw new ApiFailure('not_connected','Bitte die Website zuerst mit CloudCRM verbinden.',403);
        if(!Environment::ownsConnection($connection))throw new ApiFailure('environment_changed','Bitte einen Website-API-Key für diese CloudCRM-Umgebung einrichten.',403);
        if(($connection['website']??'')!==Protocol::website(home_url('/')))throw new ApiFailure('website_changed','Die Websiteadresse hat sich geändert. Bitte die Verbindung in CloudCRM erneuern.',403);
        $keys = Secrets::get('keys');
        if (empty($keys['private']) || (($connection['auth_mode'] ?? '') === 'api_key' && empty(Secrets::get('api')['key']))) {
            throw new ApiFailure('credentials_missing', 'Die Kopplungsdaten fehlen. Bitte den Website-API-Key für dieselbe Website in CloudCRM erneuern.', 403);
        }
        $pending=Secrets::get('rotation');
        if($pending){
            if (!$resolveRotation) {
                throw new ApiFailure('rotation_pending', 'Ein Schlüsselwechsel ist offen. Bitte die Verbindung in WordPress manuell prüfen.', 409);
            }
            try{$proof=self::request('status',[],$id,$pending['private']);if(($proof['public_key']??'')!==$pending['public'])throw new ApiFailure('rotation','Der Schlüsselwechsel muss erneut bestätigt werden.',503);Secrets::set('keys',$pending);Secrets::remove('rotation');}
            catch(ApiFailure $e){if($e->http!==401)throw $e;try{self::rotate();}catch(ApiFailure $failure){if($failure->http===401)throw new ApiFailure('rotation_pending','Der Schlüsselwechsel ist noch nicht bestätigt. Bitte in der Plugin-Verwaltung erneut prüfen.',503,30);throw $failure;}}
            $keys = Secrets::get('keys');
        }
        return self::request($action,$data,$id,$keys['private']);
    }
    private static function request(string $action,array $data,string $id,string $private,#[\SensitiveParameter] ?string $apiKey=null): array
    {
        $body=Protocol::json(['action'=>$action]+$data);if(strlen($body)>Protocol::MAX_BODY)throw new ApiFailure('size','Der Vorgang enthält zu viele Daten.',413);
        $at=(string)time();$nonce=bin2hex(random_bytes(16));$canonical=Protocol::canonical(Environment::ORIGIN,'POST',Protocol::PATH,$body,$at,$nonce,$id);$secret=base64_decode($private,true);
        if(!is_string($secret)||strlen($secret)!==SODIUM_CRYPTO_SIGN_SECRETKEYBYTES)throw new ApiFailure('keys','Die Verbindungsschlüssel sind nicht lesbar.',403);
        $apiKey??=(string)(Secrets::get('api')['key']??'');$auth=$apiKey!==''?['Authorization'=>'Bearer '.$apiKey]:[];
        $response=wp_safe_remote_post(Environment::ORIGIN.Protocol::PATH,[
            'timeout'=>15,'redirection'=>0,'sslverify'=>true,'reject_unsafe_urls'=>true,'limit_response_size'=>4194304,
            'headers'=>$auth+['Content-Type'=>'application/json','Accept'=>'application/json','X-Connect-Site'=>$id,'X-Connect-Time'=>$at,'X-Connect-Nonce'=>$nonce,'X-Connect-Signature'=>base64_encode(sodium_crypto_sign_detached($canonical,$secret))],
            'body'=>$body,'data_format'=>'body','user-agent'=>'CloudCRM-Connect/'.Environment::VERSION,
        ]);
        if(is_wp_error($response))throw new ApiFailure('network','CloudCRM ist gerade nicht erreichbar. Die Übertragung wird später erneut versucht.');
        $http=(int)wp_remote_retrieve_response_code($response);$retry=min(3600,max(0,(int)wp_remote_retrieve_header($response,'retry-after')));
        if($http>=300&&$http<400)throw new ApiFailure('redirect_rejected','CloudCRM hat eine unerlaubte Weiterleitung geliefert. Es wurden keine Zugangsdaten weitergeleitet.',(int)$http);
        $raw=wp_remote_retrieve_body($response);
        try{$value=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new ApiFailure('protocol','CloudCRM hat keine gültige Antwort geliefert.',(int)($http>=500?$http:503));}
        if(!is_array($value)||($value['ok']??false)!==true||$http<200||$http>=300){
            $remoteCode = $value['code'] ?? null;
            $code = is_string($remoteCode) && preg_match('/^[a-z_]{1,60}$/D', $remoteCode) ? $remoteCode : 'remote';
            $text = is_string($value['message'] ?? null)
                ? mb_substr(wp_strip_all_tags($value['message'], true), 0, 500)
                : 'Die Übertragung wurde nicht bestätigt.';
            $remoteCorrelation = $value['correlation'] ?? null;
            $correlation = is_string($remoteCorrelation) && preg_match('/^[a-f0-9]{32}$/D', $remoteCorrelation) ? $remoteCorrelation : '';
            $ingress = $action === 'status' && $code === 'protection_unavailable'
                ? self::ingressEvidence($value['ingress_protection'] ?? null, 'observe')
                : null;
            // The message is plain text for JSON or escaped at HTML output. The other fields are transport metadata.
            throw new ApiFailure($code, $text, $http, $retry, $correlation, $ingress); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Keep typed metadata and plain text in the exception.
        }
        if(!is_array($value['data']??null))throw new ApiFailure('protocol','Die CloudCRM-Antwort ist unvollständig.',503);
        return $value['data'];
    }
    public static function connectKey(#[\SensitiveParameter] string $key): array
    {
        if (!preg_match('/^ccw_([a-f0-9]{32})_[a-f0-9]{64}$/D', $key, $match)) {
            throw new \InvalidArgumentException('Bitte einen Website-API-Key aus CloudCRM → Unternehmen → API-Zugriff → CloudCRM Connect verwenden.');
        }
        $website = Protocol::website(home_url('/'));
        $pending = self::pairingMaterial('api_pending');
        if (!$pending || !hash_equals((string) ($pending['key'] ?? ''), $key)) {
            $pending = ['key' => $key, 'request_id' => bin2hex(random_bytes(16))];
        }
        $keys = $pending['keys'] ?? self::pairingMaterial('keys');
        if (empty($keys['public']) || empty($keys['private'])) {
            $keys = Secrets::generateSigningKeys();
        }
        $pending['keys'] = $keys;
        Secrets::set('api_pending', $pending);

        $result = self::request('connect_key', [
            'request_id' => $pending['request_id'],
            'public_key' => $keys['public'],
            'website' => $website,
        ], $pending['request_id'], $keys['private'], $key);
        $id = Protocol::id($result['connection_id'] ?? null);
        if (!hash_equals($match[1], $id) || !in_array($result['status'] ?? '', ['active', 'pending'], true)) {
            throw new ApiFailure('protocol', 'Die Verbindung wurde nicht eindeutig bestätigt.', 503);
        }

        Secrets::set('keys', $keys);
        Secrets::set('api', ['key' => $key]);
        $paired = [
            'id' => $id,
            'origin' => Environment::ORIGIN,
            'website' => $website,
            'status' => $result['status'],
            'modules' => [],
            'auth_mode' => 'api_key',
        ];
        update_option('dwoccrm_connection', $paired, false);
        if (get_option('dwoccrm_connection', []) !== $paired) {
            throw new ConnectionFailure('Die bestätigte Kopplung konnte lokal nicht gespeichert werden. Bitte denselben Website-API-Key erneut eingeben.');
        }
        Secrets::remove('api_pending');
        Secrets::remove('pairing');
        Secrets::remove('rotation');
        delete_transient('dwoccrm_catalog_admin');
        return self::refresh();
    }

    private static function pairingMaterial(string $name): array
    {
        try {
            return Secrets::get($name);
        } catch (ConnectionFailure | \JsonException) {
            // An administrator with a replacement website key can repair unreadable local secrets.
            return [];
        }
    }

    private static function ingressEvidence(mixed $proof, string $expected): ?array
    {
        if (!is_array($proof) || ($proof['scope'] ?? '') !== 'cloudcrm_connect_ingress'
            || ($proof['mode'] ?? '') !== $expected || !is_int($proof['checked_at'] ?? null)
            || $proof['checked_at'] < 1 || $proof['checked_at'] > time() + 60) return null;
        return ['mode'=>$expected, 'checked_at'=>$proof['checked_at']];
    }

    public static function refresh(bool $resolveRotation = true): array
    {
        $connection = get_option('dwoccrm_connection', []);
        try {
            $result = self::call('status', [], $resolveRotation);
            if (($result['connection_id'] ?? '') !== ($connection['id'] ?? '')
                || ($result['website'] ?? '') !== ($connection['website'] ?? '')
                || !in_array($result['status'] ?? '', ['active', 'pending', 'blocked', 'revoked', 'unpaired'], true)
                || !is_array($result['modules'] ?? null)
            ) {
                throw new ApiFailure('protocol', 'CloudCRM hat die gekoppelte Website nicht eindeutig bestätigt.', 503);
            }
        } catch (\Throwable $e) {
            if (!empty($connection['id']) && self::stillCurrent($connection)) {
                $connection['last_attempt'] = time();
                $connection['last_check_error'] = $e instanceof ApiFailure ? $e->reason : ($e instanceof ConnectionFailure ? 'keys' : 'local');
                $connection['last_check_correlation'] = $e instanceof ApiFailure ? $e->correlation : '';
                $proof = $e instanceof ApiFailure ? $e->ingressProtection : null;
                $connection['ingress_current'] = $proof !== null;
                if ($proof) $connection['ingress_evidence'] = $proof;
                if ($e instanceof ConnectionFailure || ($e instanceof ApiFailure && in_array($e->http, [401,403], true))) {
                    $connection['status'] = 'credentials_invalid';
                }
                update_option('dwoccrm_connection', $connection, false);
            }
            throw $e;
        }

        if (!self::stillCurrent($connection)) {
            throw new ApiFailure('connection_changed', 'Die Verbindung wurde während der Prüfung geändert. Bitte erneut prüfen.', 409);
        }
        $connection['last_attempt'] = $connection['last_checked'] = time();
        $connection['last_check_error'] = $connection['last_check_correlation'] = '';
        $connection['company'] = is_array($result['company'] ?? null) ? $result['company'] : [];
        $connection['status'] = $result['status'];
        $connection['modules'] = array_values(array_intersect(['contact','catalog','quote','shop'], $result['modules']));
        $connection['merchant'] = is_array($result['merchant'] ?? null) ? $result['merchant'] : [];
        $proof = self::ingressEvidence($result['ingress_protection'] ?? null, 'enforce');
        $connection['ingress_current'] = $proof !== null;
        if ($proof) $connection['ingress_evidence'] = $proof;
        unset($connection['protection']);
        update_option('dwoccrm_connection', $connection, false);
        return $connection;
    }

    private static function stillCurrent(array $before): bool
    {
        // Re-read the non-autoloaded option after HTTP so a disconnect or replacement during I/O wins.
        wp_cache_delete('dwoccrm_connection', 'options');
        wp_cache_delete('notoptions', 'options');
        return get_option('dwoccrm_connection', []) === $before;
    }
    public static function rotate(): void
    {
        $connection=get_option('dwoccrm_connection',[]);
        if(!Environment::ownsConnection($connection))throw new ApiFailure('environment_changed','Bitte einen Website-API-Key für diese CloudCRM-Umgebung einrichten.',403);
        $pending=Secrets::get('rotation');$keys=Secrets::keys();
        if(!$pending){$pair=sodium_crypto_sign_keypair();$pending=['private'=>base64_encode(sodium_crypto_sign_secretkey($pair)),'public'=>base64_encode(sodium_crypto_sign_publickey($pair))];Secrets::set('rotation',$pending);}
        // Keep pending material before requesting a change: a timeout cannot lose the new private key.
        $result=self::request('rotate',['public_key'=>$pending['public']],Protocol::id($connection['id']??null),$keys['private']);
        if(($result['public_key']??'')!==$pending['public'])throw new ApiFailure('rotation','Der Schlüsselwechsel wurde nicht bestätigt.',503);
        Secrets::set('keys',$pending);Secrets::remove('rotation');
    }
}
