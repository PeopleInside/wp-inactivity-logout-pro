<?php
/**
 * Rileva plugin/codice che gestiscono sessioni di login o logout per inattività
 * e avvisa l'amministratore di un possibile conflitto.
 *
 * @package WPInactivityLogoutPro
 * @since   1.1.6
 */

namespace WPInactivityLogoutPro;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CompatChecker {

	const DISMISS_META = 'wpinact_conflict_dismissed';

	/** Prefissi cartella di plugin noti (estendibile con il filtro wpinact_conflict_plugins). */
	private static function known_plugins(): array {
		return (array) apply_filters( 'wpinact_conflict_plugins', [
			'inactive-logout'        => 'Inactive Logout',
			'wp-session-timeout'     => 'WP Session Timeout',
			'wp-auto-logout'         => 'WP Auto Logout',
			'auto-logout'            => 'Auto Logout',
			'idle-user-logout'       => 'Idle User Logout',
			'wp-idle-logout'         => 'WP Idle Logout',
			'better-wp-security'     => 'Solid Security (session hardening)',
			'solid-security'         => 'Solid Security (session hardening)',
			'ithemes-security-pro'   => 'Solid Security Pro (session hardening)',
		] );
	}

	public function init() {
		add_action( 'admin_init', [ $this, 'handle_dismiss' ] );
		add_action( 'admin_notices', [ $this, 'render_notice' ] );
	}

	/** @return array<int,array{id:string,label:string,detail:string}> */
	public static function detect(): array {
		$found = [];
		$own   = plugin_basename( WPINACT_PLUGIN_FILE );

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = function_exists( 'get_plugins' ) ? get_plugins() : [];
		$active = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}
		$known    = self::known_plugins();
		$patterns = [
			'/(auto|idle|inactiv\w*|force[d]?)[\s_-]*(user[\s_-]*)?(log[\s_-]?out|sign[\s_-]?out)/i',
			'/session[\s_-]*(expir\w*|timeout|manag\w*|limit\w*|control)/i',
			'/(idle|login)[\s_-]*(timeout|session)/i',
		];

		foreach ( array_unique( $active ) as $basename ) {
			if ( $basename === $own ) {
				continue;
			}
			$slug = dirname( $basename );
			$slug = '.' === $slug ? basename( $basename, '.php' ) : $slug;
			$name = isset( $all[ $basename ]['Name'] ) ? (string) $all[ $basename ]['Name'] : $slug;

			if ( isset( $known[ $slug ] ) ) {
				$found[ 'plugin:' . $slug ] = [ 'id' => 'plugin:' . $slug, 'label' => $name, 'detail' => (string) $known[ $slug ] ];
				continue;
			}
			foreach ( $patterns as $re ) {
				if ( preg_match( $re, $name ) || preg_match( $re, $slug ) ) {
					$found[ 'plugin:' . $slug ] = [ 'id' => 'plugin:' . $slug, 'label' => $name, 'detail' => '' ];
					break;
				}
			}
		}

		// Codice che altera durata cookie o gestione token di sessione.
		foreach ( [ 'auth_cookie_expiration' => 'auth_cookie_expiration', 'session_token_manager' => 'session_token_manager' ] as $hook => $label ) {
			foreach ( self::hook_owners( $hook ) as $owner ) {
				$found[ 'hook:' . $hook . ':' . $owner ] = [
					'id'     => 'hook:' . $hook . ':' . $owner,
					'label'  => $owner,
					'detail' => $label,
				];
			}
		}

		return array_values( $found );
	}

	/** Restituisce i "proprietari" (plugin/tema) dei callback registrati su un hook, escluso questo plugin. */
	private static function hook_owners( string $hook ): array {
		global $wp_filter;
		$owners = [];
		if ( empty( $wp_filter[ $hook ] ) || ! is_object( $wp_filter[ $hook ] ) || empty( $wp_filter[ $hook ]->callbacks ) ) {
			return $owners;
		}
		$plugin_dir = wp_normalize_path( WP_PLUGIN_DIR ) . '/';
		$own_dir    = wp_normalize_path( WPINACT_PLUGIN_DIR );

		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $cb ) {
				$file = self::callback_file( $cb['function'] ?? null );
				$file = '' !== $file ? wp_normalize_path( $file ) : '';
				if ( '' !== $file && 0 === strpos( $file, $own_dir ) ) {
					continue;
				}
				if ( '' !== $file && 0 === strpos( $file, $plugin_dir ) ) {
					$rel      = substr( $file, strlen( $plugin_dir ) );
					$owners[] = explode( '/', $rel )[0];
				} elseif ( '' !== $file && false !== strpos( $file, '/themes/' ) ) {
					$owners[] = 'theme';
				} else {
					$owners[] = 'custom code (mu-plugin / functions.php)';
				}
			}
		}
		return array_values( array_unique( $owners ) );
	}

	private static function callback_file( $fn ): string {
		try {
			if ( is_array( $fn ) && isset( $fn[0], $fn[1] ) ) {
				return (string) ( new \ReflectionMethod( $fn[0], (string) $fn[1] ) )->getFileName();
			}
			if ( is_string( $fn ) && function_exists( $fn ) ) {
				return (string) ( new \ReflectionFunction( $fn ) )->getFileName();
			}
			if ( $fn instanceof \Closure ) {
				return (string) ( new \ReflectionFunction( $fn ) )->getFileName();
			}
			if ( is_object( $fn ) && method_exists( $fn, '__invoke' ) ) {
				return (string) ( new \ReflectionMethod( $fn, '__invoke' ) )->getFileName();
			}
		} catch ( \Throwable $e ) {
			return '';
		}
		return '';
	}

	private static function signature( array $conflicts ): string {
		$ids = wp_list_pluck( $conflicts, 'id' );
		sort( $ids );
		return md5( implode( '|', $ids ) );
	}

	public function handle_dismiss() {
		if ( empty( $_GET['wpinact_dismiss_conflict'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'wpinact_dismiss_conflict' );
		update_user_meta( get_current_user_id(), self::DISMISS_META, sanitize_key( wp_unslash( (string) $_GET['wpinact_dismiss_conflict'] ) ) );
		wp_safe_redirect( remove_query_arg( [ 'wpinact_dismiss_conflict', '_wpnonce' ] ) );
		exit;
	}

	public function render_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, [ 'plugins', 'dashboard', 'settings_page_' . AdminSettings::PAGE_SLUG ], true ) ) {
			return;
		}

		$conflicts = self::detect();
		if ( empty( $conflicts ) ) {
			return;
		}
		$sig = self::signature( $conflicts );
		if ( get_user_meta( get_current_user_id(), self::DISMISS_META, true ) === $sig ) {
			return;
		}

		$is_it = 0 === strpos( strtolower( (string) determine_locale() ), 'it' );
		$items = '';
		foreach ( $conflicts as $c ) {
			$items .= '<li><strong>' . esc_html( $c['label'] ) . '</strong>' . ( '' !== $c['detail'] ? ' <code>' . esc_html( $c['detail'] ) . '</code>' : '' ) . '</li>';
		}
		$dismiss = wp_nonce_url( add_query_arg( 'wpinact_dismiss_conflict', $sig ), 'wpinact_dismiss_conflict' );

		echo '<div class="notice notice-warning"><p><strong>WP Inactivity Logout Pro:</strong> ' . esc_html(
			$is_it
				? 'rilevati altri plugin o codice che gestiscono sessioni/logout o la durata dei cookie di login. Più sistemi attivi insieme possono generare disconnessioni anticipate, popup duplicati o timeout incoerenti. Disattiva la funzione equivalente negli altri plugin oppure verifica il comportamento:'
				: 'detected other plugins or code that manage login sessions/logout or the login cookie lifetime. Running several systems together can cause early logouts, duplicate popups or inconsistent timeouts. Disable the equivalent feature in the other plugins, or verify the behaviour:'
		) . '</p><ul style="list-style:disc;margin-left:22px;">' . $items . '</ul><p><a href="' . esc_url( $dismiss ) . '">' . esc_html( $is_it ? 'Ho capito, nascondi questo avviso' : 'Got it, hide this notice' ) . '</a></p></div>';
	}
}
