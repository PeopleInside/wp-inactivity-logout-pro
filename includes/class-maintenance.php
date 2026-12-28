<?php
/**
 * Manutenzione: cron di pulizia log, upgrade, strumenti privacy GDPR.
 *
 * @package WPInactivityLogoutPro
 * @since   1.1.6
 */

namespace WPInactivityLogoutPro;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Maintenance {

	const CRON_HOOK  = 'wpinact_purge_logs_event';
	const DB_VERSION = 'wpinact_db_version';

	public function init() {
		add_action( self::CRON_HOOK, [ ActivityLogger::class, 'purge_expired' ] );
		add_action( 'init', [ __CLASS__, 'ensure_cron' ] );
		add_action( 'admin_init', [ $this, 'maybe_upgrade' ] );
		add_action( 'admin_init', [ $this, 'register_privacy_policy_content' ] );
		add_filter( 'wp_privacy_personal_data_exporters', [ $this, 'register_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ $this, 'register_eraser' ] );
	}

	public static function ensure_cron() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function unschedule_cron() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/** Migrazione una tantum: elimina il vecchio timestamp per-utente e aggiorna i default 1.1.7. */
	public function maybe_upgrade() {
		$current_db_version = (string) get_option( self::DB_VERSION, '' );
		if ( $current_db_version === WPINACT_VERSION ) {
			return;
		}
		delete_metadata( 'user', 0, '_wpinact_last_activity', '', true );

		// Migrazione una tantum per la 1.1.7: loop audio ogni 5 min attivo di default e sfondo più trasparente.
		if ( '' === $current_db_version || version_compare( $current_db_version, '1.1.7', '<' ) ) {
			$saved_settings = get_option( 'wpinact_settings', null );
			if ( is_array( $saved_settings ) ) {
				$updated = false;
				if ( ! array_key_exists( 'audio_loop_interval_minutes', $saved_settings ) ) {
					$saved_settings['enable_audio_loop']           = true;
					$saved_settings['audio_loop_interval_minutes'] = 5;
					$updated                                       = true;
				}
				if ( ! array_key_exists( 'backdrop_opacity', $saved_settings ) ) {
					$saved_settings['backdrop_opacity'] = 35;
					$updated                            = true;
				}
				if ( $updated ) {
					update_option( 'wpinact_settings', $saved_settings );
				}
			}
		}

		self::ensure_cron();
		ActivityLogger::purge_expired();
		update_option( self::DB_VERSION, WPINACT_VERSION, false );
	}

	public function register_privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<h3>WP Inactivity Logout Pro</h3>'
			. '<p>' . esc_html__( 'Il plugin memorizza, per ogni utente autenticato, un timestamp di ultima attività all’interno del token di sessione di WordPress. Se il registro attività è abilitato, vengono salvati per un periodo limitato: data/ora, evento (logout o rinvio sessione), nome utente, ruolo, pagina visitata e, in base alle impostazioni, l’indirizzo IP (anonimizzato, completo o assente). I dati sono cancellati automaticamente alla scadenza del periodo di conservazione configurato e non sono inviati a terzi.', 'wp-inactivity-logout-pro' ) . '</p>';
		wp_add_privacy_policy_content( 'WP Inactivity Logout Pro', wp_kses_post( $text ) );
	}

	public function register_exporter( $exporters ) {
		$exporters['wp-inactivity-logout-pro'] = [
			'exporter_friendly_name' => 'WP Inactivity Logout Pro',
			'callback'               => [ $this, 'export_user_data' ],
		];
		return $exporters;
	}

	public function register_eraser( $erasers ) {
		$erasers['wp-inactivity-logout-pro'] = [
			'eraser_friendly_name' => 'WP Inactivity Logout Pro',
			'callback'             => [ $this, 'erase_user_data' ],
		];
		return $erasers;
	}

	public function export_user_data( $email_address, $page = 1 ) {
		$user  = get_user_by( 'email', (string) $email_address );
		$items = [];
		if ( $user ) {
			foreach ( ActivityLogger::get_user_entries( (int) $user->ID ) as $i => $e ) {
				$items[] = [
					'group_id'    => 'wpinact-activity-log',
					'group_label' => 'Inactivity Logout Log',
					'item_id'     => 'wpinact-log-' . $user->ID . '-' . $i,
					'data'        => [
						[ 'name' => 'Time', 'value' => wp_date( 'Y-m-d H:i:s', (int) ( $e['time'] ?? 0 ) ) ],
						[ 'name' => 'Event', 'value' => (string) ( $e['event'] ?? '' ) ],
						[ 'name' => 'Page', 'value' => (string) ( $e['page_url'] ?? '' ) ],
						[ 'name' => 'IP', 'value' => (string) ( $e['ip'] ?? '' ) ],
					],
				];
			}
		}
		return [ 'data' => $items, 'done' => true ];
	}

	public function erase_user_data( $email_address, $page = 1 ) {
		$user    = get_user_by( 'email', (string) $email_address );
		$removed = $user ? ActivityLogger::remove_user_entries( (int) $user->ID ) : 0;
		return [
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => [],
			'done'           => true,
		];
	}
}
