# Windrose Anchors - Network Media

> Part of **[the Windrose Suite](https://www.webpresencecare.com/windrose/)**: WordPress for networks of sites, private by default, multilingual if you want it, free for everyone. Each Windrose plugin and theme works on its own.

Network media for WordPress multisite networks, part of the Windrose Suite. A **media hub** is a site that shares items of its media library with the network: they appear in a **Network** tab of the media dialog on every allowed site that uses that hub. Picking one creates a local media item on that site, with its own title, alternative text, caption and description, while the file stays on the hub. No file is ever copied. The network's main site is always a media hub, and the hub of every site unless another is chosen.

Requires WordPress 7.2 and PHP 8.4. Network-activated only. Works with or without Multisite Language Switcher.

How it works, in short: every site takes network media from one hub. A network can have **several media hubs**, for example the main site of each language group, each with its own shared media; with Windrose Sabir, the hubs can follow the language groups. Every media type is treated the same in the media dialog; the block inserter's Media tab offers network images, videos and audio. Network administrators get a Usage report and Leave safely, which turns network items into normal media items before the plugin is deactivated. Other plugins make a site's network item of a hub item with `Proxy::create( $hub_id, $parent_id )` (Windrose Sabir's Copy does, for the media of a copied post); it also works for media attached to a post not published yet on the hub, for the people who may read that post there (see below). The changelog in `readme.txt` says which version brought what.

Windrose Anchors is tested on WordPress installations with one network. On an installation with several networks, each network would have its own hubs (the settings are network options, and a hub serves the sites of its own network only), but that has not been tested.

## What it does

- **Network admin, Windrose Anchors, Sites**: a **Media hubs** card (the hubs, each linked to its Media Library, and, when Windrose Sabir is active, **Follow language groups**), then the sites (DataViews table with search): Allow and Stop allowing (also bulk), **Choose media hub** (also bulk), **Make media hub**, **Stop being a media hub**, and a Media hub column. The main site is always a hub and the default hub of every site; hubs are always allowed. A site that is no longer allowed loses the Network tab; the network media it already uses keeps working.
- **Several hubs**: every site takes network media from one hub: itself when it is a hub, else its language group's main site (while groups are followed; filter `windrose_anchors_group_hubs`, answered by Windrose Sabir), else the hub chosen for it, else the main site. Each network item keeps the hub it was made from (`_msls_linked['blog']`), so changing a site's hub, or making it a hub, never breaks the items it holds; new ones come from the new hub. A hub stops being one only while no other site uses its items (Leave safely first); following language groups stops only under the same condition for group hubs. Hubs serve sites of their own network only.
- **Media hubs, sharing**: "Share with the network" in the attachment details (media dialog, Media Library grid, edit screen), "Share with the network" / "Stop sharing" as row actions and bulk actions in the list view, a **Network** column naming the sites that use each item (linked to their Media Library), and filters "Shared with the network", "Used by other sites", "Not shared" (list view menu next to the dates, grid view type menu). A "Shared" badge on shared tiles. Files uploaded while the Network tab of the media dialog is open are shared at once (classic uploader and the REST uploads of 7.2's block editor). Stopping is refused while sites use the item. Sharing and stopping need `upload_files` and `edit_post` on the item (`Hub::can_share()`), so an Author shares only their own media.
- **Every allowed site, media dialog**: tabs "Upload files", "This site" (core's "Media Library") and "Network", in every dialog that browses a library (image block, gallery, featured image...). Network items carry negative IDs (minus the hub ID); picking one asks the site for its network item (created once, then reused) and puts that local item in the selection. Search and media type filters run on the server; pages of 40.
- **Media, Network media** on every allowed site that is not a hub: the shared items of the site's hub (DataViews grid or table, search, filter "On this site" / "Not on this site yet"), each with **Add to this site** (also as a bulk action) or "On this site" and a **Show** link.
- **Media Library on other sites**: a **Network** column ("From the network", and the fields changed here), a "From the network" badge on tiles, filters "From the network" / "Not from the network"; "Delete from this site" instead of "Delete permanently" on network items, with a confirmation saying the file stays on its media hub.
- **Network items** ("proxies") show "From the network" and the fields changed on the site in their attachment details, with **Reset to network values**. They have no "Edit Image": cropping one in the block editor creates a normal local copy. A network item shows a hub item only when the hub agrees (`Proxy::hub_item()`, the one place that reads it): the item is shared there, and its usage record, kept on that hub, names this site (the record is written when the network item is made, also for a hub the site used before and for the image of a draft). Without the record, only an item that the site's own hub lists to everyone. Otherwise it reads as a missing item, so meta written by hand on a site cannot show another site's media, a private item or the media of a draft. A site that was cloned or imported has network items without records: those of items its hub lists to everyone show at once, and "Repair usage records" writes their records (also for a hub the site used before); those of a private item, or of an item attached to a post that is not published, show no file until that post is published.
- **Guards**:
  - deleting a network item never deletes a hub file: its path is a virtual one inside the site's own uploads (`windrose-anchors/<hub ID>/<file name>`, never created), and while it is being deleted a guard refuses to delete the hub item's files (its file, original, sizes, other formats and backup sizes, read from the hub's own metadata) and anything the deletion aims at outside the site's own uploads folder. Every other file deletion goes through, so other media deleted in the same request lose their files as usual. The guard starts on `delete_attachment` and ends on the `clean_post_cache` that follows `deleted_post`; when that never comes (the database refuses the deletion, cache invalidation is suspended), it stays until `shutdown`, where the usage record is updated too. It holds back nothing but those files meanwhile, and ends as soon as the protected item itself is deleted on its own site. The same guard covers attachments linked to another site's attachment (`_msls_linked`): their own local files are deleted with them, the other site's files never;
  - a hub item that sites use cannot be deleted, trashed or edited in the image editor, by anyone (super admins included). The REST API answers 409 with the list of sites;
  - deleting a site removes it from every item's usage and from the allowed sites.
- Other sites never see private media. **Media attached to an unpublished post** of the hub (not in the trash) is listed only to the people who may read that post on the hub (`read_post`: its author, the hub's editors), in the Network tab, the inserter and Media, Network media, marked "Not published yet" with the reason (`windroseAnchors.unpublished`); they alone can make its network item (`Proxy::create()`, 404 for everyone else). The readable posts are resolved first (`Hub::readable_unpublished_parents()`) and passed to the query as IDs: `read_post` cannot be asked in SQL, and filtering after the query would make the totals and pages wrong. Known limit: only the 200 newest unpublished posts of the hub that hold shared media are looked at; on a hub with more of them, the media of the older ones is listed to other sites once those posts are published. **Afterwards the network item is like any other**: it is a media item of its site, seen by that site's users, and it stays when the hub post is never published or goes to the trash; the hub item cannot be deleted or stop being shared while a site uses it (as for every item). The hub's own messages say so: the attachment's Network field, and "Hidden from other sites (private, or shown only to readers of its draft)" on the Usage screen.
- **Block inserter, Media tab** (allowed sites): **Network images**, **Network videos**, **Network audio** in 7.2's "Media source" menu (only for the types the site's hub shares: the inserter takes no other type), with search and pages. Documents and other files come from the media dialog's Network tab (File block, and every block or plugin that opens WordPress's media dialog). Items carry a placeholder ID (minus the hub ID): the editor inserts an item with an ID as is (one without would be downloaded and uploaded as a copy). Right after insertion, by click or drag, `src/inserter` swaps the placeholder for the site's network item (`proxies`, created once, then reused; image, video, audio and file blocks); the editor's request for the placeholder's media details waits for the swap instead of failing; if the swap fails, the block is removed with a notice. On save, any placeholder left in content (`"id":-<n>` of image, video, audio and file blocks, the class `wp-image--<n>` of a tag) becomes the site's network item, or is removed where none can be made (site not allowed, no `upload_files`, item not shared). Content is read with core's block processor and HTML API: the same words typed in a text or in another block's attributes are left alone, and only the delimiters and tags that change are written again.
- **Network admin, Usage** (DataViews, two tabs): **Shared items** (sites using each, number of network items, what to look at) and **Network items on sites** (site, media hub item, fields changed here, where it is used, notes). Notes: changed locally, not found in content (media is looked for the way [Gutenberg pull request 84300](https://github.com/WordPress/gutenberg/pull/84300) does, an open proposal for an "Unused" view of the Media Library that is not part of WordPress 7.2: media blocks' ID attributes, the class `wp-image-<id>` and the id `wp-attachment-<id>` of a tag (read with the HTML API, so the same words in a text do not count), `[gallery ids]`, the item's address, featured images, site logo, icon and classic logo; filter `windrose_anchors_media_id_attributes` for other blocks), duplicates (two network items of one hub item on a site), deleted on its media hub, no longer shared (its network items then show no file until it is shared again), hidden from other sites, usage record out of date. **Repair usage records** rewrites `_windrose_anchors_usage` from what the sites hold: a site that no longer holds an item leaves its record; a site joins a record only for an item its hub shares and lists to everyone (for any other item the note "usage record out of date" stays, to look at). **Delete from its site** (also in bulk, with a confirmation) for network items not found in content: checked again on the server, rights checked on each site, the hub's file kept. On a media hub, items other sites use are added to the answer of that pull request's filter `gutenberg_used_attachment_ids`, so its "Unused" view would not offer them; nothing calls that filter in WordPress 7.2.
- **Network admin, Leave safely**: a dry run of every site's network items (new file, files and size to copy, content to update, problems), for every site or one; with a backup confirmed, **Convert** (batches of 20 per request). Each network item: the hub file, its original and every size are copied into the site's uploads, in the same year/month folder (a name that exists there gets a number: `canola-1.jpg`, `canola-1-300x225.jpg`); the item gets its own `_wp_attached_file` and `_wp_attachment_metadata` and loses `_windrose_anchors_hub`, `_windrose_anchors_overridden` and the matching `_msls_linked` (same ID, title, alternative text, caption, description); the site's content (all post types, revisions included, also JSON-escaped URLs) points to the copies, on the site's own address; the hub item's usage loses the site. A failed copy leaves the item as it was. By default the site (or every site) stops being allowed first. Hub files are never changed.
- **Network Plugins screen**: links to Usage and Leave safely, and a warning under the plugin while other sites use network items.

## Data

| Where | Key | Holds |
|---|---|---|
| Network option | `windrose_anchors_sites` | IDs of the allowed sites (hubs are not stored: always allowed) |
| Network option | `windrose_anchors_hubs` | IDs of the sites marked as media hubs (the main site is not stored: always a hub) |
| Network option | `windrose_anchors_site_hubs` | Site ID => hub site ID, for sites whose hub is not the main site |
| Network option | `windrose_anchors_follow_groups` | `1` while each site of a language group uses its group's main site as hub |
| Hub attachment | `_windrose_anchors_shared` | `1` when shared |
| Hub attachment | `_windrose_anchors_usage` | IDs of the sites holding a network item of it |
| Network item | `_windrose_anchors_hub` | ID of the hub attachment it shows |
| Network item | `_msls_linked` | `['blog' => <hub site ID>, 'post' => <hub attachment ID>]`, Multisite Language Switcher's format; the hub the item was made from |
| Network item | `_windrose_anchors_overridden` | Fields changed on the site: `title`, `alt`, `caption`, `description` |

A network item never stores `_wp_attached_file`, `_wp_attachment_metadata` or `_wp_attachment_backup_sizes` (writes are refused). At read time, `wp_get_attachment_url`, `get_post_metadata` (for `_wp_attachment_metadata`), `wp_calculate_image_srcset`, `get_attached_file` and `load_image_to_edit_path` give the hub's URL, sizes and dimensions, `srcset` and real file for editing. A hub's URLs are built on the hub's own address (inside `switch_to_blog()`, `WP_CONTENT_URL` still belongs to the requested site, which breaks with domain mapping). So regenerating thumbnails on a hub updates every site that uses its items.

Hub items are cached in the global object cache group `windrose_anchors`, one entry per hub and item (`item:<hub site>:<ID>`, so two hubs, or two networks, never share an entry), cleared when the item or its meta changes. Without a persistent object cache, each item is read once per request.

**Uninstall** removes `windrose_anchors_sites`, `windrose_anchors_hubs`, `windrose_anchors_site_hubs`, `windrose_anchors_follow_groups` and the cached update check. It keeps the meta above: without the plugin, network items have no file of their own, so run Leave safely before deactivating on a network that uses them.

REST routes (`windrose-anchors/v1`, always on the current site, which reads its media hub server side):

| Route | Methods | Permission (current site); then what the route itself checks |
|---|---|---|
| `network` | GET (`page`, `per_page`, `search`, `type`, `local` = yes or no) | `upload_files`, site allowed |
| `proxies` | POST (`hub`, `post`) | `upload_files`, site allowed; `edit_post` on `post` when one is named. On a media hub the route answers 400: a hub uses its own items |
| `proxies/<id>/reset` | POST | `edit_post` on the network item |
| `sites` | GET (`page`, `per_page`, `search`; each site with `status`, `hub`, `hubRole`), POST (`sites`, `allowed`) | `manage_network_options` |
| `hubs` | GET (hubs with `role` main, marked or group; `follow`; `groupsAvailable`), POST (`site`, `hub`) | `manage_network_options` |
| `hubs/choose` | POST (`sites`, `hub`) | `manage_network_options` |
| `hubs/follow` | POST (`follow`) | `manage_network_options` |
| `usage` | GET (the whole report) | `manage_network_options` |
| `usage/repair` | POST | `manage_network_options` |
| `usage/delete` | POST (`items`: `site`, `id`, at most 50) | `manage_network_options`; then, for each item on its site, `delete_post` |
| `leave` | GET (`site`, 0 for every site: dry run), POST (`site`, `ids`, at most 20) | `manage_network_options`; then, for each item on its site, `upload_files` and `edit_post` |

Core's `/wp/v2/media` also gets a `windrose_anchors` field (people who may upload files: on a media hub `shared` and `usage`, elsewhere `network`, `hub`, `overridden`) and a `windrose_anchors` parameter (`shared`, `used`, `not-shared` on a media hub; `network`, `local` elsewhere), for any screen or code that reads media from that route.

**Windrose Common**, the small library every Windrose plugin bundles (it holds the updater), is in `common/`. Its source is the `common/` folder of [Windrose Helm](https://github.com/webpresencecare/windrose-helm): the copy here is replaced as a whole by that repository's `bin/sync-common.sh`, so a change is made there, never in this folder.

## Releasing

For maintainers; a release is made from the `main` branch of this repository.

1. Write the new version in every place that holds it: the `Version` header and the `WINDROSE_ANCHORS_VERSION` constant in `windrose-anchors.php`, the same constant in `stubs/constants.php`, `version` in `package.json` and `package-lock.json`, and `Stable tag` in `readme.txt`, with a changelog entry there. Then `npm run build`, refresh the translations template, run the checks (both under Development) and commit.
2. When the CI run of that commit is green, push a tag named `v` and the version (`vX.Y.Z`). `.github/workflows/release.yml` then builds `windrose-anchors.zip` with `bin/build-zip.sh` and publishes the release; its notes start with the `Requires at least` and `Requires PHP` headers of `windrose-anchors.php`, which the updater reads (the workflow fails when one is missing or is not a version of two or three numbers). The release is a draft first: the workflow reads its notes back and publishes it only when the two lines are there, each on its own; otherwise it stays a draft, which no site sees.

## Development

JavaScript in `src/` (built into `build/`, committed): `src/network` (network admin screens Sites, Usage, Leave safely: one bundle) and `src/library` (Media, Network media), React with WordPress components and DataViews (bundled: WordPress does not provide it); `src/media` (the media dialog and Media Library grid, Backbone); `src/inserter` (the block inserter's Network source).

```
npm install
npm run build
npx wp-scripts lint-js src
npx wp-scripts lint-style "src/**/*.scss"
```

After every build, `bin/guard-build.mjs` adds the direct access guard to the generated PHP files (`*.asset.php`; `bin/build-zip.sh` refuses a build without it), and `bin/third-party-notices.js` writes `build/third-party-notices.txt`: the npm packages whose code webpack put into the built files (`webpack.config.js` adds that list to wp-scripts' own configuration), each with its version, license and license text.

PHP checks: `composer install`, then `vendor/bin/phpcs --standard=phpcs.xml.dist` and `vendor/bin/phpstan analyse -c phpstan.neon.dist` (PHP 8.4). PHPUnit runs in multisite mode against the WordPress test library (`bin/install-wp-tests.sh <folder>` installs it with a test database; `WP_TESTS_DIR` points to it), never on real data.

**Browser tests.** The Playwright tests in `tests/e2e/` are not run on GitHub, and nothing in this repository installs or configures Playwright. To run them you need `@playwright/test` and `@axe-core/playwright` installed yourself; a Playwright configuration of your own (`testDir` this folder, `baseURL` the main site's `https://` address, and the stored login of a network administrator); and WP-CLI (`wp`) on the same machine, working on that network and able to read and delete files in its uploads folders. The tests read four environment variables: `WINDROSE_E2E_HOST` (the network's host, default `localhost`), `WINDROSE_E2E_USER` (the login name of that network administrator, default `admin`), `WINDROSE_E2E_WP_PATH` (the WordPress folder; without it WP-CLI finds WordPress from the folder the tests run in, and the tests ask it for the folder) and `WINDROSE_E2E_DATA` (the `data` folder of the WordPress test library, `tests/phpunit/data` of wordpress-develop, for the test image, video, audio and PDF; no default: the tests stop without it). They expect a test network, never a live one: a subdirectory network whose main site is in English, with the sites `/fr/` (site ID 2), `/ar/` (site ID 3, in Arabic with its language pack installed, and the administrator's own language left at the site's, so its admin screens are right-to-left) and `/social/`; Windrose Anchors active for the network; and Windrose Sabir active for the network (one test follows its language groups). They create and delete their own sites (`/hubs-e2e-hub/`, `/hubs-e2e-site/`, `/anchors-e2e/`), media items and posts, and put back the allowed sites, the media hub settings and Windrose Sabir's groups as they were. One test deactivates Windrose Anchors for the network for a moment and activates it again.

**Translations.** `languages/windrose-anchors.pot` is the template translators start from, made with WP-CLI from the PHP files and the built scripts. Refresh it after `npm run build` when texts have changed, from the plugin's folder:

```
wp i18n make-pot . languages/windrose-anchors.pot --exclude=node_modules,vendor,tests,src,bin,stubs,dist --headers='{"Report-Msgid-Bugs-To":"https://github.com/webpresencecare/windrose-anchors/issues"}'
```

**On GitHub**, `.github/workflows/ci.yml` runs on every push to `main` and every pull request: `php -l` on PHP 8.4, 8.5 and 8.6, PHPCS, PHPStan (PHP 8.4), JavaScript and style lint with a fresh build equal to the committed `build/`, PHPUnit multisite on PHP 8.4, 8.5 and 8.6 against the newest WordPress release and the nightly (`bin/install-wp-tests.sh`, `WP_BUILD`). Playwright stays local (it needs a running network).

## Status

Updates come from this repository's GitHub releases: each download is checked against the sha256 digest GitHub publishes before it is installed. A release that needs a newer WordPress or PHP than the site has is not installed: WordPress refuses it where it checks, and the plugin's updater refuses the download in every other case. A wordpress.org version may come later, after independent reviews.

## Security

Please report vulnerabilities privately, never in a public issue: see [SECURITY.md](SECURITY.md).

## Contributing

Reviews, tests and issues are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md).

## How this code is written

I write this plugin with Claude Code (Anthropic's AI coding assistant): I design each feature, test it on real sites and review every release. Commits written with Claude say so in a `Co-Authored-By` line. Human review is especially welcome.

## License

GPL-2.0-or-later. The built scripts contain code of npm packages under their own licenses (most of them MIT): `build/third-party-notices.txt`, also in the release zip, names each one with its version and its license text.
