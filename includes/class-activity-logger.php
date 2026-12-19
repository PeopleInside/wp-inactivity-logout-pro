<?php
/**
 * Registro cronologia logout & sessioni rinviate (con opzioni privacy).
 *
 * @package WPInactivityLogoutPro
 * @since   1.1.4
 * @version 1.1.6
 */

namespace WPInactivityLogoutPro;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ActivityLogger {

	const OPTION_LOGS = 'wpinact_activity_logs';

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

		// Anti-flooding: un utente non può riempire il log con richieste ripetute.
		if ( self::is_rate_limited( (int) $user->ID, $event ) ) {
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
		if ( ! empty( $settings['log_strip_query'] ) && '' !== $clean_url ) {
			$clean_url = explode( '#', explode( '?', $clean_url, 2 )[0], 2 )[0];
		}

		$entry = [
			'time'       => time(),
			'event'      => $event,
			'user_id'    => (int) $user->ID,
			'user_login' => sanitize_user( (string) ( $user->user_login ?? '' ), true ),
			'roles'      => implode( ', ', $roles ),
			'page_url'   => $clean_url,
			'ip'         => self::resolve_ip( $settings ),
		];

		$logs = self::get_logs();
		array_unshift( $logs, $entry );
		$logs = self::prune( $logs, $settings );
		if ( count( $logs ) > $max_entries ) {
			$logs = array_slice( $logs, 0, $max_entries );
		}
		update_option( self::OPTION_LOGS, $logs, false );
	}

	private static function is_rate_limited( int $user_id, string $event ): bool {
		$key = 'wpinact_rl_' . $user_id . '_' . $event;
		if ( get_transient( $key ) ) {
			return true;
		}
		set_transient( $key, 1, 'session_postponed' === $event ? 60 : 5 );
		return false;
	}

	private static function resolve_ip( array $settings ): string {
		$mode = (string) ( $settings['log_ip_mode'] ?? 'anonymized' );
		if ( 'none' === $mode ) {
			return '';
		}

		$source    = (string) ( $settings['log_ip_source'] ?? 'remote_addr' );
		$candidate = '';
		if ( 'cloudflare' === $source && ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
			$candidate = trim( wp_unslash( (string) $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
		} elseif ( 'x_forwarded_for' === $source && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			// Ultimo elemento = aggiunto dal proxy fidato più vicino (il primo è falsificabile dal client).
			$parts     = array_map( 'trim', explode( ',', wp_unslash( (string) $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) );
			$candidate = (string) end( $parts );
		}
		if ( false === filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
			$candidate = ! empty( $_SERVER['REMOTE_ADDR'] ) ? trim( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		}
		if ( false === filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		if ( 'anonymized' === $mode && function_exists( 'wp_privacy_anonymize_ip' ) ) {
			return (string) wp_privacy_anonymize_ip( $candidate );
		}
		return $candidate;
	}

	/** Rimuove le righe oltre la retention (giorni; 0 = nessun limite temporale). */
	private static function prune( array $logs, array $settings ): array {
		$days = max( 0, min( 365, (int) ( $settings['log_retention_days'] ?? 30 ) ) );
		if ( $days <= 0 ) {
			return $logs;
		}
		$limit = time() - ( $days * DAY_IN_SECONDS );
		return array_values( array_filter( $logs, static function ( $e ) use ( $limit ) {
			return is_array( $e ) && (int) ( $e['time'] ?? 0 ) >= $limit;
		} ) );
	}

	/** Pulizia periodica (cron giornaliero e al salvataggio impostazioni). */
	public static function purge_expired( $settings = null ): void {
		$settings = is_array( $settings ) ? $settings : Core::get_settings();
		$logs     = self::get_logs();
		if ( empty( $logs ) ) {
			return;
		}
		$pruned = self::prune( $logs, $settings );
		if ( count( $pruned ) !== count( $logs ) ) {
			update_option( self::OPTION_LOGS, $pruned, false );
		}
	}

	/** Applica la politica IP anche alle righe già memorizzate (idempotente). */
	public static function apply_ip_policy( string $mode ): void {
		if ( 'full' === $mode ) {
			return;
		}
		$logs    = self::get_logs();
		$changed = false;
		foreach ( $logs as $i => $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['ip'] ) ) {
				continue;
			}
			$new = ( 'none' === $mode || ! function_exists( 'wp_privacy_anonymize_ip' ) )
				? ''
				: (string) wp_privacy_anonymize_ip( (string) $entry['ip'] );
			if ( $new !== $entry['ip'] ) {
				$logs[ $i ]['ip'] = $new;
				$changed          = true;
			}
		}
		if ( $changed ) {
			update_option( self::OPTION_LOGS, $logs, false );
		}
	}

	public static function get_logs(): array {
		$logs = get_option( self::OPTION_LOGS, [] );
		return is_array( $logs ) ? $logs : [];
	}

	public static function get_user_entries( int $user_id ): array {
		return array_values( array_filter( self::get_logs(), static function ( $e ) use ( $user_id ) {
			return is_array( $e ) && (int) ( $e['user_id'] ?? 0 ) === $user_id;
		} ) );
	}

	/** @return int Numero di righe rimosse. */
	public static function remove_user_entries( int $user_id ): int {
		$logs = self::get_logs();
		$kept = array_values( array_filter( $logs, static function ( $e ) use ( $user_id ) {
			return ! ( is_array( $e ) && (int) ( $e['user_id'] ?? 0 ) === $user_id );
		} ) );
		if ( count( $kept ) !== count( $logs ) ) {
			update_option( self::OPTION_LOGS, $kept, false );
		}
		return count( $logs ) - count( $kept );
	}

	public static function clear_logs(): void {
		delete_option( self::OPTION_LOGS );
	}
}
