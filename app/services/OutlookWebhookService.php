<?php
/** Microsoft Graph notification trigger. All email processing remains in OutlookAutoSyncService. */
require_once __DIR__ . '/OutlookMailboxService.php';
final class OutlookWebhookService {
    private PDO $db;
    private const RESOURCE = "me/mailFolders('Inbox')/messages";
    public function __construct() { $this->db = Database::getConnection(); }
    public static function endpoint(): string { return BASE_URL . '/outlook/webhook.php'; }
    public static function supported(): bool {
        if (!OUTLOOK_WEBHOOK_ENABLED) return false;
        $host = strtolower((string)parse_url(BASE_URL, PHP_URL_HOST));
        return parse_url(BASE_URL, PHP_URL_SCHEME) === 'https' && $host !== '' && $host !== 'localhost'
            && !filter_var($host, FILTER_VALIDATE_IP) && !str_ends_with($host, '.local') && !str_ends_with($host, '.test');
    }
    private function state(): ?array {
        $q=$this->db->prepare('SELECT * FROM outlook_webhook_state WHERE connection_id=1 AND notification_url=?');
        $q->execute([self::endpoint()]); return $q->fetch() ?: null;
    }
    public function status(): array {
        if (!self::supported()) return ['mode'=>'polling'];
        try {
            $s=$this->state();
            return ['mode'=> $s && $s['subscription_id'] && strtotime($s['expires_at_utc'].' UTC')>time() ? 'webhook' : 'polling',
                'expires_at'=>$s['expires_at_utc']??null, 'last_notification'=>$s['last_notification_at']??null,
                'pending'=>$s && (int)$s['pending_generation']>(int)$s['processed_generation']];
        } catch (Throwable $e) { return ['mode'=>'polling']; }
    }
    /** Called under the existing mailbox advisory lock. Remote failures never block polling. */
    public function maintain(OutlookMailboxService $mailbox): void {
        if (!self::supported()) return;
        $s=$this->state();
        if (!$s) {
            // A copied database can contain a different environment's subscription. Never use it here.
            $q=$this->db->prepare('INSERT INTO outlook_webhook_state (connection_id, notification_url, client_state) VALUES (1,?,?) ON DUPLICATE KEY UPDATE subscription_id=NULL, expires_at_utc=NULL, client_state=VALUES(client_state), notification_url=VALUES(notification_url), next_attempt_at=NULL, renew_required=0, last_notification_at=NULL, pending_generation=0, processed_generation=0');
            $q->execute([self::endpoint(),bin2hex(random_bytes(32))]);
            $s=$this->state();
        }
        if (!$s) throw new RuntimeException('Outlook webhook state could not be initialized.');
        if ($s['subscription_id'] && empty($s['renew_required']) && strtotime($s['expires_at_utc'].' UTC') > time()+86400) return;
        if ($s['next_attempt_at'] && strtotime($s['next_attempt_at'].' UTC')>time()) return;
        // Avoid repeated subscription API failures on every browser poll.
        $this->db->exec('UPDATE outlook_webhook_state SET next_attempt_at=UTC_TIMESTAMP()+INTERVAL 5 MINUTE WHERE connection_id=1');
        $expiry=gmdate('Y-m-d\TH:i:s\Z',time()+6*86400);
        if ($s['subscription_id'] && strtotime($s['expires_at_utc'].' UTC')>time()) {
            try {
                $result=$mailbox->subscriptionRequest('PATCH', (string)$s['subscription_id'], ['expirationDateTime'=>$expiry]);
                $this->saveSubscription($result); return;
            } catch (OutlookGraphHttpException $e) {
                if ($e->httpStatus!==404 && $e->httpStatus!==410) throw $e;
            }
        }
        $payload=['changeType'=>'created','notificationUrl'=>self::endpoint(),'lifecycleNotificationUrl'=>self::endpoint(),
            'resource'=>self::RESOURCE,'expirationDateTime'=>$expiry,'clientState'=>$s['client_state']];
        try { $result=$mailbox->subscriptionRequest('POST',null,$payload); }
        catch (OutlookGraphHttpException $e) {
            if ($e->httpStatus!==409) throw $e;
            // Recover an orphan created by this app at this exact URL (e.g. lost DB response).
            // Never remove subscriptions belonging to another URL or resource.
            $list=$mailbox->subscriptionRequest('GET');
            $found=false;
            foreach ($list['value']??[] as $sub) {
                if (is_array($sub) && ($sub['notificationUrl']??'')===self::endpoint()
                    && strtolower((string)($sub['resource']??''))===strtolower(self::RESOURCE)
                    && ($sub['changeType']??'')==='created' && !empty($sub['id'])) {
                    $mailbox->subscriptionRequest('DELETE',(string)$sub['id']); $found=true;
                }
            }
            if (!$found) throw $e;
            $result=$mailbox->subscriptionRequest('POST',null,$payload);
        }
        $this->saveSubscription($result);
    }
    private function saveSubscription(array $result): void {
        $id=$result['id']??null; $expiry=strtotime((string)($result['expirationDateTime']??''));
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9-]{1,100}$/D',$id) || !$expiry || $expiry<=time())
            throw new RuntimeException('Microsoft returned an invalid Outlook subscription response.');
        $q=$this->db->prepare('UPDATE outlook_webhook_state SET subscription_id=?,expires_at_utc=?,next_attempt_at=NULL,renew_required=0 WHERE connection_id=1 AND notification_url=?');
        $q->execute([$id,gmdate('Y-m-d H:i:s',$expiry),self::endpoint()]);
    }
    /** Validate the subscription and unpredictable clientState, then durably record a wake-up.
     * Never trust notification resource paths or download data supplied by the caller. */
    public function accept(array $notifications): bool {
        if (!self::supported()) return false;
        $s=$this->state(); if (!$s || !$s['subscription_id']) return false;
        $valid=false; $renew=false; $removed=false;
        foreach ($notifications as $n) {
            if (!is_array($n) || !is_string($n['clientState']??null) || !is_string($n['subscriptionId']??null)
                || !hash_equals((string)$s['client_state'],$n['clientState']) || !hash_equals((string)$s['subscription_id'],$n['subscriptionId'])) continue;
            $l=$n['lifecycleEvent']??null;
            if (($n['changeType']??null)!=='created' && !in_array($l,['missed','reauthorizationRequired','subscriptionRemoved'],true)) continue;
            $valid=true; $renew=$renew||$l==='reauthorizationRequired'; $removed=$removed||$l==='subscriptionRemoved';
        }
        if (!$valid) return false;
        // Conditional update prevents a late event from affecting a replacement subscription.
        $q=$this->db->prepare('UPDATE outlook_webhook_state SET pending_generation=pending_generation+1,last_notification_at=UTC_TIMESTAMP(),
            next_attempt_at=CASE WHEN ?=1 THEN NULL ELSE next_attempt_at END,
            renew_required=CASE WHEN ?=1 THEN 1 ELSE renew_required END,
            subscription_id=CASE WHEN ?=1 THEN NULL ELSE subscription_id END
            WHERE connection_id=1 AND notification_url=? AND subscription_id=? AND client_state=?');
        $q->execute([($renew||$removed)?1:0,$renew?1:0,$removed?1:0,self::endpoint(),$s['subscription_id'],$s['client_state']]);
        return $q->rowCount()===1;
    }
    public function generation(bool $strict=false): ?array {
        if (!self::supported()) return null;
        try { $s=$this->state(); return $s ? ['secret'=>$s['client_state'],'pending'=>(int)$s['pending_generation'],'processed'=>(int)$s['processed_generation']] : null; }
        catch (Throwable $e) { if ($strict) throw $e; return null; }
    }
    public function markProcessed(array $generation): void {
        $q=$this->db->prepare('UPDATE outlook_webhook_state SET processed_generation=GREATEST(processed_generation,?) WHERE connection_id=1 AND notification_url=? AND client_state=?');
        $q->execute([$generation['pending'],self::endpoint(),$generation['secret']]);
    }
    public function remove(OutlookMailboxService $mailbox): void {
        if (!self::supported()) return;
        $s=$this->state();
        if ($s && $s['subscription_id']) $mailbox->subscriptionRequest('DELETE',(string)$s['subscription_id']);
    }
}
