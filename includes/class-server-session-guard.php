<?php
/**
 * Modulo di Protezione Server-Side a Scheda Chiusa
 *
 * @package WPInactivityLogoutPro
 * @since   1.0.3
 * @author  PeopleInside
 */

namespace WPInactivityLogoutPro;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ServerSessionGuard {

    const META_KEY_LAST_ACTIVITY = '_wpinact_last_activity'; // legacy (solo migrazione)
    const THROTTLE_SECONDS       = 60; // Aggiorna il timestamp nel DB max 1 volta ogni 60s

    private bool $show_frontend_expired_popup = false;

    public function init() {
        // 'init' garantisce che l'ambiente WordPress e pluggable.php siano pronti
        add_action( 'init', [ $this, 'verify_session_inactivity' ], 1 );
        add_action( 'wp_enqueue_scripts', [ $this, 'maybe_enqueue_frontend_expired_popup' ], 20 );

        // Avviso personalizzato sulla schermata wp-login.php
        add_filter( 'login_message', [ $this, 'render_login_inactivity_notice' ] );

        // Registra il timestamp iniziale sul NUOVO token di sessione (per-sessione, non per-utente)
        add_action( 'set_logged_in_cookie', [ $this, 'on_logged_in_cookie' ], 10, 6 );

        // Compatibilità con User Switching: aggiorna il timestamp all'avvio e al ritorno dallo switch
        add_action( 'switch_to_user', [ $this, 'on_user_switch' ], 10, 4 );
        add_action( 'switch_back_user', [ $this, 'on_user_switch' ], 10, 4 );
    }

    /**
     * Se la sessione è scaduta a scheda chiusa sul frontend e l'opzione no-redirect è attiva,
     * carica il popup di notifica anche se l'utente è appena stato disconnesso.
     */
    public function maybe_enqueue_frontend_expired_popup() {
        // Utente appena disconnesso e rimandato a home/URL personalizzato: mostra il motivo.
        if ( ! $this->show_frontend_expired_popup && ! is_user_logged_in() ) {
            $status = self::get_request_status();
            if ( '' !== $status ) {
                Core::enqueue_tracker_assets( [
                    'showLoggedOutImmediately' => true,
                    'loggedOutStatus'          => $status,
                ] );
            }
            return;
        }

        if ( ! $this->show_frontend_expired_popup ) {
            return;
        }

        Core::enqueue_tracker_assets( [
            'showLoggedOutImmediately' => true,
            'loggedOutStatus'          => 'closed_tab_expired',
        ] );
    }

    /**
     * Stato di logout valido letto dalla query string (allowlist).
     */
    public static function get_request_status(): string {
        $status = isset( $_GET['wpinact_status'] ) && is_string( $_GET['wpinact_status'] )
            ? sanitize_key( wp_unslash( $_GET['wpinact_status'] ) )
            : '';
        return in_array( $status, [ 'closed_tab_expired', 'inactivity_logout' ], true ) ? $status : '';
    }

    /**
     * Al login WordPress crea un nuovo token: lo marchiamo con l'attività iniziale.
     */
    public function on_logged_in_cookie( $cookie = '', $expire = 0, $expiration = 0, $user_id = 0, $scheme = '', $token = '' ) {
        if ( (int) $user_id > 0 && is_string( $token ) && '' !== $token ) {
            SessionStore::touch( (int) $user_id, $token );
        }
    }

    /**
     * Compatibilità con User Switching: marca le sessioni coinvolte.
     */
    public function on_user_switch( $new_user_id = 0, $old_user_id = 0, $new_token = '', $old_token = '' ) {
        if ( (int) $new_user_id > 0 && is_string( $new_token ) && '' !== $new_token ) {
            SessionStore::touch( (int) $new_user_id, $new_token );
        }
        if ( (int) $old_user_id > 0 && is_string( $old_token ) && '' !== $old_token ) {
            SessionStore::touch( (int) $old_user_id, $old_token );
        }
    }

    /**
     * Verifica l'inattività dell'utente su ogni richiesta HTTP in ingresso.
     * Previene rigorosamente qualsiasi errore 500, redirect loop o eccezioni di classe non trovata.
     */
    public function verify_session_inactivity() {
        // Ignora processi cron o CLI in background
        if ( ( defined( 'DOING_CRON' ) && DOING_CRON ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
            return;
        }

        if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
            return;
        }

        $user_id = (int) get_current_user_id();
        if ( ! $user_id || $user_id <= 0 ) {
            return;
        }

        $options = Core::get_settings();
        if ( empty( $options['enable_closed_tab_guard'] ) ) {
            return;
        }

        $user = wp_get_current_user();
        if ( ! $user || ! Core::is_user_role_targeted( $user ) ) {
            return;
        }

        $is_ajax     = function_exists( 'wp_doing_ajax' ) && wp_doing_ajax();
        $ajax_action = ( $is_ajax && isset( $_REQUEST['action'] ) )
            ? sanitize_key( wp_unslash( (string) $_REQUEST['action'] ) )
            : '';

        // Lascia completare l'handler di logout esplicito senza interferire con un 401 anticipato
        if ( $is_ajax && 'wpinact_logout_now' === $ajax_action ) {
            return;
        }

        // Rispetta l'ambito configurato per le richieste di pagina normali (mantenendo sempre attivi keepalive e heartbeat)
        $area        = $options['enforce_area'] ?? 'all';
        $is_rest_req = ( defined( 'REST_REQUEST' ) && REST_REQUEST )
            || ( isset( $_SERVER['REQUEST_URI'] ) && false !== strpos( (string) $_SERVER['REQUEST_URI'], '/wp-json/' ) )
            || isset( $_GET['rest_route'] );
        if ( ! $is_ajax ) {
            if ( ! $is_rest_req ) {
                if ( 'admin_only' === $area && ! is_admin() ) {
                    return;
                }
                if ( 'frontend_only' === $area && is_admin() ) {
                    return;
                }
            }
        }

        // Evita redirect loop se siamo già sulla pagina di login (wp-login.php)
        global $pagenow;
        if ( 'wp-login.php' === $pagenow || ( isset( $_SERVER['SCRIPT_NAME'] ) && false !== strpos( (string) $_SERVER['SCRIPT_NAME'], 'wp-login.php' ) ) ) {
            return;
        }

        $timeout_seconds = max( 60, (int) ( ( $options['timeout_minutes'] ?? 30 ) * 60 ) );
        $last_activity   = SessionStore::get_last_activity( $user_id );
        if ( '' === SessionStore::current_token() ) {
            return; // Nessun token di sessione leggibile (cookie non standard): non intervenire.
        }
        $current_time    = time();

        // Se l'utente non ha ancora un timestamp di attività registrato, inizializzalo adesso
        if ( $last_activity <= 0 ) {
            SessionStore::touch( $user_id, '', $current_time );
            return;
        }

        $elapsed = $current_time - $last_activity;

        // CONTROLLO CRITICO: Il tempo trascorso a scheda chiusa/inattività supera la soglia?
        if ( $elapsed > $timeout_seconds ) {
            $no_redirect = ! empty( $options['disable_logout_redirect'] );

            $raw_return_url = '';
            if ( $is_ajax && isset( $_POST['return_url'] ) ) {
                $raw_return_url = wp_unslash( (string) $_POST['return_url'] );
            } elseif ( ! $is_ajax ) {
                $raw_return_url = Core::get_current_request_url();
            }

            $return_url = Core::sanitize_return_url( $raw_return_url );
            if ( '' === $return_url && function_exists( 'wp_get_referer' ) ) {
                $return_url = Core::sanitize_return_url( (string) wp_get_referer() );
            }

            // Registra nel log prima di distruggere la sessione
            if ( class_exists( __NAMESPACE__ . '\ActivityLogger' ) ) {
                ActivityLogger::log_event( 'logout_closed_tab', $user, $return_url );
            }

            // Distrugge la sessione con le API native e sicure di WordPress
            $this->destroy_user_session( $user_id );

            $is_rest = ( defined( 'REST_REQUEST' ) && REST_REQUEST )
                || ( isset( $_SERVER['REQUEST_URI'] ) && false !== strpos( (string) $_SERVER['REQUEST_URI'], '/wp-json/' ) )
                || isset( $_GET['rest_route'] );

            // Se è una richiesta AJAX o REST, rispondi con JSON 401 pulito invece di fare redirect
            if ( $is_ajax || $is_rest ) {
                $locale = function_exists( 'determine_locale' ) ? (string) determine_locale() : 'en_US';
                $is_it  = ( 0 === strpos( strtolower( (string) $locale ), 'it' ) );
                $msg    = $is_it
                    ? 'La sessione è scaduta per inattività prolungata.'
                    : 'Session expired due to prolonged inactivity.';

                wp_send_json_error( [
                    'code'        => 'session_timeout_closed_tab',
                    'message'     => $msg,
                    'no_redirect' => $no_redirect,
                    'redirect'    => Core::get_logout_redirect_url( 'closed_tab_expired', $return_url ),
                ], 401 );
                exit;
            }

            // Se l'opzione no-redirect è attiva sul frontend, non reindirizza ma mostra il popup di avviso
            if ( $no_redirect && ! is_admin() ) {
                $this->show_frontend_expired_popup = true;
                return;
            }

            // Calcolo dell'URL di destinazione in base alla configurazione
            $redirect_type = $options['redirect_type'] ?? 'login_notice';
            $redirect_url  = Core::get_logout_redirect_url( 'closed_tab_expired', $return_url );

            // Fallback robusto se gli header HTTP sono già stati inviati
            if ( headers_sent() ) {
                echo '<meta http-equiv="refresh" content="0;url=' . esc_url( $redirect_url ) . '">';
                echo '<script>window.location.href=' . wp_json_encode( $redirect_url ) . ';</script>';
                exit;
            }

            if ( 'custom_url' === $redirect_type ) {
                wp_redirect( $redirect_url, 302 );
            } else {
                wp_safe_redirect( $redirect_url );
            }
            exit;
        }

        // Solo le vere navigazioni di pagina aggiornano il timestamp lato server. AJAX (heartbeat e polling di altri
        // plugin) e REST non contano: l'attività reale dell'utente arriva dal keepalive del client (wpinact_keepalive).
        if ( $is_ajax || $is_rest_req ) {
            return;
        }
        if ( ! apply_filters( 'wpinact_request_counts_as_activity', true, $user_id ) ) {
            return;
        }

        // Throttling di scrittura DB: aggiorna il timestamp solo dopo 60 secondi
        if ( $elapsed >= self::THROTTLE_SECONDS ) {
            SessionStore::touch( $user_id, '', $current_time );
        }
    }

    /**
     * Distrugge in modo sicuro la sessione e pulisce i cookie di autenticazione.
     * Utilizza le funzioni native di WordPress in modo completamente immune da errori 500.
     */
    private function destroy_user_session( $user_id ) {
        // wp_logout() nativo distrugge il token di sessione, resetta i cookie e azzera current_user
        if ( function_exists( 'wp_logout' ) ) {
            wp_logout();
        } else {
            if ( function_exists( 'wp_destroy_current_session' ) ) {
                wp_destroy_current_session();
            }
            if ( function_exists( 'wp_clear_auth_cookie' ) ) {
                wp_clear_auth_cookie();
            }
            if ( function_exists( 'wp_set_current_user' ) ) {
                wp_set_current_user( 0 );
            }
        }
    }

    /**
     * Mantenuto per retrocompatibilità: non accorcia più la scadenza del cookie WordPress
     * perché causava la disconnessione forzata di utenti attivi dopo timeout_minutes dal login.
     */
    public function filter_auth_cookie_expiration( $expiration, $user_id = 0, $remember = false ) {
        return (int) $expiration;
    }

    /**
     * Mostra l'avviso sulla schermata di login quando l'utente viene reindirizzato.
     */
    public function render_login_inactivity_notice( $message = '' ) {
        $status = self::get_request_status();
        if ( '' === $status ) {
            return (string) $message;
        }

        $options = Core::get_settings();
        $locale  = function_exists( 'determine_locale' ) ? (string) determine_locale() : 'en_US';
        $lang    = ( 0 === strpos( strtolower( (string) $locale ), 'it' ) ) ? 'it' : 'en';

        if ( 'closed_tab_expired' === $status ) {
            $default_fallback = ( 'it' === $lang )
                ? 'La tua sessione precedente è scaduta mentre la scheda era chiusa.'
                : 'Your previous session expired while your browser tab was closed.';

            $notice_text = ! empty( $options["strings_{$lang}"]['closed_tab_notice'] )
                ? $options["strings_{$lang}"]['closed_tab_notice']
                : $default_fallback;
        } else {
            $default_fallback = ( 'it' === $lang )
                ? 'Sei stato disconnesso per inattività prolungata.'
                : 'You have been logged out due to extended inactivity.';

            $notice_text = ! empty( $options["strings_{$lang}"]['loggedout_notice'] )
                ? $options["strings_{$lang}"]['loggedout_notice']
                : $default_fallback;
        }

        $title = ( 'it' === $lang ) ? 'Avviso di Sicurezza' : 'Security Notice';

        $notice_html = sprintf(
            '<div class="notice notice-warning message" style="border-left-color: #d63638;"><p><strong>%s:</strong> %s</p></div>',
            esc_html( $title ),
            esc_html( $notice_text )
        );

        return $notice_html . (string) $message;
    }
}
