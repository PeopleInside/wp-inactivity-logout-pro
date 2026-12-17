<?php
/**
 * Gestore Richieste AJAX e Endpoint REST
 *
 * @package WPInactivityLogoutPro
 * @since   1.0.3
 * @author  PeopleInside
 */

namespace WPInactivityLogoutPro;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AjaxHandler {

    const NONCE_ACTION = 'wpinact_session_nonce';

    public function init() {
        add_action( 'wp_ajax_wpinact_keepalive', [ $this, 'handle_keepalive_ajax' ] );
        add_action( 'wp_ajax_wpinact_logout_now', [ $this, 'handle_logout_ajax' ] );
        add_action( 'rest_api_init', [ $this, 'register_rest_routes' ] );
    }

    public function register_rest_routes() {
        register_rest_route( 'wpinact/v1', '/keepalive', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'handle_keepalive_rest' ],
            'permission_callback' => function() {
                return function_exists( 'is_user_logged_in' ) && is_user_logged_in();
            },
        ] );
    }

    public function handle_keepalive_ajax() {
        check_ajax_referer( self::NONCE_ACTION, 'nonce' );

        $user_id = get_current_user_id();
        if ( ! $user_id ) {
            wp_send_json_error( [ 'message' => 'Unauthorized' ], 401 );
        }

        update_user_meta( $user_id, '_wpinact_last_activity', time() );

        $reason = isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( (string) $_POST['reason'] ) ) : '';
        if ( 'stay_logged_in' === $reason && class_exists( __NAMESPACE__ . '\ActivityLogger' ) ) {
            $raw_return_url = isset( $_POST['return_url'] ) ? wp_unslash( (string) $_POST['return_url'] ) : '';
            $return_url     = Core::sanitize_return_url( $raw_return_url );
            ActivityLogger::log_event( 'session_postponed', wp_get_current_user(), $return_url );
        }

        wp_send_json_success( [
            'status'    => 'session_refreshed',
            'timestamp' => time(),
            'nonce'     => wp_create_nonce( self::NONCE_ACTION ),
        ] );
    }

    public function handle_keepalive_rest( $request = null ) {
        $user_id = get_current_user_id();
        if ( $user_id ) {
            update_user_meta( $user_id, '_wpinact_last_activity', time() );
        }

        if ( function_exists( 'rest_ensure_response' ) ) {
            return rest_ensure_response( [
                'success'   => true,
                'status'    => 'session_refreshed',
                'timestamp' => time(),
            ] );
        }

        return [ 'success' => true ];
    }

    public function handle_logout_ajax() {
        $raw_return_url = isset( $_POST['return_url'] ) ? wp_unslash( (string) $_POST['return_url'] ) : '';
        $return_url     = Core::sanitize_return_url( $raw_return_url );
        if ( '' === $return_url && function_exists( 'wp_get_referer' ) ) {
            $return_url = Core::sanitize_return_url( (string) wp_get_referer() );
        }

        $settings    = Core::get_settings();
        $no_redirect = ! empty( $settings['disable_logout_redirect'] );
        $redirect    = Core::get_logout_redirect_url( 'inactivity_logout', $return_url );

        if ( ! is_user_logged_in() ) {
            wp_send_json_success( [
                'logged_out'  => true,
                'no_redirect' => $no_redirect,
                'redirect'    => $redirect,
            ] );
        }

        check_ajax_referer( self::NONCE_ACTION, 'nonce' );

        $user    = wp_get_current_user();
        $user_id = get_current_user_id();
        $reason  = isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( (string) $_POST['reason'] ) ) : 'auto_timeout';
        $event   = ( 'manual_button' === $reason ) ? 'logout_manual' : 'logout_auto';

        if ( $user_id ) {
            if ( class_exists( __NAMESPACE__ . '\ActivityLogger' ) ) {
                ActivityLogger::log_event( $event, $user, $return_url );
            }

            if ( function_exists( 'wp_logout' ) ) {
                wp_logout();
            }

            delete_user_meta( $user_id, '_wpinact_last_activity' );
        }

        wp_send_json_success( [
            'logged_out'  => true,
            'no_redirect' => $no_redirect,
            'redirect'    => $redirect,
        ] );
    }
}
