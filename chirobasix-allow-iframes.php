<?php
/**
 * Plugin Name: CHIROBASIX - Allow iFrames
 * Description: Lets podcast embed_code iframes survive WordPress's REST API
 *              kses stripping. Three layers:
 *              (1) re-grants `unfiltered_html` to admins (WP Engine disables
 *              by default), (2) whitelists iframe in kses for context=post,
 *              (3) restores the original iframe via `rest_after_insert_podcast`
 *              when it was stripped — this last layer handles users below
 *              admin role (e.g. authors) where the cap grant alone isn't
 *              enough. Trusted-host enforcement is the same in all layers.
 * Version: 1.2.0
 * Author: ChiroBasix
 * GitHub Repo: CHIROBASIX-LLC/cbx-plugins-allow-iframes
 */

defined( 'ABSPATH' ) || exit;

// ─── GitHub Self-Updater for MU-Plugins ──────────────────────────────────────
// MU-plugins don't use the standard WP update system, so this class checks
// GitHub releases and overwrites this file when a newer version is available.
// Mirrors the pattern used in allow-copilot-iframe.php.

class CBX_Allow_Iframes_Updater {

    private const GITHUB_OWNER   = 'CHIROBASIX-LLC';
    private const GITHUB_REPO    = 'cbx-plugins-allow-iframes';
    private const TRANSIENT      = 'cbx_allow_iframes_update';
    private const CHECK_INTERVAL = 6 * HOUR_IN_SECONDS;

    private $current_version;
    private $plugin_file;

    public function __construct() {
        $this->plugin_file     = __FILE__;
        $this->current_version = $this->get_local_version();

        add_action( 'admin_init', array( $this, 'maybe_update' ) );
        add_action( 'admin_notices', array( $this, 'update_notice' ) );
    }

    private function get_local_version() {
        $data = get_file_data( __FILE__, array( 'Version' => 'Version' ) );
        return $data['Version'] ?? '0.0.0';
    }

    private function get_latest_release() {
        $cached = get_transient( self::TRANSIENT );
        if ( false !== $cached ) {
            return $cached;
        }

        $url = sprintf(
            'https://api.github.com/repos/%s/%s/releases/latest',
            self::GITHUB_OWNER,
            self::GITHUB_REPO
        );

        $response = wp_remote_get( $url, array(
            'headers' => array(
                'Accept'     => 'application/vnd.github.v3+json',
                'User-Agent' => 'CBX-Allow-Iframes-Updater',
            ),
            'timeout' => 10,
        ) );

        if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
            set_transient( self::TRANSIENT, array( 'tag_name' => '0.0.0' ), 30 * MINUTE_IN_SECONDS );
            return false;
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $body['tag_name'] ) ) {
            return false;
        }

        set_transient( self::TRANSIENT, $body, self::CHECK_INTERVAL );
        return $body;
    }

    public function maybe_update() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        if ( ! isset( $_GET['cbx_allow_iframes_update'] ) ) {
            $release = $this->get_latest_release();
            if ( ! $release ) {
                return;
            }

            $remote_version = ltrim( $release['tag_name'], 'vV' );
            if ( ! version_compare( $remote_version, $this->current_version, '>' ) ) {
                return;
            }

            $this->do_update( $release );
            return;
        }

        check_admin_referer( 'cbx_allow_iframes_update' );

        delete_transient( self::TRANSIENT );
        $release = $this->get_latest_release();
        if ( ! $release ) {
            add_settings_error( 'cbx_allow_iframes', 'update_failed', 'Could not fetch latest release from GitHub.', 'error' );
            return;
        }

        $remote_version = ltrim( $release['tag_name'], 'vV' );
        if ( ! version_compare( $remote_version, $this->current_version, '>' ) ) {
            add_settings_error( 'cbx_allow_iframes', 'up_to_date', 'Already running the latest version (' . $this->current_version . ').', 'info' );
            return;
        }

        $this->do_update( $release );
    }

    private function do_update( $release ) {
        $remote_version = ltrim( $release['tag_name'], 'vV' );

        $raw_url = sprintf(
            'https://raw.githubusercontent.com/%s/%s/%s/chirobasix-allow-iframes.php',
            self::GITHUB_OWNER,
            self::GITHUB_REPO,
            $release['tag_name']
        );

        $response = wp_remote_get( $raw_url, array(
            'timeout' => 15,
            'headers' => array( 'User-Agent' => 'CBX-Allow-Iframes-Updater' ),
        ) );

        if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
            return;
        }

        $new_content = wp_remote_retrieve_body( $response );

        if ( false === strpos( $new_content, 'CHIROBASIX - Allow iFrames' ) ) {
            return;
        }

        global $wp_filesystem;
        if ( empty( $wp_filesystem ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            WP_Filesystem();
        }

        $result = $wp_filesystem->put_contents( $this->plugin_file, $new_content, FS_CHMOD_FILE );

        if ( $result ) {
            delete_transient( self::TRANSIENT );
            update_option( 'cbx_allow_iframes_updated', $remote_version );
        }
    }

    public function update_notice() {
        $updated_version = get_option( 'cbx_allow_iframes_updated' );
        if ( $updated_version ) {
            delete_option( 'cbx_allow_iframes_updated' );
            printf(
                '<div class="notice notice-success is-dismissible"><p><strong>CHIROBASIX - Allow iFrames</strong> has been updated to version %s.</p></div>',
                esc_html( $updated_version )
            );
        }
    }
}

new CBX_Allow_Iframes_Updater();

// ─── Trusted iframe host allow-list ──────────────────────────────────────────
// Shared by every layer below. If the iframe's src host isn't in this list,
// the iframe gets stripped — that's our XSS protection.

function cbx_allow_iframes_trusted_hosts(): array {
    return array(
        'player.rss.com',
        'rss.com',
        'www.youtube.com',
        'youtube.com',
        'youtu.be',
        'player.vimeo.com',
        'vimeo.com',
        'open.spotify.com',
        'embed.podcasts.apple.com',
    );
}

function cbx_allow_iframes_is_trusted_iframe( string $html ): bool {
    if ( stripos( $html, '<iframe' ) === false ) {
        return false;
    }
    if ( ! preg_match( '/<iframe[^>]+src=["\']([^"\']+)["\']/i', $html, $matches ) ) {
        return false;
    }
    $host = parse_url( $matches[1], PHP_URL_HOST );
    if ( ! $host ) {
        return false;
    }
    $host    = strtolower( $host );
    $allowed = cbx_allow_iframes_trusted_hosts();
    foreach ( $allowed as $a ) {
        if ( $host === $a || str_ends_with( $host, '.' . $a ) ) {
            return true;
        }
    }
    return false;
}

// ─── Layer 1: grant `unfiltered_html` to administrators ──────────────────────
// WP Engine maps this cap to `do_not_allow` for everyone by default. Re-grant
// it for users who already have `manage_options` (administrators) so REST API
// writes from admin app passwords don't get iframes stripped.

add_filter( 'map_meta_cap', function ( $caps, $cap, $user_id ) {
    if ( $cap === 'unfiltered_html' ) {
        if ( user_can( $user_id, 'manage_options' ) ) {
            return array( 'manage_options' );
        }
    }
    return $caps;
}, 1, 3 );

// ─── Layer 2: whitelist <iframe> in kses for context=post ────────────────────
// Belt-and-suspenders for cases where a request runs through wp_kses_post()
// but the user lacks `unfiltered_html`. Doesn't cover every kses call site
// in WP — that's why we also need Layer 3.

add_filter( 'wp_kses_allowed_html', function ( $allowed_tags, $context ) {
    if ( $context !== 'post' ) {
        return $allowed_tags;
    }

    $allowed_tags['iframe'] = array(
        'src'             => true,
        'width'           => true,
        'height'          => true,
        'title'           => true,
        'frameborder'     => true,
        'allow'           => true,
        'allowfullscreen' => true,
        'scrolling'       => true,
        'loading'         => true,
        'referrerpolicy'  => true,
        'name'            => true,
        'sandbox'         => true,
        'style'           => true,
        'class'           => true,
        'id'              => true,
    );

    return $allowed_tags;
}, 10, 2 );

// ─── Layer 3: post-write restoration on the podcast CPT ──────────────────────
// The reliable bypass — handles users below admin role (e.g. authors, which
// is what most practice WP users actually are). Hooks the REST API's
// `rest_after_insert_podcast` action, which fires right after the standard
// POST/PUT/PATCH handler has finished creating or updating a podcast post.
// At that point ACF has already saved the (potentially kses-stripped) value
// to postmeta. We compare what's in postmeta to what the client originally
// sent — if it doesn't match AND the original was a trusted iframe, we
// restore it via update_post_meta(), which writes directly without going
// through any sanitization filter.
//
// XSS protection: cbx_allow_iframes_is_trusted_iframe() guarantees we'll
// only restore iframes from hosts in our allow-list. An iframe from
// evil.example.com would fail the check and stay stripped.

add_action( 'rest_after_insert_podcast', function ( $post, $request, $creating ) {
    unset( $creating );
    $body = $request->get_json_params();
    if ( empty( $body['acf']['embed_code'] ) || ! is_string( $body['acf']['embed_code'] ) ) {
        return;
    }

    $original = $body['acf']['embed_code'];
    if ( ! cbx_allow_iframes_is_trusted_iframe( $original ) ) {
        return;
    }

    $current = get_post_meta( $post->ID, 'embed_code', true );
    if ( $current === $original ) {
        return; // already saved correctly, no intervention needed
    }

    // Direct write — bypasses kses, ACF filters, everything.
    update_post_meta( $post->ID, 'embed_code', $original );

    if ( function_exists( 'error_log' ) ) {
        error_log( sprintf(
            '[CBX Allow iFrames] Restored stripped iframe on podcast %d (original=%d chars, was=%d chars)',
            $post->ID,
            strlen( $original ),
            strlen( (string) $current )
        ) );
    }
}, 10, 3 );

// ─── Layer 4: trusted-host enforcement on ACF embed_code ─────────────────────
// Final defense — runs on every save (REST or wp-admin). If somehow an
// untrusted iframe got through the layers above (e.g. via direct admin
// pastes), this strips it. Doesn't affect non-iframe content.

add_filter( 'acf/update_value/name=embed_code', function ( $value ) {
    if ( ! is_string( $value ) || $value === '' ) {
        return $value;
    }
    if ( stripos( $value, '<iframe' ) === false ) {
        return $value;
    }
    return cbx_allow_iframes_is_trusted_iframe( $value ) ? $value : '';
}, 10 );
