<?php
// Minimal dependency-free SMTP client (no Composer/PHPMailer available on this host).
// Speaks just enough SMTP + AUTH LOGIN to send a multipart/alternative (text+HTML) email.

class Mailer {
    // Every email V4 sends must be BCC'd here -- baked into send() itself (not left to each
    // controller's call site) so it can never be missed as new send call sites get added.
    const MANDATORY_BCC = 'bow@burncomputers.co.za';

    private $socket;
    private $lastError = '';

    public function getLastError() {
        return $this->lastError;
    }

    // $attachments: array of ['filename' => ..., 'mime' => ..., 'content' => raw bytes]
    // $bccAddresses: recipients added to the SMTP envelope (they receive the mail) but never
    // written into a header, so neither the To/Cc recipients nor each other can see them.
    public function send($toAddresses, $subject, $htmlBody, $textBody = null, $ccAddresses = [], $attachments = [], $bccAddresses = []) {
        $toAddresses = array_values(array_filter((array)$toAddresses));
        $ccAddresses = array_values(array_filter((array)$ccAddresses));
        $bccAddresses = array_values(array_filter((array)$bccAddresses));

        $visibleRecipients = array_map('strtolower', array_merge($toAddresses, $ccAddresses));
        if (!in_array(strtolower(self::MANDATORY_BCC), $visibleRecipients) &&
            !in_array(strtolower(self::MANDATORY_BCC), array_map('strtolower', $bccAddresses))) {
            $bccAddresses[] = self::MANDATORY_BCC;
        }

        if (empty($toAddresses)) {
            $this->lastError = 'No recipient email address provided';
            return false;
        }
        if (!$textBody) {
            $textBody = 'This email requires an HTML-capable mail client to view.';
        }

        try {
            $this->connect();
            $this->expect(220);

            $this->command("EHLO " . SMTP_HOST, 250);
            $this->command("AUTH LOGIN", 334);
            $this->command(base64_encode(SMTP_USERNAME), 334);
            $this->command(base64_encode(SMTP_PASSWORD), 235);

            $this->command("MAIL FROM:<" . SMTP_FROM . ">", 250);
            foreach (array_merge($toAddresses, $ccAddresses, $bccAddresses) as $addr) {
                $this->command("RCPT TO:<" . $addr . ">", [250, 251]);
            }

            $this->command("DATA", 354);

            $altBoundary = 'v4-alt-' . bin2hex(random_bytes(10));
            $headers = [];
            $headers[] = 'Date: ' . date('r');
            $headers[] = 'From: ' . SMTP_FROM_NAME . ' <' . SMTP_FROM . '>';
            $headers[] = 'To: ' . implode(', ', $toAddresses);
            if (!empty($ccAddresses)) {
                $headers[] = 'Cc: ' . implode(', ', $ccAddresses);
            }
            $headers[] = 'Subject: ' . $this->encodeHeader($subject);
            $headers[] = 'MIME-Version: 1.0';

            $altPart = '';
            $altPart .= "--$altBoundary\r\n";
            $altPart .= "Content-Type: text/plain; charset=UTF-8\r\n";
            $altPart .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
            $altPart .= $textBody . "\r\n\r\n";
            $altPart .= "--$altBoundary\r\n";
            $altPart .= "Content-Type: text/html; charset=UTF-8\r\n";
            $altPart .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
            $altPart .= $htmlBody . "\r\n\r\n";
            $altPart .= "--$altBoundary--\r\n";

            if (empty($attachments)) {
                $headers[] = 'Content-Type: multipart/alternative; boundary="' . $altBoundary . '"';
                $body = $altPart;
            } else {
                $mixedBoundary = 'v4-mixed-' . bin2hex(random_bytes(10));
                $headers[] = 'Content-Type: multipart/mixed; boundary="' . $mixedBoundary . '"';

                $body = "--$mixedBoundary\r\n";
                $body .= "Content-Type: multipart/alternative; boundary=\"$altBoundary\"\r\n\r\n";
                $body .= $altPart . "\r\n";

                foreach ($attachments as $att) {
                    $body .= "--$mixedBoundary\r\n";
                    $body .= "Content-Type: {$att['mime']}; name=\"{$att['filename']}\"\r\n";
                    $body .= "Content-Transfer-Encoding: base64\r\n";
                    $body .= "Content-Disposition: attachment; filename=\"{$att['filename']}\"\r\n\r\n";
                    $body .= chunk_split(base64_encode($att['content'])) . "\r\n";
                }

                $body .= "--$mixedBoundary--\r\n";
            }

            $message = implode("\r\n", $headers) . "\r\n\r\n" . $body;
            $message = $this->dotStuff($message);

            $this->write($message . "\r\n.");
            $this->expect(250);

            $this->command("QUIT", 221);
            fclose($this->socket);

            return true;
        } catch (Exception $e) {
            $this->lastError = $e->getMessage();
            if ($this->socket) {
                @fclose($this->socket);
            }
            return false;
        }
    }

    private function connect() {
        $prefix = SMTP_SSL ? 'ssl://' : '';
        $this->socket = @fsockopen($prefix . SMTP_HOST, SMTP_PORT, $errno, $errstr, 15);
        if (!$this->socket) {
            throw new Exception("Could not connect to SMTP server: $errstr ($errno)");
        }
        stream_set_timeout($this->socket, 15);
    }

    private function write($data) {
        fwrite($this->socket, $data . "\r\n");
    }

    private function readResponse() {
        $response = '';
        while ($line = fgets($this->socket, 515)) {
            $response .= $line;
            // Multi-line replies use "250-text", the final line uses "250 text"
            if (preg_match('/^\d{3} /', $line)) {
                break;
            }
        }
        return $response;
    }

    private function expect($expectedCodes) {
        $expectedCodes = (array)$expectedCodes;
        $response = $this->readResponse();
        $code = (int)substr($response, 0, 3);
        if (!in_array($code, $expectedCodes)) {
            throw new Exception("SMTP error: expected " . implode('/', $expectedCodes) . ", got: " . trim($response));
        }
        return $response;
    }

    private function command($cmd, $expectedCodes) {
        $this->write($cmd);
        return $this->expect($expectedCodes);
    }

    private function dotStuff($message) {
        // Lines that start with a literal "." must be escaped as ".." per SMTP DATA rules
        return preg_replace('/\r\n\./', "\r\n..", $message);
    }

    private function encodeHeader($text) {
        if (preg_match('/[^\x20-\x7E]/', $text)) {
            return '=?UTF-8?B?' . base64_encode($text) . '?=';
        }
        return $text;
    }
}
?>
