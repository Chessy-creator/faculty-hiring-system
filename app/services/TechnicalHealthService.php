<?php
/**
 * Safe, read-only technical checks and curated operational events.
 * Never exposes environment values, tokens, emails, applicant records or raw PHP logs.
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';

final class TechnicalHealthService
{
    private PDO $db;

    private const EVENT_CODES = [
        'SSO_START_FAILED', 'SSO_CALLBACK_FAILED', 'OUTLOOK_CALLBACK_FAILED',
        'OUTLOOK_SYNC_FAILED', 'OUTLOOK_ATTACHMENT_FAILED',
        'OUTLOOK_REPLY_FAILED', 'OUTLOOK_RESCHEDULE_REPLY_FAILED',
        'OUTLOOK_PAGE_FAILED', 'GEMINI_PROFILE_FAILED', 'GEMINI_PROFILE_INVALID',
        'GEMINI_FALLBACK_USED', 'GEMINI_EXTRACTION_FAILED',
        'INTAKE_ACTION_FAILED', 'INTAKE_PAGE_FAILED', 'QUALIFICATION_EXTRACTION_FAILED',
        'OUTLOOK_WEBHOOK_FAILED', 'OUTLOOK_TRIGGER_FAILED', 'OUTLOOK_DOCUMENT_REPLY_FAILED',
    ];
    private const EVENT_COMPONENTS = ['microsoft_sso', 'outlook', 'gemini', 'intake', 'qualification'];

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    public static function recordEvent(string $component, string $code, Throwable|string|null $detail = null): void
    {
        // Only known components/codes and privacy-filtered diagnostics are persisted.
        if (!in_array($component, self::EVENT_COMPONENTS, true) || !in_array($code, self::EVENT_CODES, true)) {
            return;
        }
        try {
            $db = Database::getConnection();
            $message = self::safeMessage($detail);
            try {
                $stmt = $db->prepare('INSERT INTO technical_events (component, event_code, error_message) VALUES (?, ?, ?)');
                $stmt->execute([$component, $code, $message]);
            } catch (PDOException $e) {
                // During rollout, still record the code if the new column is not present.
                if ($e->getCode()!=='42S22') throw $e;
                $db->prepare('INSERT INTO technical_events (component,event_code) VALUES (?,?)')->execute([$component,$code]);
            }
        } catch (Throwable $ignored) {
            // An unavailable diagnostics table must never break hiring, SSO or integrations.
        }
    }

    /** Preserve useful application-authored diagnostics; never persist raw SQL, API bodies or paths. */
    public static function safeMessage(Throwable|string|null $detail): ?string {
        if ($detail===null) return null;
        if ($detail instanceof PDOException) {
            $state=(string)($detail->errorInfo[0]??$detail->getCode());
            return match (substr($state,0,2)) {
                '23'=>'Database integrity constraint rejected the operation (duplicate or related record).',
                '42'=>'Database query or schema is incompatible. Check the applied migrations.',
                '08'=>'Database connection failed or was interrupted.',
                '40'=>'Database transaction was interrupted or deadlocked. Retry the operation.',
                default=>'Database operation failed. Sensitive query details withheld.'
            };
        }
        $raw=$detail instanceof Throwable ? $detail->getMessage() : $detail;
        // External error bodies may echo applicant names, emails, IDs or credentials. Keep the
        // actual transport/HTTP failure category, not the provider-controlled message tail.
        if (preg_match('/^Microsoft Graph (?:HTTP |request failed \(HTTP )(\d{3})/',$raw,$m)) {
            $http=(int)$m[1];
            if ($http===400 && (stripos($raw,'validation')!==false || stripos($raw,'notificationUrl')!==false)) return 'Microsoft Graph notification URL validation failed. Confirm that the HTTPS webhook is publicly reachable. (HTTP 400)';
            $reason=match($http){400=>'Invalid Microsoft Graph request.',401=>'Mailbox authorization is missing or expired.',403=>'Microsoft Graph denied access or permissions.',404=>'Requested Microsoft Graph resource was not found.',409=>'Microsoft Graph reported a conflicting subscription or resource.',410=>'The Microsoft Graph resource or subscription is no longer available.',429=>'Microsoft Graph rate limit exceeded.',default=>$http>=500?'Microsoft Graph service is unavailable.':'Microsoft Graph rejected the request.'};
            return $reason.' (HTTP '.$http.')';
        }
        if (str_starts_with($raw,'Unable to contact Microsoft over HTTPS:') || str_starts_with($raw,'Microsoft request outcome uncertain:')) {
            if (stripos($raw,'timed out')!==false || stripos($raw,'timeout')!==false) return 'Microsoft HTTPS request timed out.';
            if (stripos($raw,'SSL')!==false || stripos($raw,'certificate')!==false) return 'Microsoft HTTPS certificate or TLS verification failed.';
            if (stripos($raw,'resolve')!==false) return 'Microsoft HTTPS hostname could not be resolved.';
            return 'Microsoft HTTPS connection failed or the request outcome is uncertain.';
        }
        // Reject arbitrary exception strings from non-application code and free-text input.
        if (!is_string($detail) && !($detail instanceof RuntimeException || $detail instanceof InvalidArgumentException)) {
            if (str_starts_with($raw,'File not found for extraction:')) return 'Source file not found for extraction.';
            if (str_starts_with($raw,'Unable to read document for extraction:')) return 'Unable to read source document for extraction.';
            return 'An unexpected '.($detail instanceof TypeError?'type error':'runtime failure').' occurred. Protected server diagnostics may contain additional details.';
        }
        // Only fixed, source-authored strings or constrained numeric status messages are kept.
        // This deliberately rejects applicant-provided names, free text, paths and raw API responses.
        $known = [
            'A bypassed stage cannot be rescheduled.',
            'A document request is being prepared for this applicant. Refresh to check its status.',
            'A document request of this type is already open for this applicant. Review its status first.',
            'A fallback AI model completed the extraction after the primary model was unavailable or unsuitable.',
            'A later completed or cancelled stage cannot be shifted.',
            'A newer invitation exists. Refresh before sending another.',
            'A recruitment activity changed concurrently.',
            'AI rate limit or quota reached (HTTP 429). Retry later or verify the document manually.',
            'AI returned an incomplete or invalid extraction. Retry later or verify manually.',
            'AI service could not be reached. Retry later or verify the document manually.',
            'Academic Head outcome template supports only applicant_name and position.',
            'Activate the Additional Document Request template before sending. Import the document-request migration first.',
            'Already handled; duplicate send blocked.',
            'An HR user and applicant are required.',
            'An active invitation already exists. Review it before issuing another proposal.',
            'An earlier schedule change still needs an applicant reply or notification review. Resolve it before making another change.',
            'An identical follow-up was already prepared. Review outgoing history.',
            'An intake record is required.',
            'An officially registered application cannot be returned to intake reservation.',
            'Another Microsoft identity request is awaiting HR approval for this account. Ask HR to review or reject the old request before trying again.',
            'Applicant email is missing or invalid.',
            'Applicant missing.',
            'Applicant must be officially registered with an active HR-stage application.',
            'Applicant not found.',
            'Attachment file write failed.',
            'Attachment was already imported.',
            'Blocked external service URL.',
            'Cannot copy attachment to official storage.',
            'Cannot create applicant PIS directory.',
            'Cannot create intake folder',
            'Cannot create official document directory.',
            'Cannot identify the original schedule in this invitation. Review its message in Communications before revising.',
            'Choose a different date, time or venue.',
            'Choose a different scheduled time.',
            'Choose a stored source document for this qualification.',
            'Choose exactly one recipient.',
            'Combined qualifications were incomplete.',
            'Combined resume content was incomplete.',
            'Combined resume format not supported.',
            'Combined resume response was unusable.',
            'Combined resume size limit exceeded.',
            'Communication is busy. Try again after checking the outgoing history.',
            'Communication not found.',
            'Configured AI models are temporarily unavailable or rate-limited. Retry later or verify the document manually.',
            'Connect Outlook before synchronizing.',
            'Document exceeds AI processing size limit.',
            'Document requests are available only during active Outlook Intake screening.',
            'Draft not found.',
            'Enter a qualification title.',
            'Enter a reason (maximum 2000 characters).',
            'Enter a valid recruitment date and starting time.',
            'Enter a valid venue.',
            'Enter the HR decision reason first.',
            'Enter the missing requirements or decline reason.',
            'Examination schedule changed concurrently.',
            'Excluded intakes may only receive the activated screening-decline notification template.',
            'Explain what the applicant needs to provide (up to 800 characters).',
            'FHS could not complete Microsoft verification. Check the PHP error log and Microsoft app settings, then try again.',
            'FHS could not verify the account against the database (SSO-DB). Check the PHP error log; no identity link was created.',
            'Finalized or reserved drafts cannot be edited.',
            'Finalized or reserved drafts cannot be edited. Reopen a reservation using the screening decision control.',
            'Gemini returned an unreadable qualification response. Please retry extraction.',
            'Incomplete attachment write',
            'Incomplete qualification data. Refresh before saving.',
            'Intake attachment folder is unavailable.',
            'Intake draft not found.',
            'Intake not found.',
            'Intake record unavailable.',
            'Intake status changed. Refresh and try again.',
            'Invalid Microsoft token issuer.',
            'Invalid Outlook subscription operation.',
            'Invalid action.',
            'Invalid applicant area.',
            'Invalid applicant email.',
            'Invalid automated intake decision.',
            'Invalid birth date.',
            'Invalid category.',
            'Invalid decision.',
            'Invalid document classification.',
            'Invalid email address.',
            'Invalid employment type.',
            'Invalid event key.',
            'Invalid examination rescheduling request.',
            'Invalid identity token.',
            'Invalid invitation request.',
            'Invalid invitation.',
            'Invalid qualification category.',
            'Invalid qualification confirmation action.',
            'Invalid request.',
            'Invalid source document extension.',
            'Invitation cannot be reviewed in its current state.',
            'Invitation is outdated or not in the current monitoring list. Refresh the page.',
            'Itinerary changed since the proposal. Please review before retrying.',
            'Message not found.',
            'Microsoft Graph notification URL validation failed. Confirm that the HTTPS webhook is publicly reachable.',
            'Microsoft SSO configuration is incomplete. Ask the administrator to check the configured client ID, secret and callback URL.',
            'Microsoft SSO requires the PHP cURL extension. Ask the administrator to enable it.',
            'Microsoft account identifier missing.',
            'Microsoft authentication service could not be reached.',
            'Microsoft authorization expired or was revoked. Reconnect Outlook.',
            'Microsoft authorization was cancelled or denied.',
            'Microsoft did not provide mailbox access and refresh tokens.',
            'Microsoft did not return a sign-in code.',
            'Microsoft did not return a valid sign-in response. Start Microsoft sign-in again.',
            'Microsoft did not return an authorization code.',
            'Microsoft did not supply a valid account identifier. Ask the administrator to check the Microsoft SSO setup.',
            'Microsoft identity token signature could not be verified.',
            'Microsoft identity token verification failed.',
            'Microsoft identity verification failed. Start a new sign-in; if it persists, check the PHP error log.',
            'Microsoft login is not configured. Contact the system administrator.',
            'Microsoft returned an invalid Outlook subscription response.',
            'Microsoft returned an invalid identity response. Retry Microsoft sign-in.',
            'Microsoft returned an unsupported identity response. Ask the administrator to check Microsoft SSO configuration.',
            'Microsoft returned invalid JSON.',
            'Microsoft sign-in session expired or the session cookie was lost. Start sign-in again in the same browser window.',
            'Microsoft sign-in succeeded, but no eligible active FHS registration was found. Ask HR to check the exact registered Microsoft email.',
            'Microsoft sign-in succeeded, but this Microsoft email is not registered in FHS. Ask HR to register the exact Microsoft email and its correct role first.',
            'Microsoft sign-in was cancelled or declined.',
            'No HR owner is recorded for the existing itinerary.',
            'No applicant-confirmed itinerary exists to replace. Review the recruitment schedule manually.',
            'No confirmed examination time is available for this applicant.',
            'No qualifications were submitted. Refresh the page and retry.',
            'No readable evaluation tool text was found. Retry browser OCR, paste the evaluation tool text or use manual entry.',
            'No schedule change is necessary.',
            'No valid Gemini model configured.',
            'Notification context is too long. Shorten the proposed venue.',
            'Notification preparation not confirmed. Review outgoing history.',
            'Official document copy failed integrity verification.',
            'Only HR may reschedule an examination.',
            'Only a tracked, previously sent invitation can be followed up.',
            'Only an active scheduled activity can be changed.',
            'Only official applicant messages without recruitment invitation tracking are authorized.',
            'Only reserved applications can be reopened.',
            'Only the authorized evaluator or HR may review this notification.',
            'Only uncertain messages can be retried.',
            'Outlook activity sync setup is incomplete. Import the activity-sync migration.',
            'Outlook attachment paging limit reached; retry the sync.',
            'Outlook authorization session was invalid or expired.',
            'Outlook callback must use HTTPS outside localhost.',
            'Outlook client ID, secret or 64-character encryption key is missing.',
            'Outlook inbox has more than 3,000 messages in the sync window. Sync is incomplete; checkpoint was not advanced.',
            'Outlook synchronization is currently running. Retry disconnect shortly.',
            'Outlook webhook state could not be initialized.',
            'PHP cURL and OpenSSL extensions are required.',
            'PHP cURL extension is required.',
            'Position not active.',
            'Provide a reason for reserving this application, including the unavailable position or vacancy.',
            'Provide a rescheduling reason (up to 2,000 characters).',
            'Qualification extraction is not available for generated institutional records.',
            'Qualification text exceeds the permitted length.',
            'Qualification title required.',
            'Qualification titles are required and must be at most 255 characters.',
            'Recipient email is invalid.',
            'Recipient, subject or message is invalid.',
            'Request is no longer open.',
            'Required activity is not allocated. Contact HR.',
            'Resending must retain the original proposed time.',
            'Reserved applicants may only receive the activated position-filled notification template.',
            'Resolve pending activity confirmations first.',
            'Resolve pending stage reschedule requests first.',
            'Restore this template before activating it.',
            'Save a valid applicant email in Personnel information.',
            'Schedule notification not found.',
            'Schedule plan is missing.',
            'Screening has been finalized. Attachments cannot be re-imported from Applicant Intake.',
            'Screening is already finalized. Decisions cannot be submitted again. Use the notification recovery control only if one is available.',
            'Screening is finalized. No pending automated notification is recorded. Review outgoing history; this intake cannot be used to issue a new invitation.',
            'Select a document type.',
            'Select a failed intake document to retry.',
            'Select a valid qualification category.',
            'Select an official registered applicant (not pending intake) for scheduling invitations.',
            'Select and save the applicant target position before reserving.',
            'Select position and employment type.',
            'Sign-in session expired. Please try again.',
            'Some activities have been changed or completed. Review their scheduling controls before replacing the full itinerary.',
            'Source file is missing or unreadable.',
            'Staff approval is required.',
            'Stage has already advanced or your access changed.',
            'Stage order conflict. A recruitment activity must follow the previous stage.',
            'Stage schedule was modified concurrently. No change was saved.',
            'Status and exclusion are managed by the intake workflow.',
            'Stored Outlook credentials are invalid.',
            'Stored Outlook credentials cannot be decrypted.',
            'Subject or message invalid.',
            'Teaching demonstration changed concurrently.',
            'Teaching demonstration evaluations exist; use stage scheduling controls.',
            'Teaching demonstration has a separately edited date.',
            'Teaching demonstration has progressed; the schedule cannot be replaced here.',
            'Teaching demonstration is no longer eligible for rescheduling.',
            'Template is already archived.',
            'Template is not archived.',
            'Template name, subject and body required.',
            'Template not active.',
            'Template not found.',
            'The applicant must have an accepted original invitation.',
            'The available examination invitation action has changed. Refresh the itinerary.',
            'The configured AI models are unavailable or not found (HTTP 404). Check the model names, or verify the document manually.',
            'The confirmed examination was updated concurrently.',
            'The document request email is too long.',
            'The document request template has unsupported placeholders. Correct it in Email Templates.',
            'The document to replace is unavailable.',
            'The evaluated stage already advanced.',
            'The evaluation tool text is too long. Paste only the rubric section.',
            'The follow-up message exceeds allowed length.',
            'The hiring process is no longer available.',
            'The intake attachment to replace is unavailable.',
            'The invitation date has passed. Propose a new date instead.',
            'The latest invitation status no longer supports this action. Refresh the page.',
            'The original venue could not be located in the invitation. Keep the venue or review the template in Communications.',
            'The originally selected notification template is no longer active. Restore it before recovering this pending message.',
            'The proposed start time would move a recruitment activity to another day. Choose an earlier time.',
            'The qualification list changed. Refresh before saving to avoid losing changes.',
            'The qualification list changed. Refresh before saving.',
            'The reason cannot contain email-template placeholders.',
            'The registered applicant must have an unscheduled, incomplete HR examination.',
            'The registered applicant must have an unscheduled, incomplete Faculty examination.',
            'The system is temporarily unable to connect to the database.',
            'The verified applicant email differs from the Outlook sender. Confirm and align both addresses before registering and inviting, so the correct applicant receives the invitation.',
            'There is no eligible confirmed HR examination action. Check the examination result and outgoing history.',
            'There is no finalized screening notification to recover.',
            'This FHS account is already linked to a different Microsoft identity. Ask HR to verify its existing link; it will not be replaced automatically.',
            'This Microsoft email is still assigned to an inactive FHS account. Ask HR to resolve the old registration before creating a new one.',
            'This Microsoft identity is linked to an inactive FHS account. Contact HR before trying to register the identity again.',
            'This Microsoft identity is still linked to an inactive FHS account. Ask HR to verify and release the old link before registering it for a different role.',
            'This decision is final or reserved. Reopen a reservation before editing.',
            'This document is no longer awaiting a failed-analysis retry. Refresh the review.',
            'This hiring process is no longer eligible for invitation actions.',
            'This invitation action is no longer available. Refresh the page.',
            'This invitation has changed. Refresh and try again.',
            'This purpose is reserved for the official Academic Head rejection template.',
            'This qualification is already recorded for the selected document. Review its existing entry.',
            'This recruitment has progressed; its confirmed examination and itinerary cannot be replaced.',
            'This registration is available in Online Applications.',
            'This request has already been completed or cancelled.',
            'This schedule change is no longer eligible for sending.',
            'Unable to acquire Outlook sync database lock.',
            'Unable to create applicant folder.',
            'Unable to create extraction cache directory.',
            'Unable to encode the AI extraction request.',
            'Unable to encrypt credentials.',
            'Unable to fingerprint document for extraction.',
            'Unable to identify Outlook mailbox.',
            'Unable to lock document extraction.',
            'Unable to lock this intake for AI analysis.',
            'Unable to read document.',
            'Unable to refresh Outlook authorization. Reconnect.',
            'Unable to verify the outgoing communication.',
            'Unexpected Microsoft response.',
            'Unexpected Microsoft response; check mailbox before retrying.',
            'Unsupported identity token.',
            'Unsupported screening action.',
            'Use HR Processing & Endorsement → Recruitment Itinerary to manage a confirmed HR examination.',
            'Valid HR authorization and invitation are required.',
            'Verify an email address before approval to avoid duplicate profiles.',
            'Verify first and last names before approval.',
            'Verify the applicant sender email in Overview before deciding.',
            'Web registration is handled only through applicant confirmation.',
            'You may send only your own authorized applicant messages.',
            'Your role is not authorized to change this active activity.',
        ];
        if (in_array($raw,$known,true)) return $raw;
        if (preg_match('/^AI extraction request rejected \(HTTP [1-5][0-9]{2}\)\. Check API key, permissions and request configuration\.$/D',$raw)
            || preg_match('/^AI extraction is temporarily unavailable \(HTTP [0-5][0-9]{2}\)\. Retry later or review the document manually\.$/D',$raw)
            || preg_match('/^Microsoft sign-in could not complete \(SSO-[A-Z_]+\)\. Check the FHS SSO callback entry in the PHP error log\.$/D',$raw)) return $raw;
        return 'The operation failed. Sensitive or unrecognized diagnostic details withheld.';
    }

    private function tableAvailable(string $table): bool
    {
        try {
            $stmt = $this->db->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
            $stmt->execute([$table]);
            return (bool)$stmt->fetchColumn();
        } catch (Throwable $ignored) {
            return false;
        }
    }

    public function overview(): array
    {
        $result = [
            'database' => false,
            'audit_total' => null,
            'audit_today' => null,
            'technical_alerts' => null,
            'last_audit' => null,
            'outlook_connected' => null,
            'outlook_last_sync' => null,
            'recent_actions' => [],
            'release_tag' => null,
        ];
        try {
            $result['database'] = (int)$this->db->query('SELECT 1')->fetchColumn() === 1;
            $audit = $this->db->query('SELECT COUNT(*) AS total, SUM(created_at >= NOW() - INTERVAL 1 DAY) AS today, MAX(created_at) AS last_action FROM audit_logs')->fetch(PDO::FETCH_ASSOC);
            $result['audit_total'] = (int)($audit['total'] ?? 0);
            $result['audit_today'] = (int)($audit['today'] ?? 0);
            $result['last_audit'] = $audit['last_action'] ?? null;
            $result['recent_actions'] = $this->db->query('SELECT action, created_at FROM audit_logs ORDER BY id DESC LIMIT 8')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $ignored) {
            // Keep the technical dashboard available when audit queries fail.
        }
        try {
            $stmt = $this->db->query('SELECT last_sync_at FROM outlook_connection WHERE id=1 LIMIT 1');
            $connected = $stmt->fetch(PDO::FETCH_ASSOC);
            $result['outlook_connected'] = $connected !== false;
            $result['outlook_last_sync'] = $connected['last_sync_at'] ?? null;
        } catch (Throwable $ignored) {
        }
        if ($this->tableAvailable('technical_events')) {
            try {
                $result['technical_alerts'] = (int)$this->db->query('SELECT COUNT(*) FROM technical_events WHERE created_at >= NOW() - INTERVAL 7 DAY')->fetchColumn();
            } catch (Throwable $ignored) {
            }
        }
        if ($this->tableAvailable('technical_release_history')) {
            try {
                $result['release_tag'] = $this->db->query('SELECT release_tag FROM technical_release_history ORDER BY deployed_on DESC, id DESC LIMIT 1')->fetchColumn() ?: null;
            } catch (Throwable $ignored) {
            }
        }
        return $result;
    }

    /** These are non-invasive readiness checks, not live API requests. */
    public function checks(): array
    {
        $checks = [];
        $push = static function (string $group, string $name, string $state, string $detail) use (&$checks): void {
            $checks[] = compact('group', 'name', 'state', 'detail');
        };
        try {
            $ok = (int)$this->db->query('SELECT 1')->fetchColumn() === 1;
            $push('Runtime', 'Database connection', $ok ? 'ok' : 'error', $ok ? 'Connection and read query succeeded.' : 'Database read check failed.');
        } catch (Throwable $ignored) {
            $push('Runtime', 'Database connection', 'error', 'Database read check failed.');
        }
        $push('Runtime', 'PHP version', PHP_VERSION_ID >= 80100 ? 'ok' : 'warning', 'PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '; application target: PHP 8.1 or newer.');
        foreach (['pdo_mysql' => 'MySQL PDO driver', 'curl' => 'cURL transport', 'json' => 'JSON support'] as $extension => $label) {
            $ok = extension_loaded($extension);
            $push('Runtime', $label, $ok ? 'ok' : 'warning', $ok ? 'Available.' : 'Not available in this PHP environment.');
        }
        $hasZip = class_exists('ZipArchive');
        $push('Runtime', 'ZIP extension', $hasZip ? 'ok' : 'info', $hasZip ? 'Available.' : 'Not installed; existing workbook fallbacks may be used.');

        $msConfigured = defined('MS_CLIENT_ID') && MS_CLIENT_ID !== '' && defined('MS_CLIENT_SECRET') && MS_CLIENT_SECRET !== '';
        $push('Integrations', 'Microsoft identity configuration', $msConfigured ? 'ok' : 'warning', $msConfigured ? 'Credentials present; no login or API call was performed.' : 'Microsoft app settings are incomplete.');
        $geminiConfigured = false;
        try {
            $gemini = require __DIR__ . '/../config/gemini.php';
            $key = trim((string)($gemini['api_key'] ?? ''));
            $geminiConfigured = $key !== '' && $key !== 'YOUR_ACTUAL_GEMINI_API_KEY_HERE';
            unset($gemini, $key);
        } catch (Throwable $ignored) {
        }
        $push('Integrations', 'Gemini configuration', $geminiConfigured ? 'ok' : 'warning', $geminiConfigured ? 'API key present; no request or token consumption.' : 'Gemini API key not configured.');
        try {
            $connected = (bool)$this->db->query('SELECT 1 FROM outlook_connection WHERE id=1 LIMIT 1')->fetchColumn();
            $push('Integrations', 'HR Outlook mailbox', $connected ? 'ok' : 'info', $connected ? 'Connection record exists; token validity and remote availability not tested.' : 'No active mailbox connection record. HR can connect it.');
        } catch (Throwable $ignored) {
            $push('Integrations', 'HR Outlook mailbox', 'warning', 'Mailbox connection status unavailable.');
        }
        foreach (['roles', 'users', 'audit_logs', 'microsoft_identities', 'outlook_connection', 'evaluation_criteria', 'maq_versions', 'technical_events', 'technical_release_history', 'outlook_sync_activity_state', 'outlook_webhook_state', 'session_inactivity_controls'] as $table) {
            $ok = $this->tableAvailable($table);
            $push('Schema', $table, $ok ? 'ok' : 'warning', $ok ? 'Table found.' : 'Table not visible or missing; verify database and migrations.');
        }
        return $checks;
    }

    public function events(int $limit = 100): array
    {
        if (!$this->tableAvailable('technical_events')) return [];
        try {
            $stmt = $this->db->prepare('SELECT id, component, event_code, error_message, created_at FROM technical_events ORDER BY id DESC LIMIT ?');
            $stmt->bindValue(1, max(1, min(100, $limit)), PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $ignored) {
            try { return $this->db->query('SELECT id,component,event_code,NULL AS error_message,created_at FROM technical_events ORDER BY id DESC LIMIT '.max(1,min(100,$limit)))->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $ignoredAgain) { return []; }
        }
    }

    public function releases(): array
    {
        if (!$this->tableAvailable('technical_release_history')) return [];
        try {
            return $this->db->query('SELECT r.id, r.release_tag, r.deployed_on, r.summary, r.recorded_at, u.first_name, u.last_name
                FROM technical_release_history r LEFT JOIN users u ON u.id = r.recorded_by ORDER BY r.deployed_on DESC, r.id DESC LIMIT 80')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $ignored) {
            return [];
        }
    }

    public function addRelease(string $tag, string $deployedOn, string $summary, int $actor): void
    {
        // This records a manually reported deployment; it cannot execute code or SQL migrations.
        $tag = trim($tag);
        $summary = trim($summary);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $deployedOn);
        if ($tag === '' || strlen($tag) > 60 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $tag) ||
            $summary === '' || strlen($summary) > 500 || !$date || $date->format('Y-m-d') !== $deployedOn ||
            $date > new DateTimeImmutable('today') || $actor < 1) {
            throw new InvalidArgumentException('Enter a valid version tag, past/present deployment date, and summary (up to 500 characters).');
        }
        $stmt = $this->db->prepare('INSERT INTO technical_release_history (release_tag, deployed_on, summary, recorded_by) VALUES (?,?,?,?)');
        $stmt->execute([$tag, $deployedOn, $summary, $actor]);
    }

    public function versionOfDatabase(): ?string
    {
        try {
            return (string)$this->db->getAttribute(PDO::ATTR_SERVER_VERSION);
        } catch (Throwable $ignored) {
            return null;
        }
    }
}
