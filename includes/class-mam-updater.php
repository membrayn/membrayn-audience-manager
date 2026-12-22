<?php
defined( 'ABSPATH' ) || exit;

/**
 * Private update channel via GitHub Releases.
 *
 * Set "owner/repo" (and an optional read-only token for private repositories)
 * under Settings > Updates. Each release must have a tag such as v0.2.1 and a
 * zip asset named membrayn-audience-manager.zip whose top-level folder is
 * membrayn-audience-manager/. Nothing is contacted until a repository is set.
 */
class MAM_Updater {

	const SLUG = 'membrayn-audience-manager';

	public static function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'info' ), 10, 3 );
		add_filter( 'http_request_args', array( __CLASS__, 'auth' ), 10, 2 );
		add_action( 'in_plugin_update_message-' . plugin_basename( MAM_FILE ), array( __CLASS__, 'warn' ) );
	}

	public static function repo() {
		$r = (string) MAM_Settings::get( 'update_repo', '' );
		return preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $r ) ? $r : '';
	}

	private static function token() {
		return MAM_Settings::secret( 'update_token' );
	}

	/**
	 * Reduce a GitHub release API response to what WordPress needs.
	 *
	 * @param array $d         Decoded release JSON.
	 * @param bool  $use_api   Use the API asset URL (needed for private repos).
	 * @return array|null
	 */
	public static function parse_release( $d, $use_api = false ) {
		if ( ! is_array( $d ) || empty( $d['tag_name'] ) || ! is_string( $d['tag_name'] ) ) {
			return null;
		}
		$version = ltrim( $d['tag_name'], 'vV' );
		if ( ! preg_match( '/^\d+(\.\d+){1,3}([-+.][0-9A-Za-z.-]+)?$/', $version ) ) {
			return null;
		}
		$package = '';
		foreach ( (array) ( isset( $d['assets'] ) ? $d['assets'] : array() ) as $a ) {
			if ( isset( $a['name'] ) && self::SLUG . '.zip' === $a['name'] ) {
				$package = $use_api ? ( isset( $a['url'] ) ? $a['url'] : '' ) : ( isset( $a['browser_download_url'] ) ? $a['browser_download_url'] : '' );
				break;
			}
		}
		if ( '' === $package || 0 !== strpos( $package, 'https://' ) ) {
			return null;
		}
		return array(
			'version' => $version,
			'package' => $package,
			'url'     => isset( $d['html_url'] ) ? esc_url_raw( $d['html_url'] ) : '',
			'notes'   => isset( $d['body'] ) ? wp_strip_all_tags( (string) $d['body'] ) : '',
		);
	}

	/** Latest release, cached for six hours (one hour after a failure). */
	public static function release() {
		$repo = self::repo();
		if ( '' === $repo ) {
			return null;
		}
		$cached = get_transient( 'mam_release' );
		if ( is_array( $cached ) && isset( $cached['repo'] ) && $cached['repo'] === $repo ) {
			return $cached['data'];
		}
		$token   = self::token();
		$headers = array(
			'Accept'     => 'application/vnd.github+json',
			'User-Agent' => 'Membrayn-Audience-Manager',
		);
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		$res  = wp_remote_get( 'https://api.github.com/repos/' . $repo . '/releases/latest', array( 'timeout' => 10, 'headers' => $headers ) );
		$data = null;
		$ttl  = HOUR_IN_SECONDS;
		if ( is_wp_error( $res ) ) {
			MAM_Log::add( 'warning', 'Update check failed: ' . $res->get_error_message() );
		} elseif ( 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			MAM_Log::add( 'warning', 'Update check returned HTTP ' . (int) wp_remote_retrieve_response_code( $res ) . ' for ' . $repo );
		} else {
			$data = self::parse_release( json_decode( wp_remote_retrieve_body( $res ), true ), '' !== $token );
			$ttl  = 6 * HOUR_IN_SECONDS;
		}
		set_transient( 'mam_release', array( 'repo' => $repo, 'data' => $data ), $ttl );
		return $data;
	}

	public static function check( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}
		$rel = self::release();
		if ( $rel && version_compare( $rel['version'], MAM_VERSION, '>' ) ) {
			$base                       = plugin_basename( MAM_FILE );
			$transient->response[ $base ] = (object) array(
				'id'          => $base,
				'slug'        => self::SLUG,
				'plugin'      => $base,
				'new_version' => $rel['version'],
				'url'         => $rel['url'],
				'package'     => $rel['package'],
			);
		}
		return $transient;
	}

	public static function info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}
		$rel = self::release();
		if ( ! $rel ) {
			return $result;
		}
		return (object) array(
			'name'          => 'Membrayn Audience Manager',
			'slug'          => self::SLUG,
			'version'       => $rel['version'],
			'author'        => 'Membrayn',
			'homepage'      => $rel['url'],
			'download_link' => $rel['package'],
			'sections'      => array( 'changelog' => nl2br( esc_html( $rel['notes'] ) ) ),
		);
	}

	/** Add the token only to the GitHub asset download request. */
	public static function auth( $args, $url ) {
		$token = self::token();
		if ( '' !== $token && 0 === strpos( $url, 'https://api.github.com/repos/' ) && false !== strpos( $url, '/releases/assets/' ) ) {
			$args['headers']['Authorization'] = 'Bearer ' . $token;
			$args['headers']['Accept']        = 'application/octet-stream';
		}
		return $args;
	}

	public static function warn() {
		echo ' <strong>' . esc_html__( 'Back up your site (files and database) before updating.', 'membrayn-audience-manager' ) . '</strong>';
	}
}
