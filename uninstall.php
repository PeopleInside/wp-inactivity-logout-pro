<?php
/**
 * Pulizia dati alla disinstallazione (se non disattivata nelle impostazioni).
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

function wpinact_uninstall_site() {
	wp_clear_scheduled_hook( 'wpinact_purge_logs_event' );
	delete_transient( 'wpilp_github_latest_release' );

	$settings = get_option( 'wpinact_settings', [] );
	$delete   = ! is_array( $settings ) || ! array_key_exists( 'delete_data_on_uninstall', $settings ) || ! empty( $settings['delete_data_on_uninstall'] );
	if ( ! $delete ) {
		return;
	}

	delete_option( 'wpinact_settings' );
	delete_option( 'wpinact_activity_logs' );
	delete_option( 'wpinact_db_version' );
	delete_metadata( 'user', 0, '_wpinact_last_activity', '', true );
	delete_metadata( 'user', 0, 'wpinact_conflict_dismissed', '', true );
}

if ( is_multisite() ) {
	foreach ( get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) as $site_id ) {
		switch_to_blog( (int) $site_id );
		wpinact_uninstall_site();
		restore_current_blog();
	}
} else {
	wpinact_uninstall_site();
}
