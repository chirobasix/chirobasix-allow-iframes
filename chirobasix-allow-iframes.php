<?php
/**
 * Plugin Name: CHIROBASIX - Allow iFrames
 * Description: Grants the `unfiltered_html` capability to administrators
 *              and whitelists trusted iframe hosts (RSS.com, YouTube, Vimeo,
 *              Spotify, Apple Podcasts) so podcast embed codes save correctly
 *              when written via the WordPress REST API. WP Engine disables
 *              `unfiltered_html` by default — this plugin reinstates it for
 *              trusted admin users only.
 * Version: 1.0.0
 * Author: ChiroBasix
 * GitHub Repo: chirobasix/chirobasix-allow-iframes
 */

defined( 'ABSPATH' ) || exit;

// ─── GitHub Self-Updater for MU-Plugins ──────────────────────────────────────
// MU-plugins don't use the standard WP update system, so this class checks
// GitHub releases and overwrites this file when a newer version is available.
// Mirrors the pattern used in allow-copilot-iframe.php.

class CBX_Allow_Iframes_Updater {

    private const GITHUB_OWNER   = 'chirobasix';
    private const GITHUB_REPO    = 'chirobasix-allow-iframes';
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
            // Cache the failure briefly so we don't hammer the API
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

        // Background schedule check (no manual trigger)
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

        // Manual trigger: ?cbx_allow_iframes_update=1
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

        // Download the raw PHP file from the release (single-file mu-plugin)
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

        // Sanity check: must contain our plugin header
        if ( false === strpos( $new_content, 'CHIROBASIX - Allow iFrames' ) ) {
            return;
        }

        // Write the updated file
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

// ─── unfiltered_html grant ───────────────────────────────────────────────────
// WP Engine maps `unfiltered_html` to `do_not_allow` for all roles by default.
// Re-grant it to anyone with `manage_options` (Administrators) so REST API
// writes don't get iframes stripped by `wp_kses_post()`.

add_filter( 'map_meta_cap', function ( $caps, $cap, $user_id ) {
    if ( $cap === 'unfiltered_html' ) {
        if ( user_can( $user_id, 'manage_options' ) ) {
            return array( 'manage_options' );
        }
    }
    return $caps;
}, 1, 3 );

// ─── kses iframe whitelist ───────────────────────────────────────────────────
// Belt-and-suspenders: even if `unfiltered_html` is somehow not granted (e.g.
// an Editor user posting via REST), iframes from trusted hosts will still
// survive kses. The `acf/update_value/name=embed_code` filter below enforces
// the trusted-host check.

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

// ─── Trusted-host enforcement on ACF embed_code ──────────────────────────────
// Restrict iframe `src` on the podcast `embed_code` field to a whitelist of
// known audio/video hosts. Runs on every save (via REST or wp-admin) so
// arbitrary iframes can never be stored even if the kses gate above lets
// something through.

add_filter( 'acf/update_value/name=embed_code', function ( $value ) {
    if ( ! is_string( $value ) || $value === '' ) {
        return $value;
    }

    $allowed_hosts = array(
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

    // Only enforce when the value contains an <iframe>
    if ( stripos( $value, '<iframe' ) === false ) {
        return $value;
    }

    if ( ! preg_match( '/<iframe[^>]+src=["\']([^"\']+)["\']/i', $value, $matches ) ) {
        return $value;
    }

    $src  = $matches[1];
    $host = parse_url( $src, PHP_URL_HOST );
    if ( ! $host ) {
        return ''; // malformed, drop
    }

    $host = strtolower( $host );
    foreach ( $allowed_hosts as $allowed ) {
        if ( $host === $allowed || str_ends_with( $host, '.' . $allowed ) ) {
            return $value; // host matches whitelist, keep the iframe
        }
    }

    // Host not in whitelist — strip the value rather than risk XSS
    return '';
}, 10 );
