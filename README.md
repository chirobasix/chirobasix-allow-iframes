# CHIROBASIX - Allow iFrames

WordPress mu-plugin that grants the `unfiltered_html` capability to administrators and whitelists trusted iframe hosts (RSS.com, YouTube, Vimeo, Spotify, Apple Podcasts) so podcast embed codes save correctly when written via the WordPress REST API.

WP Engine disables `unfiltered_html` by default — even for Administrators. This plugin reinstates it for trusted admin users only, with a strict trusted-host check on `acf/update_value/name=embed_code` as a backstop.

## Why this exists

The Copilot publishes podcast episodes by POSTing to `/wp-json/wp/v2/podcast` with an `acf.embed_code` value containing an `<iframe>` to RSS.com's player. WordPress's `wp_kses_post()` filter strips the iframe (returning an empty string) unless the authenticated user has the `unfiltered_html` capability — so on WP Engine the field saves empty and the podcast page renders without a player. This plugin fixes that.

## Install (first time)

mu-plugins live in `wp-content/mu-plugins/` and aren't installable via `wp-admin` or REST. The first time you install, drop `chirobasix-allow-iframes.php` directly into that directory via SSH/SFTP. After that, the auto-updater takes over.

```bash
# WP Engine SSH example (one site)
scp chirobasix-allow-iframes.php \
  {site}@{site}.ssh.wpengine.net:sites/{site}/wp-content/mu-plugins/

# Bulk across many sites — same `wp eval-file` pattern used for previous rollouts
```

## Auto-update

On every wp-admin page load, if the current admin user has `manage_options`, the plugin polls `https://api.github.com/repos/CHIROBASIX-LLC/cbx-plugins-allow-iframes/releases/latest` (cached 6h). When the latest release tag is newer than the local `Version` header, the plugin downloads the raw `.php` from the release tag and overwrites itself via `WP_Filesystem`.

To ship an update:

1. Edit `chirobasix-allow-iframes.php` (bump the `Version` header in the file's docblock)
2. Commit + push to `main`
3. Tag a release matching the new version (e.g. `v1.1.0`)

```bash
gh release create v1.1.0 --title "v1.1.0" --notes "Release notes here"
```

All sites running the plugin will pick up the new version within 6 hours of the next admin login (or instantly via the manual `?cbx_allow_iframes_update=1` trigger).

## Source of truth

The canonical source for this plugin lives in the Copilot monorepo at `wp-engine/mu-plugins/chirobasix-allow-iframes.php`. This standalone repo exists only as the auto-update host — the file here should always match the file in the monorepo at the same version.
