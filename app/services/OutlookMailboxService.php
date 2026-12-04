<?php
require_once __DIR__ . '/TechnicalHealthService.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';

final class OutlookGraphHttpException extends RuntimeException {
    public function __construct(public readonly int $httpStatus, string $message) { parent::__construct($message); }
}
final class OutlookMailboxService {
    private const OAUTH = 'https://login.microsoftonline.com/consumers/oauth2/v2.0/';
    private const GRAPH = 'https://graph.microsoft.com/v1.0/';
    private PDO $db;
    public function __construct() { $this->db = Database::getConnection(); }
    public static function callback(): string { return BASE_URL . '/outlook/callback.php'; }
    private static function settings(string $key): string {
        $v = getenv($key);
        if ($v !== false && $v !== '') return trim($v);
        $vars = loadLocalEnv(__DIR__ . '/../../.env');
        return trim($vars[$key] ?? '');
    }
    private static function config(): array {
        $id=self::settings('OUTLOOK_CLIENT_ID'); $secret=self::settings('OUTLOOK_CLIENT_SECRET');
        $key=self::settings('OUTLOOK_ENCRYPTION_KEY');
        if ($id==='' || $secret==='' || !preg_match('/^[a-f0-9]{64}$/i',$key)) throw new RuntimeException('Outlook client ID, secret or 64-character encryption key is missing.');
        if (!preg_match('~^https://|^http://(?:localhost|127\.0\.0\.1)(?:[:/]|$)~i',self::callback())) throw new RuntimeException('Outlook callback must use HTTPS outside localhost.');
        if (!extension_loaded('curl') || !extension_loaded('openssl')) throw new RuntimeException('PHP cURL and OpenSSL extensions are required.');
        return [$id,$secret,hex2bin($key)];
    }
    private static function encrypt(string $v): string {
        $key=self::config()[2]; $iv=random_bytes(12); $tag='';
        $ct=openssl_encrypt($v,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag);
        if ($ct===false) throw new RuntimeException('Unable to encrypt credentials.');
        return base64_encode($iv.$tag.$ct);
    }
    private static function decrypt(string $v): string {
        $raw=base64_decode($v,true);
        if ($raw===false || strlen($raw)<28) throw new RuntimeException('Stored Outlook credentials are invalid.');
        $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',self::config()[2],OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));
        if ($plain===false) throw new RuntimeException('Stored Outlook credentials cannot be decrypted.');
        return $plain;
    }
    private static function request(string $url, ?array $form=null, ?string $bearer=null): array {
        $isGraph=str_starts_with($url,self::GRAPH);
        if (!($isGraph || str_starts_with($url,self::OAUTH))) throw new RuntimeException('Blocked external service URL.');
        $ch=curl_init($url);
        $headers=['Accept: application/json'];
        if ($form!==null) $headers[]='Content-Type: application/x-www-form-urlencoded';
        if ($bearer!==null) $headers[]='Authorization: Bearer '.$bearer;
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>35,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>$headers,CURLOPT_ENCODING=>'']);
        if($form!==null) curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($form)]);
        $body=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); $error=curl_error($ch); curl_close($ch);
        if ($body===false) throw new RuntimeException('Unable to contact Microsoft over HTTPS: '.$error);
        $data=json_decode($body,true);
        if ($status<200 || $status>=300) {
            $code=is_array($data)?(string)($data['error']['code']??$data['error']??'') : '';
            if ($status===401 || $status===403 || str_contains(strtolower($code),'invalid_grant')) throw new RuntimeException('Microsoft authorization expired or was revoked. Reconnect Outlook.');
            throw new RuntimeException('Microsoft Graph request failed (HTTP '.$status.').');
        }
        if(!is_array($data)) throw new RuntimeException('Microsoft returned invalid JSON.');
        return $data;
    }
    private static function token(array $form): array {
        [$id,$secret]=self::config();
        return self::request(self::OAUTH.'token',array_merge(['client_id'=>$id,'client_secret'=>$secret],$form));
    }
    public function connection(): ?array {
        $row=$this->db->query('SELECT id, account_id, email, expires_at, connected_at, last_sync_at, last_error FROM outlook_connection WHERE id=1')->fetch();
        return $row?:null;
    }
    public function begin(): never {
        [$id]=self::config();
        $state=bin2hex(random_bytes(32)); $verifier=rtrim(strtr(base64_encode(random_bytes(48)),'+/','-_'),'=');
        $_SESSION['outlook_oauth']=['state'=>$state,'verifier'=>$verifier,'uid'=>(int)($_SESSION['user']['id']??0),'at'=>time()];
        $params=['client_id'=>$id,'response_type'=>'code','redirect_uri'=>self::callback(),'response_mode'=>'query','scope'=>'offline_access Mail.Read Mail.Send User.Read','state'=>$state,'code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'='),'code_challenge_method'=>'S256','prompt'=>'select_account'];
        header('Location: '.self::OAUTH.'authorize?'.http_build_query($params)); exit;
    }
    public function finish(string $code,string $state): void {
        $pending=$_SESSION['outlook_oauth']??null; unset($_SESSION['outlook_oauth']);
        if (!is_array($pending) || time()-($pending['at']??0)>600 || ($pending['uid']??0)!==(int)($_SESSION['user']['id']??0) || !hash_equals((string)($pending['state']??''),$state)) throw new RuntimeException('Outlook authorization session was invalid or expired.');
        if ($code==='') throw new RuntimeException('Microsoft did not return an authorization code.');
        $tokens=self::token(['grant_type'=>'authorization_code','code'=>$code,'redirect_uri'=>self::callback(),'code_verifier'=>$pending['verifier']]);
        if (empty($tokens['access_token']) || empty($tokens['refresh_token'])) throw new RuntimeException('Microsoft did not provide mailbox access and refresh tokens.');
        $me=self::request(self::GRAPH.'me?$select=id,mail,userPrincipalName',null,$tokens['access_token']);
        $accountId=(string)($me['id']??''); $email=strtolower((string)($me['mail']??$me['userPrincipalName']??''));
        if($accountId===''||$email==='') throw new RuntimeException('Unable to identify Outlook mailbox.');
        $existing=$this->connection();
        if ($existing && $existing['account_id'] !== $accountId) $this->disconnect(); // Never combine mailboxes.
        $sql='INSERT INTO outlook_connection (id,account_id,email,access_token,refresh_token,expires_at,connected_at,last_error) VALUES (1,?,?,?,?,?,NOW(),NULL) ON DUPLICATE KEY UPDATE account_id=VALUES(account_id),email=VALUES(email),access_token=VALUES(access_token),refresh_token=VALUES(refresh_token),expires_at=VALUES(expires_at),connected_at=NOW(),last_error=NULL';
        $this->db->prepare($sql)->execute([$accountId,$email,self::encrypt($tokens['access_token']),self::encrypt($tokens['refresh_token']),date('Y-m-d H:i:s',time()+max(60,(int)($tokens['expires_in']??3600))-90)]);
    }
    private function accessToken(): string {
        $row=$this->db->query('SELECT access_token,refresh_token,expires_at FROM outlook_connection WHERE id=1')->fetch();
        if(!$row) throw new RuntimeException('Connect Outlook before synchronizing.');
        if(strtotime($row['expires_at'])>time()+60) return self::decrypt($row['access_token']);
        $tokens=self::token(['grant_type'=>'refresh_token','refresh_token'=>self::decrypt($row['refresh_token']),'scope'=>'offline_access Mail.Read Mail.Send User.Read']);
        if(empty($tokens['access_token'])) throw new RuntimeException('Unable to refresh Outlook authorization. Reconnect.');
        $sql='UPDATE outlook_connection SET access_token=?,refresh_token=?,expires_at=?,last_error=NULL WHERE id=1';
        $this->db->prepare($sql)->execute([self::encrypt($tokens['access_token']),self::encrypt($tokens['refresh_token']??self::decrypt($row['refresh_token'])),date('Y-m-d H:i:s',time()+max(60,(int)($tokens['expires_in']??3600))-90)]);
        return $tokens['access_token'];
    }
    /** Send an HR-authorized message directly. A 202 response means Graph accepted the request,
     * not that recipient delivery has been independently confirmed. */
    public function sendAuthorizedMessage(string $email,string $subject,string $body): void {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || trim($subject)==='' || trim($body)==='') {
            throw new RuntimeException('Recipient, subject or message is invalid.');
        }
        $this->graphJson('POST','me/sendMail',[
            'message'=>[
                'subject'=>$subject,
                'body'=>['contentType'=>'Text','content'=>$body],
                'toRecipients'=>[['emailAddress'=>['address'=>$email]]]
            ],
            'saveToSentItems'=>true
        ],$this->accessToken());
    }
    private function graphJson(string $method,string $path,?array $body,string $token): array {
        $url=self::GRAPH.$path;
        $ch=curl_init($url);
        $headers=['Authorization: Bearer '.$token,'Accept: application/json','Content-Type: application/json'];
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>40,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CUSTOMREQUEST=>$method]);
        if($body!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($body,JSON_THROW_ON_ERROR));
        $raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$err=curl_error($ch);curl_close($ch);
        if($raw===false)throw new RuntimeException('Microsoft request outcome uncertain: '.$err);
        if ($status<200 || $status>=300) {
            $errorData=json_decode((string)$raw,true);
            $graphCode=is_array($errorData)?(string)($errorData['error']['code']??''):'';
            $graphMessage=is_array($errorData)?(string)($errorData['error']['message']??''):'';
            // Avoid exposing raw response content, tokens or user-controlled HTML.
            $description=trim(preg_replace('/[\x00-\x1F\x7F]+/',' ',strip_tags($graphMessage)));
            throw new OutlookGraphHttpException($status,'Microsoft Graph HTTP '.$status
                .($graphCode!==''?' ('.substr($graphCode,0,90).')':'')
                .($description!==''?': '.substr($description,0,320):'. Check Outlook connection and permissions.'));
        }
        if($raw==='')return [];
        $result=json_decode($raw,true);
        if(!is_array($result))throw new RuntimeException('Unexpected Microsoft response; check mailbox before retrying.');
        return $result;
    }
    /** Only fixed Graph subscription paths are allowed, using the existing encrypted mailbox authorization. */
    public function subscriptionRequest(string $method, ?string $id=null, ?array $body=null): array {
        if (!in_array($method,['GET','POST','PATCH','DELETE'],true) || (($method==='PATCH'||$method==='DELETE') && $id===null)
            || ($id!==null && !preg_match('/^[a-zA-Z0-9-]{1,100}$/D',$id))) throw new InvalidArgumentException('Invalid Outlook subscription operation.');
        return $this->graphJson($method,'subscriptions'.($id===null?'':'/'.rawurlencode($id)),$body,$this->accessToken());
    }
    public function disconnect(): void {
        // Local disconnect; provider consent may still be granted. Delete synchronized copies as well.
        $lock=$this->db->query("SELECT GET_LOCK('fhs_outlook_sync', 5)")->fetchColumn();
        if ((int)$lock!==1) throw new RuntimeException('Outlook synchronization is currently running. Retry disconnect shortly.');
        try {
            require_once __DIR__.'/OutlookWebhookService.php';
            try { (new OutlookWebhookService())->remove($this); }
            catch (Throwable $ignored) { /* Local disconnect invalidates all future notifications via FK cascade. */ }
            $this->db->exec('DELETE FROM outlook_connection WHERE id=1');
        } finally { $this->db->query("SELECT RELEASE_LOCK('fhs_outlook_sync')"); }
    }
    public function messages(): array {
        return $this->db->query('SELECT id,sender,subject,received_at,has_attachments,created_at FROM outlook_messages ORDER BY received_at DESC LIMIT 60')->fetchAll();
    }
    public function message(int $id): ?array {
        $q=$this->db->prepare('SELECT * FROM outlook_messages WHERE id=?'); $q->execute([$id]); return $q->fetch()?:null;
    }
    public function attachments(int $id): array {
        $q=$this->db->prepare('SELECT id,filename,mime_type,bytes,stored,status FROM outlook_attachments WHERE message_id=? ORDER BY id'); $q->execute([$id]); return $q->fetchAll();
    }
    public function download(int $messageId,int $attachmentId): ?array {
        $q=$this->db->prepare('SELECT a.* FROM outlook_attachments a WHERE a.id=? AND a.message_id=? AND a.stored=1'); $q->execute([$attachmentId,$messageId]); return $q->fetch()?:null;
    }
    /** The initial checkpoint is persisted before fetching so an interrupted first run
     * resumes with the same cutoff instead of skipping an older batch. Stored timestamps
     * from Microsoft Graph are UTC; this checkpoint must also remain UTC. */
    private function syncCheckpoint(): string {
        $q = $this->db->query('SELECT sync_anchor_utc FROM outlook_connection WHERE id=1');
        $anchor = $q->fetchColumn();
        if ($anchor === false) throw new RuntimeException('Connect Outlook before synchronizing.');
        if (is_string($anchor) && $anchor !== '') return $anchor;

        $latest = $this->db->query('SELECT MAX(received_at) FROM outlook_messages WHERE connection_id=1')->fetchColumn();
        $initial = is_string($latest) && $latest !== ''
            ? strtotime($latest . ' UTC') - 86400
            : time() - 30 * 86400;
        // A future-dated message must not prevent newer messages from being collected.
        $initial = min($initial, time() - 600);
        $anchor = gmdate('Y-m-d H:i:s', $initial);
        $this->db->prepare('UPDATE outlook_connection SET sync_anchor_utc=? WHERE id=1 AND sync_anchor_utc IS NULL')->execute([$anchor]);
        return $anchor;
    }

    /** Keep Graph attachment caching reusable for new messages and interrupted runs. */
    private function cacheAttachments(int $messageId, string $graphId, string $token, array &$summary): void {
        $url = self::GRAPH . 'me/messages/' . rawurlencode($graphId) . '/attachments?$top=50';
        $pages = 0;
        do {
            $payload = self::request($url, null, $token);
            foreach (($payload['value'] ?? []) as $a) {
                if (!is_array($a) || empty($a['id'])) continue;
                $size = (int)($a['size'] ?? 0);
                $file = is_string($a['contentBytes'] ?? null) ? base64_decode($a['contentBytes'], true) : false;
                $stored = ($a['@odata.type'] ?? '') === '#microsoft.graph.fileAttachment'
                    && $size <= 2097152 && $size >= 0 && $file !== false && strlen($file) <= 2097152;
                $q = $this->db->prepare('INSERT IGNORE INTO outlook_attachments (message_id,graph_id,filename,mime_type,bytes,stored,status,content) VALUES (?,?,?,?,?,?,?,?)');
                $q->execute([$messageId, (string)$a['id'], substr(basename(str_replace('\\', '/', (string)($a['name'] ?? 'attachment'))), 0, 250), substr((string)($a['contentType'] ?? 'application/octet-stream'), 0, 150), $size, $stored ? 1 : 0, $stored ? 'stored' : 'not_cached', $stored ? $file : null]);
                if ($q->rowCount() > 0) $stored ? $summary['attachments']++ : $summary['skipped']++;
            }
            $url = (string)($payload['@odata.nextLink'] ?? '');
            if ($url !== '' && ++$pages >= 10) throw new RuntimeException('Outlook attachment paging limit reached; retry the sync.');
        } while ($url !== '');
    }

    /** Import only the mail newer than the last completely examined checkpoint, while
     * following Graph's opaque paging URLs. Old mail remains in the database unchanged. */
    public function sync(): array {
        $runStartedUtc = gmdate('Y-m-d H:i:s');
        $summary = ['new'=>0,'existing'=>0,'attachments'=>0,'skipped'=>0,'pages'=>0,'new_message_ids'=>[]];
        try {
            $token = $this->accessToken();
            $anchor = strtotime($this->syncCheckpoint() . ' UTC') - 600; // Overlap for late arrivals.
            $url = self::GRAPH . 'me/mailFolders/inbox/messages?' . http_build_query([
                '$top'=>50, '$orderby'=>'receivedDateTime desc',
                '$select'=>'id,internetMessageId,subject,from,receivedDateTime,body,bodyPreview,hasAttachments'
            ]);
            $reachedCheckpoint = false;
            do {
                $payload = self::request($url, null, $token);
                $summary['pages']++;
                foreach (($payload['value'] ?? []) as $item) {
                    if (!is_array($item) || empty($item['id'])) continue;
                    $date = (string)($item['receivedDateTime'] ?? '');
                    $stamp = $date !== '' ? strtotime($date) : false;
                    if ($stamp !== false && $stamp < $anchor) {
                        $reachedCheckpoint = true;
                        break;
                    }
                    $graphId = (string)$item['id'];
                    $q = $this->db->prepare('SELECT id FROM outlook_messages WHERE connection_id=1 AND graph_id=?');
                    $q->execute([$graphId]);
                    if ($q->fetchColumn()) { $summary['existing']++; continue; }
                    $sender = (string)($item['from']['emailAddress']['address'] ?? '');
                    $body = (string)($item['body']['content'] ?? '');
                    $type = (string)($item['body']['contentType'] ?? 'text');
                    // Safely store text; never render remote HTML or tracking pixels.
                    if (strtolower($type) === 'html') {
                        $body = html_entity_decode(strip_tags(preg_replace('~<(script|style)\\b[^>]*>.*?</\\1>~is', '', $body) ?? $body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    }
                    $q = $this->db->prepare('INSERT IGNORE INTO outlook_messages (connection_id,graph_id,internet_message_id,sender,subject,received_at,body_text,has_attachments) VALUES (1,?,?,?,?,?,?,?)');
                    $q->execute([$graphId, substr((string)($item['internetMessageId'] ?? ''), 0, 500), substr($sender, 0, 320), substr((string)($item['subject'] ?? ''), 0, 500), gmdate('Y-m-d H:i:s', $stamp ?: time()), substr($body, 0, 200000), empty($item['hasAttachments']) ? 0 : 1]);
                    if ($q->rowCount() === 0) { $summary['existing']++; continue; }
                    $summary['new']++;
                    $messageId = (int)$this->db->lastInsertId();
                    $summary['new_message_ids'][] = $messageId;
                    if (!empty($item['hasAttachments'])) {
                        try { $this->cacheAttachments($messageId, $graphId, $token, $summary); }
                        catch (Throwable $e) {
                            $summary['skipped']++;
                            $summary['attachment_error'] = true;
                            error_log('Outlook attachment sync error: '.$e->getMessage());
                            TechnicalHealthService::recordEvent('outlook', 'OUTLOOK_ATTACHMENT_FAILED', $e);
                        }
                    }
                }
                $url = $reachedCheckpoint ? '' : (string)($payload['@odata.nextLink'] ?? '');
                // Fail rather than silently advance the checkpoint past unexamined mail.
                if ($url !== '' && $summary['pages'] >= 60) {
                    throw new RuntimeException('Outlook inbox has more than 3,000 messages in the sync window. Sync is incomplete; checkpoint was not advanced.');
                }
            } while ($url !== '');

            // Retry temporary attachment fetch failures from previous sync runs.
            // Deliberately skip messages with existing attachment rows, even if files were
            // too large to cache, to preserve the established 2 MiB safety limit.
            $pending = $this->db->query('SELECT m.id,m.graph_id FROM outlook_messages m WHERE m.connection_id=1 AND m.has_attachments=1 AND NOT EXISTS (SELECT 1 FROM outlook_attachments a WHERE a.message_id=m.id) ORDER BY m.id DESC LIMIT 20')->fetchAll();
            foreach ($pending as $m) {
                try { $this->cacheAttachments((int)$m['id'], (string)$m['graph_id'], $token, $summary); }
                catch (Throwable $e) {
                    $summary['skipped']++;
                    $summary['attachment_error'] = true;
                    error_log('Outlook attachment retry error: '.$e->getMessage());
                    TechnicalHealthService::recordEvent('outlook', 'OUTLOOK_ATTACHMENT_FAILED', $e);
                }
            }
            // Reprocess stored replies too: a previous run could have failed after import.
            require_once __DIR__.'/SchedulingReplyService.php';
            try { $summary['replies'] = (new SchedulingReplyService())->processInbox(); }
            catch (Throwable $replyError) {
                error_log('Scheduling reply processing: '.$replyError->getMessage());
                TechnicalHealthService::recordEvent('outlook', 'OUTLOOK_REPLY_FAILED', $replyError);
                $summary['reply_error'] = true;
            }
            try {
                require_once __DIR__.'/StageRescheduleAutomationService.php';
                $summary['reschedule_replies'] = (new StageRescheduleAutomationService($this->db))->processInbox();
            } catch (Throwable $rescheduleError) {
                error_log('Rescheduling reply processing: '.$rescheduleError->getMessage());
                TechnicalHealthService::recordEvent('outlook', 'OUTLOOK_RESCHEDULE_REPLY_FAILED', $rescheduleError);
                $summary['reschedule_reply_error'] = true;
            }
            try {
                require_once __DIR__.'/DocumentRequestService.php';
                $summary['document_requests'] = (new DocumentRequestService($this->db))->processInbox();
            } catch (Throwable $documentReplyError) {
                error_log('Document request reply processing: '.$documentReplyError->getMessage());
                TechnicalHealthService::recordEvent('outlook','OUTLOOK_DOCUMENT_REPLY_FAILED',$documentReplyError);
                $summary['document_request_error'] = true;
            }
            $this->db->prepare('UPDATE outlook_connection SET sync_anchor_utc=?,last_sync_at=NOW(),last_error=NULL WHERE id=1')->execute([$runStartedUtc]);
            return $summary;
        } catch (Throwable $e) {
            try { $this->db->prepare('UPDATE outlook_connection SET last_error=? WHERE id=1')->execute([substr($e->getMessage(),0,255)]); }
            catch (Throwable $ignored) { /* Preserve the original failure. */ }
            error_log('Outlook inbox sync error: '.$e->getMessage());
            TechnicalHealthService::recordEvent('outlook', 'OUTLOOK_SYNC_FAILED', $e);
            throw $e;
        }
    }
}
