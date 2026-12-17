<?php
/**
 * Registro Cronologia Logout & Sessioni Rinviate
 *
 * Memorizza gli eventi di logout automatico, logout manuale da popup,
 * scadenza a scheda chiusa e rinvio sessione ("Rimani connesso") con limite
 * configurabile di righe (autoload=false).
 *
 * @package WPInactivityLogoutPro
 * @since   1.1.4
 * @author  PeopleInside
 */

namespace WPInactivityLogoutPro;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ActivityLogger {

	const OPTION_LOGS = 'wpinact_activity_logs';

	/**
	 * Registra un evento di sicurezza/inattività.
	 *
	 * @param string        $event    Uno tra: logout_auto, logout_manual, logout_closed_tab, session_postponed.
	 * @param \WP_User|null $user     Utente coinvolto (se null usa corrente).
	 * @param string        $page_url URL della pagina coinvolta.
	 */
	public static function log_event( string $event, $user = null, string $page_url = '' ): void {
		$settings = Core::get_settings();
		if ( empty( $settings['enable_activity_log'] ) ) {
			return;
		}

		$allowed_events = [ 'logout_auto', 'logout_manual', 'logout_closed_tab', 'session_postponed' ];
		if ( ! in_array( $event, $allowed_events, true ) ) {
			return;
		}

		if ( ! is_object( $user ) || empty( $user->ID ) ) {
			$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		}

		if ( ! is_object( $user ) || empty( $user->ID ) ) {
			return;
		}

		$max_entries = max( 10, min( 500, (int) ( $settings['log_max_entries'] ?? 200 ) ) );

		$roles = [];
		if ( ! empty( $user->roles ) && is_array( $user->roles ) ) {
			foreach ( $user->roles as $role ) {
				$roles[] = sanitize_key( (string) $role );
			}
		}

		$clean_url = Core::sanitize_return_url( $page_url );
		if ( '' === $clean_url ) {
			$clean_url = Core::get_current_request_url();
		}

		$remote_ip = '';
		if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			$candidate_ip = trim( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) );
			if ( false !== filter_var( $candidate_ip, FILTER_VALIDATE_IP ) ) {
				$remote_ip = $candidate_ip;
			}
		}

		$entry = [
			'time'       => time(),
			'event'      => $event,
			'user_id'    => (int) $user->ID,
			'user_login' => sanitize_user( (string) ( $user->user_login ?? '' ), true ),
			'roles'      => implode( ', ', $roles ),
			'page_url'   => $clean_url,
			'ip'         => $remote_ip,
		];

		$logs = get_option( self::OPTION_LOGS, [] );
		if ( ! is_array( $logs ) ) {
			$logs = [];
		}

		array_unshift( $logs, $entry );
		if ( count( $logs ) > $max_entries ) {
			$logs = array_slice( $logs, 0, $max_entries );
		}

		update_option( self::OPTION_LOGS, $logs, false );
	}

	/**
	 * Restituisce i log memorizzati (più recenti in alto).
	 *
	 * @return array
	 */
	public static function get_logs(): array {
		$logs = get_option( self::OPTION_LOGS, [] );
		return is_array( $logs ) ? $logs : [];
	}

	/**
	 * Svuota tutti i log memorizzati.
	 */
	public static function clear_logs(): void {
		delete_option( self::OPTION_LOGS );
	}
}
