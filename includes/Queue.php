<?php
declare(strict_types=1);
namespace Dwoberland\CloudCRMConnect\WordPress;
use Dwoberland\CloudCRMConnect\Protocol;
if(!defined('ABSPATH'))exit;
final class Queue
{
    public static function table(): string{global $wpdb;return $wpdb->prefix.'dwoccrm_connect_queue';}
    public static function install(): void
    {
        global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$collate=$wpdb->get_charset_collate();$table=self::table();
        dbDelta("CREATE TABLE $table (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            operation_id char(32) NOT NULL,
            kind varchar(20) NOT NULL,
            connection_id char(32) NOT NULL,
            payload_hash char(64) NOT NULL,
            payload longtext NOT NULL,
            status varchar(24) NOT NULL DEFAULT 'pending',
            attempts int NOT NULL DEFAULT 0,
            due_at bigint NOT NULL,
            locked_until bigint NOT NULL DEFAULT 0,
            lock_token char(32) NOT NULL DEFAULT '',
            result longtext NOT NULL,
            error_code varchar(60) NOT NULL DEFAULT '',
            correlation char(32) NOT NULL DEFAULT '',
            created_at bigint NOT NULL,
            updated_at bigint NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY operation_id (operation_id),
            KEY due (status,due_at)
        ) $collate;");
    }
    public static function submit(string $kind,array $input,?string $connectionId=null,?Guest $guest=null): array
    {
        if(!in_array($kind,['contact','quote_request','order'],true))throw new \InvalidArgumentException('Ungültiger Vorgang.');
        global $wpdb;
        $op = Protocol::id($input['operation_id'] ?? null);
        $json = Protocol::json($input);
        $hash = hash('sha256', $json);
        $table = self::table();
        $old = null;
        $now = time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Begin the transaction that coordinates the session revision and queue row.
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new ApiFailure('storage', 'Der Vorgang konnte nicht sicher gespeichert werden.', 503);
        }
        try {
            $guest?->assertCurrent();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the current operation inside the submission transaction.
            $old = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE operation_id=%s", $table, $op), ARRAY_A);
            if (!$old) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Use the unique operation ID to reject duplicate inserts atomically.
                $ok = $wpdb->insert($table, ['operation_id'=>$op,'kind'=>$kind,
                    'connection_id'=>$connectionId??(get_option('dwoccrm_connection',[])['id']??''),
                    'payload_hash'=>$hash,'payload'=>$json,'status'=>'pending','due_at'=>$now,
                    'result'=>'{}','created_at'=>$now,'updated_at'=>$now]);
                if ($ok === false) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the concurrent insert under a row lock to check idempotency.
                    $old = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE operation_id=%s FOR UPDATE", $table, $op), ARRAY_A);
                    if (!$old) throw new ApiFailure('storage', 'Der Vorgang konnte nicht sicher gespeichert werden.', 503);
                }
            }
            if ($old && ($old['kind']!==$kind || !hash_equals($old['payload_hash'], $hash))) {
                throw new ApiFailure('operation_conflict', 'Diese Vorgangskennung wurde bereits mit anderen Angaben verwendet.', 409);
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirm the queued operation and session check in the same transaction.
            if ($wpdb->query('COMMIT') === false) throw new ApiFailure('storage', 'Die Speicherung konnte nicht bestätigt werden.', 503);
        } catch (\Throwable $error) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Abort the submission transaction after a failure.
            $wpdb->query('ROLLBACK');
            throw $error;
        }
        if ($old) return self::publicStatus($old);
        self::one($op);
        return self::status($op);
    }
    public static function status(string $op,?string $connectionId=null,?string $kind=null): array
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the latest delivery status before checking the caller’s connection.
        global $wpdb;$t=self::table();$row=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE operation_id=%s",$t,Protocol::id($op)),ARRAY_A);if(!$row||($connectionId!==null&&$row['connection_id']!==$connectionId)||($kind!==null&&$row['kind']!==$kind))throw new ApiFailure('not_found','Vorgang nicht gefunden.',404);return self::publicStatus($row);
    }
    private static function publicStatus(array $row): array
    {
        $result=json_decode($row['result'],true);return ['operation_id'=>$row['operation_id'],'status'=>$row['status'],'reference'=>is_array($result)?($result['reference']??''):'','message'=>$row['status']==='processed'?(is_array($result)?($result['message']??'In CloudCRM verarbeitet.'):'In CloudCRM verarbeitet.'):match($row['status']){'failed'=>'Die Übertragung wurde nicht bestätigt. Bitte kontaktieren Sie den Anbieter mit Ihrer Vorgangskennung.','needs_confirmation'=>'Bitte den aktuellen Bestellstand erneut prüfen und bestätigen. Es wurde keine neue Bestellung übertragen.',default=>'Lokal angenommen. Die Übertragung an CloudCRM ist noch ausstehend.'}];
    }
    public static function work(): void
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update expired claims and select work using the database clock state.
        global $wpdb;$t=self::table();$now=time();$wpdb->query($wpdb->prepare("UPDATE %i SET status='failed',error_code='attempts_exhausted',locked_until=0 WHERE status='sending' AND locked_until<%d AND attempts>=8",$t,$now));$rows=$wpdb->get_col($wpdb->prepare("SELECT operation_id FROM %i WHERE status IN ('pending','retry','sending') AND due_at<=%d AND locked_until<%d ORDER BY due_at,id LIMIT 5",$t,$now,$now));foreach($rows as$op)self::one($op);
        // Personal contents are no longer needed locally after confirmed processing. Keep only the receipt and hashes.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove retained payloads after confirmed processing.
        $wpdb->query($wpdb->prepare("UPDATE %i SET payload='' WHERE status='processed' AND updated_at<%d AND payload<>''",$t,$now-86400));
        // Failed submissions expire locally after 30 days; no late automatic sending.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Expire old payloads only after their worker lease has ended.
        $wpdb->query($wpdb->prepare("UPDATE %i SET payload='',status='failed',error_code='retention_expired',locked_until=0 WHERE status<>'processed' AND created_at<%d AND locked_until<%d AND payload<>''",$t,$now-30*86400,$now));
    }
    public static function one(string $op): void
    {
        $connection=get_option('dwoccrm_connection',[]);
        if(!empty($connection['id'])&&!Environment::ownsConnection($connection))return;
        global $wpdb;$t=self::table();$token=bin2hex(random_bytes(16));$now=time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Claim an eligible operation atomically before transferring it.
        $claimed=$wpdb->query($wpdb->prepare("UPDATE %i SET status='sending',lock_token=%s,locked_until=%d,attempts=attempts+1,updated_at=%d WHERE operation_id=%s AND status IN ('pending','retry','sending') AND due_at<=%d AND locked_until<%d AND attempts<8",$t,$token,$now+120,$now,$op,$now,$now));
        if($claimed!==1)return;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the payload for this exact worker claim.
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE operation_id=%s AND lock_token=%s",$t,$op,$token),ARRAY_A);
        try{
            if(($row['connection_id']??'')!==(get_option('dwoccrm_connection',[])['id']??null))throw new ApiFailure('connection_changed','Dieser Vorgang gehört zur ursprünglichen Websiteverbindung. Bitte nicht an eine neue Firma übertragen.',403);
            $payload=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);$result=Transport::call($row['kind'],$payload);
            if(($result['status']??'')!=='processed')throw new ApiFailure('protocol','Der Verarbeitungsausgang ist noch nicht bestätigt.',503);
            $result=array_intersect_key($result,array_flip(['status','reference','message']));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Store the receipt and erase the payload only for the current claim.
            $wpdb->query($wpdb->prepare("UPDATE %i SET status='processed',result=%s,payload='',error_code='',correlation='',locked_until=0,updated_at=%d WHERE operation_id=%s AND lock_token=%s",$t,Protocol::json($result),time(),$op,$token));
        }catch(\Throwable $e){
            $error=$e instanceof ApiFailure?$e:new ApiFailure('local','Die Übertragung konnte nicht abgeschlossen werden.',503);
            $attempt=(int)$row['attempts'];$retry=$error->retryable()&&$attempt<8;$status=$retry?'retry':(in_array($error->reason,['price_changed','quote_expired','quote_invalid'],true)?'needs_confirmation':'failed');$delay=max($error->retryAfter,min(3600,30*(2**min($attempt-1,7))))+random_int(0,15);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update retry state only for the current worker claim.
            $wpdb->query($wpdb->prepare("UPDATE %i SET status=%s,due_at=%d,error_code=%s,correlation=%s,locked_until=0,updated_at=%d WHERE operation_id=%s AND lock_token=%s",$t,$status,time()+$delay,$error->reason,$error->correlation,time(),$op,$token));
        }
    }
    public static function retry(int $id): void
    {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Requeue only the eligible current row in a single statement.
        global $wpdb;$t=self::table();$changed=$wpdb->query($wpdb->prepare("UPDATE %i SET status='pending',attempts=0,due_at=%d,locked_until=0,updated_at=%d WHERE id=%d AND status IN ('retry','failed') AND error_code<>'privacy_erased' AND payload<>'' AND locked_until<%d",$t,time(),time(),$id,time()));if($changed!==1)throw new \InvalidArgumentException('Dieser Vorgang kann nicht erneut übertragen werden. Bitte den aktuellen Status prüfen.');
    }
}
