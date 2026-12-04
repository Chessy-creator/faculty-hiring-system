<?php

class EmailService
{
    public function sendPlainText(string $toEmail, string $subject, string $body): array
    {
        $toEmail = trim($toEmail);
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'error' => 'Invalid recipient email address.'];
        }
        if (trim(SMTP_USER) === '' || trim(SMTP_PASS) === '') {
            return ['success' => false, 'error' => 'SMTP credentials are not configured. Set SMTP_USER and SMTP_PASS in the local .env file.'];
        }

        $transport = SMTP_SECURITY === 'ssl' ? 'ssl://' : '';
        $socket = @fsockopen($transport . SMTP_HOST, SMTP_PORT, $errno, $errstr, 10);
        if (!$socket) {
            return ['success' => false, 'error' => 'SMTP connection failed: ' . ($errstr ?: 'unknown error') . ' (' . $errno . ')'];
        }

        try {
            stream_set_timeout($socket, 15);
            $response = $this->readResponse($socket);
            $this->expect($response, [220], 'SMTP greeting was rejected.');

            $response = $this->command($socket, 'EHLO ' . $this->clientName());
            $this->expect($response, [250], 'SMTP EHLO failed.');

            if (SMTP_SECURITY === 'tls') {
                $response = $this->command($socket, 'STARTTLS');
                $this->expect($response, [220], 'SMTP STARTTLS was rejected.');

                $crypto = stream_socket_enable_crypto(
                    $socket,
                    true,
                    STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
                );
                if ($crypto !== true) {
                    throw new RuntimeException('SMTP TLS handshake failed.');
                }

                $response = $this->command($socket, 'EHLO ' . $this->clientName());
                $this->expect($response, [250], 'SMTP EHLO after TLS failed.');
            }

            // Gmail accepts AUTH LOGIN for normal Google App Password SMTP access.
            // If the server rejects LOGIN but advertises PLAIN, retry with AUTH PLAIN.
            $response = $this->command($socket, 'AUTH LOGIN');
            if ($this->isPositive($response, [334])) {
                $response = $this->command($socket, base64_encode(SMTP_USER));
                $this->expect($response, [334], 'SMTP username was not accepted.');
                $response = $this->command($socket, base64_encode(SMTP_PASS));
                $this->expect($response, [235], $this->authenticationError($response));
            } elseif (strpos($response, '504') === 0 || strpos($response, '502') === 0) {
                $response = $this->command($socket, 'AUTH PLAIN ' . base64_encode("\0" . SMTP_USER . "\0" . SMTP_PASS));
                $this->expect($response, [235], $this->authenticationError($response));
            } else {
                throw new RuntimeException($this->authenticationError($response));
            }

            $from = SMTP_USER;
            $response = $this->command($socket, 'MAIL FROM: <' . $from . '>');
            $this->expect($response, [250], 'SMTP MAIL FROM was rejected.');

            $response = $this->command($socket, 'RCPT TO: <' . $toEmail . '>');
            $this->expect($response, [250, 251], 'SMTP recipient was rejected.');

            $response = $this->command($socket, 'DATA');
            $this->expect($response, [354], 'SMTP DATA was rejected.');

            $safeSubject = str_replace(["\r", "\n"], ' ', $subject);
            $encodedSubject = preg_match('/[^\x20-\x7E]/', $safeSubject)
                ? '=?UTF-8?B?' . base64_encode($safeSubject) . '?='
                : $safeSubject;
            $safeName = str_replace(["\r", "\n"], ' ', SMTP_FROM_NAME);
            $messageId = sprintf('<%s@%s>', bin2hex(random_bytes(12)), $this->messageDomain($from));
            $headers = "Date: " . date('r') . "\r\n";
            $headers .= "From: {$safeName} <{$from}>\r\n";
            $headers .= "To: <{$toEmail}>\r\n";
            $headers .= "Reply-To: <{$from}>\r\n";
            $headers .= "X-Envelope-From: <{$from}>\r\n";
            $headers .= "Message-ID: {$messageId}\r\n";
            $headers .= "Subject: {$encodedSubject}\r\n";
            $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";
            $headers .= "Content-Transfer-Encoding: 8bit\r\n";
            $headers .= "MIME-Version: 1.0\r\n";
            $headers .= "X-Mailer: Faculty Hiring & Qualification System\r\n\r\n";
            $payload = $headers . $this->dotStuff($body) . "\r\n.";

            $response = $this->command($socket, $payload);
            $this->expect($response, [250], 'SMTP server did not accept the message.');

            $this->command($socket, 'QUIT');
            fclose($socket);
            return ['success' => true, 'error' => null];
        } catch (Throwable $e) {
            fclose($socket);
            error_log('EmailService: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    private function expect(string $response, array $codes, string $message): void
    {
        if (!$this->isPositive($response, $codes)) {
            throw new RuntimeException($message . ' Server response: ' . trim($response));
        }
    }

    private function authenticationError(string $response): string
    {
        return 'SMTP authentication failed. Verify SMTP_USER is the Gmail account that owns the Google App Password, and SMTP_PASS is a current Google App Password. Server response: ' . trim($response);
    }

    private function messageDomain(string $from): string
    {
        $parts = explode('@', $from, 2);
        return isset($parts[1]) && filter_var($parts[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            ? $parts[1]
            : 'localhost';
    }

    private function clientName(): string
    {
        $name = gethostname() ?: 'localhost';
        return preg_replace('/[^A-Za-z0-9.-]/', '-', $name) ?: 'localhost';
    }

    private function command($socket, string $command): string
    {
        fwrite($socket, $command . "\r\n");
        return $this->readResponse($socket);
    }

    private function readResponse($socket): string
    {
        $response = '';
        while (($line = fgets($socket, 512)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        return $response;
    }

    private function isPositive(string $response, array $codes): bool
    {
        foreach ($codes as $code) {
            if (strpos($response, (string)$code) === 0) {
                return true;
            }
        }
        return false;
    }

    private function dotStuff(string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $body = preg_replace('/^\./m', '..', $body) ?? $body;
        return str_replace("\n", "\r\n", $body);
    }
}
