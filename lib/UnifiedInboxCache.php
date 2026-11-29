<?php

/**
 * Short-lived per-user session header cache with explicit invalidation.
 *
 * Keeps Unified Inbox responsive across pagination, filtering, and message
 * reading without storing credentials or message bodies on disk.
 */
class UnifiedInboxCache
{
    private const SESSION_KEY = 'unified_inbox_cache';
    private int $ttl;

    public function __construct(int $ttl = 60)
    {
        $this->ttl = max(0, $ttl);
    }

    public function get(string $account_key, int $limit): ?array
    {
        if ($this->ttl === 0) {
            return null;
        }

        $cache = $_SESSION[self::SESSION_KEY][$account_key] ?? null;
        if (!is_array($cache)) {
            return null;
        }

        $expires_at = (int) ($cache['expires_at'] ?? 0);
        $cached_limit = (int) ($cache['limit'] ?? 0);
        if (time() > $expires_at || $cached_limit < $limit) {
            return null;
        }

        return is_array($cache['messages'] ?? null) ? $cache['messages'] : null;
    }

    public function set(string $account_key, int $limit, array $messages): void
    {
        if ($this->ttl === 0) {
            return;
        }

        if (!isset($_SESSION[self::SESSION_KEY]) || !is_array($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = [];
        }

        $_SESSION[self::SESSION_KEY][$account_key] = [
            'expires_at' => time() + $this->ttl,
            'limit'      => $limit,
            'messages'   => $messages,
        ];
    }

    public function invalidate_account(string $account_key): void
    {
        if (isset($_SESSION[self::SESSION_KEY][$account_key])) {
            unset($_SESSION[self::SESSION_KEY][$account_key]);
        }
    }

    public function invalidate_all(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }
}
