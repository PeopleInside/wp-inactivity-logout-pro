<?php
/**
 * Aggiornamenti del plugin tramite GitHub Releases.
 * Integrato nel meccanismo nativo di WordPress (stessa interfaccia "Aggiornamento disponibile",
 * compatibile con gli auto-update nativi di WordPress).
 */

namespace WPInactivityLogoutPro;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Updater {

	private static ?Updater $instance = null;
	private string $last_asset_sha256 = '';

	const GITHUB_REPO = 'PeopleInside/wp-inactivity-logout-pro';
	const GITHUB_API_URL = 'https://api.github.com/repos/' . self::GITHUB_REPO . '/releases/latest';
	const PLUGIN_SLUG = 'wp-inactivity-logout-pro';
	const CACHE_KEY = 'wpilp_github_latest_release';
	
	/**
	 * FIX: Ridotto da 12 ore a 2 ore per un rilevamento più reattivo delle nuove release.
	 */
	const CACHE_TTL = 2 * HOUR_IN_SECONDS;
	const CACHE_FAIL_TTL = 15 * MINUTE_IN_SECONDS;

	public static function instance(): Updater {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject_update_info' ) );
		add_filter( 'plugins_api', array( $this, 'inject_plugin_info' ), 20, 3 );
		add_filter( 'upgrader_source_selection', array( $this, 'fix_source_dir' ), 10, 4 );
		add_filter( 'upgrader_pre_download', array( $this, 'verify_package_host' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( $this, 'clear_cache_after_update' ), 10, 2 );
	    // FIX: Inizializza il filesystem per prevenire errori fs_unavailable in cron
		$this->ensure_filesystem_initialized();
	}

		/**
	 * Inizializza WP_Filesystem in modo sicuro per gli aggiornamenti in background.
	 * Risolve il falso positivo "Impossibile accedere al file system" (fs_unavailable)
	 * su alcuni ambienti quando wp-cron gira senza tutte le variabili d'ambiente.
	 * Il fix è scoped esclusivamente alla directory dei plugin per massima sicurezza.
	 */
	private function ensure_filesystem_initialized() {
		// Solo in cron/WP-CLI e solo se l'amministratore non ha fissato FS_METHOD: non tocca gli aggiornamenti
		// manuali né quelli degli altri plugin eseguiti dalla bacheca.
		if ( ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) && ! defined( 'FS_METHOD' ) ) {
			add_filter( 'filesystem_method', function( $method, $args, $context ) {
				if ( defined( 'WP_PLUGIN_DIR' ) && is_string( $context ) && strpos( $context, WP_PLUGIN_DIR ) === 0 ) {
					return 'direct';
				}
				return $method;
			}, 10, 3 );
		}

		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			global $wp_filesystem;
			if ( ! ( $wp_filesystem instanceof \WP_Filesystem_Base ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				WP_Filesystem();
			}
		}
	}

	private function plugin_basename(): string {
		return plugin_basename( WPINACT_PLUGIN_FILE );
	}

	private function installed_version( $transient, string $basename ): string {
		if ( isset( $transient->checked[ $basename ] ) && '' !== $transient->checked[ $basename ] ) {
			return (string) $transient->checked[ $basename ];
		}
		return WPINACT_VERSION;
	}

	private function target_dir_name(): string {
		$dir = dirname( $this->plugin_basename() );
		if ( '.' === $dir || '' === $dir || '/' === $dir ) {
			$dir = self::PLUGIN_SLUG;
		}
		return $dir;
	}

	public function get_latest_release() {
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( 'skip' === $cached ) {
			return new \WP_Error( 'wpilp_github_check_deferred', __( 'Controllo aggiornamenti rinviato dopo un errore recente.', 'wp-inactivity-logout-pro' ) );
		}

		$response = wp_remote_get(
			self::GITHUB_API_URL,
			array(
				'timeout' => 8,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'WPInactivityLogoutPro/' . WPINACT_VERSION,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $this->remember_failure( $response );
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			if ( 404 === $code ) {
				return $this->remember_failure( new \WP_Error( 'wpilp_github_no_release', __( 'Nessuna release pubblicata su GitHub.', 'wp-inactivity-logout-pro' ) ) );
			}
			return $this->remember_failure(
				new \WP_Error(
					'wpilp_github_http_error',
					sprintf( __( 'GitHub ha risposto con codice %d.', 'wp-inactivity-logout-pro' ), $code )
				)
			);
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['tag_name'] ) ) {
			return $this->remember_failure( new \WP_Error( 'wpilp_github_bad_response', __( 'Risposta di GitHub non valida.', 'wp-inactivity-logout-pro' ) ) );
		}

		$version = preg_replace( '/^v/i', '', (string) $body['tag_name'] );
		if ( ! preg_match( '/^\d+(\.\d+){1,3}$/', $version ) ) {
			return $this->remember_failure( new \WP_Error( 'wpilp_github_invalid_version', __( 'Numero di versione della release non valido.', 'wp-inactivity-logout-pro' ) ) );
		}

		$this->last_asset_sha256 = '';
		$package_url = $this->resolve_package_url( $body );
		if ( is_wp_error( $package_url ) ) {
			return $this->remember_failure( $package_url );
		}

		$result = array(
			'version'     => $version,
			'package_url' => $package_url,
			'sha256'      => $this->last_asset_sha256,
			'html_url'    => isset( $body['html_url'] ) ? esc_url_raw( (string) $body['html_url'] ) : 'https://github.com/' . self::GITHUB_REPO . '/releases',
			'body'        => isset( $body['body'] ) ? (string) $body['body'] : '',
		);

		set_transient( self::CACHE_KEY, $result, self::CACHE_TTL );
		return $result;
	}

	private function remember_failure( \WP_Error $error ): \WP_Error {
		set_transient( self::CACHE_KEY, 'skip', self::CACHE_FAIL_TTL );
		return $error;
	}

	private function resolve_package_url( array $release ) {
		$assets = isset( $release['assets'] ) && is_array( $release['assets'] ) ? $release['assets'] : array();

		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) || empty( $asset['browser_download_url'] ) || empty( $asset['name'] ) ) {
				continue;
			}
			$asset_name = strtolower( (string) $asset['name'] );
			if ( '.zip' !== substr( $asset_name, -4 ) ) {
				continue;
			}
			$url = (string) $asset['browser_download_url'];
			if ( $this->is_trusted_github_url( $url ) ) {
				$this->last_asset_sha256 = '';
				if ( ! empty( $asset['digest'] ) && preg_match( '/^sha256:([a-f0-9]{64})$/i', (string) $asset['digest'], $m ) ) {
					$this->last_asset_sha256 = strtolower( $m[1] );
				}
				return esc_url_raw( $url );
			}
		}

		if ( ! empty( $release['zipball_url'] ) && $this->is_trusted_github_url( (string) $release['zipball_url'] ) ) {
			return esc_url_raw( (string) $release['zipball_url'] );
		}

		return new \WP_Error( 'wpilp_github_no_package', __( 'Nessun pacchetto scaricabile trovato per questa release.', 'wp-inactivity-logout-pro' ) );
	}

	/**
	 * FIX: Aggiunto 'github-releases.githubusercontent.com' alla whitelist.
	 * Questo dominio è usato da GitHub per servire gli asset delle release
	 * e senza di esso il download viene bloccato silenziosamente.
	 */
private function is_trusted_github_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' !== $parts['scheme'] ) {
			return false;
		}
		$host = strtolower( $parts['host'] );
		$path = strtolower( isset( $parts['path'] ) ? (string) $parts['path'] : '' );
		$repo = strtolower( self::GITHUB_REPO );

		// Host che servono direttamente repository/release: il percorso deve appartenere a QUESTO repository.
		$repo_prefixes = array(
			'github.com'          => '/' . $repo . '/',
			'api.github.com'      => '/repos/' . $repo . '/',
			'codeload.github.com' => '/' . $repo . '/',
		);
		if ( isset( $repo_prefixes[ $host ] ) ) {
			return 0 === strpos( $path, $repo_prefixes[ $host ] ) && false === strpos( $path, '..' );
		}

		// CDN degli asset delle release (URL firmati, il percorso non contiene il repository).
		return in_array( $host, array( 'objects.githubusercontent.com', 'github-releases.githubusercontent.com' ), true );
	}

	public function inject_update_info( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		$release = $this->get_latest_release();
		if ( is_wp_error( $release ) ) {
			return $transient;
		}

		$basename = $this->plugin_basename();

		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
			$transient->no_update = array();
		}

		$installed_version = $this->installed_version( $transient, $basename );

		if ( ! version_compare( $release['version'], $installed_version, '>' ) ) {
			unset( $transient->response[ $basename ] );
			$transient->no_update[ $basename ] = $this->build_item( $installed_version, '', $release['html_url'] );
			return $transient;
		}

		unset( $transient->no_update[ $basename ] );
		$transient->response[ $basename ] = $this->build_item( $release['version'], $release['package_url'], $release['html_url'] );

		return $transient;
	}

	private function build_item( string $version, string $package_url, string $html_url ): \stdClass {
		$item = new \stdClass();
		$item->id           = 'github.com/' . self::GITHUB_REPO;
		$item->slug         = self::PLUGIN_SLUG;
		$item->plugin       = $this->plugin_basename();
		$item->new_version  = $version;
		$item->url          = $html_url;
		$item->package      = $package_url;
		$item->tested       = '';
		$item->requires_php = '';
		$item->icons        = array();
		$item->banners      = array();
		$item->banners_rtl  = array();
		return $item;
	}

	public function inject_plugin_info( $result, string $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) ) {
			return $result;
		}
		if ( self::PLUGIN_SLUG !== $args->slug && $this->target_dir_name() !== $args->slug ) {
			return $result;
		}

		$release = $this->get_latest_release();
		if ( is_wp_error( $release ) ) {
			return $result;
		}

		$info                = new \stdClass();
		$info->name          = 'WP Inactivity Logout Pro';
		$info->slug          = self::PLUGIN_SLUG;
		$info->version       = $release['version'];
		$info->author        = '<a href="https://github.com/PeopleInside">PeopleInside</a>';
		$info->homepage      = $release['html_url'];
		$info->download_link = $release['package_url'];
		$info->sections      = array(
			'description' => wp_kses_post( wpautop( $release['body'] ) ),
		);

		return $info;
	}

	public function verify_package_host( $reply, $package, $upgrader, $hook_extra = array() ) {
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}

		$basename = $this->plugin_basename();
		$is_ours = ( ! empty( $hook_extra['plugin'] ) && $basename === (string) $hook_extra['plugin'] );

		if ( ! $is_ours && $upgrader instanceof \Plugin_Upgrader && ! empty( $upgrader->skin->plugin ) ) {
			$is_ours = ( $basename === $upgrader->skin->plugin );
		}

		if ( ! $is_ours ) {
			return $reply;
		}

		if ( ! $this->is_trusted_github_url( (string) $package ) ) {
			return new \WP_Error(
				'wpilp_untrusted_package_host',
				__( 'Il pacchetto di aggiornamento non proviene da un host GitHub attendibile: download bloccato.', 'wp-inactivity-logout-pro' )
			);
		}

		// Verifica d'integrità SHA-256 (se GitHub la pubblica per l'asset): scarichiamo noi il pacchetto e lo
		// restituiamo a WordPress solo se l'hash coincide. Senza digest il flusso nativo resta invariato.
		$release = get_transient( self::CACHE_KEY );
		$sha256  = ( is_array( $release ) && ! empty( $release['sha256'] ) && ( $release['package_url'] ?? '' ) === (string) $package ) ? (string) $release['sha256'] : '';
		if ( '' !== $sha256 ) {
			if ( ! function_exists( 'download_url' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			$tmp = download_url( (string) $package, 300 );
			if ( is_wp_error( $tmp ) ) {
				return $tmp;
			}
			if ( ! hash_equals( $sha256, (string) hash_file( 'sha256', $tmp ) ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				return new \WP_Error( 'wpilp_bad_checksum', __( 'Checksum SHA-256 del pacchetto non valido: aggiornamento bloccato.', 'wp-inactivity-logout-pro' ) );
			}
			return $tmp;
		}

		return $reply;
	}

	public function fix_source_dir( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		$plugin = isset( $hook_extra['plugin'] ) ? (string) $hook_extra['plugin'] : '';
		if ( $this->plugin_basename() !== $plugin ) {
			return $source;
		}

		global $wp_filesystem;
		if ( empty( $wp_filesystem ) ) {
			return $source;
		}

		$target_dir     = $this->target_dir_name();
		$source_dirname = basename( untrailingslashit( $source ) );
		if ( $target_dir === $source_dirname ) {
			return $source;
		}

		$desired_source = trailingslashit( dirname( untrailingslashit( $source ) ) ) . $target_dir . '/';

		if ( $wp_filesystem->exists( $desired_source ) ) {
			$wp_filesystem->delete( $desired_source, true );
		}

		$moved = $wp_filesystem->move( untrailingslashit( $source ), untrailingslashit( $desired_source ) );
		if ( ! $moved ) {
			return new \WP_Error( 'wpilp_rename_failed', __( 'Impossibile rinominare la cartella del pacchetto scaricato.', 'wp-inactivity-logout-pro' ) );
		}

		return $desired_source;
	}

	public function clear_cache_after_update( $upgrader, $hook_extra ): void {
		if ( empty( $hook_extra['action'] ) || 'update' !== $hook_extra['action'] ) {
			return;
		}
		if ( empty( $hook_extra['type'] ) || 'plugin' !== $hook_extra['type'] ) {
			return;
		}

		$plugins = array();
		if ( ! empty( $hook_extra['plugins'] ) && is_array( $hook_extra['plugins'] ) ) {
			$plugins = $hook_extra['plugins'];
		} elseif ( ! empty( $hook_extra['plugin'] ) ) {
			$plugins = array( $hook_extra['plugin'] );
		}

		if ( in_array( $this->plugin_basename(), $plugins, true ) ) {
			delete_transient( self::CACHE_KEY );
		}
	}
}
