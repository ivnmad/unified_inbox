<?php

/**
 * Reads the primary account session and enabled Gecka separate-account rows.
 *
 * Gecka does not expose a public account-provider API in the inspected source.
 * This adapter deliberately isolates the schema/session dependency.
 */
class UnifiedInboxAccountProvider
{
    private rcmail $rc;

    public function __construct(rcmail $rc)
    {
        $this->rc = $rc;
    }

    public function get_accounts(): array
    {
        $accounts = [];

        $primary = $this->get_primary_account();
        if ($primary) {
            $accounts[] = $primary;
        }

        if (!class_exists('ident_switch')) {
            return $accounts;
        }

        $table = $this->rc->db->table_name('ident_switch');
        $identities_table = $this->rc->db->table_name('identities');

        // Inspect optional SMTP columns safely so schema variations across
        // Gecka ident_switch versions never break account discovery.
        $columns = $this->table_columns($table);
        $select = [
            'isw.id',
            'isw.iid',
            'isw.label',
            'isw.username',
            'isw.password',
            'isw.imap_host',
            'isw.imap_port',
            'isw.flags',
            'ii.email AS identity_email',
            'ii.name AS identity_name',
        ];
        foreach (['smtp_host', 'smtp_port', 'smtp_user', 'smtp_pass'] as $opt_col) {
            if (isset($columns[$opt_col])) {
                $select[] = 'isw.' . $opt_col;
            }
        }

        $sql = 'SELECT ' . implode(', ', $select)
            . ' FROM ' . $table . ' isw '
            . 'INNER JOIN ' . $identities_table . ' ii ON isw.iid = ii.identity_id '
            . 'WHERE isw.user_id = ? AND (isw.flags & 1) > 0 AND isw.parent_id IS NULL '
            . 'ORDER BY isw.id';

        $query = $this->rc->db->query($sql, $this->rc->user->ID);
        while ($row = $this->rc->db->fetch_assoc($query)) {
            $host_info = $this->parse_host((string) ($row['imap_host'] ?: 'localhost'));
            $username = trim((string) ($row['username'] ?? ''));

            if ($username === '' && class_exists('ident_switch') && method_exists('ident_switch', 'resolve_username')) {
                $username = ident_switch::resolve_username((int) $row['iid'], $username);
            }
            if ($username === '') {
                $username = (string) $row['identity_email'];
            }

            $label = trim((string) ($row['label'] ?? ''));
            if ($label === '') {
                $label = $username ?: (string) $row['identity_email'];
            }

            $ssl = $host_info['ssl'] ?: (((int) $row['flags'] & 4) ? 'tls' : null);
            $smtp_host_raw = (string) ($row['smtp_host'] ?? '');
            $smtp_info = $smtp_host_raw !== '' ? $this->parse_host($smtp_host_raw) : ['host' => '', 'ssl' => null];
            $smtp_ssl = $smtp_info['ssl'] ?: (((int) $row['flags'] & 8) ? 'tls' : null);

            $accounts[] = [
                'key'           => 'gecka:' . (int) $row['id'],
                'label'         => $label,
                'email'         => (string) ($row['identity_email'] ?? $username),
                'identity_name' => (string) ($row['identity_name'] ?? ''),
                'host'          => $host_info['host'],
                'ssl'           => $ssl,
                'port'          => (int) ($row['imap_port'] ?: ($ssl === 'ssl' ? 993 : 143)),
                'username'      => $username,
                'password'      => (string) $row['password'],
                'encrypted'     => true,
                'smtp_host'     => $smtp_info['host'],
                'smtp_ssl'      => $smtp_ssl,
                'smtp_port'     => (int) ($row['smtp_port'] ?? ($smtp_ssl === 'ssl' ? 465 : 587)),
                'smtp_user'     => (string) ($row['smtp_user'] ?? $username),
                'smtp_pass'     => (string) ($row['smtp_pass'] ?? $row['password']),
                'smtp_encrypted'=> true,
                'source'        => 'gecka',
                'iid'           => (int) $row['iid'],
            ];
        }

        return $accounts;
    }

    private function get_primary_account(): ?array
    {
        $postfix = '_iswitch';
        $username = (string) ($this->rc->user->data['username'] ?? '');
        if ($username === '') {
            return null;
        }

        // Gecka sets iid_iswitch to -1 when the user switches back to the
        // primary mailbox. Always prefer the active session credentials when
        // the primary mailbox is active; otherwise use the _iswitch snapshot.
        $active_username = (string) ($_SESSION['username'] ?? '');
        $active_iid = $_SESSION['iid' . $postfix] ?? null;
        $primary_is_active = ($active_username !== '' && strcasecmp($active_username, $username) === 0)
            || (is_numeric($active_iid) && (int) $active_iid === -1);

        if ($primary_is_active) {
            $password = $_SESSION['password'] ?? null;
            $encrypted = true;

            if (!is_string($password) || $password === '') {
                $password = method_exists($this->rc, 'get_user_password')
                    ? $this->rc->get_user_password()
                    : null;
                $encrypted = false;
            }

            $host = (string) ($_SESSION['storage_host'] ?? 'localhost');
            $ssl = $_SESSION['storage_ssl'] ?? null;
            $port = (int) ($_SESSION['storage_port'] ?? 143);
        } else {
            $password = $_SESSION['password' . $postfix] ?? null;
            if (!is_string($password) || $password === '') {
                return null;
            }

            $encrypted = true;
            $host = (string) ($_SESSION['storage_host' . $postfix] ?? 'localhost');
            $ssl = $_SESSION['storage_ssl' . $postfix] ?? null;
            $port = (int) ($_SESSION['storage_port' . $postfix] ?? 143);
        }

        if (!is_string($password) || $password === '') {
            return null;
        }

        $parsed = $this->parse_host($host);
        if ($parsed['ssl']) {
            $ssl = $parsed['ssl'];
        }

        $identity = $this->rc->user->get_identity();
        $email = trim((string) ($identity['email'] ?? ''));
        $label = $email !== '' ? $email : $username;

        $smtp_server = (string) $this->rc->config->get('smtp_server', '');
        $smtp_parsed = $smtp_server !== '' ? $this->parse_host($smtp_server) : ['host' => '', 'ssl' => null];
        $smtp_port = (int) $this->rc->config->get('smtp_port', 587);

        return [
            'key'           => 'primary:0',
            'label'         => $label,
            'email'         => $email !== '' ? $email : $username,
            'identity_name' => (string) ($identity['name'] ?? ''),
            'host'          => $parsed['host'],
            'ssl'           => $ssl,
            'port'          => $port ?: ($ssl === 'ssl' ? 993 : 143),
            'username'      => $username,
            'password'      => $password,
            'encrypted'     => $encrypted,
            'smtp_host'     => $smtp_parsed['host'],
            'smtp_ssl'      => $smtp_parsed['ssl'],
            'smtp_port'     => $smtp_port ?: 587,
            'smtp_user'     => (string) $this->rc->config->get('smtp_user', $username),
            'smtp_pass'     => $password,
            'smtp_encrypted'=> $encrypted,
            'source'        => 'primary',
            'iid'           => (int) ($identity['identity_id'] ?? 0),
        ];
    }

    private function table_columns(string $table): array
    {
        $columns = [];
        try {
            if (method_exists($this->rc->db, 'list_cols')) {
                $cols = $this->rc->db->list_cols($table);
                if (is_array($cols)) {
                    foreach ($cols as $col) {
                        $columns[strtolower((string) $col)] = true;
                    }
                }
            }
        } catch (Throwable $e) {
            // Fall back to base columns only.
        }
        return $columns;
    }

    private function parse_host(string $host): array
    {
        $ssl = null;
        if (stripos($host, 'ssl://') === 0) {
            $ssl = 'ssl';
            $host = substr($host, 6);
        } elseif (stripos($host, 'tls://') === 0) {
            $ssl = 'tls';
            $host = substr($host, 6);
        }
        return ['host' => $host, 'ssl' => $ssl];
    }
}
