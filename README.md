# Author or User Image

[![CI](https://github.com/alimuzzaman/author-or-user-image/actions/workflows/ci.yml/badge.svg)](https://github.com/alimuzzaman/author-or-user-image/actions/workflows/ci.yml)

Use a local avatar or profile picture for registered WordPress users, with a site default and a Gravatar alternative for those accounts.

## Features

- Self-service avatar upload and removal (`Users > Author or User Image` and standard WordPress **Profile** / **Edit User** screens), with a focal-point and zoom crop picker that works without JavaScript as a center crop.
- Front-end **Avatar upload** block (`author-or-user-image/avatar-upload`) and `[author_or_user_image_upload]` shortcode with configurable display and label attributes (`showPreview`, `previewSize`, `alignment`, `uploadLabel`, `removeLabel`, `loginLabel`).
- Per-site upload eligibility policy allowing all users who can read or selected roles only, plus per-user block controls and rate limits.
- Square `zmai-avatar` (1x) and `zmai-avatar-2x` renditions stored as private Media Library attachments, with descriptive metadata stripped by default (retaining ICC color data). Avatar attachments are hidden from the Media Library unless `zmai_show_avatars_in_media_library` returns `true`.
- A site default avatar and optional default avatars per role.
- Local-only mode that never requests Gravatar and serves the role or site default, a bundled silhouette SVG, or SVG initials built from public display names.
- A **Local Avatar** column, `Has local avatar` / `Avatar blocked` views, and bulk actions (remove avatar, block or allow uploads) on the core Users list.
- Site-scoped REST API under `/wp-json/author-or-user-image/v1/` with capability, policy, rate-limit, and multisite membership enforcement (on multisite, REST self-service endpoints and WordPress Profile / Edit User screens require current-site membership, while the default "all users who can read" setting retains WordPress's `read` capability behavior on the dashboard page and front-end form).
- Importer for local avatars from Simple Local Avatars, One User Avatar / WP User Avatar, WP User Avatars, and User Profile Picture / Metronet in admin and via WP-CLI (`wp zmai import`).
- `wp zmai regenerate` to rebuild squares after the configured avatar size changes. Each avatar keeps its saved crop.
- Read-only lifecycle lock diagnostics under **Users > Avatar Management > Settings** and exact-token WP-CLI recovery commands (`wp zmai locks`).
- Photos larger than the upload limits are shrunk in the browser before upload, so a phone photo no longer fails with a size error.
- `wp zmai gravatar import` copies existing Gravatar images into the site as local avatars. It is the only feature that contacts an external service, and it runs only when an operator starts it.
- Actions for developers: `zmai_avatar_saved`, `zmai_avatar_removed` and `zmai_avatar_block_changed` fire after a user's avatar was stored or removed, or uploads were disabled or allowed for a user.
- `wp zmai avatar set|remove|list` to set a user's avatar from a file on the server, remove it, or list the users who have one, and `wp zmai avatar block|unblock|blocked` to disable or allow uploads for a user. `wp zmai avatar import-csv` sets the avatars of many users from a CSV file, and `wp zmai avatar export` writes such a file with the images. `wp zmai avatar verify` checks that every avatar still has its files.
- `wp zmai status` for a one-screen summary of versions, counts and settings.
- `wp zmai settings list|set` to read and change the plugin settings from the command line.
- Background data upgrades through WP-Cron, `wp zmai upgrade`, and **Tools > Site Health** checks for image support and upgrade state.
- Personal-data export/erasure integration, multisite-safe cleanup on account deletion, and optional opted-in uninstall cleanup.

## REST API (`author-or-user-image/v1`)

| Method & Route | Access | Purpose |
| --- | --- | --- |
| `GET /avatars` | `manage_options` | Paginated list of users with local avatars (`role`, `page`, `per_page`, `size`) |
| `GET /avatars/{user_id}` | Self (`read`) or `manage_options` + `edit_user` | Read a user's local avatar state and upload eligibility |
| `POST /avatars/{user_id}` | Self (policy + rate limit) or `manage_options` + `edit_user` | Upload/replace a user's avatar (`file` or `user_avatar`, optional `crop_x`, `crop_y`, `crop_zoom`) |
| `DELETE /avatars/{user_id}` | Self (`read`) or `manage_options` + `edit_user` | Remove a user's local avatar |
| `GET/POST/DELETE /default` | `manage_options` | Read, upload (`file` or `default_avatar`), or remove the site default avatar |
| `GET/POST /blocked`, `DELETE /blocked/{user_id}` | `manage_options` (+ `edit_user` on target) | List, block, or unblock users |
| `POST /bulk` | `manage_options` (+ `edit_user` per target) | Bulk `delete`, `block`, or `unblock` for up to 50 `user_ids` |
| `GET /role-defaults`, `POST/DELETE /role-defaults/{role}` | `manage_options` | List, upload (`file` or `role_avatar`), or remove a role's default avatar |
| `GET/POST /settings` | `manage_options` | Read or update `upload_policy`, `local_only_mode`, `avatar_size`, and `delete_data_on_uninstall` |
| `GET /initials` | Public | SVG initials image for local-only mode (`i` = one or two characters, `c` = palette index 0 to 11) |

## WP-CLI

```sh
wp zmai import sources [--all] [--format=table|json|csv|yaml]
wp zmai import status [--format=table|json|yaml]
wp zmai import run <source> [--max-batches=<n>] [--format=table|json]
wp zmai import pause|resume|retry|finish [--format=table|json]
wp zmai locks list [--show-tokens] [--format=table|json|csv|yaml]
wp zmai locks unlock <name> --token=<exact-token> --yes
wp zmai regenerate [--user-ids=<ids>] [--default-only] [--role=<slug>] [--force] [--dry-run] [--format=table|json]
wp zmai upgrade [--passes=<n>] [--format=table|json]
wp zmai avatar set <user> <file> [--format=table|json]
wp zmai avatar remove <user> [--yes]
wp zmai avatar list [--format=table|json|csv|ids|count]
wp zmai gravatar import [--user-ids=<ids>] [--role=<slug>] [--limit=<n>] [--start-after=<user-id>] [--rating=g|pg|r|x] [--dry-run] [--yes] [--format=table|json]
wp zmai avatar block <user> [--yes]
wp zmai avatar unblock <user>
wp zmai avatar blocked [--format=table|json|csv|ids|count]
wp zmai settings list [--format=table|json|csv]
wp zmai settings set <avatar_size|upload_policy|upload_roles|local_only_mode|delete_data_on_uninstall> <value>
wp zmai status [--format=table|json]
wp zmai avatar import-csv <file> [--base-dir=<dir>] [--skip-existing] [--dry-run] [--format=table|json]
wp zmai avatar export <dir> [--force] [--format=table|json]
wp zmai avatar verify [--fix] [--all] [--format=table|json|csv|count]
```

## Shortcode & Block Attributes

```text
[author_or_user_image_upload show_preview="true" preview_size="96" alignment="center" upload_label="Upload photo" remove_label="Remove photo" login_label="Sign in to update your avatar."]
```

Only presentation attributes are honored; user/URL/default attributes are ignored.

```text
[author_or_user_image user="maya" size="128" link="author" class="round"]
```

Shows an avatar. `user` is a user ID or login and defaults to the author of the current post; `size` is 16 to 512 pixels.

## Requirements

- WordPress 6.6 or later (tested up to 7.2)
- PHP 7.4 or later (tested through PHP 8.5)
- GD or Imagick PHP extension (with EXIF support for JPEG uploads)

## Development & Verification

- Release validation and packaging: see [docs/release-checklist.md](docs/release-checklist.md) and run:
  ```sh
  python3 tests/test-release-check.py
  python3 tools/check-release.py --tag 3.7.7 --zip-output /tmp/author-or-user-image.zip
  ```
- Disposable local WordPress test suites (PHP unit/integration, HTTP multipart, concurrency, REST, CLI, and Playwright E2E): see [tests/README.md](tests/README.md) and [tests/e2e/README.md](tests/e2e/README.md).
- Lifecycle recovery documentation: [docs/lifecycle-recovery.md](docs/lifecycle-recovery.md).

## License

GPL-2.0-or-later ([LICENSE.txt](LICENSE.txt)).
