# Changelog

## 1.1.0 (2026-12-28)

### Added

- A six-step setup wizard lets you choose a Deck board, a GitHub Project and sync directions. The mapping is saved only when you activate it.
- Preview likely card, project item, list and status changes before activation or on an existing mapping. The preview excludes comments and individual field changes.
- Choose which side wins when both sides change. The newest change wins by default.
- Review counts for the last ten sync runs per mapping, including errors and warnings.

### Changed

- Refreshed the personal and admin settings for desktop and mobile, with German and English labels.
- Limited preview requests and coordinated previews of existing mappings with sync locks and GitHub cooldowns.
- Added automated checks for Nextcloud 31–36 and an integration test with Deck on Nextcloud 36.

### Fixed

- Background sync now restores the Deck user context and avoids loading attachments during card lookups.
- Archived and deleted Deck cards are skipped. Failed assignee updates produce warnings.
- Failed comment uploads are retried. Duplicate comment uploads are suppressed.
- Improved OAuth token refresh and error handling for inaccessible mappings.

## 1.0.1 (2026-12-27)

Bugfix release.

- Shorten the comment hash so it fits the 64-character `sync_hash` column
  on PostgreSQL and no longer aborts the board sync.

## 1.0.0 (2026-09-23)

First stable release.

- Everything from 0.5.0, hardened through reviews and live tests against
  Nextcloud 36 with Deck 2.x.
- Idempotent bidirectional sync with per-side hashes, duplicate protection,
  rate-limit cooldowns, and best-effort warnings for optional fields.
- Reviewed controller security, user scoping, migration safety, and
  App Store metadata validation.

## 0.5.0 (2026-09-23)

Initial release candidate.

- Bidirectional Deck ↔ GitHub Projects v2 synchronization with configurable direction per field.
- Project draft items and optional GitHub Issues, including conversion of linked drafts.
- Status, labels, assignees, dates, completion state, and comments.
- GitHub OAuth, personal access tokens, and optional GitHub App credentials.
- Scheduled and manual sync, optional webhook, and English/German settings.
- Documentation, demo screenshots, and App Store metadata.
