<?php

/**
 * Short-lived IMAP client scoped to one originating account.
 *
 * Handles unified folder resolution (INBOX, Unread, Flagged, Sent, Trash),
 * header retrieval, sanitized message reading, folder listing, flag updates,
 * move/delete operations, and reply context extraction.
 */
class UnifiedInboxImapReader
{
    private rcmail $rc;
    private array $account;
    private int $timeout;

    public function __construct(rcmail $rc, array $account, int $timeout = 8)
    {
        $this->rc = $rc;
        $this->account = $account;
        $this->timeout = max(3, $timeout);
    }

    /** Retrieve latest headers for a unified virtual folder (inbox, unread, flagged, sent, trash). */
    public function latest_headers(int $limit, string $unified_folder = 'inbox'): array
    {
        return $this->with_connection(function (rcube_imap_generic $imap) use ($limit, $unified_folder): array {
            $mailbox = $this->resolve_unified_mailbox($imap, $unified_folder);
            if ($mailbox === null) {
                return [];
            }

            if (!$imap->select($mailbox)) {
                throw new RuntimeException('Could not select ' . $mailbox . '.');
            }

            $criteria = 'ALL';
            if ($unified_folder === 'unread') {
                $criteria = 'UNSEEN';
            } elseif ($unified_folder === 'flagged') {
                $criteria = 'FLAGGED';
            }

            // SEARCH returns UIDs, never message sequence numbers.
            $result = $imap->search($mailbox, $criteria, true);
            if (!$result || $result->is_error() || $result->is_empty()) {
                return [];
            }

            $uids = $result->get();
            if (!is_array($uids) || !$uids) {
                return [];
            }

            rsort($uids, SORT_NUMERIC);
            $uids = array_slice($uids, 0, max(1, $limit));

            $headers = $imap->fetchHeaders($mailbox, $uids, true);
            if (!is_array($headers)) {
                throw new RuntimeException('Could not retrieve message headers.');
            }

            $messages = [];
            foreach ($headers as $header) {
                if (!is_object($header)) {
                    continue;
                }

                $uid = (int) ($header->uid ?? 0);
                if ($uid < 1) {
                    continue;
                }

                $timestamp = 0;
                if (!empty($header->internaldate)) {
                    $timestamp = is_numeric($header->internaldate)
                        ? (int) $header->internaldate
                        : (strtotime((string) $header->internaldate) ?: 0);
                }
                if (!$timestamp && !empty($header->date)) {
                    $timestamp = strtotime((string) $header->date) ?: 0;
                }

                $flags = is_array($header->flags ?? null) ? $header->flags : [];
                $seen = $this->has_flag($flags, 'seen');
                $flagged = $this->has_flag($flags, 'flagged');

                $messages[] = [
                    'account'     => $this->account['label'],
                    'account_key' => $this->account['key'],
                    'folder'      => $mailbox,
                    'uid'         => $uid,
                    'timestamp'   => $timestamp,
                    'from'        => $this->header_value($header, 'from') ?: $this->raw_header_value($imap, $mailbox, $uid, 'from'),
                    'to'          => $this->header_value($header, 'to'),
                    'subject'     => $this->header_value($header, 'subject'),
                    'flags'       => $flags,
                    'seen'        => $seen,
                    'flagged'     => $flagged,
                ];
            }

            return $messages;
        });
    }

    /** Fetch one message by account-local UID without changing its \Seen flag. */
    public function fetch_message(int $uid, string $mailbox = 'INBOX', bool $load_remote_images = false): array
    {
        if ($uid < 1 || $mailbox === '') {
            throw new InvalidArgumentException('Invalid message reference.');
        }

        return $this->with_connection(function (rcube_imap_generic $imap) use ($uid, $mailbox, $load_remote_images): array {
            if (!$imap->select($mailbox)) {
                throw new RuntimeException('Could not select the requested mailbox.');
            }

            $header = $imap->fetchHeader($mailbox, $uid, true, true);
            if (!$header || !is_object($header)) {
                throw new RuntimeException('The message no longer exists in this mailbox.');
            }

            $structure = $header->bodystructure ?? $imap->getStructure($mailbox, $uid, true);
            $parts = [];
            $fallback_parts = [];
            $attachments = [];
            if (is_array($structure) && $structure) {
                $this->collect_text_parts($structure, '', $parts, $fallback_parts);
                $this->collect_attachments($structure, '', $attachments);
            } else {
                $fallback_parts[] = [
                    'part'     => '',
                    'type'     => 'text/plain',
                    'encoding' => strtolower((string) ($header->encoding ?? '')),
                    'charset'  => (string) ($header->charset ?? ''),
                ];
            }

            $candidates = $this->order_candidate_parts($parts, $fallback_parts, ['text/html', 'text/plain']);
            $has_remote_images = false;
            $rendered = '';

            foreach ($candidates as $candidate) {
                $raw_body = $this->fetch_part_body_robust($imap, $mailbox, $uid, $candidate);
                if (!is_string($raw_body) || trim($raw_body) === '') {
                    continue;
                }

                $decoded = $this->decode_transfer_body_if_needed($raw_body, $candidate['encoding'] ?? '', $candidate['type']);
                $charset = $candidate['charset'] !== '' ? $candidate['charset'] : (string) ($header->charset ?? 'UTF-8');
                $utf8_body = $this->convert_to_utf8($decoded, $charset);

                $is_html = $candidate['type'] === 'text/html'
                    || ($candidate['part'] === '' && preg_match('/<\s*(?:!doctype|html|body|div|p|table|br|span)\b/i', $utf8_body));

                if ($is_html) {
                    $washed = $this->wash_email_html($utf8_body, $load_remote_images, $has_remote_images);
                    if ($washed !== '') {
                        $rendered = '<div class="unified-message-html">' . $washed . '</div>';
                        break;
                    }
                    // If HTML washed to empty and no separate text/plain candidate follows, extract readable text.
                    $plain_fallback = $this->html_to_plain_text($utf8_body);
                    if ($plain_fallback !== '' && !$this->has_plain_candidate($candidates, $candidate)) {
                        $rendered = '<div class="unified-message-plain">' . nl2br(htmlspecialchars($plain_fallback, ENT_QUOTES | ENT_SUBSTITUTE, RCUBE_CHARSET)) . '</div>';
                        break;
                    }
                } else {
                    $plain = trim($utf8_body);
                    if ($plain !== '') {
                        $rendered = '<div class="unified-message-plain">' . nl2br(htmlspecialchars($utf8_body, ENT_QUOTES | ENT_SUBSTITUTE, RCUBE_CHARSET)) . '</div>';
                        break;
                    }
                }
            }

            // Ultimate raw fallback if BODYSTRUCTURE was malformed or yielded nothing.
            if ($rendered === '') {
                $raw_text = $this->fetch_part_body_robust($imap, $mailbox, $uid, ['part' => '', 'encoding' => '', 'type' => 'text/plain']);
                if (is_string($raw_text) && trim($raw_text) !== '') {
                    $utf8_raw = $this->convert_to_utf8($raw_text, (string) ($header->charset ?? 'UTF-8'));
                    if (preg_match('/<\s*(?:!doctype|html|body|div|p|table|br)\b/i', $utf8_raw)) {
                        $washed = $this->wash_email_html($utf8_raw, $load_remote_images, $has_remote_images);
                        if ($washed !== '') {
                            $rendered = '<div class="unified-message-html">' . $washed . '</div>';
                        }
                    }
                    if ($rendered === '') {
                        $rendered = '<div class="unified-message-plain">' . nl2br(htmlspecialchars($utf8_raw, ENT_QUOTES | ENT_SUBSTITUTE, RCUBE_CHARSET)) . '</div>';
                    }
                }
            }

            $body_html = $rendered !== '' ? $rendered : '<p class="hint">This message has no displayable text body.</p>';
            $flags = is_array($header->flags ?? null) ? $header->flags : [];

            return [
                'uid'               => $uid,
                'folder'            => $mailbox,
                'from'              => $this->message_header_value($header, 'from') ?: $this->raw_header_value($imap, $mailbox, $uid, 'from'),
                'to'                => $this->message_header_value($header, 'to'),
                'cc'                => $this->message_header_value($header, 'cc'),
                'subject'           => $this->message_header_value($header, 'subject'),
                'date'              => (string) ($header->date ?? $header->internaldate ?? ''),
                'seen'              => $this->has_flag($flags, 'seen'),
                'flagged'           => $this->has_flag($flags, 'flagged'),
                'has_remote_images' => $has_remote_images,
                'attachments'       => $attachments,
                'body_html'         => $body_html,
            ];
        }, 12);
    }

    /** List selectable IMAP mailboxes on this originating account. */
    public function list_folders(): array
    {
        return $this->with_connection(function (rcube_imap_generic $imap): array {
            $raw_folders = $imap->listMailboxes('', '*');
            if (!is_array($raw_folders)) {
                return ['INBOX'];
            }

            $folders = [];
            foreach ($raw_folders as $folder) {
                $name = is_string($folder) ? $folder : '';
                if ($name === '') {
                    continue;
                }
                if (isset($imap->data['LIST'][$name]) && is_array($imap->data['LIST'][$name])) {
                    $attrs = array_map('strtolower', $imap->data['LIST'][$name]);
                    if (in_array('\\noselect', $attrs, true)) {
                        continue;
                    }
                }
                $folders[] = $name;
            }

            $folders = array_values(array_unique($folders));
            usort($folders, static function (string $a, string $b): int {
                if (strcasecmp($a, 'INBOX') === 0) {
                    return -1;
                }
                if (strcasecmp($b, 'INBOX') === 0) {
                    return 1;
                }
                return strnatcasecmp($a, $b);
            });

            return $folders ?: ['INBOX'];
        });
    }

    /** Set or clear an IMAP system flag (\Seen or \Flagged) on the original server. */
    public function set_message_flag(int $uid, string $mailbox, string $flag, bool $enabled): void
    {
        if ($uid < 1 || $mailbox === '') {
            throw new InvalidArgumentException('Invalid message reference.');
        }

        $allowed = ['SEEN' => 'SEEN', 'FLAGGED' => 'FLAGGED'];
        $flag_key = strtoupper(ltrim($flag, "\\"));
        if (!isset($allowed[$flag_key])) {
            throw new InvalidArgumentException('Unsupported flag.');
        }

        $this->with_connection(function (rcube_imap_generic $imap) use ($uid, $mailbox, $flag_key, $enabled): void {
            if (!$imap->select($mailbox)) {
                throw new RuntimeException('Could not select mailbox ' . $mailbox . '.');
            }

            $ok = $enabled
                ? $imap->setFlag($mailbox, [$uid], $flag_key)
                : $imap->unsetFlag($mailbox, [$uid], $flag_key);

            if (!$ok) {
                throw new RuntimeException('IMAP flag update failed.');
            }
        });
    }

    /** Move a message to another folder on the same originating IMAP server. */
    public function move_message(int $uid, string $from_mailbox, string $to_mailbox): void
    {
        if ($uid < 1 || $from_mailbox === '' || $to_mailbox === '') {
            throw new InvalidArgumentException('Invalid move parameters.');
        }
        if ($from_mailbox === $to_mailbox) {
            return;
        }

        $this->with_connection(function (rcube_imap_generic $imap) use ($uid, $from_mailbox, $to_mailbox): void {
            if (!$imap->select($from_mailbox)) {
                throw new RuntimeException('Could not select source mailbox.');
            }

            if (method_exists($imap, 'move') && $imap->move([$uid], $from_mailbox, $to_mailbox)) {
                return;
            }

            if (!$imap->copy([$uid], $from_mailbox, $to_mailbox)) {
                throw new RuntimeException('Could not copy message to ' . $to_mailbox . '.');
            }

            if (!$imap->delete($from_mailbox, [$uid])) {
                throw new RuntimeException('Message copied, but removing original failed.');
            }

            $imap->expunge($from_mailbox, [$uid]);
        });
    }

    /**
     * Delete a message on its originating server: move to Trash when available
     * and not already in Trash, otherwise mark \Deleted and expunge.
     */
    public function delete_message(int $uid, string $mailbox = 'INBOX'): string
    {
        if ($uid < 1 || $mailbox === '') {
            throw new InvalidArgumentException('Invalid message reference.');
        }

        return $this->with_connection(function (rcube_imap_generic $imap) use ($uid, $mailbox): string {
            $folders = $imap->listMailboxes('', '*') ?: [];
            $trash = $this->find_special_folder($imap, $folders, '\\trash', ['Trash', 'INBOX.Trash', 'Deleted Items', 'Deleted', 'Bin']);

            if ($trash !== null && strcasecmp($trash, $mailbox) !== 0) {
                if (!$imap->select($mailbox)) {
                    throw new RuntimeException('Could not select mailbox ' . $mailbox . '.');
                }
                if (method_exists($imap, 'move') && $imap->move([$uid], $mailbox, $trash)) {
                    return 'moved_to_trash';
                }
                if ($imap->copy([$uid], $mailbox, $trash)) {
                    $imap->delete($mailbox, [$uid]);
                    $imap->expunge($mailbox, [$uid]);
                    return 'moved_to_trash';
                }
            }

            if (!$imap->select($mailbox)) {
                throw new RuntimeException('Could not select mailbox ' . $mailbox . '.');
            }
            if (!$imap->delete($mailbox, [$uid])) {
                throw new RuntimeException('Could not mark message as deleted.');
            }
            $imap->expunge($mailbox, [$uid]);
            return 'expunged';
        });
    }

    /** Extract threading headers and plain-text quote data for Phase 4 replies. */
    public function fetch_reply_context(int $uid, string $mailbox = 'INBOX', bool $reply_all = false): array
    {
        if ($uid < 1 || $mailbox === '') {
            throw new InvalidArgumentException('Invalid message reference.');
        }

        return $this->with_connection(function (rcube_imap_generic $imap) use ($uid, $mailbox, $reply_all): array {
            if (!$imap->select($mailbox)) {
                throw new RuntimeException('Could not select the requested mailbox.');
            }

            $header = $imap->fetchHeader($mailbox, $uid, true, true);
            if (!$header || !is_object($header)) {
                throw new RuntimeException('The message no longer exists in this mailbox.');
            }

            $from = $this->message_header_value($header, 'from') ?: $this->raw_header_value($imap, $mailbox, $uid, 'from');
            $reply_to = $this->message_header_value($header, 'reply-to') ?: $this->raw_header_value($imap, $mailbox, $uid, 'reply-to');
            $to_header = $this->message_header_value($header, 'to');
            $cc_header = $this->message_header_value($header, 'cc');
            $subject = $this->message_header_value($header, 'subject');
            $date = (string) ($header->date ?? $header->internaldate ?? '');

            $message_id = trim((string) ($header->messageID ?? $this->raw_header_value($imap, $mailbox, $uid, 'message-id')));
            $references = trim((string) ($header->references ?? $this->raw_header_value($imap, $mailbox, $uid, 'references')));

            $reply_subject = preg_match('/^re:/i', $subject) ? $subject : 'Re: ' . ($subject !== '' ? $subject : '(no subject)');
            $primary_recipient = $reply_to !== '' ? $reply_to : $from;

            $to_list = $primary_recipient;
            $cc_list = '';
            if ($reply_all) {
                $own_email = strtolower((string) ($this->account['email'] ?? ''));
                $all_other = $this->filter_out_address(
                    implode(', ', array_filter([$to_header, $cc_header])),
                    [$own_email, strtolower($this->extract_email($primary_recipient))]
                );
                $cc_list = $all_other;
            }

            $plain_quote = '';
            $structure = $header->bodystructure ?? $imap->getStructure($mailbox, $uid, true);
            $parts = [];
            $fallback_parts = [];
            if (is_array($structure) && $structure) {
                $this->collect_text_parts($structure, '', $parts, $fallback_parts);
            } else {
                $fallback_parts[] = [
                    'part'     => '',
                    'type'     => 'text/plain',
                    'encoding' => strtolower((string) ($header->encoding ?? '')),
                    'charset'  => (string) ($header->charset ?? ''),
                ];
            }

            $candidates = $this->order_candidate_parts($parts, $fallback_parts, ['text/plain', 'text/html']);
            foreach ($candidates as $candidate) {
                $raw_body = $this->fetch_part_body_robust($imap, $mailbox, $uid, $candidate, 1048576);
                if (!is_string($raw_body) || trim($raw_body) === '') {
                    continue;
                }
                $decoded = $this->decode_transfer_body_if_needed($raw_body, $candidate['encoding'] ?? '', $candidate['type']);
                $charset = $candidate['charset'] !== '' ? $candidate['charset'] : (string) ($header->charset ?? 'UTF-8');
                $utf8_body = $this->convert_to_utf8($decoded, $charset);
                if ($candidate['type'] === 'text/html') {
                    $utf8_body = $this->html_to_plain_text($utf8_body);
                }
                $plain_quote = trim($utf8_body);
                if ($plain_quote !== '') {
                    break;
                }
            }

            $new_references = trim(implode(' ', array_filter([$references, $message_id])));
            $quoted_lines = [];
            foreach (explode("\n", str_replace("\r\n", "\n", $plain_quote)) as $line) {
                $quoted_lines[] = '> ' . $line;
            }

            $attribution = sprintf('On %s, %s wrote:', $date ?: 'earlier', $from ?: 'sender');
            $quoted_body = "\n\n" . $attribution . "\n" . implode("\n", $quoted_lines);

            return [
                'uid'         => $uid,
                'folder'      => $mailbox,
                'to'          => $to_list,
                'cc'          => $cc_list,
                'subject'     => $reply_subject,
                'in_reply_to' => $message_id,
                'references'  => $new_references,
                'quoted_body' => $quoted_body,
                'orig_from'   => $from,
                'orig_date'   => $date,
                'orig_subject'=> $subject,
            ];
        }, 12);
    }

    /** Append a sent MIME message into the originating account's Sent folder if found. */
    public function append_sent_message(string $raw_mime): void
    {
        if ($raw_mime === '') {
            return;
        }

        try {
            $this->with_connection(function (rcube_imap_generic $imap) use ($raw_mime): void {
                $folders = $imap->listMailboxes('', '*') ?: [];
                $sent = $this->find_special_folder($imap, $folders, '\\sent', ['Sent', 'INBOX.Sent', 'Sent Items', 'Sent Messages']);
                if ($sent !== null) {
                    $imap->append($sent, $raw_mime, ['SEEN']);
                }
            });
        } catch (Throwable $e) {
            // Non-fatal if Sent append is unsupported by a specific server.
        }
    }

    private function resolve_unified_mailbox(rcube_imap_generic $imap, string $unified_folder): ?string
    {
        $folder = strtolower(trim($unified_folder));
        if ($folder === '' || $folder === 'inbox' || $folder === 'unread' || $folder === 'flagged') {
            return 'INBOX';
        }
        $folders = $imap->listMailboxes('', '*') ?: [];
        if ($folder === 'sent') {
            return $this->find_special_folder($imap, $folders, '\\sent', ['Sent', 'INBOX.Sent', 'Sent Items', 'Sent Messages']);
        }
        if ($folder === 'trash') {
            return $this->find_special_folder($imap, $folders, '\\trash', ['Trash', 'INBOX.Trash', 'Deleted Items', 'Deleted', 'Bin']);
        }
        return 'INBOX';
    }

    private function with_connection(callable $fn, ?int $override_timeout = null)
    {
        $password = $this->account['password'];
        if (!empty($this->account['encrypted'])) {
            $password = $this->rc->decrypt($password);
        }
        if (!is_string($password) || $password === '') {
            throw new RuntimeException('Could not decrypt the stored IMAP password.');
        }

        $imap = new rcube_imap_generic();
        $options = [
            'port'     => (int) $this->account['port'],
            'ssl_mode' => $this->account['ssl'] ?: null,
            'timeout'  => $override_timeout ?? $this->timeout,
        ];

        try {
            if (!$imap->connect(
                (string) $this->account['host'],
                (string) $this->account['username'],
                $password,
                $options
            )) {
                throw new RuntimeException('IMAP connection or authentication failed.');
            }
            return $fn($imap);
        } finally {
            if ($imap->connected()) {
                $imap->closeConnection();
            }
            unset($password);
        }
    }

    private function find_special_folder(rcube_imap_generic $imap, array $folders, string $special_attr, array $fallback_names): ?string
    {
        foreach ($folders as $folder) {
            $attrs = $imap->data['LIST'][$folder] ?? [];
            if (is_array($attrs)) {
                foreach ($attrs as $attr) {
                    if (strtolower((string) $attr) === $special_attr) {
                        return $folder;
                    }
                }
            }
        }
        foreach ($fallback_names as $candidate) {
            foreach ($folders as $folder) {
                if (strcasecmp($folder, $candidate) === 0) {
                    return $folder;
                }
            }
        }
        return null;
    }

    private function extract_email(string $address_spec): string
    {
        if (preg_match('/<([^<>@\s]+@[^<>@\s]+)>/', $address_spec, $m)) {
            return $m[1];
        }
        return trim($address_spec);
    }

    private function filter_out_address(string $raw_list, array $exclude_emails): string
    {
        $exclude = array_filter(array_map('strtolower', $exclude_emails));
        $items = array_filter(array_map('trim', explode(',', $raw_list)));
        $kept = [];
        foreach ($items as $item) {
            $email = strtolower($this->extract_email($item));
            if ($email !== '' && !in_array($email, $exclude, true)) {
                $kept[] = $item;
            }
        }
        return implode(', ', $kept);
    }

    private function has_flag(array $flags, string $wanted): bool
    {
        foreach ($flags as $key => $value) {
            $key_name = strtolower(ltrim((string) $key, "\\"));
            $value_name = is_scalar($value) ? strtolower(ltrim((string) $value, "\\")) : '';
            if ($key_name === $wanted && $this->flag_enabled($value)) {
                return true;
            }
            if ($value_name === $wanted || $value_name === 'system_' . $wanted) {
                return true;
            }
        }
        return false;
    }

    private function flag_enabled($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value !== 0;
        }
        return in_array(strtolower(trim((string) $value)), ['true', 'yes', 'on'], true);
    }

    private function header_value($header, string $name): string
    {
        return $this->message_header_value($header, $name);
    }

    private function normalize_header_component($value): string
    {
        if (is_object($value)) {
            $address = method_exists($value, 'mailto') ? (string) $value->mailto() : '';
            if ($address === '' && isset($value->email) && is_scalar($value->email)) {
                $address = (string) $value->email;
            }
            if ($address === '' && isset($value->address) && is_scalar($value->address)) {
                $address = (string) $value->address;
            }

            $name = isset($value->name) && is_scalar($value->name) ? (string) $value->name : '';
            if ($name === '' && isset($value->string) && is_scalar($value->string)) {
                $candidate = (string) $value->string;
                if ($candidate !== $address) {
                    $name = $candidate;
                }
            }

            if ($address !== '') {
                $name = $this->decode_header_text($name);
                return $name !== '' ? $name . ' <' . $address . '>' : $address;
            }
            if (isset($value->string) && is_scalar($value->string)) {
                $value = (string) $value->string;
            } else {
                return '';
            }
        }

        if (!is_scalar($value)) {
            return '';
        }

        return $this->decode_header_text((string) $value);
    }

    private function decode_header_text(string $value): string
    {
        if (class_exists('rcube_mime') && $value !== '') {
            $value = rcube_mime::decode_mime_string($value);
        }
        return trim(strip_tags($value));
    }

    private function collect_text_parts(
        array $node,
        string $path,
        array &$parts,
        array &$fallback_parts = [],
        bool $in_attachment = false
    ): void {
        // Multipart node: child parts are arrays starting at index 0.
        if (isset($node[0]) && is_array($node[0])) {
            $index = 0;
            while (isset($node[$index]) && is_array($node[$index])) {
                $part_id = $path === '' ? (string) ($index + 1) : $path . '.' . ($index + 1);
                $this->collect_text_parts($node[$index], $part_id, $parts, $fallback_parts, $in_attachment);
                $index++;
            }
            return;
        }

        $is_attachment = $in_attachment || $this->is_attachment_disposition($node);
        $type = strtolower(trim((string) ($node[0] ?? '')));
        $subtype = strtolower(trim((string) ($node[1] ?? '')));

        // Embedded message/rfc822 (.eml) carries its sub-message BODYSTRUCTURE at index 8.
        if ($type === 'message' && $subtype === 'rfc822' && isset($node[8]) && is_array($node[8])) {
            $sub = $node[8];
            if (isset($sub[0]) && is_array($sub[0])) {
                $this->collect_text_parts($sub, $path, $parts, $fallback_parts, $is_attachment);
            } else {
                $sub_path = $path !== '' ? $path . '.1' : '1';
                $this->collect_text_parts($sub, $sub_path, $parts, $fallback_parts, $is_attachment);
            }
            return;
        }

        if ($type === 'text' && in_array($subtype, ['plain', 'html'], true)) {
            $params = $this->parse_bodystructure_params($node[2] ?? null);
            $charset = (string) ($params['charset'] ?? '');
            $encoding = strtolower(trim((string) ($node[5] ?? '')));

            $entry = [
                'part'     => $path,
                'type'     => 'text/' . $subtype,
                'encoding' => $encoding,
                'charset'  => $charset,
            ];

            if ($is_attachment) {
                $fallback_parts[] = $entry;
            } else {
                $parts[] = $entry;
            }
        }
    }

    private function collect_attachments(array $node, string $path, array &$attachments): void
    {
        if (isset($node[0]) && is_array($node[0])) {
            $index = 0;
            while (isset($node[$index]) && is_array($node[$index])) {
                $part_id = $path === '' ? (string) ($index + 1) : $path . '.' . ($index + 1);
                $this->collect_attachments($node[$index], $part_id, $attachments);
                $index++;
            }
            return;
        }

        $type = strtolower(trim((string) ($node[0] ?? '')));
        $subtype = strtolower(trim((string) ($node[1] ?? '')));
        $mime = $type !== '' && $subtype !== '' ? $type . '/' . $subtype : '';
        $cparams = $this->parse_bodystructure_params($node[2] ?? null);
        $dparams = $this->extract_disposition_params($node);
        $filename = (string) ($dparams['filename'] ?? $cparams['name'] ?? '');
        $is_att = $this->is_attachment_disposition($node) || ($filename !== '' && $type !== 'text') || $mime === 'message/rfc822';

        if ($is_att && $mime !== '') {
            $attachments[] = [
                'part'     => $path !== '' ? $path : '1',
                'filename' => $filename !== '' ? $this->decode_header_text($filename) : ($mime === 'message/rfc822' ? 'message.eml' : 'attachment'),
                'mimetype' => $mime,
                'size'     => (int) ($node[6] ?? 0),
            ];
        }
    }

    private function is_attachment_disposition(array $node): bool
    {
        foreach ([8, 9, 10, 11] as $idx) {
            $disposition = $node[$idx] ?? null;
            if (is_array($disposition) && isset($disposition[0]) && is_string($disposition[0])) {
                if (strtolower($disposition[0]) === 'attachment') {
                    return true;
                }
            }
        }
        return false;
    }

    private function extract_disposition_params(array $node): array
    {
        foreach ([8, 9, 10, 11] as $idx) {
            $disposition = $node[$idx] ?? null;
            if (is_array($disposition) && isset($disposition[0]) && is_string($disposition[0])) {
                $disp_type = strtolower($disposition[0]);
                if (in_array($disp_type, ['attachment', 'inline'], true) && isset($disposition[1]) && is_array($disposition[1])) {
                    return $this->parse_bodystructure_params($disposition[1]);
                }
            }
        }
        return [];
    }

    private function parse_bodystructure_params($raw): array
    {
        $out = [];
        if (!is_array($raw)) {
            return $out;
        }
        // IMAP BODYSTRUCTURE stores parameters as indexed [key0, val0, key1, val1, ...].
        if (array_is_list($raw)) {
            $count = count($raw);
            for ($i = 0; $i + 1 < $count; $i += 2) {
                if (is_scalar($raw[$i]) && is_scalar($raw[$i + 1])) {
                    $out[strtolower(trim((string) $raw[$i]))] = trim((string) $raw[$i + 1]);
                }
            }
            return $out;
        }
        foreach ($raw as $k => $v) {
            if (is_scalar($k) && is_scalar($v)) {
                $out[strtolower(trim((string) $k))] = trim((string) $v);
            }
        }
        return $out;
    }

    private function order_candidate_parts(array $parts, array $fallback_parts, array $priority): array
    {
        $ordered = [];
        foreach ([$parts, $fallback_parts] as $group) {
            foreach ($priority as $wanted) {
                foreach ($group as $part) {
                    if ($part['type'] === $wanted) {
                        $ordered[] = $part;
                    }
                }
            }
        }
        return $ordered;
    }

    private function has_plain_candidate(array $candidates, array $current): bool
    {
        $passed = false;
        foreach ($candidates as $c) {
            if ($c === $current) {
                $passed = true;
                continue;
            }
            if ($passed && $c['type'] === 'text/plain') {
                return true;
            }
        }
        return false;
    }

    private function fetch_part_body_robust(
        rcube_imap_generic $imap,
        string $mailbox,
        int $uid,
        array $part,
        int $max_bytes = 2097152
    ): ?string {
        $part_path = trim((string) ($part['part'] ?? ''));
        $encoding = strtolower(trim((string) ($part['encoding'] ?? '')));

        $section_candidates = $part_path !== '' ? [$part_path] : ['1', 'TEXT', ''];
        foreach ($section_candidates as $section) {
            $body = $imap->handlePartBody(
                $mailbox,
                $uid,
                true,
                $section,
                $encoding !== '' ? $encoding : null,
                null,
                null,
                false,
                $max_bytes
            );
            if (is_string($body) && $body !== '') {
                return $body;
            }
            // Retry raw fetch without server-side/stream transfer decoding if handlePartBody returned false/empty.
            if ($encoding !== '') {
                $raw = $imap->handlePartBody($mailbox, $uid, true, $section, null, null, null, false, $max_bytes);
                if (is_string($raw) && $raw !== '') {
                    return $raw;
                }
            }
        }

        return null;
    }

    private function convert_to_utf8(string $body, string $charset): string
    {
        $charset = strtoupper(trim($charset, " \t\r\n\"'")) ?: 'UTF-8';
        $target = defined('RCUBE_CHARSET') ? RCUBE_CHARSET : 'UTF-8';

        if (class_exists('rcube_charset')) {
            if ($charset !== '' && $charset !== $target) {
                $converted = rcube_charset::convert($body, $charset, $target);
                if (is_string($converted) && $converted !== '') {
                    $body = $converted;
                }
            }
            return rcube_charset::clean($body);
        }

        if ($charset !== $target && function_exists('mb_convert_encoding')) {
            $converted = @mb_convert_encoding($body, $target, $charset);
            if (is_string($converted) && $converted !== '') {
                $body = $converted;
            }
        }
        return $body;
    }

    private function wash_email_html(string $html, bool $load_remote_images, bool &$has_remote_images): string
    {
        $target = defined('RCUBE_CHARSET') ? RCUBE_CHARSET : 'UTF-8';
        $meta = '<meta charset="' . $target . '" />';
        // Strip old charset meta tags (which often conflict after UTF-8 conversion) and inject UTF-8 head meta.
        $prepared = preg_replace('/<meta[^>]+charset=[a-z0-9_"\'\s-]+[^>]*>/Ui', '', $html);
        $prepared = preg_replace('/(<head[^>]*>)/Ui', '$1' . $meta, $prepared, 1, $rcount);
        if (!$rcount) {
            if (($pos = stripos($prepared, '<html')) === false) {
                $prepared = '<html><head>' . $meta . '</head>' . $prepared;
            } else {
                $end = strpos($prepared, '>', $pos);
                if ($end !== false) {
                    $prepared = substr_replace($prepared, '<head>' . $meta . '</head>', $end + 1, 0);
                }
            }
        }

        $blocked_src = (isset($this->rc->output) && method_exists($this->rc->output, 'asset_url'))
            ? $this->rc->output->asset_url('program/resources/blocked.gif')
            : 'program/resources/blocked.gif';

        $wash_opts = [
            'show_washed'     => false,
            'add_comments'    => false,
            'allow_remote'    => $load_remote_images,
            'blocked_src'     => $blocked_src,
            'html_elements'   => ['body'],
            'ignore_elements' => ['script', 'applet', 'embed', 'style'],
            'charset'         => $target,
        ];

        $washed = '';
        try {
            $washer = new rcube_washtml($wash_opts);
            $washed = (string) $washer->wash($prepared);
            if (!empty($washer->extlinks)) {
                $has_remote_images = true;
            }
        } catch (Throwable $e) {
            $washed = '';
        }

        if (trim(strip_tags($washed)) === '' && stripos($washed, '<img') === false) {
            return '';
        }

        return $washed;
    }

    private function html_to_plain_text(string $html): string
    {
        $target = defined('RCUBE_CHARSET') ? RCUBE_CHARSET : 'UTF-8';
        $clean = preg_replace('/<(?:style|script|head)\b[^>]*>.*?<\/(?:style|script|head)>/is', '', $html);
        $clean = preg_replace('/<(?:br|p|div|li|tr|h[1-6])\b[^>]*>/i', "\n", (string) $clean);
        $text = strip_tags((string) $clean);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, $target);
        $text = preg_replace("/\n{3,}/", "\n\n", str_replace("\r\n", "\n", $text));
        return trim((string) $text);
    }

    private function message_header_value($header, string $name): string
    {
        $value = $header->$name ?? null;
        $normalized = $this->normalize_header_value($value);
        if ($normalized !== '') {
            return $normalized;
        }

        foreach (['others', 'headers'] as $container) {
            if (isset($header->$container) && is_array($header->$container)) {
                foreach ($header->{$container} as $key => $candidate) {
                    if (strtolower((string) $key) === $name) {
                        $normalized = $this->normalize_header_value($candidate);
                        if ($normalized !== '') {
                            return $normalized;
                        }
                    }
                }
            }
        }

        $address_field = $name . 'address';
        if (isset($header->$address_field) && is_scalar($header->$address_field)) {
            return $this->decode_header_text((string) $header->$address_field);
        }

        return '';
    }

    private function raw_header_value($imap, string $mailbox, int $uid, string $name): string
    {
        if (!method_exists($imap, 'fetchPartHeader')) {
            return '';
        }

        $raw = $imap->fetchPartHeader($mailbox, $uid, true);
        if (!is_string($raw) || $raw === '') {
            return '';
        }

        $unfolded = preg_replace("/\r?\n[\t ]+/", ' ', $raw);
        if (!preg_match('/(?:^|\r?\n)' . preg_quote($name, '/') . ':\s*([^\r\n]*)/i', $unfolded, $match)) {
            return '';
        }

        $value = trim($match[1]);
        if ($value === '') {
            return '';
        }
        if (class_exists('rcube_mime')) {
            $value = rcube_mime::decode_mime_string($value);
        }
        $value = trim($value);
        if (preg_match('/^<([^<>]+)>$/', $value, $address)) {
            return trim($address[1]);
        }

        return $value;
    }

    private function normalize_header_value($value): string
    {
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                $part = $this->normalize_header_component($item);
                if ($part !== '') {
                    $parts[] = $part;
                }
            }
            return trim(implode(', ', $parts));
        }

        return $this->normalize_header_component($value);
    }

    private function decode_transfer_body_if_needed(string $body, $encoding, string $mime_type): string
    {
        $encoding = strtolower(trim((string) $encoding));
        if (in_array($encoding, ['quoted-printable', '4'], true)) {
            if (preg_match('/=(?:\r?\n|[0-9A-F]{2})/i', $body)) {
                return quoted_printable_decode($body);
            }
            return $body;
        }

        if (!in_array($encoding, ['base64', '3'], true)) {
            return $body;
        }

        if (preg_match('/<\s*(?:!doctype|html|body|table|div|p|span|br|a)\b/i', $body)) {
            return $body;
        }

        $compact = preg_replace('/\s+/', '', $body);
        if ($compact === '' || !preg_match('/^[A-Za-z0-9+\/=]+$/', $compact)) {
            return $body;
        }

        $decoded = base64_decode($compact, true);
        if ($decoded === false || $decoded === '') {
            return $body;
        }

        if ($mime_type === 'text/html' && !preg_match('/[<>\r\n\t\x20-\x7E]/', $decoded)) {
            return $body;
        }

        return $decoded;
    }
}
