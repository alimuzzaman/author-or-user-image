=== Author or User Image ===
Contributors: alimuzzamanalim
Tags: local avatar, profile picture, gravatar alternative
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 3.7.7
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Use a local avatar or profile picture for registered users, with a site default and a Gravatar alternative for those accounts.

== Description ==

Author or User Image lets registered users upload an image that WordPress uses as their avatar in comments, author boxes, and other places that call the standard avatar functions.

Features include:

* Self-service avatar upload and removal for registered users (`Users > Author or User Image`, standard WordPress Profile / Edit User screens, and front-end block/shortcode), with an interactive focal-point and zoom square crop picker.
* An `[author_or_user_image]` shortcode that shows the avatar of the post author or of a named user.
* An Avatar upload block with live block editor preview and `[author_or_user_image_upload]` shortcode with configurable preview visibility, preview size, alignment, and labels for signed-in visitors.
* An upload setting that allows all users who can read, or only selected roles, on each site.
* High-DPI 1× and 2× square renditions for new uploads and regenerations (`wp zmai regenerate`), without generating avatar crops for unrelated Media Library uploads.
* Optional default avatars per user role and a site-wide default avatar.
* Optional local-only mode that never calls Gravatar, serving role/site defaults, a bundled neutral silhouette SVG, or local initials avatars derived from public display names.
* Plugin-owned avatar attachments hidden from the Media Library by default (customizable with `zmai_show_avatars_in_media_library`).
* Core Users list (`users.php`) Local Avatar status column, administrator filter views (`Has local avatar`, `Avatar blocked`), and bulk actions to remove avatars or block and allow uploads.
* Administrator controls to manage or block individual users on Edit User and `Users > Avatar Management`, with a search box to find a user by login, email address or name, plus read-only lifecycle lock diagnostics under Settings.
* A WordPress REST API (`author-or-user-image/v1`) for authenticated avatar, role-default, block-list, bulk, and settings management.
* An importer for avatars from Simple Local Avatars, One User Avatar, WP User Avatar, WP User Avatars, and User Profile Picture / Metronet, available in admin and via WP-CLI (`wp zmai import`).
* Large photos are shrunk in the browser before upload, so a phone photo over the size limits still works.
* An optional WP-CLI command that copies existing Gravatar images into the site as local avatars (`wp zmai gravatar import`).
* WP-CLI commands to set a user's avatar from a file on the server, remove it, list the users who have one, and disable or allow uploads for a user (`wp zmai avatar`).
* WP-CLI commands to read and change the plugin settings (`wp zmai settings`) and to show a summary of the plugin on a site (`wp zmai status`).
* Personal-data export and erasure integration.
* Upgrade migration for images and blocked-user settings created by older versions.

The plugin does not send image or user data to an external service on its own. One optional command, `wp zmai gravatar import`, contacts Gravatar when a server operator runs it. See **External services** below.

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/author-or-user-image`, or install the plugin through the Plugins screen.
2. Activate **Author or User Image**.
3. Open **Users > Author or User Image** or your WordPress **Profile** screen to upload your avatar.
4. Administrators can set the site default on **Users > Author or User Image**, manage users under **Users > Avatar Management** or **Edit User**, and inspect lifecycle lock status under **Users > Avatar Management > Settings**.
5. To let signed-in visitors upload from a page, add the **Avatar upload** block, or use the `[author_or_user_image_upload]` shortcode on a Classic Editor page.
6. Administrators can import avatars from an older avatar plugin under **Users > Avatar Management > Avatar Migration** or via WP-CLI (`wp zmai import`).

== Frequently Asked Questions ==

= Where are new avatar images stored? =

Version 3.0.0 stores new uploads as WordPress Media Library attachments. Attachments created by the plugin are marked internally so replacement, privacy erasure, and optional uninstall cleanup only delete plugin-managed files.

Since 3.3.1 these attachments have private status. WordPress then refuses to show an avatar attachment, its owner, or the address of its uncropped original to logged-out visitors and to other users without the `read_private_posts` capability. This covers the REST API media routes, `?attachment_id=` addresses and oEmbed. The image files themselves are served like any other upload, so anyone who has a file's address can still open it. File names are random.

= What happens to images from an older version? =

The plugin upgrades its data in the background through WP-Cron after an update. An administrator visit to wp-admin or `wp zmai upgrade` does the same. The plugin imports valid legacy JPG files into the Media Library and keeps the old files as a safe fallback. Existing image-size and blocked-user options are also understood and migrated.

Temporary import failures are retried on a later background pass or administrator visit. **Tools > Site Health** reports an upgrade that has not finished. On multisite, avatars and blocked-upload settings belong to each individual site.

Imported images are stored separately from explicit uploads and removals, so a legacy import in progress cannot replace a newer user choice.

Legacy images are read from the fixed `wp-content/uploads/author-image` location used by the old plugin, including on sites with a custom upload directory. On multisite, removing an avatar hides its legacy fallback on that site and retains the shared original for other sites. Privacy erasure reports any shared original it retains.

= Does network user deletion clean avatars on every site? =

Network cleanup requires network activation, or activation on the main site so the plugin loads in network admin. Activation only on a subsite cannot install a network deletion hook, so that subsite's avatar data may remain after a network account is deleted.

Deletion checks all existing sites in pages of 100. Sites without plugin settings, affected user metadata or owned images are skipped with one database existence check and receive no plugin rows. Cleanup runs synchronously and holds a fence for each affected site until deletion ends. Large networks should allow enough execution time and delete accounts in small batches. Keep site creation, removal and first avatar setup quiescent during deletion. A busy site aborts the account deletion so it can be retried.

= Does uninstalling delete avatar data? =

Not by default. Administrators may opt in under **Users > Avatar Management > Settings**. Deactivation never deletes data.

Opted-in cleanup removes plugin settings, upload and import data, and managed Media Library attachments for that site, including originals and square renditions. Legacy JPG fallback files retained during upgrades remain in `uploads/author-image`; remove those separately if they are no longer needed.

Blocks and shortcodes stay in your content after uninstall and do nothing. Remove each Avatar upload block and `[author_or_user_image_upload]` shortcode before you uninstall.

= Can subscribers upload an avatar? =

By default, yes. Any logged-in user who can read the site can upload an image for their own account, unless an administrator has blocked local avatar uploads for that user. Administrators can narrow this for each site under **Users > Avatar Management > Settings**:

* **All users who can read** keeps the default rule. It includes users in custom roles and users given read access individually.
* **Selected roles only** allows uploads only from members of that site who have a checked role. Super administrators need a checked role too.

Unchecking every role turns off self-service uploads. Existing avatars stay visible, and users can still remove their own. A user with several roles qualifies if any checked role matches. A deleted role stops matching, and a role created later with the same slug matches again. Roles created after you save the list are not included until you check them.

An individual block still stops that user from uploading, whatever their role. Only administrators can change the default image or manage other users. On multisite, the Profile screen and REST API self-service endpoints always require membership on that site, while the **All users who can read** setting preserves WordPress's standard `read` capability rule on the dashboard and front-end form.

= Is there an upload rate limit? =

Each user can make five authorized self-upload attempts per minute and twenty per hour, shared across the dashboard, Profile screen, front-end form, and REST API on the same site. Multisite counters are per site, so a member of several sites has a separate allowance on each. Failed image attempts count too. Removal, privacy erasure, administrator moderation, imports and site-default changes do not use this counter.

= How do I add an upload form to a page? =

Insert the **Avatar upload** block in the block editor. On a Classic Editor page, use the `[author_or_user_image_upload]` shortcode instead.

The form changes only the signed-in visitor's own avatar. Presentation options (`showPreview`, `previewSize`, `alignment`, and button or link labels) are supported, while attributes that choose a user, an attachment, a source URL, or the default avatar are ignored. Logged-out visitors see a log-in link. Blocked users, and users the upload setting excludes, see the reason instead of the form. The form posts directly to WordPress, so uploads and removals work with JavaScript turned off.

Place the block or shortcode as standalone content. Nesting it inside another form is not supported, and some themes nest content that way.

= How do I set avatars for many users at once? =

Put the image files on the server and write a CSV file with one line per user: the user (ID, login or email address), a comma, and the path of the image. Run `wp zmai avatar import-csv staff.csv --dry-run` to check the file, then run it again without `--dry-run`. Relative image paths start from the folder of the CSV file. Add `--skip-existing` to leave users alone who already have an avatar. The image files are only read.

= Can my code react when an avatar changes? =

Yes. Three actions fire after the plugin has finished its own work:

* `zmai_avatar_saved` with the user ID, the attachment ID and the source (`upload`, `file` or `import`), after a user's avatar was stored.
* `zmai_avatar_removed` with the user ID, after a user's avatar was removed, also by disabling uploads for the user or by a personal data erasure. It does not fire when one avatar replaces another or when the account is deleted.
* `zmai_avatar_block_changed` with the user ID and `true` or `false`, after uploads were disabled or allowed again for a user. When disabling uploads removes an avatar, `zmai_avatar_removed` fires first.

For example, `add_action( 'zmai_avatar_saved', 'my_function', 10, 3 );` can clear a page cache for that author. The actions do not fire for the site default or the role defaults. An action fires only after the whole change succeeded: a removal that fails part-way fires nothing, also not when a later attempt finishes it. `zmai_avatar_saved` with the source `import` can fire while a bulk import is still running, so a listener should not start or change an import itself. A listener that itself removes an avatar or changes the block causes further actions, and those are delivered before the remaining ones of the first change, so read the current state instead of relying on the order of the actions.

= How do I check that no avatar image is missing? =

Run `wp zmai avatar verify`. It lists every avatar whose image file is missing or unreadable, or whose square copies are missing or the wrong size, for example after a restore or a move between servers. `wp zmai avatar verify --fix` rebuilds the square copies. An avatar whose stored image is gone cannot be rebuilt; set it again or remove it.

= How do I back up avatars or move them to another site? =

Run `wp zmai avatar export /path/to/folder`. The folder must exist and must be outside the WordPress folder and the uploads folder, because the exported files are the images before cropping. The command writes one image per user and a file named `avatars.csv`. Copy the folder to the other server and run `wp zmai avatar import-csv /path/to/folder/avatars.csv` there. Users are matched by login, so the logins must be the same on both sites. The crop each user chose is not exported; the import crops every image around its centre again. Keep the folder where the web server does not serve files: the command refuses the WordPress, content and uploads folders and the folder of the site address, but it cannot know about other folders your web server publishes.

= How do I show an avatar in a post or page? =

Use the `[author_or_user_image]` shortcode. With no attributes it shows the avatar of the author of the current post at 96 pixels. `[author_or_user_image user="maya" size="128" link="author" class="round"]` shows the avatar of the user with the login `maya` at 128 pixels, linked to that user's posts, with an extra CSS class. `user` takes a user ID or a login. An email address is not looked up, unless it is also the user's login. In the block editor you can also use the core **Avatar** block, which shows the same image. A user who has no avatar here gets the same picture WordPress shows for them elsewhere: with Local-only mode off that is a Gravatar image, which the visitor's browser requests from gravatar.com; with Local-only mode on nothing is requested from Gravatar.

= Do I need to exclude form pages from caching? =

Yes. The form is personal to each signed-in visitor, so a full-page cache must not serve it to anyone else. Exclude every page that contains the block or shortcode from full-page caching, including forms placed in widgets or templates. For signed-in visitors, the plugin sends early no-cache headers when the queried content contains the block or shortcode. Rendering a form also sets DONOTCACHEPAGE and sends headers if they are still available. Other pages keep their normal cache behavior. A cache that answers before WordPress runs ignores these signals, so configure the exclusion in that cache.

= Can a login or security plugin block the upload form? =

Yes. The form submits to `admin-post.php`. Login and security plugins that block wp-admin for some users can block that file too, and then uploads and removals fail. Allow `admin-post.php` for logged-in users.

= Which file types are accepted? =

The plugin accepts JPEG, PNG, and static WebP images. GIF, SVG, AVIF, APNG, and animated WebP are rejected. Images must be no larger than 8 MiB or the site upload limit, whichever is smaller, and no more than 4096 pixels on either side. WordPress verifies the actual file type and processes the upload with its image APIs. JPEG processing requires the server's EXIF extension so phone-photo orientation can be handled safely. PNG and WebP do not require EXIF.

= How are new avatars cropped? =

Each new upload, role default, legacy migration, and competitor import generates verified 1× and 2× high-DPI square renditions (without upscaling, 2× capped at 1024px) while keeping the sanitized original uncropped. Unrelated Media Library uploads never receive avatar crops.

On the Profile screen, `Users > Author or User Image`, and the front-end upload form, selecting an image opens an interactive focal-point and zoom crop picker so you can frame faces cleanly. Forms work without JavaScript and default to center cropping. Run `wp zmai regenerate` via WP-CLI to rebuild existing squares after changing the configured avatar size (each avatar's saved crop is preserved).

Plugin-owned avatar attachments are hidden from the Media Library Grid, List, and REST collections by default. To display them to authorized Media Library users, return `true` from the `zmai_show_avatars_in_media_library` filter. Because the attachments are private since 3.3.1, they then appear only for users who can read private posts, which by default means editors and administrators. Note that WordPress's Media Library list-view summary counts query the database directly and may still include hidden attachments.

= How do I copy existing Gravatar images into the site? =

Run `wp zmai gravatar import --dry-run` to see how many users would be looked up, then `wp zmai gravatar import`. For each user of the site who has no avatar here, the server asks Gravatar for the image that belongs to the user's email address and stores it as a private local avatar. Users who uploaded or removed an avatar, and accounts with uploads disabled, are left alone and are not looked up. `--role`, `--user-ids`, `--limit` and `--rating` narrow the run. A run asks about at most 500 users unless `--limit` says otherwise; a redirect inside gravatar.com is followed and not counted. When it stops there it prints the last user ID it handled; run it again with `--start-after=<that ID>` to carry on. Without `--start-after`, a later run looks up every user who still has no avatar, including those Gravatar had no image for and those an earlier run counted as failed.

The command needs WP-CLI. There is no button for it in wp-admin, and the plugin never runs it by itself.

= Can I disable Gravatar completely? =

Yes. Under **Users > Avatar Management > Settings**, enable **Local-only mode** and choose either **Local silhouette** (role/site default or bundled local silhouette SVG) or **Local initials** (role/site default or local SVG initials derived strictly from public display names). When enabled, no avatar requests are sent to Gravatar. Sites that block unauthenticated REST API routes should allowlist `author-or-user-image/v1/initials` or choose **Local silhouette**.

= Are media-offload setups supported? =

New uploads need the local file until the square avatar is generated. Offload setups that delete local copies before then are not supported for uploads. Existing avatars keep rendering from attachment metadata.

Existing avatars and legacy JPG files are not rewritten. They keep their current display until the user replaces them. Changing the avatar size affects newly processed uploads and imports only.

When square-rendition metadata is missing or invalid, avatar display uses WordPress's normal attachment-size fallback, which may serve an uncropped image.

Cropping is not redaction. The original keeps its full image.

= Does the plugin remove photo metadata? =

Starting with 3.1, new uploads, imported copies and legacy migration copies remove EXIF, GPS, XMP, IPTC, comments and embedded thumbnails before WordPress stores the image. JPEG, PNG eXIf and WebP EXIF orientation is applied to pixels first, including mirrored orientations. Rendering data, transparency and ICC color profiles are retained. Malformed files or failed sanitation are rejected, keeping the previous avatar. Oriented CMYK JPEGs are rejected when the selected editor cannot preserve their color space.

Previously uploaded originals and existing legacy files keep their metadata until the user re-uploads. There is no automatic backfill. Competitor source files and metadata are never changed.

Trusted PHP code can opt out for an individual operation with the `zmai_strip_image_metadata` filter, which receives a boolean defaulting to true and a context array with `owner` and `source` keys. Source is `upload`, `default`, `import` or `legacy`. This exception retains descriptive metadata and cannot be enabled through form fields, block attributes or imported settings. It does not bypass upload validation, provenance, permissions or rate limits.

= How do I import avatars from another plugin? =

Open **Users > Avatar Management > Avatar Migration** and use the import action for the detected source plugin. The tab is always available. A separate **Users > Avatar Migration** menu appears when a supported plugin or saved avatar data is detected, or an unfinished import needs attention. No source selector is needed. Only an administrator can run an import. Competitor imports start only from this screen or via WP-CLI (`wp zmai import`). The automatic migration of this plugin's older data remains separate. The import runs in pages and reports counts, errors, and completion. Stop pauses the import, and Resume continues it. Closing the page stops further batches, so reopen the page and choose Continue or Resume.

A user who already has an imported avatar is skipped by later runs, so the first source imported for that user wins. A user who removes an avatar stays without one, and removal blocks any later re-import for that user.

Upload settings do not stop an administrator's import. Individual blocks still do.

Missing, offloaded, malformed, oversized, animated, and unsupported files are permanent skips for that sweep. A sweep with only these skips finishes. The screen lists up to 100 skipped user IDs and reason codes so you can repair their source files, then start a new import. Counts include every skipped user. Temporary lock or persistence failures pause the job; choose Retry repaired sources after resolving them. A paused job also offers Finish this import, which retains its results and lets you start another source. It does not clear recovery locks or undo imported avatars.

= Which avatar plugins can the importer read? =

The importer supports these sources and verified versions:

* Simple Local Avatars 2.8.6
* One User Avatar 2.5.6 / WP User Avatar 2.2.16 attachment IDs
* WP User Avatars 2.2.0
* User Profile Picture / Metronet 2.6.4

Other versions, other avatar plugins (including ProfilePress), historical formats, and cloud-hosted files are not covered.

The importer reads source data and never changes it. It does not deactivate, delete, or clean up source plugins. Imports copy files, so they use additional disk space. Erasing an imported image does not erase the source plugin data.

Source plugins can keep overriding avatars while they are active. Review the results, then turn off that plugin's avatar override yourself if needed. Avatar ratings, defaults, and override preferences are not migrated. For User Profile Picture / Metronet, the importer imports stored profile pictures and does not claim the same display as the source plugin.

On multisite, each site imports only its own users and local media. A shared avatar that came from another site needs its source file restored by hand. There is no network-wide or cross-site import.

The importer does not migrate source settings or ratings, sync avatars across a network, or import remote files. The bounded skip list contains user IDs and fixed reason codes only; it stores no source URL or file path and is replaced when you start a new job.

== External services ==

The plugin contacts one external service, and only when a server operator runs the WP-CLI command `wp zmai gravatar import`. Without that command the plugin makes no outbound requests.

The command asks [Gravatar](https://gravatar.com/), a service of Automattic Inc., for the avatar image of each selected user who has no avatar on the site. For each of those users the site's server sends an HTTPS request to `secure.gravatar.com`, and follows up to two redirects that stay on `gravatar.com` hosts. Each request carries:

* a SHA-256 hash of the user's email address, lower-cased;
* the requested image size and the highest content rating to accept;
* the server's IP address, as with any request.

The email address itself, the user's name and the site's address are not sent. An image that comes back is stored on the site as that user's avatar.

Gravatar's terms of service: https://wordpress.com/tos/
Gravatar's privacy policy: https://automattic.com/privacy/

== Screenshots ==

1. Upload, replace, or remove your avatar from your profile menu.
2. Review user images and block local avatar uploads with administrator bulk controls.
3. Choose the generated avatar size and whether plugin data is removed on uninstall.
4. Custom avatars appear in front-end author cards and WordPress comments.
5. Administrators can set a site default avatar for registered users without an uploaded image.
6. Upload, replace, or remove your avatar on a page with the Avatar upload block or shortcode.
7. Import avatars from one detected source plugin at a time, and see progress and results on the Avatar Migration tab.

== Upgrade Notice ==

= 3.7.7 =

Adds three actions for developers: `zmai_avatar_saved`, `zmai_avatar_removed` and `zmai_avatar_block_changed`.

= 3.7.6 =

Adds a search box to the user tables under Users > Avatar Management.

= 3.7.5 =

Adds `wp zmai avatar verify`, which checks that every stored avatar still has its image file and its square copies, and can rebuild the copies.

= 3.7.4 =

Adds `wp zmai avatar export`, which copies the avatar images of a site into a folder for a backup or a move to another site.

= 3.7.3 =

Adds `wp zmai avatar import-csv`, which sets the avatars of many users from a CSV file of users and image files.

= 3.7.2 =

Adds `wp zmai status`, a one-screen summary of the plugin on a site, and corrects the local-only field on the Site Health Info screen.

= 3.7.1 =

Adds `wp zmai settings list` and `wp zmai settings set`, so the plugin settings can be read and changed from the command line.

= 3.7.0 =

Adds the `[author_or_user_image]` shortcode, which shows the avatar of the post author or of a named user.

= 3.6.2 =

Adds bulk actions to the Users list: remove local avatars, block avatar uploads, or allow them again for the selected users.

= 3.6.1 =

Adds `wp zmai avatar block`, `unblock` and `blocked`, so avatar uploads can be disabled for a user from the command line.

= 3.6.0 =

Adds `wp zmai gravatar import`, an optional command that copies existing Gravatar images into the site as local avatars. Nothing is sent to Gravatar unless you run it.

= 3.5.0 =

Photos larger than the upload limits are now shrunk in the browser before upload, so a large phone photo no longer fails with a size error.

= 3.4.1 =

Adds `wp zmai avatar set`, `remove` and `list`, so avatars can be managed from the command line.

= 3.4.0 =

Finishes data upgrades in the background, so avatars from before 3.3.1 become private without waiting for an administrator to open wp-admin. Adds Site Health checks, `wp zmai upgrade` and a Settings link on the Plugins screen.

= 3.3.1 =

Fixes a privacy issue. Logged-out visitors could read an avatar's owner ID and the address of its uncropped original through the REST API and attachment URLs. Open wp-admin once after updating so existing avatars become private.

= 3.3.0 =

Stops generating avatar crops on unrelated uploads and hides avatar attachments from the Media Library. Adds 2× retina avatars, a local-only mode without Gravatar, focal-point and zoom cropping, per-role defaults, a Users list status column, a block editor preview, and `wp zmai regenerate`.

= 3.2.0 =

Adds Profile and Edit User screen avatar management, REST API (`author-or-user-image/v1`), configurable Avatar upload block/shortcode display attributes, WP-CLI importer and lock recovery commands, and read-only lock diagnostics.

= 3.1.0 =

Adds a front-end upload block and shortcode, role settings, square crops and an avatar importer. Source data stays untouched. Self-uploads are rate limited. Exclude pages with the upload form from full-page caching.

= 3.0.1 =

Fixes privacy erasure and avatar cleanup during user deletion. Release metadata and package contents are checked before publication.

= 3.0.0 =

Major security and standards rewrite. Existing settings and legacy JPG avatars are migrated automatically and remain available as fallbacks.

== Changelog ==

= 3.7.7 =

* Added the `zmai_avatar_saved` action. It fires after a user's avatar was stored and passes the user ID, the attachment ID and where the image came from: `upload`, `file` or `import`.
* Added the `zmai_avatar_removed` action. It fires after a user's avatar was removed and passes the user ID. It also fires when disabling uploads or a personal data erasure removes the avatar. It does not fire when one avatar replaces another or when the user account is deleted.
* Added the `zmai_avatar_block_changed` action. It fires after uploads were disabled or allowed again for a user and passes the user ID and the new state.
* The actions fire after the plugin has finished its own work, so a listener can read or change the avatar. They do not fire for the site default or the role defaults.
* A personal data erasure, which removes the avatar and allows uploads again, fires `zmai_avatar_removed` and `zmai_avatar_block_changed` as well.

= 3.7.6 =

* Added a search box to the **User images** and **Blocked users** tables under **Users > Avatar Management**. It matches part of a login, email address or display name.
* The page links of a table keep the search, and a **Show all** link drops it.
* A search only narrows the table. It never lists a user who has no avatar on the **User images** tab or who is not blocked on the **Blocked users** tab.
* The search box shows the text as it was typed, including a percent sign followed by two letters or digits such as `50%ab`, and cuts long text at a whole character.

= 3.7.5 =

* Added `wp zmai avatar verify`. It checks the site default, the role defaults and the avatar of every user, and lists the ones whose image file is missing, can no longer be read, or whose square copies are missing or the wrong size. It exits with an error when it finds a problem, so it can be used in a monitoring script.
* `wp zmai avatar verify --fix` rebuilds the square copies where the stored image is intact. It never removes or replaces an avatar.
* `--all` lists the healthy avatars too, and `--format=count` prints the number of avatars with a problem.
* A new state `missing_attachment` reports an avatar, site default or role default that points to a media item which no longer exists.
* The state `not_avatar` reports one that points to a media item which exists but is not an image the plugin stored for that owner. `--fix` leaves it alone.
* The state `blocked_leftover` reports a user for whom uploads are disabled while an avatar is still stored. Running `wp zmai avatar block` for that user again removes it.
* An image larger than the upload limit of the command-line PHP is reported as `unchecked` with a warning, not as damaged.
* A run in which avatars were busy or could not be checked ends with exit code 2, also with `--format=count`. The `--fix` hint only appears when `--fix` could repair something, and `--format=json` and `--format=csv` print the data alone.

= 3.7.4 =

* Added `wp zmai avatar export <dir>`. It copies the stored image of every user who has an avatar into a folder and writes `avatars.csv`, which lists them. `wp zmai avatar import-csv` reads that file, so the folder works as a backup or to move avatars to another site.
* `import-csv` reads a list of up to 2 MiB, which is tens of thousands of users. Split a larger `avatars.csv` into several files before importing it.
* The exported images and `avatars.csv` can be read only by the server account that ran the command. A very large photo is exported as it was stored, not as the scaled copy WordPress attaches. When a photo is missing on the site or cannot be written, that user keeps the image and the row of an earlier export into the same folder; the rest of `avatars.csv` follows the site.
* The images are the stored originals, before cropping. The command therefore refuses a folder inside the WordPress folder, the content folder, the uploads folder or the folder of the site address, where a browser could reach the files, and it reminds you to keep the folder out of the web server's reach. The crop each user chose is not exported.
* Files already in the folder are not replaced unless `--force` is given. The site itself is not changed.
* `avatars.csv` lists every user as `login:<login>`, so a login made of digits only is restored to the right user and no cell starts like a spreadsheet formula. The list is written in one step, so a failed run leaves no half-written file.

= 3.7.3 =

* Added `wp zmai avatar import-csv <file>`. Each line of the CSV file holds a user (ID, login or email address) and the path of an image file on the server. Every image goes through the same checks as `wp zmai avatar set`.
* `--dry-run` checks the users and files and stores nothing. It checks the type, size and dimensions of each image; an image can still be refused when it is stored, for example a CMYK JPEG on a server that cannot convert it. `--skip-existing` leaves users alone who already have an avatar. `--base-dir` sets the folder that relative image paths start from; the default is the folder of the CSV file.
* A line that cannot be used is reported with its line number and reason, and the run goes on with the next line. The command exits with an error when any line failed.
* In the CSV file, `login:` in front of a name forces a login match. Use it for a login made of digits only, which is otherwise read as a user ID.
* `--skip-existing` also leaves users alone who have a picture from before version 3.0, and `--dry-run` reports a JPEG that the server could not process.
* With `--format=json` the output is the JSON document alone.

= 3.7.2 =

* Added `wp zmai status`. It shows the plugin and data versions, whether the data upgrade has finished, how many users have an avatar or are blocked, the defaults, the main settings, the image formats the server can process, and avatar locks left by a stopped operation. It only reads, and it prints no logins or email addresses.
* Fixed: **Tools > Site Health > Info** reported local-only mode as on after the mode had been saved as off.

= 3.7.1 =

* Added `wp zmai settings list`. It shows the settings from **Users > Avatar Management > Settings**: avatar size, who can upload, the role list, local-only mode and the uninstall choice.
* Added `wp zmai settings set <name> <value>`. It changes one setting and refuses values the settings screen would not accept, such as an avatar size outside 32 to 1024 or a role the site does not have.
* After a change of the avatar size the command reminds you to run `wp zmai regenerate`.
* `wp zmai settings set` drops a saved role that no longer exists instead of failing, and reports an error when `avatar_size` or `delete_data_on_uninstall` could not be stored.

= 3.7.0 =

* Added the `[author_or_user_image]` shortcode. It shows the avatar of the author of the current post, or of the user given as `user` (a user ID or login).
* `size` sets the size in pixels, from 16 to 512 (default 96). `link="author"` links the image to the user's posts. `class` adds CSS classes.
* The shortcode uses the standard WordPress avatar function, so role defaults, the site default and local-only mode apply. It shows nothing for an unknown user or when avatars are turned off under **Settings > Discussion**. A user is not looked up by email address.
* The readme says what the shortcode shows for a user without an avatar: the picture WordPress uses elsewhere, which is a Gravatar image unless Local-only mode is on.

= 3.6.2 =

* Added three bulk actions to **Users > All Users** for administrators: **Remove local avatar**, **Block avatar uploads and remove local avatar** and **Allow avatar uploads**. They do the same as the actions on **Users > Avatar Management**, without leaving the Users list.
* A notice reports how many users were changed, how many were skipped because there was nothing to change or you may not edit them, and how many could not be changed because their avatar data was busy.
* The bulk actions are not added to the network Users list. On a network they are offered to users who can manage network users, because WordPress lets nobody else edit another user there.

= 3.6.1 =

* Added `wp zmai avatar block <user>`. It disables avatar uploads for a user and deletes the avatar they have, the same as **Block** on **Users > Avatar Management**. It asks for confirmation unless `--yes` is given.
* Added `wp zmai avatar unblock <user>`. It allows the user to upload again. The deleted avatar is not restored.
* Added `wp zmai avatar blocked`. It lists the users of the site who have uploads disabled, as a table, JSON, CSV, user IDs or a count.
* `wp zmai avatar block` on a user who is already blocked but still has an avatar now deletes that avatar instead of reporting that nothing is left to do.

= 3.6.0 =

* Added `wp zmai gravatar import`. For each user of the site who has no avatar, the server asks Gravatar for the user's image and stores it as a private local avatar. This helps a site switch to Local-only mode without losing the pictures its users already have.
* The command is the only part of the plugin that contacts an external service, and it runs only when a server operator starts it. It asks for confirmation first; `--dry-run` reports how many users would be looked up and sends nothing.
* Gravatar receives a SHA-256 hash of each looked-up user's email address and the server's IP address. The readme has a new External services section with the details.
* Users who uploaded or removed an avatar, and accounts with uploads disabled, are not looked up.
* `--role`, `--user-ids`, `--limit` (default 500) and `--rating` (default `g`) narrow a run. The command stops when Gravatar limits requests or cannot be reached three times in a row.
* A run that stops at `--limit`, or because Gravatar limits requests, reports the last user ID it handled. `--start-after=<user-id>` carries on from there, so users without a Gravatar image are not asked about twice. Users a run counted as failed are picked up by a later run without `--start-after`.
* A user who still has a picture from before version 3.0 counts as having an avatar and is not looked up.
* The request to Gravatar is made before the avatar lock is taken, so a slow answer never holds up an upload by the same user.
* With `--format=json` the output is the JSON document alone.

= 3.5.0 =

* A photo wider or taller than 4096 pixels, or heavier than the upload limit, used to be refused after the upload finished. The crop picker now replaces it with a smaller copy before the upload starts. The copy is at most 2048 pixels on its longer side and keeps the file type and proportions. A line under the picker gives the new size.
* The copy is made in the browser. The photo is not sent to any other service.
* Nothing changes for photos within the limits, or in browsers with JavaScript turned off. The server checks every upload as before.
* If the form is submitted while the smaller copy is still being made, the upload waits for it instead of sending the original.
* An animated PNG or WebP is never shrunk, so it is refused as before.

= 3.4.1 =

* Added `wp zmai avatar set <user> <file>`. It sets a user's avatar from a JPEG, PNG or static WebP file on the server. The user can be an ID, a login or an email address. The file is only read; the stored copy is checked, stripped of metadata and kept private, the same as an upload from the profile screen.
* Added `wp zmai avatar remove <user>`. It deletes a user's avatar and its files after a confirmation, or at once with `--yes`.
* Added `wp zmai avatar list`. It lists the users of the site who have an avatar, as a table, JSON, CSV, user IDs or a count.
* Accounts with avatar uploads disabled are refused by `wp zmai avatar set`.
* With `--format=json`, `wp zmai avatar set` and `wp zmai upgrade` now print only the JSON, without a "Success" line after it.

= 3.4.0 =

* Data upgrades now run in the background through WP-Cron. On a site updated to 3.3.1, avatars uploaded earlier stayed publicly readable until an administrator opened wp-admin. They are now switched to private within minutes of the update. The plugin retries an unfinished upgrade every ten minutes, up to 20 times for each version.
* Added `wp zmai upgrade` to finish the data upgrade from the command line.
* Added two checks to **Tools > Site Health**. One reports image formats the server cannot process, including JPEG without the EXIF extension. The other reports an unfinished upgrade, avatar attachments that are still public, and an interrupted upgrade lock.
* Added an Author or User Image section to **Site Health > Info** with the plugin and data versions, avatar size and supported formats. It contains no personal data.
* Added a Settings link to the plugin's row on the Plugins screen.

= 3.3.1 =

* Stored avatar attachments with private status. Until now a logged-out visitor could read an avatar attachment's owner ID and the address of its uncropped original from `/wp/v2/media/<id>`, `/wp/v2/media?include=<ids>`, `?attachment_id=<id>` or oEmbed. Avatars uploaded before this version are switched the next time an administrator opens wp-admin on each site.
* Remembered each comment-email lookup for the rest of the request. A guest comment avatar used to cost two database queries every time it was rendered. It now costs one query for each distinct email address.
* Fixed the redirect after an upload or removal on the admin avatar page. Subscribers were sent to an address where the page loaded without a title, and PHP 8.1 or later logged a deprecation notice each time.
* Tested with WordPress 7.2.

= 3.3.0 =

* Stopped registering `zmai-avatar` globally so unrelated site uploads and `wp media regenerate` no longer create avatar crops, and suppressed unused theme subsizes on avatar uploads.
* Added 2× high-DPI square avatar renditions (`zmai-avatar-2x`, single-decode generation) so retina displays and large author boxes render sharply without falling back to uncropped rectangles.
* Memoized legacy `uploads/author-image` directory absence and file mtimes per request and short-circuited legacy user pagination when the legacy folder is absent.
* Hid plugin-owned avatar attachments (`_zmai_avatar_owner`) from the Media Library Grid, List, and `/wp/v2/media` collections by default, with a `zmai_show_avatars_in_media_library` filter for authorized Media Library users.
* Added `wp zmai regenerate` WP-CLI command (`--user-ids`, `--default-only`, `--role`, `--force`, `--dry-run`, `--format`) with safe metadata-before-delete cleanup and shared-file protection.
* Added a **Local Avatar** status column and administrator filter views (`Has local avatar`, `Avatar blocked`) to the core Users list (`users.php`).
* Extended early front-end no-cache detection to inspect synced patterns (`core/block`) with branch-local cycle protection and fail-safe scan budgets.
* Added **Local-only mode** (`off`, `default`, `initials`) to prevent all Gravatar requests, serving role/site defaults, a bundled neutral silhouette SVG, or local SVG initials derived strictly from public display names.
* Added an interactive, progressively enhanced focal-point and zoom square crop picker on Profile, Edit User, `Users > Author or User Image`, the front-end block/shortcode, and REST upload endpoints.
* Added per-role default avatars (`Users > Author or User Image`, REST `/role-defaults`, and `wp zmai regenerate --role`), with multisite-safe role resolution and explicit `post_author=0` protection.
* Added live editor preview (`ServerSideRender` + signed-in/logged-out preview toggle) to the Avatar upload block with inert preview markup in REST requests.

= 3.2.0 =

* Added WordPress Profile and Edit User (`profile.php` / `user-edit.php`) avatar upload, removal, and administrator block controls.
* Added a site-scoped REST API under `author-or-user-image/v1` (`/avatars`, `/avatars/{user_id}`, `/default`, `/blocked`, `/blocked/{user_id}`, `/bulk`, and `/settings`) enforcing capabilities, upload policy, rate limits, and metadata stripping.
* Added presentation-only attributes (`showPreview`, `previewSize`, `alignment`, `uploadLabel`, `removeLabel`, `loginLabel`) and inspector controls to the Avatar upload block and `[author_or_user_image_upload]` shortcode.
* Added WP-CLI commands (`wp zmai import sources|status|run|pause|resume|retry|finish` and `wp zmai locks list|unlock`) for batch competitor imports and exact-token lock recovery.
* Added read-only lifecycle lock diagnostics under **Users > Avatar Management > Settings** without exposing lock tokens in the admin screen.
* Hardened directory listing, regular-file checks, upload-size checks, and error logging for hosts that disable PHP functions such as scandir, lstat, ini_get, and error_log.

= 3.1.0 =

* Added the Avatar upload block and `[author_or_user_image_upload]` shortcode for signed-in visitors.
* Added a site-local upload setting that limits self-service uploads to selected roles. The default keeps the existing rule.
* Added per-user self-upload attempt limits shared by dashboard and front-end forms.
* Restricted importer adoption to subject-owned or legitimately administrator-assigned attachments. Unprovable URL-only references are skipped as not_owned.
* Replaced arbitrary administrator error text with fixed messages.
* Added center-square renditions for new uploads and competitor imports. Originals keep their full, uncropped pixels. New stored files strip descriptive metadata by default while retaining ICC color data. Earlier uploads retain metadata until re-uploaded.
* Added an Avatar Migration tab in Avatar Management, with a separate menu when a source or unfinished import is available. Direct actions import one detected source plugin at a time, in pages that can resume, from Simple Local Avatars, One User Avatar and WP User Avatar attachment IDs, WP User Avatars, and User Profile Picture / Metronet.
* Import leaves source plugin data unchanged and never deactivates or removes source plugins.

= 3.0.1 =

* Serialized avatar changes and cleanup to prevent orphaned files and false privacy-erasure success.
* Bounded eraser retries, cleaned network user data, and released completed deletion fences on shutdown.
* Kept legacy migration moving past failed imports and reported recovery failures.
* Split storage, locking, migration and user cleanup into separate classes.
* Aligned release metadata and added a production package check.

= 3.0.0 =

* Rebuilt avatar handling around current WordPress avatar, upload, image, and Media Library APIs.
* Replaced login-based primary storage with user-ID attachment metadata.
* Added idempotent migration and legacy-data fallbacks.
* Added nonce and capability checks to every state-changing request.
* Added strict upload validation, sanitization, and escaped output.
* Replaced AJAX administration with accessible server-rendered forms and paginated tables.
* Added personal-data exporter and eraser support.
* Added optional, explicit uninstall cleanup.
* Removed unused undocumented binary assets and the former branding from the display name.

= 2.0.2 =

* Previous public release.
