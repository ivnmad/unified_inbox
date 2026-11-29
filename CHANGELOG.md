# Changelog

## [0.1.14] - 2026-11-29

### Fixed
- Add a last-resort raw RFC 5322 header lookup when Roundcube/IMAP parsed header data does not provide a usable sender. The fallback is used consistently in the merged message list and opened-message header, without substituting the receiving account address.
- Normalize bare angle-bracket sender values such as `<orders@hive.co.uk>` to a readable address.
- Reduce default paragraph margins inside sanitized HTML messages to limit excess vertical whitespace while retaining the message's own table structure and inline formatting.

### Security
- Continue to sanitize message HTML with Roundcube's `rcube_washtml`; remote images remain blocked unless the user explicitly requests them for that message.

## [0.1.13] - 2026-11-28

### Fixed
- Corrected the message-reader subject-header call to use the implemented shared header normalizer. This fixes the fatal undefined-method error that prevented every selected message from opening in v0.1.12.
- Retained the v0.1.12 sender/recipient normalization, guarded transfer-decoding fallback, and per-message remote-image control.

## [0.1.12] - 2026-11-28

### Fixed
- Normalize parsed sender and recipient address objects consistently in both the merged message list and message reader, with fallbacks to alternate Roundcube header representations.
- Add a guarded fallback for base64 text parts when the IMAP body helper returns transfer-encoded content unchanged; already-decoded content is not decoded again.

### Added
- Add a per-message **Load remote images** control. Remote images remain blocked by default and are enabled only after an explicit click for the currently selected message.

### Security
- Continue to pass message HTML through Roundcube's HTML sanitizer in both remote-image modes; no raw message HTML is rendered.


## [0.1.11] - 2026-11-28

### Fixed
- Decode RFC 2047 MIME-encoded subject and sender headers in the merged message summary, matching the decoding already used in the message reader.
- Preserve sender display names and email addresses when Roundcube supplies parsed address objects, rather than displaying only the address or omitting the name.
- Keep decoded long subject and sender text contained within the fixed summary columns.

## [0.1.10] - 2026-11-28

### Fixed
- Constrained the Unified Inbox work area to the available browser height so the message list and reading pane scroll independently instead of scrolling the whole page.
- Added viewport resize handling so the pane height adjusts when the browser window changes size.
- Improved message-list column widths, typography, wrapping, truncation, selected-row styling, and sticky headers/pagination.
- Normalized the reading-pane typography and constrained wide message content, images, and tables to reduce layout breakage.

### Changed
- Documented that the current view uses Roundcube's standard page chrome but is not yet integrated with the native mailbox list/message controller.

## [0.1.9] - 2026-11-28

### Added
- Replaced the separate message-opening navigation flow with an integrated two-pane Unified Inbox view.
- Kept the merged message list visible while displaying the selected message in the reader pane.
- Added responsive layout rules that stack the list and reader on narrower screens.

### Changed
- Message selection now remains on the Unified Inbox action and retains the current page.
- Added a clear-selection link to return the reader pane to its empty state.

### Security
- Continued to validate the selected account against the user's enabled account selection before fetching a message.
- Continued to sanitize HTML message bodies and block remote resources.

## [0.1.8] - 2026-11-28

### Fixed
- Select the primary mailbox's active Roundcube session credentials when Gecka has switched back to the primary account (`iid_iswitch = -1` or the active session username matches the login username).
- Use the preserved `_iswitch` primary credential snapshot only while a secondary Gecka account is active, avoiding stale-snapshot authentication failures after switching back.

All notable changes to Unified Inbox are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.1.7] - 2026-11-28

### Fixed
- Discover the primary mailbox when Unified Inbox is opened directly from the primary account by using Roundcube's `get_user_password()` accessor when no Gecka-preserved primary snapshot exists.
- Avoid decrypting the primary password twice when Roundcube has already returned it in plaintext.
- Retain the Gecka `_iswitch` encrypted primary-session path when the user is currently switched to a secondary account.

### Documentation
- Separate project overview and usage information in `README.md` from version-by-version release notes in `CHANGELOG.md`.

## [0.1.6] - 2026-11-27

### Fixed
- Display the primary account's email address as its account label rather than the user's display name.
- Removed a fragile session-username comparison from primary-account discovery.

## [0.1.5] - 2026-11-27

### Fixed
- Added primary login mailbox discovery when Gecka has not yet created a saved `_iswitch` primary-session snapshot.
- Preserved the saved-primary-session path when Gecka has switched to a secondary account.

## [0.1.4] - 2026-11-27

### Added
- Added a message-reading page opened from the subject link in Unified Inbox.
- Opened messages using the originating account key and account-local IMAP UID in the account's INBOX.
- Added sender, recipients, date, account label, and a sanitized message body to the read-only message view.

### Security
- Sanitized HTML message content with Roundcube's HTML sanitizer and blocked remote resources by default.

## [0.1.3] - 2026-11-27

### Changed
- Replaced raw numeric IMAP flag output with the four independent statuses: **Unread**, **Read**, **Unread Flagged**, and **Read Flagged**.
- Interpreted `\Seen` and `\Flagged` independently.

## [0.1.2] - 2026-11-27

### Fixed
- Registered the `plugin.body` handler expected by Roundcube's built-in plugin template, fixing the blank page.

### Added
- Added a native **Settings → Unified Inbox** entry.
- Added per-user account selection preferences.
- Preserved Gecka's original account-switch handler when a real account is selected in its selector.
- Isolated per-account failures so an unavailable account does not prevent the remaining accounts from loading.
