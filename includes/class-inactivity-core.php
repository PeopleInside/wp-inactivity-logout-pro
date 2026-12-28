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

        self::enqueue_tracker_assets();
    }

    /**
     * Enqueues CSS/JS and localized config for either active tracking or post-logout notice mode.
     *
     * @param array $overrides Optional localized config overrides.
     */
    public static function enqueue_tracker_assets( array $overrides = [] ) {
        $settings = self::get_settings();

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

        $current_page_url   = self::get_current_request_url();
        $login_redirect_url = self::get_logout_redirect_url( 'inactivity_logout', $current_page_url );
        $audio_repeat_count = max( 1, min( 10, (int) ( $settings['audio_repeat_count'] ?? 3 ) ) );
        $audio_sound_preset = sanitize_key( $settings['audio_sound_preset'] ?? 'soft_chime' );
        if ( '' === $audio_sound_preset ) {
            $audio_sound_preset = 'soft_chime';
        }

        $popup_design      = self::sanitize_choice( $settings['popup_design'] ?? 'classic_card', self::get_valid_popup_designs(), 'classic_card' );
        $popup_color_mode  = self::sanitize_choice( $settings['popup_color_mode'] ?? 'auto', [ 'light', 'dark', 'auto' ], 'auto' );
        $popup_light_theme = self::sanitize_choice( $settings['popup_light_theme'] ?? 'classic_blue', self::get_valid_light_themes(), 'classic_blue' );
        $popup_dark_theme  = self::sanitize_choice( $settings['popup_dark_theme'] ?? 'dark_blue', self::get_valid_dark_themes(), 'dark_blue' );
        $backdrop_opacity  = isset( $settings['backdrop_opacity'] ) ? max( 0, min( 90, (int) $settings['backdrop_opacity'] ) ) : 35;
        $audio_loop_mins   = isset( $settings['audio_loop_interval_minutes'] ) ? max( 5, min( 60, (int) $settings['audio_loop_interval_minutes'] ) ) : 5;

        $data = [
            'locale'                     => $locale,
            'lang'                       => $lang,
            'timeoutMs'                  => $timeout_minutes * 60 * 1000,
            'warningMs'                  => $warning_minutes * 60 * 1000,
            'countdownDurationMs'        => $countdown_diff * 60 * 1000,
            'serverSyncIntervalMs'       => 60000,
            'enableWarningModal'         => $enable_modal,
            'enableMultiTabSync'         => ! empty( $settings['enable_multi_tab_sync'] ),
            'enableAudioAlert'           => ! empty( $settings['enable_audio_alert'] ),
            'audioSoundPreset'           => $audio_sound_preset,
            'audioRepeatCount'           => $audio_repeat_count,
            'enableAudioLoop'            => ! empty( $settings['enable_audio_loop'] ),
            'audioLoopIntervalMinutes'   => $audio_loop_mins,
            'enableTitleAlert'           => ! empty( $settings['enable_title_alert'] ),
            'enableDesktopNotification'  => ! empty( $settings['enable_desktop_notification'] ),
            'disableLogoutRedirect'      => ! empty( $settings['disable_logout_redirect'] ),
            'returnToLastPage'           => ! empty( $settings['return_to_last_page'] ),
            'popupDesign'                => $popup_design,
            'popupColorMode'             => $popup_color_mode,
            'popupLightTheme'            => $popup_light_theme,
            'popupDarkTheme'             => $popup_dark_theme,
            'backdropOpacity'            => $backdrop_opacity,
            'showLoggedOutImmediately'   => false,
            'loggedOutStatus'            => 'inactivity_logout',
            'ajaxUrl'                   => admin_url( 'admin-ajax.php' ),
            'restUrl'                   => esc_url_raw( rest_url( 'wpinact/v1/keepalive' ) ),
            'logoutUrl'                 => wp_logout_url( $login_redirect_url ),
            'loginRedirectUrl'          => $login_redirect_url,
            'nonce'                     => wp_create_nonce( 'wpinact_session_nonce' ),
            'loginAgainUrl'             => self::get_login_again_url( $current_page_url ),
            'strings'                   => [
                // Testi già sanitizzati al salvataggio; il JS li inserisce con textContent (nessun doppio escaping).
                'modalTitle'          => (string) ( $strings['modal_title'] ?? '' ),
                'modalMessage'        => (string) ( $strings['modal_message'] ?? '' ),
                'countdownLabel'      => (string) ( $strings['countdown_label'] ?? '' ),
                'btnStayLogin'        => (string) ( $strings['btn_stay_login'] ?? '' ),
                'btnLogoutNow'        => (string) ( $strings['btn_logout_now'] ?? '' ),
                'tabAlertTitle'       => (string) ( ! empty( $strings['tab_alert_title'] ) ? $strings['tab_alert_title'] : ( 'it' === $lang ? 'Sessione in scadenza!' : 'Session Expiring!' ) ),
                'loggedoutPopupTitle' => (string) ( ! empty( $strings['loggedout_popup_title'] ) ? $strings['loggedout_popup_title'] : ( 'it' === $lang ? 'Sessione scaduta' : 'Session Expired' ) ),
                'loggedoutNotice'     => (string) ( ! empty( $strings['loggedout_notice'] ) ? $strings['loggedout_notice'] : ( 'it' === $lang ? 'Sei stato disconnesso per inattività prolungata.' : 'You have been logged out due to extended inactivity.' ) ),
                'loggedoutManualNotice' => 'it' === $lang ? 'Ti sei disconnesso. Accedi di nuovo per continuare.' : 'You have logged out. Log in again to continue.',
                'closedTabNotice'     => (string) ( ! empty( $strings['closed_tab_notice'] ) ? $strings['closed_tab_notice'] : ( 'it' === $lang ? 'La tua sessione precedente è scaduta mentre la scheda era chiusa.' : 'Your previous session expired while your browser tab was closed.' ) ),
                'btnLoginAgain'       => (string) ( ! empty( $strings['btn_login_again'] ) ? $strings['btn_login_again'] : ( 'it' === $lang ? 'Accedi di nuovo' : 'Log In Again' ) ),
                'btnClosePopup'       => (string) ( ! empty( $strings['btn_close_popup'] ) ? $strings['btn_close_popup'] : ( 'it' === $lang ? 'Chiudi' : 'Close' ) ),
            ],
        ];

        if ( ! empty( $overrides ) ) {
            $data = array_merge( $data, $overrides );
        }

        wp_localize_script( 'wpinact-tracker-js', 'wpInactivityData', $data );
    }

    public static function get_valid_popup_designs() {
        return [
            'classic_card',
            'modern_banner',
            'minimal_clean',
            'radial_ring',
            'split_hero',
            'digital_blocks',
            'floating_glass',
            'bottom_bar',
        ];
    }

    public static function get_valid_light_themes() {
        return [ 'classic_blue', 'emerald_mint', 'amber_warm', 'indigo_pro', 'crimson_alert' ];
    }

    public static function get_valid_dark_themes() {
        return [ 'dark_blue', 'dark_orange', 'dark_charcoal', 'dark_emerald', 'dark_purple' ];
    }

    private static function sanitize_choice( $value, array $allowed, $fallback ) {
        $key = sanitize_key( (string) $value );
        return in_array( $key, $allowed, true ) ? $key : $fallback;
    }

    /**
     * Ricostruisce in modo sicuro l'URL della richiesta corrente usando lo schema/host canonico del sito.
     */
    public static function get_current_request_url() {
        if ( empty( $_SERVER['REQUEST_URI'] ) ) {
            return '';
        }

        $home_parts = wp_parse_url( home_url( '/' ) );
        if ( ! is_array( $home_parts ) || empty( $home_parts['scheme'] ) || empty( $home_parts['host'] ) ) {
            return '';
        }

        $port = ! empty( $home_parts['port'] ) ? ':' . (int) $home_parts['port'] : '';
        $uri  = wp_unslash( (string) $_SERVER['REQUEST_URI'] );

        // Evita endpoint tecnici interni come target di ritorno
        if ( false !== strpos( $uri, 'admin-ajax.php' ) || false !== strpos( $uri, 'wp-cron.php' ) || false !== strpos( $uri, '/wp-json/' ) ) {
            return '';
        }

        $raw = $home_parts['scheme'] . '://' . $home_parts['host'] . $port . $uri;
        return self::sanitize_return_url( $raw );
    }

    /**
     * Valida e normalizza un URL di ritorno impedendo Open Redirect o loop su wp-login.php.
     */
    public static function sanitize_return_url( $raw_url ) {
        if ( ! is_string( $raw_url ) || '' === trim( $raw_url ) ) {
            return '';
        }

        $clean = esc_url_raw( trim( $raw_url ) );
        if ( '' === $clean ) {
            return '';
        }

        $clean = remove_query_arg( [ 'wpinact_status', 'reauth', 'loggedout' ], $clean );

        $parts = wp_parse_url( $clean );
        if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true ) ) {
            return '';
        }

        $path = isset( $parts['path'] ) ? strtolower( (string) $parts['path'] ) : '';
        if ( false !== strpos( $path, 'wp-login.php' ) || false !== strpos( $path, 'admin-ajax.php' ) || false !== strpos( $path, '/wp-json/' ) ) {
            return '';
        }

        if ( function_exists( 'wp_validate_redirect' ) ) {
            $validated = wp_validate_redirect( $clean, '' );
            return is_string( $validated ) ? $validated : '';
        }

        return $clean;
    }

    public static function get_logout_redirect_url( $status = 'inactivity_logout', $return_url = '' ) {
        $settings      = self::get_settings();
        $redirect_type = $settings['redirect_type'] ?? 'login_notice';

        if ( 'custom_url' === $redirect_type && ! empty( $settings['custom_redirect_url'] ) ) {
            return add_query_arg( [ 'wpinact_status' => $status ], esc_url_raw( $settings['custom_redirect_url'] ) );
        }

        if ( 'front_page' === $redirect_type ) {
            return add_query_arg( [ 'wpinact_status' => $status ], home_url( '/' ) );
        }

        $validated_return = '';
        if ( ! empty( $settings['return_to_last_page'] ) ) {
            $validated_return = self::sanitize_return_url( (string) $return_url );
        }

        $login_url = '' !== $validated_return ? wp_login_url( $validated_return ) : wp_login_url();
        return add_query_arg( [ 'wpinact_status' => $status ], $login_url );
    }

    /**
     * URL del pulsante "Accedi di nuovo": sempre la schermata di login (con ritorno alla pagina), indipendente dal redirect configurato.
     */
    public static function get_login_again_url( $return_url = '' ) {
        $settings = self::get_settings();
        $valid    = ! empty( $settings['return_to_last_page'] ) ? self::sanitize_return_url( (string) $return_url ) : '';
        return '' !== $valid ? wp_login_url( $valid ) : wp_login_url();
    }

    public static function get_settings() {
        $defaults = [
            'timeout_minutes'         => 30,
            'warning_minutes'         => 15,
            'enable_closed_tab_guard' => true,
            'enforce_area'            => 'all',
            'selected_roles'          => [ 'administrator', 'editor', 'author', 'shop_manager', 'customer', 'subscriber' ],
            'redirect_type'           => 'login_notice',
            'custom_redirect_url'     => '',
            'return_to_last_page'     => true,
            'disable_logout_redirect' => false,
            'popup_design'                => 'classic_card',
            'popup_color_mode'            => 'auto',
            'popup_light_theme'           => 'classic_blue',
            'popup_dark_theme'            => 'dark_blue',
            'backdrop_opacity'            => 35,
            'enable_audio_alert'          => true,
            'audio_sound_preset'          => 'soft_chime',
            'audio_repeat_count'          => 3,
            'enable_audio_loop'           => true,
            'audio_loop_interval_minutes' => 5,
            'enable_title_alert'          => true,
            'enable_desktop_notification' => false,
            'enable_multi_tab_sync'       => true,
            'enable_activity_log'         => true,
            'log_max_entries'             => 200,
            'log_retention_days'          => 30,
            'log_ip_mode'                 => 'anonymized',
            'log_ip_source'               => 'remote_addr',
            'log_strip_query'             => true,
            'delete_data_on_uninstall'    => true,
            'strings_it'              => [
                'modal_title'           => 'Sessione in scadenza per inattività',
                'modal_message'         => 'Non abbiamo rilevato alcuna attività di recente. Per motivi di sicurezza, verrai disconnesso automaticamente.',
                'countdown_label'       => 'Disconnessione automatica tra:',
                'btn_stay_login'        => 'Rimani connesso',
                'btn_logout_now'        => 'Disconnettiti ora',
                'loggedout_notice'      => 'Sei stato disconnesso per inattività prolungata.',
                'closed_tab_notice'     => 'La tua sessione precedente è scaduta mentre la scheda era chiusa.',
                'tab_alert_title'       => 'Sessione in scadenza!',
                'loggedout_popup_title' => 'Sessione scaduta',
                'btn_login_again'       => 'Accedi di nuovo',
                'btn_close_popup'       => 'Chiudi',
            ],
            'strings_en'              => [
                'modal_title'           => 'Session Expiring Due to Inactivity',
                'modal_message'         => 'We have not detected any activity recently. For your security, you will be logged out automatically.',
                'countdown_label'       => 'Automatic logout in:',
                'btn_stay_login'        => 'Stay Logged In',
                'btn_logout_now'        => 'Log Out Now',
                'loggedout_notice'      => 'You have been logged out due to extended inactivity.',
                'closed_tab_notice'     => 'Your previous session expired while your browser tab was closed.',
                'tab_alert_title'       => 'Session Expiring!',
                'loggedout_popup_title' => 'Session Expired',
                'btn_login_again'       => 'Log In Again',
                'btn_close_popup'       => 'Close',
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
