# Changelog

All notable changes to Unified Inbox are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.2] - 2026-11-29

### Fixed
- Fixed message bodies failing to render for single-part, `quoted-printable`, `base64`, non-UTF-8 (`BODYSTRUCTURE` parameter pair charset parsing), and `message/rfc822` (`.eml`) messages.
- Hardened `rcube_washtml` HTML sanitization for Roundcube 1.7 / PHP 8.4 (`<meta charset="UTF-8" />` normalization, UTF-8 scrubbing, and automatic fallback to `text/plain` or extracted text when HTML sanitization returns empty).
- Removed the redundant "Accounts included" section from `#layout-sidebar` and moved account selection access directly to the sidebar header settings action.
- Refined Elastic DOM structure and styles (`#message-header`, `#message-objects`, `#attachment-list`, `#messagelist`, and toolbar actions) for closer native integration.

## [0.2.1] - 2026-11-29

### Fixed
- Integrated Unified Inbox into Roundcube Elastic's native 4-pane mail shell (`#layout-sidebar`, `#layout-list`, `#layout-content`) via `skins/elastic/templates/unified_inbox.html`, including support for Elastic child skins via `skin_extends`.
- Restored and hardened `Unified Inbox` inside Gecka `ident_switch`'s `#plugin-ident_switch-account` dropdown using capture-phase `change` interception so it works regardless of plugin load order in `$config['plugins']`.
- Removed obsolete `templates/plugin.html` and avoided duplicate `unified_inbox.js` inclusion.
- Added unified virtual folders (`Unified Inbox`, `Unread`, `Flagged`, `Sent`, `Trash`) and sidebar account filtering.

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
