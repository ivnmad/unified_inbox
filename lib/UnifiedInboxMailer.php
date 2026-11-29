<?php

/**
 * Phase 4 SMTP sender scoped to the originating account's identity and SMTP server.
 *
 * Uses Roundcube's Mail_mime and rcube_smtp directly with the originating account's
 * decrypted SMTP credentials (or Roundcube's configured fallback) so replies
 * always originate from the exact mailbox and preserve threading headers.
 */
class UnifiedInboxMailer
{
    private rcmail $rc;
    private array $account;

    public function __construct(rcmail $rc, array $account)
    {
        $this->rc = $rc;
        $this->account = $account;
    }

    public function send_reply(array $params): array
    {
        $to = trim((string) ($params['to'] ?? ''));
        $cc = trim((string) ($params['cc'] ?? ''));
        $subject = trim((string) ($params['subject'] ?? ''));
        $body = (string) ($params['body'] ?? '');
        $in_reply_to = trim((string) ($params['in_reply_to'] ?? ''));
        $references = trim((string) ($params['references'] ?? ''));

        if ($to === '') {
            throw new InvalidArgumentException('Recipient address is required.');
        }

        $from_email = trim((string) ($this->account['email'] ?? ''));
        if ($from_email === '') {
            throw new RuntimeException('Originating account email identity is missing.');
        }

        $from_name = trim((string) ($this->account['identity_name'] ?? ''));
        $from_header = $from_name !== '' ? sprintf('"%s" <%s>', addcslashes($from_name, '"\\'), $from_email) : $from_email;

        $mime = new Mail_mime("\r\n");
        $mime->setTXTBody($body);

        $headers = [
            'From'       => $from_header,
            'To'         => $to,
            'Subject'    => $subject !== '' ? $subject : '(no subject)',
            'Date'       => date('r'),
            'Message-ID' => $this->rc->gen_message_id($from_email),
            'User-Agent' => 'Roundcube Webmail/' . RCMAIL_VERSION,
        ];
        if ($cc !== '') {
            $headers['Cc'] = $cc;
        }
        if ($in_reply_to !== '') {
            $headers['In-Reply-To'] = $in_reply_to;
        }
        if ($references !== '') {
            $headers['References'] = $references;
        }

        $msg_body = $mime->get([
            'head_charset' => RCUBE_CHARSET,
            'text_charset' => RCUBE_CHARSET,
        ]);
        $hdrs = $mime->headers($headers, true);
        $raw_headers = $mime->txtHeaders($hdrs);
        $raw_message = $raw_headers . "\r\n" . $msg_body;

        $recipients = $this->extract_recipients(implode(', ', array_filter([$to, $cc])));
        if (!$recipients) {
            throw new InvalidArgumentException('No valid recipient email addresses were found.');
        }

        $smtp_host = trim((string) ($this->account['smtp_host'] ?? ''));
        $smtp_ssl = $this->account['smtp_ssl'] ?? null;
        $smtp_port = (int) ($this->account['smtp_port'] ?? 587);
        $smtp_user = (string) ($this->account['smtp_user'] ?? $this->account['username'] ?? '');
        $smtp_pass = (string) ($this->account['smtp_pass'] ?? $this->account['password'] ?? '');

        if (!empty($this->account['smtp_encrypted']) && $smtp_pass !== '') {
            $smtp_pass = (string) $this->rc->decrypt($smtp_pass);
        }

        // Fall back to Roundcube's global SMTP server if Gecka row has no explicit SMTP host.
        if ($smtp_host === '') {
            $global_server = (string) $this->rc->config->get('smtp_server', 'localhost');
            if (stripos($global_server, 'ssl://') === 0) {
                $smtp_ssl = 'ssl';
                $smtp_host = substr($global_server, 6);
            } elseif (stripos($global_server, 'tls://') === 0) {
                $smtp_ssl = 'tls';
                $smtp_host = substr($global_server, 6);
            } else {
                $smtp_host = $global_server;
            }
            $smtp_port = (int) $this->rc->config->get('smtp_port', 587);
        }

        $smtp_target = $smtp_ssl ? ($smtp_ssl . '://' . $smtp_host) : $smtp_host;

        $smtp = new rcube_smtp();
        $smtp_error = null;
        try {
            $connected = $smtp->connect($smtp_target, $smtp_port, $smtp_user, $smtp_pass);
            if (!$connected) {
                $err = $smtp->get_error();
                $detail = is_array($err) ? implode(' ', $err) : (string) $err;
                throw new RuntimeException('SMTP connection failed' . ($detail !== '' ? ': ' . $detail : '.'));
            }

            if (!$smtp->send_mail($from_email, $recipients, $raw_headers, $msg_body)) {
                $err = $smtp->get_error();
                $detail = is_array($err) ? implode(' ', $err) : (string) $err;
                throw new RuntimeException('SMTP delivery failed' . ($detail !== '' ? ': ' . $detail : '.'));
            }
        } finally {
            $smtp->disconnect();
            unset($smtp_pass);
        }

        // Append to originating account's Sent mailbox if available.
        $reader = new UnifiedInboxImapReader($this->rc, $this->account);
        $reader->append_sent_message($raw_message);

        return [
            'message_id' => $headers['Message-ID'],
            'from'       => $from_header,
            'to'         => $to,
            'cc'         => $cc,
            'subject'    => $headers['Subject'],
            'smtp_host'  => $smtp_target . ':' . $smtp_port,
        ];
    }

    private function extract_recipients(string $raw): array
    {
        $emails = [];
        if (class_exists('rcube_mime') && method_exists('rcube_mime', 'decode_address_list')) {
            $parsed = rcube_mime::decode_address_list($raw, null, false);
            if (is_array($parsed)) {
                foreach ($parsed as $item) {
                    if (!empty($item['mailto'])) {
                        $emails[] = $item['mailto'];
                    }
                }
            }
        }
        if (!$emails) {
            foreach (explode(',', $raw) as $part) {
                if (preg_match('/([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})/i', $part, $m)) {
                    $emails[] = $m[1];
                }
            }
        }
        return array_values(array_unique($emails));
    }
}
