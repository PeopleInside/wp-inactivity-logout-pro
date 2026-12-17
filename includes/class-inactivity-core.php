<?php
/**
 * Core Controller del Plugin
 *
 * @package WPInactivityLogoutPro
 * @since   1.0.3
 * @author  PeopleInside
 */

namespace WPInactivityLogoutPro;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Core {

    public function init() {
        add_action( 'init', [ $this, 'load_textdomain' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
    }

    public function load_textdomain() {
        load_plugin_textdomain(
            WPINACT_TEXTDOMAIN,
            false,
            dirname( plugin_basename( WPINACT_PLUGIN_FILE ) ) . '/languages'
        );
    }

    public function enqueue_assets() {
        if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
            return;
        }

        $user = wp_get_current_user();
        if ( ! self::is_user_role_targeted( $user ) ) {
            return;
        }

        $settings = self::get_settings();
        $area     = $settings['enforce_area'] ?? 'all';

        if ( 'admin_only' === $area && ! is_admin() ) {
            return;
        }
        if ( 'frontend_only' === $area && is_admin() ) {
            return;
        }

        wp_enqueue_style(
            'wpinact-modal-css',
            WPINACT_PLUGIN_URL . 'assets/css/inactivity-modal.css',
            [],
            WPINACT_VERSION
        );

        wp_enqueue_script(
            'wpinact-tracker-js',
            WPINACT_PLUGIN_URL . 'assets/js/inactivity-tracker.js',
            [],
            WPINACT_VERSION,
            true
        );

        // Rileva la lingua di WordPress
        $locale = function_exists( 'determine_locale' ) ? (string) determine_locale() : ( function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US' );
        $lang   = ( 0 === strpos( strtolower( (string) $locale ), 'it' ) ) ? 'it' : 'en';

        // Prende i messaggi personalizzati della lingua attiva, con fallback
        $strings = ! empty( $settings["strings_{$lang}"] ) ? $settings["strings_{$lang}"] : ( 'it' === $lang ? $settings['strings_it'] : $settings['strings_en'] );

        $timeout_minutes = max( 1, (int) ( $settings['timeout_minutes'] ?? 30 ) );
        $raw_warning     = isset( $settings['warning_minutes'] ) ? (int) $settings['warning_minutes'] : 15;

        // Se warning_minutes è 0 o il timeout è di 1 minuto, l'avviso popup è DISATTIVATO.
        // Se è > 0, deve consentire almeno 1 minuto di differenza rispetto al timeout totale.
        if ( $raw_warning <= 0 || $timeout_minutes <= 1 ) {
            $warning_minutes = 0;
            $enable_modal    = false;
            $countdown_diff  = 0;
        } else {
            $warning_minutes = min( $timeout_minutes - 1, max( 1, $raw_warning ) );
            $enable_modal    = true;
            $countdown_diff  = max( 1, $timeout_minutes - $warning_minutes );
        }

        $login_redirect_url = self::get_logout_redirect_url( 'inactivity_logout' );
        $audio_repeat_count = max( 1, min( 10, (int) ( $settings['audio_repeat_count'] ?? 3 ) ) );
        $audio_sound_preset = sanitize_key( $settings['audio_sound_preset'] ?? 'soft_chime' );
        if ( '' === $audio_sound_preset ) {
            $audio_sound_preset = 'soft_chime';
        }

        wp_localize_script( 'wpinact-tracker-js', 'wpInactivityData', [
            'locale'               => $locale,
            'lang'                 => $lang,
            'timeoutMs'            => $timeout_minutes * 60 * 1000,
            'warningMs'            => $warning_minutes * 60 * 1000,
            'countdownDurationMs'  => $countdown_diff * 60 * 1000,
            'serverSyncIntervalMs' => 60000,
            'enableWarningModal'   => $enable_modal,
            'enableMultiTabSync'   => ! empty( $settings['enable_multi_tab_sync'] ),
            'enableAudioAlert'     => ! empty( $settings['enable_audio_alert'] ),
            'audioSoundPreset'     => $audio_sound_preset,
            'audioRepeatCount'     => $audio_repeat_count,
            'enableTitleAlert'     => ! empty( $settings['enable_title_alert'] ),
            'ajaxUrl'              => admin_url( 'admin-ajax.php' ),
            'restUrl'              => esc_url_raw( rest_url( 'wpinact/v1/keepalive' ) ),
            'logoutUrl'            => wp_logout_url( $login_redirect_url ),
            'loginRedirectUrl'     => $login_redirect_url,
            'nonce'                => wp_create_nonce( 'wpinact_session_nonce' ),
            'strings'              => [
                'modalTitle'     => esc_html( $strings['modal_title'] ?? '' ),
                'modalMessage'   => esc_html( $strings['modal_message'] ?? '' ),
                'countdownLabel' => esc_html( $strings['countdown_label'] ?? '' ),
                'btnStayLogin'   => esc_html( $strings['btn_stay_login'] ?? '' ),
                'btnLogoutNow'   => esc_html( $strings['btn_logout_now'] ?? '' ),
                'tabAlertTitle'  => esc_html( ! empty( $strings['tab_alert_title'] ) ? $strings['tab_alert_title'] : ( 'it' === $lang ? 'Sessione in scadenza!' : 'Session Expiring!' ) ),
            ],
        ] );
    }

    public static function get_logout_redirect_url( $status = 'inactivity_logout' ) {
        $settings      = self::get_settings();
        $redirect_type = $settings['redirect_type'] ?? 'login_notice';

        if ( 'custom_url' === $redirect_type && ! empty( $settings['custom_redirect_url'] ) ) {
            return esc_url_raw( $settings['custom_redirect_url'] );
        }

        if ( 'front_page' === $redirect_type ) {
            return add_query_arg( [ 'wpinact_status' => $status ], home_url( '/' ) );
        }

        return add_query_arg( [ 'wpinact_status' => $status ], wp_login_url() );
    }

    public static function get_settings() {
        $defaults = [
            'timeout_minutes'         => 30,
            'warning_minutes'         => 15,
            'enable_closed_tab_guard' => true,
            'enforce_area'            => 'all',
            'selected_roles'          => [ 'administrator', 'editor', 'author', 'shop_manager', 'subscriber' ],
            'redirect_type'           => 'login_notice',
            'custom_redirect_url'     => '',
            'enable_audio_alert'      => true,
            'audio_sound_preset'      => 'soft_chime',
            'audio_repeat_count'      => 3,
            'enable_title_alert'      => true,
            'enable_multi_tab_sync'   => true,
            'strings_it'              => [
                'modal_title'       => 'Sessione in scadenza per inattività',
                'modal_message'     => 'Non abbiamo rilevato alcuna attività di recente. Per motivi di sicurezza, verrai disconnesso automaticamente.',
                'countdown_label'   => 'Disconnessione automatica tra:',
                'btn_stay_login'    => 'Rimani connesso',
                'btn_logout_now'    => 'Disconnettiti ora',
                'loggedout_notice'  => 'Sei stato disconnesso per inattività prolungata.',
                'closed_tab_notice' => 'La tua sessione precedente è scaduta mentre la scheda era chiusa.',
                'tab_alert_title'   => 'Sessione in scadenza!',
            ],
            'strings_en'              => [
                'modal_title'       => 'Session Expiring Due to Inactivity',
                'modal_message'     => 'We have not detected any activity recently. For your security, you will be logged out automatically.',
                'countdown_label'   => 'Automatic logout in:',
                'btn_stay_login'    => 'Stay Logged In',
                'btn_logout_now'    => 'Log Out Now',
                'loggedout_notice'  => 'You have been logged out due to extended inactivity.',
                'closed_tab_notice' => 'Your previous session expired while your browser tab was closed.',
                'tab_alert_title'   => 'Session Expiring!',
            ],
        ];

        $saved = get_option( 'wpinact_settings', [] );
        if ( ! is_array( $saved ) ) {
            $saved = [];
        }

        $merged = wp_parse_args( $saved, $defaults );

        foreach ( [ 'strings_it', 'strings_en' ] as $lang_key ) {
            $saved_lang           = ( isset( $saved[ $lang_key ] ) && is_array( $saved[ $lang_key ] ) ) ? $saved[ $lang_key ] : [];
            $filtered_saved_lang  = array_filter( $saved_lang, static function( $val ) {
                return '' !== $val && null !== $val;
            } );
            $merged[ $lang_key ]  = wp_parse_args( $filtered_saved_lang, $defaults[ $lang_key ] );
        }

        return $merged;
    }

    public static function is_user_role_targeted( $user = null ) {
        if ( ! is_object( $user ) || empty( $user->roles ) || ! is_array( $user->roles ) ) {
            return false;
        }

        $settings = self::get_settings();
        $targeted = $settings['selected_roles'] ?? [];

        if ( empty( $targeted ) || ! is_array( $targeted ) ) {
            return true;
        }

        foreach ( $user->roles as $role ) {
            if ( in_array( $role, $targeted, true ) ) {
                return true;
            }
        }

        return false;
    }
}
