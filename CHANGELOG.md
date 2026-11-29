# Changelog

All notable changes to Unified Inbox are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.0] - 2026-11-29

### Added
- **Phase 2 Filter & Cache**: Account filter selector, Unread-only toggle, sender/subject search, Refresh button, and `UnifiedInboxCache` per-user session header cache with automatic invalidation.
- **Phase 3 Message Operations**: Mark Read / Mark Unread (`\Seen`), Flag / Unflag (`\Flagged`), Move to any folder on the originating IMAP account, and Delete (Trash move or expunge) via CSRF-protected POST actions.
- **Phase 4 Reply Integration**: `UnifiedInboxMailer` and `plugin.unified_inbox_reply` composer for Reply and Reply All using the originating Roundcube identity, Gecka/Roundcube SMTP configuration, `In-Reply-To` / `References` threading headers, and Sent folder append.
- Configurable `unified_inbox_per_page` and `unified_inbox_cache_ttl` options in `config.inc.php.dist`.

### Security
- Enforced Roundcube CSRF token validation (`$rc->check_request()`) on preference saves, message operations, and reply submissions.
- Retained `rcube_washtml` sanitization and default remote-image blocking.

## [0.1.14] - 2026-11-28

### Fixed
- Preserved raw RFC 5322 `From` header fallback when parsed `from` header objects are empty.
- Normalized bare angle-bracket sender values and tightened HTML paragraph margins.

## [0.1.13] - 2026-11-28

### Fixed
- Corrected message-reader subject-header call to use the shared header normalizer.
