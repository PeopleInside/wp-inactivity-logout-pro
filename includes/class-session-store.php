<?php
/**
 * Ultima attività per singola sessione (token di login), non per utente.
 *
 * Il timestamp è salvato dentro il token di sessione nativo di WordPress
 * (WP_Session_Tokens), così ogni dispositivo/browser scade in modo indipendente
 * e un cookie rubato non resta vivo grazie all'attività dell'utente altrove.
 *
 * @package WPInactivityLogoutPro
 * @since   1.1.6
 */

namespace WPInactivityLogoutPro;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SessionStore {

	const KEY = 'wpinact_last';

	public static function current_token(): string {
		return function_exists( 'wp_get_session_token' ) ? (string) wp_get_session_token() : '';
	}

	/** Ultimo timestamp registrato per la sessione (0 se assente). */
	public static function get_last_activity( int $user_id, string $token = '' ): int {
		$token = '' !== $token ? $token : self::current_token();
		if ( $user_id <= 0 || '' === $token || ! class_exists( '\WP_Session_Tokens' ) ) {
			return 0;
		}
		$session = \WP_Session_Tokens::get_instance( $user_id )->get( $token );
		return ( is_array( $session ) && isset( $session[ self::KEY ] ) ) ? (int) $session[ self::KEY ] : 0;
	}

	/** Aggiorna il timestamp della sessione indicata (o di quella corrente). */
	public static function touch( int $user_id, string $token = '', int $time = 0 ): bool {
		$token = '' !== $token ? $token : self::current_token();
		if ( $user_id <= 0 || '' === $token || ! class_exists( '\WP_Session_Tokens' ) ) {
			return false;
		}
		$manager = \WP_Session_Tokens::get_instance( $user_id );
		$session = $manager->get( $token );
		if ( ! is_array( $session ) ) {
			return false;
		}
		$session[ self::KEY ] = $time > 0 ? $time : time();
		$manager->update( $token, $session );
		return true;
	}
}
