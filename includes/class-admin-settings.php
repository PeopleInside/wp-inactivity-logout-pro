<?php
/**
 * Gestione Pagina Impostazioni in WordPress Admin
 *
 * @package WPInactivityLogoutPro
 * @since   1.0.3
 * @author  PeopleInside
 */

namespace WPInactivityLogoutPro;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AdminSettings {

    const OPTION_NAME = 'wpinact_settings';
    const PAGE_SLUG   = 'wp-inactivity-logout-pro';

    public function init() {
        add_action( 'admin_menu', [ $this, 'register_menu_page' ] );
        add_action( 'admin_init', [ $this, 'register_settings' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_preview_assets' ] );
        add_action( 'admin_post_wpinact_clear_logs', [ $this, 'handle_clear_logs' ] );
        add_filter( 'plugin_action_links_' . plugin_basename( WPINACT_PLUGIN_FILE ), [ $this, 'add_action_links' ] );
    }

    public function handle_clear_logs() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Unauthorized access.', 'wp-inactivity-logout-pro' ) );
        }

        check_admin_referer( 'wpinact_clear_logs_action', 'wpinact_clear_logs_nonce' );

        if ( class_exists( __NAMESPACE__ . '\ActivityLogger' ) ) {
            ActivityLogger::clear_logs();
        }

        $redirect = add_query_arg(
            [
                'page'                 => self::PAGE_SLUG,
                'wpinact_logs_cleared' => '1',
            ],
            admin_url( 'options-general.php' )
        ) . '#wpinact-tab-log';

        wp_safe_redirect( $redirect );
        exit;
    }

    public function enqueue_admin_preview_assets( $hook_suffix ) {
        if ( 'settings_page_' . self::PAGE_SLUG !== $hook_suffix ) {
            return;
        }

        wp_enqueue_style(
            'wpinact-modal-css',
            WPINACT_PLUGIN_URL . 'assets/css/inactivity-modal.css',
            [],
            WPINACT_VERSION
        );
    }

    public function register_menu_page() {
        $locale = function_exists( 'determine_locale' ) ? (string) determine_locale() : 'en_US';
        $is_it  = ( 0 === strpos( strtolower( (string) $locale ), 'it' ) );

        $page_title = $is_it
            ? 'Inactivity Logout Pro - Impostazioni'
            : 'Inactivity Logout Pro - Settings';

        $menu_title = 'Inactivity Logout';

        add_options_page(
            $page_title,
            $menu_title,
            'manage_options',
            self::PAGE_SLUG,
            [ $this, 'render_settings_page' ]
        );
    }

    public function register_settings() {
        register_setting(
            'wpinact_settings_group',
            self::OPTION_NAME,
            [
                'type'              => 'array',
                'sanitize_callback' => [ $this, 'sanitize_settings' ],
                'default'           => [],
            ]
        );
    }

    public function add_action_links( $links ) {
        if ( ! is_array( $links ) ) {
            $links = [];
        }

        $locale = function_exists( 'determine_locale' ) ? (string) determine_locale() : 'en_US';
        $is_it  = ( 0 === strpos( strtolower( (string) $locale ), 'it' ) );
        $label  = $is_it ? 'Impostazioni' : 'Settings';

        $settings_link = sprintf(
            '<a href="%s">%s</a>',
            esc_url( admin_url( 'options-general.php?page=' . self::PAGE_SLUG ) ),
            esc_html( $label )
        );
        array_unshift( $links, $settings_link );
        return $links;
    }

    public function sanitize_settings( $input ) {
        if ( ! is_array( $input ) ) {
            return [];
        }

        $clean = [];

        $timeout = absint( $input['timeout_minutes'] ?? 30 );
        $clean['timeout_minutes'] = max( 1, min( 1440, $timeout ) );

        // Avviso popup: con 0 è DISATTIVATO. Se > 0, deve essere inferiore al timeout totale di almeno 1 minuto.
        $raw_warning = isset( $input['warning_minutes'] ) ? absint( $input['warning_minutes'] ) : 15;
        if ( 0 === $raw_warning ) {
            $clean['warning_minutes'] = 0;
        } else {
            if ( $clean['timeout_minutes'] <= 1 ) {
                $clean['warning_minutes'] = 0;
                add_settings_error(
                    'wpinact_settings',
                    'wpinact_warning_adjusted',
                    __( "Con un tempo totale di logout di 1 minuto, l'avviso popup è stato impostato a 0 (disattivato).", 'wp-inactivity-logout-pro' ),
                    'warning'
                );
            } elseif ( $raw_warning >= $clean['timeout_minutes'] ) {
                $raw_warning = max( 1, $clean['timeout_minutes'] - 1 );
                add_settings_error(
                    'wpinact_settings',
                    'wpinact_warning_adjusted',
                    __( "L'avviso popup deve avere un valore inferiore al tempo totale di logout di almeno 1 minuto. È stato regolato automaticamente (oppure imposta 0 per disattivarlo del tutto).", 'wp-inactivity-logout-pro' ),
                    'warning'
                );
                $clean['warning_minutes'] = $raw_warning;
            } else {
                $clean['warning_minutes'] = $raw_warning;
            }
        }

        $existing = get_option( self::OPTION_NAME, [] );
        if ( ! is_array( $existing ) ) {
            $existing = [];
        }

        $clean['enable_closed_tab_guard']     = ! empty( $input['enable_closed_tab_guard'] );
        $clean['enable_audio_alert']          = ! empty( $input['enable_audio_alert'] );
        $clean['enable_audio_loop']           = ! empty( $input['enable_audio_loop'] );
        $clean['enable_title_alert']          = ! empty( $input['enable_title_alert'] );
        $clean['enable_desktop_notification'] = ! empty( $input['enable_desktop_notification'] );
        $clean['enable_multi_tab_sync']       = ! empty( $input['enable_multi_tab_sync'] );
        $clean['return_to_last_page']         = ! empty( $input['return_to_last_page'] );
        $clean['disable_logout_redirect']     = ! empty( $input['disable_logout_redirect'] );
        $clean['enable_activity_log']         = ! empty( $input['enable_activity_log'] );

        $log_max = isset( $input['log_max_entries'] ) ? absint( $input['log_max_entries'] ) : 200;
        $clean['log_max_entries'] = max( 10, min( 500, $log_max ) );

        $ret_days = isset( $input['log_retention_days'] ) ? absint( $input['log_retention_days'] ) : (int) ( $existing['log_retention_days'] ?? 30 );
        $clean['log_retention_days'] = max( 0, min( 365, $ret_days ) );

        $raw_ip_mode = sanitize_key( $input['log_ip_mode'] ?? ( $existing['log_ip_mode'] ?? 'anonymized' ) );
        $clean['log_ip_mode'] = in_array( $raw_ip_mode, [ 'anonymized', 'full', 'none' ], true ) ? $raw_ip_mode : 'anonymized';

        $raw_ip_src = sanitize_key( $input['log_ip_source'] ?? ( $existing['log_ip_source'] ?? 'remote_addr' ) );
        $clean['log_ip_source'] = in_array( $raw_ip_src, [ 'remote_addr', 'cloudflare', 'x_forwarded_for' ], true ) ? $raw_ip_src : 'remote_addr';

        $clean['log_strip_query']          = ! empty( $input['log_strip_query'] );
        $clean['delete_data_on_uninstall'] = ! empty( $input['delete_data_on_uninstall'] );

        $valid_presets = [ 'soft_chime', 'warm_bell', 'gentle_marimba', 'calm_droplet', 'classic_chime' ];
        $raw_preset    = sanitize_key( $input['audio_sound_preset'] ?? 'soft_chime' );
        $clean['audio_sound_preset'] = in_array( $raw_preset, $valid_presets, true ) ? $raw_preset : 'soft_chime';

        $repeat_count = isset( $input['audio_repeat_count'] ) ? absint( $input['audio_repeat_count'] ) : 3;
        $clean['audio_repeat_count'] = max( 1, min( 10, $repeat_count ) );

        $loop_interval = isset( $input['audio_loop_interval_minutes'] ) ? absint( $input['audio_loop_interval_minutes'] ) : 5;
        $clean['audio_loop_interval_minutes'] = max( 5, min( 60, $loop_interval ) );

        $backdrop_opacity = isset( $input['backdrop_opacity'] ) ? absint( $input['backdrop_opacity'] ) : ( isset( $existing['backdrop_opacity'] ) ? absint( $existing['backdrop_opacity'] ) : 35 );
        $clean['backdrop_opacity'] = max( 0, min( 90, $backdrop_opacity ) );

        $valid_redirects = [ 'login_notice', 'front_page', 'custom_url' ];
        $raw_redirect    = $input['redirect_type'] ?? ( $existing['redirect_type'] ?? 'login_notice' );
        $clean['redirect_type'] = in_array( $raw_redirect, $valid_redirects, true ) ? $raw_redirect : 'login_notice';
        $clean['custom_redirect_url'] = isset( $input['custom_redirect_url'] )
            ? esc_url_raw( $input['custom_redirect_url'] )
            : ( isset( $existing['custom_redirect_url'] ) ? esc_url_raw( $existing['custom_redirect_url'] ) : '' );

        $valid_designs = Core::get_valid_popup_designs();
        $raw_design    = sanitize_key( $input['popup_design'] ?? ( $existing['popup_design'] ?? 'classic_card' ) );
        $clean['popup_design'] = in_array( $raw_design, $valid_designs, true ) ? $raw_design : 'classic_card';

        $valid_modes = [ 'light', 'dark', 'auto' ];
        $raw_mode    = sanitize_key( $input['popup_color_mode'] ?? ( $existing['popup_color_mode'] ?? 'auto' ) );
        $clean['popup_color_mode'] = in_array( $raw_mode, $valid_modes, true ) ? $raw_mode : 'auto';

        $valid_light_themes = Core::get_valid_light_themes();
        $raw_light_theme    = sanitize_key( $input['popup_light_theme'] ?? ( $existing['popup_light_theme'] ?? 'classic_blue' ) );
        $clean['popup_light_theme'] = in_array( $raw_light_theme, $valid_light_themes, true ) ? $raw_light_theme : 'classic_blue';

        $valid_dark_themes = Core::get_valid_dark_themes();
        $raw_dark_theme    = sanitize_key( $input['popup_dark_theme'] ?? ( $existing['popup_dark_theme'] ?? 'dark_blue' ) );
        $clean['popup_dark_theme'] = in_array( $raw_dark_theme, $valid_dark_themes, true ) ? $raw_dark_theme : 'dark_blue';

        $valid_areas = [ 'all', 'admin_only', 'frontend_only' ];
        $clean['enforce_area'] = in_array( $input['enforce_area'] ?? 'all', $valid_areas, true )
            ? $input['enforce_area']
            : 'all';

        $clean['selected_roles'] = [];
        $wp_roles_obj = function_exists( 'wp_roles' ) ? wp_roles() : null;
        $editable_roles = ( $wp_roles_obj && isset( $wp_roles_obj->roles ) ) ? array_keys( $wp_roles_obj->roles ) : [];

        if ( ! empty( $input['selected_roles'] ) && is_array( $input['selected_roles'] ) ) {
            foreach ( $input['selected_roles'] as $role ) {
                if ( in_array( $role, $editable_roles, true ) ) {
                    $clean['selected_roles'][] = sanitize_key( $role );
                }
            }
        }

        foreach ( [ 'it', 'en' ] as $lang ) {
            $source = $input["strings_{$lang}"] ?? [];
            $clean["strings_{$lang}"] = [
                'modal_title'           => sanitize_text_field( $source['modal_title'] ?? '' ),
                'modal_message'         => sanitize_textarea_field( $source['modal_message'] ?? '' ),
                'countdown_label'       => sanitize_text_field( $source['countdown_label'] ?? '' ),
                'btn_stay_login'        => sanitize_text_field( $source['btn_stay_login'] ?? '' ),
                'btn_logout_now'        => sanitize_text_field( $source['btn_logout_now'] ?? '' ),
                'loggedout_notice'      => sanitize_text_field( $source['loggedout_notice'] ?? '' ),
                'closed_tab_notice'     => sanitize_text_field( $source['closed_tab_notice'] ?? '' ),
                'tab_alert_title'       => sanitize_text_field( $source['tab_alert_title'] ?? '' ),
                'loggedout_popup_title' => sanitize_text_field( $source['loggedout_popup_title'] ?? '' ),
                'btn_login_again'       => sanitize_text_field( $source['btn_login_again'] ?? '' ),
                'btn_close_popup'       => sanitize_text_field( $source['btn_close_popup'] ?? '' ),
            ];
        }

        // Applica subito la politica privacy ai log già memorizzati (IP e retention).
        if ( class_exists( __NAMESPACE__ . '\\ActivityLogger' ) ) {
            ActivityLogger::apply_ip_policy( $clean['log_ip_mode'] );
            ActivityLogger::purge_expired( $clean );
        }

        return $clean;
    }

    public function render_settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Unauthorized access.', 'wp-inactivity-logout-pro' ) );
        }

        $settings = Core::get_settings();
        $locale   = function_exists( 'determine_locale' ) ? (string) determine_locale() : 'en_US';
        $is_it    = ( 0 === strpos( strtolower( (string) $locale ), 'it' ) );

        $wp_roles_obj = function_exists( 'wp_roles' ) ? wp_roles() : null;
        $roles        = ( $wp_roles_obj && isset( $wp_roles_obj->roles ) ) ? $wp_roles_obj->roles : [];

        $it = $settings['strings_it'] ?? [];
        $en = $settings['strings_en'] ?? [];
        $active_strings = $is_it ? $it : $en;

        $popup_designs = [
            'classic_card'   => [
                'label' => $is_it ? 'Card Classica' : 'Classic Card',
                'desc'  => $is_it ? 'Icona orologio, timer classico, sfocatura media.' : 'Clock icon, classic timer box, medium blur.',
            ],
            'modern_banner'  => [
                'label' => $is_it ? 'Banner Moderno' : 'Modern Banner',
                'desc'  => $is_it ? 'Icona campana, barra timer orizzontale, sfocatura leggera.' : 'Bell icon, horizontal timer bar, light blur.',
            ],
            'minimal_clean'  => [
                'label' => $is_it ? 'Minimale Essenziale' : 'Minimal Clean',
                'desc'  => $is_it ? 'Compatto, linea superiore colorata, velo leggero.' : 'Compact card, top accent line, light veil.',
            ],
            'radial_ring'    => [
                'label' => $is_it ? 'Anello Circolare Neon' : 'Radial Neon Ring',
                'desc'  => $is_it ? 'Icona scudo, timer ad anello animato, sfocatura cinema.' : 'Shield icon, circular SVG countdown ring, deep blur.',
            ],
            'split_hero'     => [
                'label' => $is_it ? 'Pannello Bicolore Split' : 'Split Hero Panel',
                'desc'  => $is_it ? 'Icona clessidra, colonna colorata con timer integrato.' : 'Hourglass icon, two-column gradient hero layout.',
            ],
            'digital_blocks' => [
                'label' => $is_it ? 'Display Digitale a Blocchi' : 'Digital Split Blocks',
                'desc'  => $is_it ? 'Icona allerta, cifre MM:SS a blocchi, vignettatura scura.' : 'Alert icon, split MM:SS digital blocks, dark vignette.',
            ],
            'floating_glass' => [
                'label' => $is_it ? 'Vetro Sospeso' : 'Floating Glass',
                'desc'  => $is_it ? 'Icona lucchetto, vetro satinato intenso e pulsanti pill.' : 'Lock icon, heavy frosted glass and pill buttons.',
            ],
            'bottom_bar'     => [
                'label' => $is_it ? 'Banner Basso (Non Bloccante)' : 'Bottom Bar (Non-Blocking)',
                'desc'  => $is_it ? 'Barra compatta a fondo pagina: non copre e non sfoca il sito.' : 'Compact bottom dock bar: leaves page visible and clickable.',
            ],
        ];

        $light_themes = [
            'classic_blue'  => [ 'label' => $is_it ? 'Blu Classico' : 'Classic Blue', 'bg' => '#ffffff', 'accent' => '#2563eb' ],
            'emerald_mint'  => [ 'label' => $is_it ? 'Verde Smeraldo' : 'Emerald Mint', 'bg' => '#ffffff', 'accent' => '#059669' ],
            'amber_warm'    => [ 'label' => $is_it ? 'Ambra Calda' : 'Warm Amber', 'bg' => '#fffdf8', 'accent' => '#d97706' ],
            'indigo_pro'    => [ 'label' => $is_it ? 'Indaco Elegante' : 'Indigo Pro', 'bg' => '#ffffff', 'accent' => '#4f46e5' ],
            'crimson_alert' => [ 'label' => $is_it ? 'Rosso Sicurezza' : 'Crimson Alert', 'bg' => '#ffffff', 'accent' => '#dc2626' ],
        ];

        $dark_themes = [
            'dark_blue'     => [ 'label' => $is_it ? 'Blu Scuro' : 'Dark Blue', 'bg' => '#0c1a36', 'accent' => '#3b82f6' ],
            'dark_orange'   => [ 'label' => $is_it ? 'Arancione Scuro' : 'Dark Orange', 'bg' => '#261206', 'accent' => '#ea580c' ],
            'dark_charcoal' => [ 'label' => $is_it ? 'Antracite Scuro' : 'Dark Charcoal', 'bg' => '#18181b', 'accent' => '#3b82f6' ],
            'dark_emerald'  => [ 'label' => $is_it ? 'Verde Notte' : 'Dark Emerald', 'bg' => '#062019', 'accent' => '#10b981' ],
            'dark_purple'   => [ 'label' => $is_it ? 'Viola Notte' : 'Dark Purple', 'bg' => '#160e29', 'accent' => '#8b5cf6' ],
        ];
        ?>
        <div class="wrap wpinact-settings-wrap">
            <h1 style="display:flex;align-items:center;gap:10px;margin-bottom:15px;">
                <span class="dashicons dashicons-shield" style="font-size:32px;width:32px;height:32px;color:#2271b1;"></span>
                <span><?php echo $is_it ? 'WP Inactivity Logout Pro - Impostazioni' : 'WP Inactivity Logout Pro - Settings'; ?></span>
                <span style="font-size:12px;font-weight:600;background:#f0f6fc;color:#2271b1;border:1px solid #c5d9ed;padding:2px 8px;border-radius:12px;">v<?php echo esc_html( WPINACT_VERSION ); ?></span>
            </h1>

            <div class="notice notice-info inline" style="margin: 15px 0 20px;">
                <p>
                    <strong><?php echo $is_it ? 'Lingua WordPress rilevata:' : 'Detected WordPress Language:'; ?></strong>
                    <?php echo $is_it ? 'Italiano (' . esc_html( $locale ) . ')' : 'English (' . esc_html( $locale ) . ')'; ?>
                    &bull; <em><?php echo $is_it ? "I messaggi e l'interfaccia si adattano automaticamente." : "Messages and interface adapt automatically."; ?></em>
                </p>
            </div>

            <?php if ( isset( $_GET['wpinact_logs_cleared'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_GET['wpinact_logs_cleared'] ) ) ) : ?>
                <div class="notice notice-success is-dismissible" style="margin: 10px 0 18px;">
                    <p><?php echo esc_html( $is_it ? 'Storico dei log svuotato con successo.' : 'Activity log cleared successfully.' ); ?></p>
                </div>
            <?php endif; ?>

            <!-- TAB HEADERS CON GESTIONE JAVASCRIPT -->
            <h2 class="nav-tab-wrapper wpinact-nav-tabs">
                <a href="#wpinact-tab-general" class="nav-tab nav-tab-active" data-tab="wpinact-tab-general">
                    <span class="dashicons dashicons-clock" style="vertical-align:text-top;margin-right:3px;"></span>
                    <?php echo $is_it ? 'Generale &amp; Logout' : 'General &amp; Logout'; ?>
                </a>
                <a href="#wpinact-tab-appearance" class="nav-tab" data-tab="wpinact-tab-appearance">
                    <span class="dashicons dashicons-art" style="vertical-align:text-top;margin-right:3px;"></span>
                    <?php echo $is_it ? 'Aspetto &amp; Colori Popup' : 'Popup Design &amp; Colors'; ?>
                </a>
                <a href="#wpinact-tab-closedtab" class="nav-tab" data-tab="wpinact-tab-closedtab">
                    <span class="dashicons dashicons-lock" style="vertical-align:text-top;margin-right:3px;"></span>
                    <?php echo $is_it ? 'Scheda Chiusa (Server-Side)' : 'Closed Tab (Server-Side)'; ?>
                </a>
                <a href="#wpinact-tab-messages-it" class="nav-tab" data-tab="wpinact-tab-messages-it">
                    <span class="dashicons dashicons-translation" style="vertical-align:text-top;margin-right:3px;"></span>
                    <?php echo $is_it ? 'Messaggi Popup (Italiano)' : 'Popup Messages (Italian)'; ?>
                    <?php if ( $is_it ) : ?><span style="background:#00a32a;color:#fff;font-size:10px;padding:1px 6px;border-radius:10px;margin-left:4px;">Attivo</span><?php endif; ?>
                </a>
                <a href="#wpinact-tab-messages-en" class="nav-tab" data-tab="wpinact-tab-messages-en">
                    <span class="dashicons dashicons-translation" style="vertical-align:text-top;margin-right:3px;"></span>
                    <?php echo $is_it ? 'Messaggi Popup (Inglese)' : 'Popup Messages (English)'; ?>
                    <?php if ( ! $is_it ) : ?><span style="background:#00a32a;color:#fff;font-size:10px;padding:1px 6px;border-radius:10px;margin-left:4px;">Active</span><?php endif; ?>
                </a>
                <a href="#wpinact-tab-roles" class="nav-tab" data-tab="wpinact-tab-roles">
                    <span class="dashicons dashicons-groups" style="vertical-align:text-top;margin-right:3px;"></span>
                    <?php echo $is_it ? 'Ruoli Utente' : 'User Roles'; ?>
                </a>
                <a href="#wpinact-tab-log" class="nav-tab" data-tab="wpinact-tab-log">
                    <span class="dashicons dashicons-list-view" style="vertical-align:text-top;margin-right:3px;"></span>
                    <?php echo $is_it ? 'Log Attività' : 'Activity Log'; ?>
                </a>
            </h2>

            <form method="post" action="options.php" style="margin-top:20px;">
                <?php settings_fields( 'wpinact_settings_group' ); ?>

                <!-- PANNELLO 1: GENERALE & LOGOUT -->
                <div id="wpinact-tab-general" class="wpinact-tab-panel">
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row">
                                <label for="timeout_minutes">
                                    <?php echo $is_it ? 'Tempo Totale di Inattività (Logout)' : 'Total Inactivity Timeout (Logout)'; ?>
                                </label>
                            </th>
                            <td>
                                <input type="number" id="timeout_minutes" name="wpinact_settings[timeout_minutes]" value="<?php echo esc_attr( (string) $settings['timeout_minutes'] ); ?>" min="1" max="1440" step="1" class="small-text" />
                                <span><?php echo $is_it ? 'minuti (Es. 30)' : 'minutes (e.g. 30)'; ?></span>
                                <p class="description">
                                    <?php echo $is_it ? 'Tempo complessivo dopo il quale la sessione utente viene terminata.' : 'Total duration before the session is completely terminated.'; ?>
                                </p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row">
                                <label for="warning_minutes">
                                    <?php echo $is_it ? 'Avviso e Conteggio Popup dopo' : 'Warning and Countdown Popup after'; ?>
                                </label>
                            </th>
                            <td>
                                <input type="number" id="warning_minutes" name="wpinact_settings[warning_minutes]" value="<?php echo esc_attr( (string) $settings['warning_minutes'] ); ?>" min="0" max="<?php echo max( 0, (int) $settings['timeout_minutes'] - 1 ); ?>" step="1" class="small-text" />
                                <span><?php echo $is_it ? 'minuti di inattività (Es. 15, oppure 0 per disattivare)' : 'minutes of inactivity (e.g. 15, or 0 to disable)'; ?></span>
                                <p class="description" id="wpinact-warning-description">
                                    <?php
                                    if ( (int) $settings['warning_minutes'] === 0 ) {
                                        echo $is_it
                                            ? '<span style="color:#2271b1;font-weight:600;">Avviso popup disattivato (0):</span> L&apos;utente verrà disconnesso direttamente al raggiungimento del tempo di logout senza mostrare alcun popup di avviso.'
                                            : '<span style="color:#2271b1;font-weight:600;">Warning popup disabled (0):</span> User will be logged out directly upon timeout without any modal popup.';
                                    } else {
                                        $diff = max( 1, (int) $settings['timeout_minutes'] - (int) $settings['warning_minutes'] );
                                        if ( $is_it ) {
                                            printf(
                                                'Con %d minuti di logout e avviso a %d minuti, il popup mostrerà un conteggio di %d minuti rimanenti prima del logout. <em>(Imposta 0 per disattivare l&apos;avviso popup)</em>.',
                                                (int) $settings['timeout_minutes'],
                                                (int) $settings['warning_minutes'],
                                                (int) $diff
                                            );
                                        } else {
                                            printf(
                                                'With %d m logout and warning at %d m, popup will countdown %d minutes remaining. <em>(Set 0 to disable the warning popup)</em>.',
                                                (int) $settings['timeout_minutes'],
                                                (int) $settings['warning_minutes'],
                                                (int) $diff
                                            );
                                        }
                                    }
                                    ?>
                                </p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><?php echo $is_it ? 'Ambito di Applicazione' : 'Enforcement Scope'; ?></th>
                            <td>
                                <fieldset>
                                    <label style="display:block;margin-bottom:6px;">
                                        <input type="radio" name="wpinact_settings[enforce_area]" value="all" <?php checked( ( $settings['enforce_area'] ?? 'all' ) === 'all' ); ?> />
                                        <strong><?php echo $is_it ? 'Tutto il Sito (Admin + Frontend)' : 'Entire Site (Admin + Frontend)'; ?></strong>
                                    </label>
                                    <label style="display:block;margin-bottom:6px;">
                                        <input type="radio" name="wpinact_settings[enforce_area]" value="admin_only" <?php checked( ( $settings['enforce_area'] ?? '' ) === 'admin_only' ); ?> />
                                        <?php echo $is_it ? 'Solo Bacheca wp-admin' : 'wp-admin Dashboard Only'; ?>
                                    </label>
                                    <label style="display:block;">
                                        <input type="radio" name="wpinact_settings[enforce_area]" value="frontend_only" <?php checked( ( $settings['enforce_area'] ?? '' ) === 'frontend_only' ); ?> />
                                        <?php echo $is_it ? 'Solo Frontend' : 'Frontend Only'; ?>
                                    </label>
                                </fieldset>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><?php echo $is_it ? 'Comportamento al Logout' : 'Logout Redirect Behavior'; ?></th>
                            <td>
                                <fieldset>
                                    <label for="disable_logout_redirect" style="display:block;margin-bottom:8px;">
                                        <input type="checkbox" id="disable_logout_redirect" name="wpinact_settings[disable_logout_redirect]" value="1" <?php checked( ! empty( $settings['disable_logout_redirect'] ) ); ?> />
                                        <strong><?php echo $is_it ? 'Non eseguire il redirect al logout — avvisa solo tramite popup' : 'Do not redirect on logout — notify via popup only'; ?></strong>
                                    </label>

                                    <div style="background:#fff8e5;border-left:4px solid #dba617;padding:10px 14px;margin:6px 0 14px;max-width:680px;">
                                        <p style="margin:0;color:#1d2327;">
                                            <strong><?php echo $is_it ? 'Attenzione:' : 'Warning:'; ?></strong>
                                            <?php echo $is_it
                                                ? 'Se questa opzione è attiva, la sessione viene comunque terminata sul server, ma le pagine riservate già aperte nel browser potrebbero restare visibili anche dopo la scadenza della sessione fino al ricaricamento (refresh) della pagina.'
                                                : 'When this option is enabled, the server session is terminated, but restricted pages already open in the browser may remain visible even after session expiration until the page is refreshed.'; ?>
                                        </p>
                                    </div>

                                    <div id="wpinact-redirect-options-box">
                                        <p style="margin:0 0 8px;font-weight:600;">
                                            <?php echo $is_it ? 'Destinazione quando il redirect è attivo (o cliccando "Accedi di nuovo"):' : 'Destination when redirect is active (or clicking "Log In Again"):'; ?>
                                        </p>
                                        <label style="display:block;margin-bottom:6px;">
                                            <input type="radio" name="wpinact_settings[redirect_type]" value="login_notice" <?php checked( ( $settings['redirect_type'] ?? 'login_notice' ) === 'login_notice' ); ?> />
                                            <?php echo $is_it ? 'Schermata di Login WordPress con avviso di sessione scaduta' : 'WordPress Login Screen with session expired notice'; ?>
                                        </label>
                                        <label style="display:block;margin-bottom:6px;">
                                            <input type="radio" name="wpinact_settings[redirect_type]" value="front_page" <?php checked( ( $settings['redirect_type'] ?? '' ) === 'front_page' ); ?> />
                                            <?php echo $is_it ? 'Home Page del sito' : 'Site Home Page'; ?>
                                        </label>
                                        <label style="display:block;margin-bottom:8px;">
                                            <input type="radio" name="wpinact_settings[redirect_type]" value="custom_url" <?php checked( ( $settings['redirect_type'] ?? '' ) === 'custom_url' ); ?> />
                                            <?php echo $is_it ? 'URL personalizzato:' : 'Custom URL:'; ?>
                                            <input type="url" name="wpinact_settings[custom_redirect_url]" value="<?php echo esc_attr( $settings['custom_redirect_url'] ?? '' ); ?>" placeholder="https://" class="regular-text" style="margin-left:6px;" />
                                        </label>

                                        <label for="return_to_last_page" style="display:block;margin-top:10px;padding-top:10px;border-top:1px solid #e2e8f0;">
                                            <input type="checkbox" id="return_to_last_page" name="wpinact_settings[return_to_last_page]" value="1" <?php checked( ! empty( $settings['return_to_last_page'] ) ); ?> />
                                            <?php echo $is_it
                                                ? 'Riporta l’utente alla pagina esatta in cui si trovava quando rieffettua il login dalla schermata di sessione scaduta'
                                                : 'Return the user to the exact page they were viewing when they log back in from the session-expired login screen'; ?>
                                        </label>
                                    </div>
                                </fieldset>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><?php echo $is_it ? 'Sincronizzazione Multi-Scheda' : 'Multi-Tab Synchronization'; ?></th>
                            <td>
                                <label for="enable_multi_tab_sync">
                                    <input type="checkbox" id="enable_multi_tab_sync" name="wpinact_settings[enable_multi_tab_sync]" value="1" <?php checked( ! empty( $settings['enable_multi_tab_sync'] ) ); ?> />
                                    <?php echo $is_it ? 'Sincronizza l’attività tra tutte le schede aperte via BroadcastChannel' : 'Synchronize activity across all open browser tabs via BroadcastChannel'; ?>
                                </label>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><?php echo $is_it ? 'Avviso Acustico' : 'Audio Alert'; ?></th>
                            <td>
                                <label for="enable_audio_alert" style="display:block;margin-bottom:12px;">
                                    <input type="checkbox" id="enable_audio_alert" name="wpinact_settings[enable_audio_alert]" value="1" <?php checked( ! empty( $settings['enable_audio_alert'] ) ); ?> />
                                    <?php echo $is_it ? 'Riproduci un segnale acustico locale alla comparsa del popup di avviso' : 'Play a local audio chime when the warning popup appears'; ?>
                                </label>

                                <?php
                                $current_preset = $settings['audio_sound_preset'] ?? 'soft_chime';
                                $current_repeat = max( 1, min( 10, (int) ( $settings['audio_repeat_count'] ?? 3 ) ) );
                                $sound_presets  = [
                                    'soft_chime'     => $is_it ? 'Campanello Dolce (Predefinito - Non stressante)' : 'Soft Chime (Default - Gentle)',
                                    'warm_bell'      => $is_it ? 'Campana Calda (Armonico)' : 'Warm Bell (Harmonic)',
                                    'gentle_marimba' => $is_it ? 'Marimba Leggera (Morbido)' : 'Gentle Marimba (Mellow)',
                                    'calm_droplet'   => $is_it ? 'Goccia Calma (Discreto)' : 'Calm Droplet (Subtle)',
                                    'classic_chime'  => $is_it ? 'Segnale Classico (Due toni)' : 'Classic Chime (Two-tone)',
                                ];
                                ?>

                                <div style="display:flex;flex-wrap:wrap;gap:14px;align-items:center;margin-top:8px;">
                                    <div>
                                        <label for="audio_sound_preset" style="display:block;font-weight:600;margin-bottom:4px;">
                                            <?php echo $is_it ? 'Suono locale:' : 'Local sound:'; ?>
                                        </label>
                                        <select id="audio_sound_preset" name="wpinact_settings[audio_sound_preset]">
                                            <?php foreach ( $sound_presets as $preset_key => $preset_label ) : ?>
                                                <option value="<?php echo esc_attr( $preset_key ); ?>" <?php selected( $current_preset, $preset_key ); ?>>
                                                    <?php echo esc_html( $preset_label ); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="button" id="wpinact-test-sound" class="button button-secondary" style="margin-left:6px;">
                                            <?php echo $is_it ? 'Prova suono' : 'Preview sound'; ?>
                                        </button>
                                    </div>

                                    <div>
                                        <label for="audio_repeat_count" style="display:block;font-weight:600;margin-bottom:4px;">
                                            <?php echo $is_it ? 'Ripetizioni:' : 'Repetitions:'; ?>
                                        </label>
                                        <input type="number" id="audio_repeat_count" name="wpinact_settings[audio_repeat_count]" value="<?php echo esc_attr( (string) $current_repeat ); ?>" min="1" max="10" step="1" class="small-text" />
                                        <span><?php echo $is_it ? 'volte (consigliato: 3)' : 'times (recommended: 3)'; ?></span>
                                    </div>
                                </div>
                                <?php
                                $current_loop_interval = max( 5, min( 60, (int) ( $settings['audio_loop_interval_minutes'] ?? 5 ) ) );
                                ?>
                                <div style="margin-top:12px;">
                                    <label for="enable_audio_loop">
                                        <input type="checkbox" id="enable_audio_loop" name="wpinact_settings[enable_audio_loop]" value="1" <?php checked( ! empty( $settings['enable_audio_loop'] ) ); ?> />
                                        <strong><?php echo $is_it ? 'Attiva loop dell’avviso sonoro (intervallo minimo 5 minuti)' : 'Enable audio alert loop (minimum 5-minute interval)'; ?></strong>
                                    </label>
                                    <div style="margin:6px 0 0 24px;display:flex;flex-wrap:wrap;align-items:center;gap:8px;">
                                        <label for="audio_loop_interval_minutes" style="font-weight:600;">
                                            <?php echo $is_it ? 'Ripeti ogni:' : 'Repeat every:'; ?>
                                        </label>
                                        <input type="number" id="audio_loop_interval_minutes" name="wpinact_settings[audio_loop_interval_minutes]" value="<?php echo esc_attr( (string) $current_loop_interval ); ?>" min="5" max="60" step="1" class="small-text" />
                                        <span><?php echo $is_it ? 'minuti (minimo obbligatorio: 5 minuti)' : 'minutes (minimum required: 5 minutes)'; ?></span>
                                    </div>
                                    <p class="description" style="margin:4px 0 0 24px;">
                                        <?php echo $is_it
                                            ? 'Attivo di default. Dopo la sequenza iniziale di ripetizioni, devono passare almeno 5 minuti prima che l’avviso sonoro venga ripetuto (finché l’utente non risponde o non avviene il logout).'
                                            : 'Enabled by default. After the initial chime sequence, at least 5 minutes must pass before the audio alert repeats (until dismissed or logged out).'; ?>
                                    </p>
                                </div>

                                <p class="description" style="margin-top:8px;">
                                    <?php echo $is_it
                                        ? 'Tutti i suoni sono generati localmente dal browser (nessun file esterno). Le ripetizioni si interrompono subito se clicchi "Rimani connesso".'
                                        : 'All sounds are synthesized locally in the browser (no external audio files). Repetitions stop immediately when clicking "Stay Logged In".'; ?>
                                </p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row"><?php echo $is_it ? 'Avviso Barra del Titolo' : 'Title Bar & Tab Alert'; ?></th>
                            <td>
                                <label for="enable_title_alert" style="display:block;margin-bottom:8px;">
                                    <input type="checkbox" id="enable_title_alert" name="wpinact_settings[enable_title_alert]" value="1" <?php checked( ! empty( $settings['enable_title_alert'] ) ); ?> />
                                    <?php echo $is_it
                                        ? 'Fai lampeggiare il titolo della scheda con il conteggio durante l’avviso (supporta anche iframe sullo stesso dominio come WordPress Playground)'
                                        : 'Flash the browser tab title with the countdown during the warning (also supports same-origin iframes such as WordPress Playground)'; ?>
                                </label>
                                <label for="enable_desktop_notification" style="display:block;">
                                    <input type="checkbox" id="enable_desktop_notification" name="wpinact_settings[enable_desktop_notification]" value="1" <?php checked( ! empty( $settings['enable_desktop_notification'] ) ); ?> />
                                    <?php echo $is_it
                                        ? 'Invia anche una notifica desktop del browser (utile in schede in background o ambienti in iframe cross-origin)'
                                        : 'Also send a browser desktop notification (useful for background tabs or cross-origin iframe environments)'; ?>
                                </label>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- PANNELLO 2: ASPETTO & COLORI POPUP -->
                <div id="wpinact-tab-appearance" class="wpinact-tab-panel" style="display:none;">
                    <div style="display:grid;grid-template-columns:minmax(320px,1.1fr) minmax(320px,1fr);gap:24px;align-items:start;">
                        <div>
                            <h3 style="margin-top:0;"><?php echo $is_it ? 'Design del Popup &amp; Banner (8 Modelli)' : 'Popup &amp; Banner Design (8 Layouts)'; ?></h3>
                            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:10px;margin-bottom:22px;">
                                <?php foreach ( $popup_designs as $design_key => $design_info ) : ?>
                                    <label style="display:block;background:#fff;border:1px solid #c3c4c7;border-radius:8px;padding:12px;cursor:pointer;">
                                        <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px;">
                                            <input type="radio" class="wpinact-preview-trigger" name="wpinact_settings[popup_design]" value="<?php echo esc_attr( $design_key ); ?>" <?php checked( ( $settings['popup_design'] ?? 'classic_card' ) === $design_key ); ?> />
                                            <strong><?php echo esc_html( $design_info['label'] ); ?></strong>
                                        </div>
                                        <span style="display:block;font-size:12px;color:#50575e;padding-left:24px;">
                                            <?php echo esc_html( $design_info['desc'] ); ?>
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                            </div>

                            <h3><?php echo $is_it ? 'Modalità Colore' : 'Color Mode'; ?></h3>
                            <fieldset style="display:flex;flex-wrap:wrap;gap:16px;margin-bottom:22px;background:#fff;padding:12px 16px;border:1px solid #c3c4c7;border-radius:8px;">
                                <label>
                                    <input type="radio" class="wpinact-preview-trigger" name="wpinact_settings[popup_color_mode]" value="auto" <?php checked( ( $settings['popup_color_mode'] ?? 'auto' ) === 'auto' ); ?> />
                                    <strong><?php echo $is_it ? 'Automatico (Sistema / OS — Predefinito)' : 'Auto (System / OS — Default)'; ?></strong>
                                </label>
                                <label>
                                    <input type="radio" class="wpinact-preview-trigger" name="wpinact_settings[popup_color_mode]" value="light" <?php checked( ( $settings['popup_color_mode'] ?? '' ) === 'light' ); ?> />
                                    <strong><?php echo $is_it ? 'Template White (Chiaro)' : 'White Template (Light)'; ?></strong>
                                </label>
                                <label>
                                    <input type="radio" class="wpinact-preview-trigger" name="wpinact_settings[popup_color_mode]" value="dark" <?php checked( ( $settings['popup_color_mode'] ?? '' ) === 'dark' ); ?> />
                                    <strong><?php echo $is_it ? 'Dark Mode (Scuro)' : 'Dark Mode'; ?></strong>
                                </label>
                            </fieldset>

                            <h3><?php echo $is_it ? 'Colori Template White (Light Mode)' : 'White Template Colors (Light Mode)'; ?></h3>
                            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(175px,1fr));gap:10px;margin-bottom:22px;">
                                <?php foreach ( $light_themes as $theme_key => $theme_info ) : ?>
                                    <label style="display:flex;align-items:center;gap:8px;background:#fff;border:1px solid #c3c4c7;border-radius:8px;padding:10px 12px;cursor:pointer;">
                                        <input type="radio" class="wpinact-preview-trigger" name="wpinact_settings[popup_light_theme]" value="<?php echo esc_attr( $theme_key ); ?>" <?php checked( ( $settings['popup_light_theme'] ?? 'classic_blue' ) === $theme_key ); ?> />
                                        <span style="display:inline-flex;width:22px;height:22px;border-radius:50%;overflow:hidden;border:1px solid #cbd5e1;flex-shrink:0;">
                                            <span style="width:50%;height:100%;background:<?php echo esc_attr( $theme_info['bg'] ); ?>;"></span>
                                            <span style="width:50%;height:100%;background:<?php echo esc_attr( $theme_info['accent'] ); ?>;"></span>
                                        </span>
                                        <span><?php echo esc_html( $theme_info['label'] ); ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>

                            <h3><?php echo $is_it ? 'Sfondo &amp; Colori Dark Mode (es. Blu Scuro / Arancione Scuro)' : 'Dark Mode Background &amp; Accent Colors'; ?></h3>
                            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(175px,1fr));gap:10px;margin-bottom:22px;">
                                <?php foreach ( $dark_themes as $theme_key => $theme_info ) : ?>
                                    <label style="display:flex;align-items:center;gap:8px;background:#fff;border:1px solid #c3c4c7;border-radius:8px;padding:10px 12px;cursor:pointer;">
                                        <input type="radio" class="wpinact-preview-trigger" name="wpinact_settings[popup_dark_theme]" value="<?php echo esc_attr( $theme_key ); ?>" <?php checked( ( $settings['popup_dark_theme'] ?? 'dark_blue' ) === $theme_key ); ?> />
                                        <span style="display:inline-flex;width:22px;height:22px;border-radius:50%;overflow:hidden;border:1px solid #94a3b8;flex-shrink:0;">
                                            <span style="width:50%;height:100%;background:<?php echo esc_attr( $theme_info['bg'] ); ?>;"></span>
                                            <span style="width:50%;height:100%;background:<?php echo esc_attr( $theme_info['accent'] ); ?>;"></span>
                                        </span>
                                        <span><?php echo esc_html( $theme_info['label'] ); ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>

                            <?php
                            $current_backdrop_opacity = isset( $settings['backdrop_opacity'] ) ? max( 0, min( 90, (int) $settings['backdrop_opacity'] ) ) : 35;
                            $current_transparency_pct = 100 - $current_backdrop_opacity;
                            ?>
                            <h3><?php echo $is_it ? 'Trasparenza dello Sfondo Esterno (fuori dal popup)' : 'Backdrop Transparency (outside the popup)'; ?></h3>
                            <div style="background:#fff;border:1px solid #c3c4c7;border-radius:8px;padding:14px 16px;">
                                <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;margin-bottom:8px;">
                                    <label for="backdrop_opacity" style="font-weight:600;">
                                        <?php echo $is_it ? 'Opacità sfondo dietro il popup:' : 'Backdrop opacity behind popup:'; ?>
                                    </label>
                                    <span id="wpinact-backdrop-opacity-readout" style="font-weight:600;color:#2271b1;">
                                        <?php
                                        echo esc_html(
                                            $is_it
                                                ? sprintf( 'Opacità: %d%% (Trasparenza: %d%%)', $current_backdrop_opacity, $current_transparency_pct )
                                                : sprintf( 'Opacity: %d%% (Transparency: %d%%)', $current_backdrop_opacity, $current_transparency_pct )
                                        );
                                        ?>
                                    </span>
                                </div>
                                <input type="range" id="backdrop_opacity" name="wpinact_settings[backdrop_opacity]" min="0" max="90" step="5" value="<?php echo esc_attr( (string) $current_backdrop_opacity ); ?>" style="width:100%;max-width:460px;cursor:pointer;" />
                                <p class="description" style="margin:6px 0 0;">
                                    <?php echo $is_it
                                        ? '0% = sfondo completamente trasparente (nessuna sfocatura), 35% = predefinito (lascia intravedere la pagina), 90% = molto opaco. Non si applica al layout "Banner Basso".'
                                        : '0% = completely transparent (no blur), 35% = default (keeps page content visible behind), 90% = very opaque. Does not apply to "Bottom Bar" layout.'; ?>
                                </p>
                                <div style="margin-top:12px;">
                                    <button type="button" class="button button-secondary wpinact-open-test-popup">
                                        <span class="dashicons dashicons-visibility" style="vertical-align:text-top;margin-right:4px;"></span>
                                        <?php echo $is_it ? 'Apri Popup di Prova' : 'Open Test Popup'; ?>
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- ANTEPRIMA LIVE -->
                        <div style="position:sticky;top:40px;">
                            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px;gap:8px;flex-wrap:wrap;">
                                <h3 style="margin:0;"><?php echo $is_it ? 'Anteprima Live Popup' : 'Live Popup Preview'; ?></h3>
                                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                    <button type="button" id="wpinact-preview-state-warning" class="button button-primary button-small">
                                        <?php echo $is_it ? 'Avviso Countdown' : 'Countdown Warning'; ?>
                                    </button>
                                    <button type="button" id="wpinact-preview-state-loggedout" class="button button-secondary button-small">
                                        <?php echo $is_it ? 'Sessione Scaduta' : 'Session Expired'; ?>
                                    </button>
                                    <button type="button" class="button button-secondary button-small wpinact-open-test-popup">
                                        <?php echo $is_it ? 'Prova Popup' : 'Test Popup'; ?>
                                    </button>
                                </div>
                            </div>

                            <div class="wpinact-preview-stage">
                                <div class="wpinact-preview-bg-sample" aria-hidden="true">
                                    <div class="wpinact-preview-bg-bar" style="width:45%;"></div>
                                    <div class="wpinact-preview-bg-bar" style="width:75%;"></div>
                                    <div class="wpinact-preview-bg-card"></div>
                                    <div class="wpinact-preview-bg-card"></div>
                                    <div class="wpinact-preview-bg-bar" style="width:60%;"></div>
                                </div>
                                <div id="wpinact-live-preview-overlay" class="wpinact-overlay wpinact-is-preview wpinact-visible wpinact-state-warning wpinact-design-classic_card wpinact-mode-light wpinact-theme-classic_blue">
                                    <div class="wpinact-modal-box">
                                        <div class="wpinact-modal-header">
                                            <div id="wpinact-preview-icon" class="wpinact-modal-icon">
                                                <svg viewBox="0 0 24 24" width="26" height="26" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round">
                                                    <circle cx="12" cy="12" r="10"></circle>
                                                    <polyline points="12 6 12 12 16 14"></polyline>
                                                </svg>
                                            </div>
                                            <div class="wpinact-header-text">
                                                <h2 id="wpinact-preview-title" class="wpinact-title"><?php echo esc_html( $active_strings['modal_title'] ?? '' ); ?></h2>
                                            </div>
                                        </div>
                                        <div class="wpinact-modal-body">
                                            <p id="wpinact-preview-message" class="wpinact-message"><?php echo esc_html( $active_strings['modal_message'] ?? '' ); ?></p>
                                            <div class="wpinact-countdown-container">
                                                <span id="wpinact-preview-countdown-label" class="wpinact-countdown-label"><?php echo esc_html( $active_strings['countdown_label'] ?? '' ); ?></span>
                                                <div class="wpinact-ring-wrapper" aria-hidden="true">
                                                    <svg class="wpinact-ring-svg" viewBox="0 0 120 120">
                                                        <circle class="wpinact-ring-bg" cx="60" cy="60" r="52"></circle>
                                                        <circle class="wpinact-ring-fg" cx="60" cy="60" r="52" style="stroke-dashoffset:114;"></circle>
                                                    </svg>
                                                    <div class="wpinact-ring-timer">04:32</div>
                                                </div>
                                                <div class="wpinact-digital-blocks" aria-hidden="true">
                                                    <span class="wpinact-digit-cell">04</span>
                                                    <span class="wpinact-digit-sep">:</span>
                                                    <span class="wpinact-digit-cell">32</span>
                                                </div>
                                                <div class="wpinact-timer-display">04:32</div>
                                                <div class="wpinact-progress-track">
                                                    <div class="wpinact-progress-fill" style="width:65%;"></div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="wpinact-modal-footer">
                                            <button type="button" id="wpinact-preview-btn-secondary" class="wpinact-btn wpinact-btn-secondary"><?php echo esc_html( $active_strings['btn_logout_now'] ?? '' ); ?></button>
                                            <button type="button" id="wpinact-preview-btn-primary" class="wpinact-btn wpinact-btn-primary"><?php echo esc_html( $active_strings['btn_stay_login'] ?? '' ); ?></button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- PANNELLO 3: SCHEDA CHIUSA -->
                <div id="wpinact-tab-closedtab" class="wpinact-tab-panel" style="display:none;">
                    <div style="background:#fff;border-left:4px solid #00a32a;padding:15px;margin-bottom:20px;box-shadow:0 1px 1px rgba(0,0,0,.04);">
                        <h3 style="margin-top:0;"><?php echo $is_it ? 'Protezione Server-Side a Scheda Chiusa' : 'Closed Tab Server-Side Protection'; ?></h3>
                        <p style="margin-bottom:0;">
                            <?php echo $is_it
                                ? 'Se un utente chiude la scheda o spegne il computer e ritorna dopo il limite impostato, la sessione viene distrutta immediatamente lato server, cancellando i cookie di autenticazione e revocando il token di sessione.'
                                : 'If a user closes their browser tab or laptop and returns after the timeout, the session is destroyed immediately server-side, clearing auth cookies and revoking the session token.'; ?>
                        </p>
                    </div>

                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><?php echo $is_it ? 'Stato Protezione' : 'Protection Status'; ?></th>
                            <td>
                                <label for="enable_closed_tab_guard">
                                    <input type="checkbox" id="enable_closed_tab_guard" name="wpinact_settings[enable_closed_tab_guard]" value="1" <?php checked( ! empty( $settings['enable_closed_tab_guard'] ) ); ?> />
                                    <strong><?php echo $is_it ? 'Attiva il controllo della sessione a scheda chiusa' : 'Enable closed-tab session validation'; ?></strong>
                                </label>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- PANNELLO 4: MESSAGGI ITALIANO -->
                <div id="wpinact-tab-messages-it" class="wpinact-tab-panel" style="display:none;">
                    <h3>Messaggi Popup (Italiano)</h3>
                    <p class="description">Testi visualizzati quando la lingua attiva di WordPress è l'Italiano.</p>

                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label>Titolo Popup</label></th>
                            <td><input type="text" name="wpinact_settings[strings_it][modal_title]" value="<?php echo esc_attr( $it['modal_title'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Messaggio Principale</label></th>
                            <td><textarea name="wpinact_settings[strings_it][modal_message]" rows="3" class="large-text"><?php echo esc_textarea( $it['modal_message'] ?? '' ); ?></textarea></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Etichetta Conteggio</label></th>
                            <td><input type="text" name="wpinact_settings[strings_it][countdown_label]" value="<?php echo esc_attr( $it['countdown_label'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Testo Pulsante "Rimani Connesso"</label></th>
                            <td><input type="text" name="wpinact_settings[strings_it][btn_stay_login]" value="<?php echo esc_attr( $it['btn_stay_login'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Testo Pulsante "Disconnettiti Ora"</label></th>
                            <td><input type="text" name="wpinact_settings[strings_it][btn_logout_now]" value="<?php echo esc_attr( $it['btn_logout_now'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Avviso Disconnessione (Login / Popup)</label></th>
                            <td><input type="text" name="wpinact_settings[strings_it][loggedout_notice]" value="<?php echo esc_attr( $it['loggedout_notice'] ?? '' ); ?>" class="large-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Avviso Scheda Chiusa (Login / Popup)</label></th>
                            <td><input type="text" name="wpinact_settings[strings_it][closed_tab_notice]" value="<?php echo esc_attr( $it['closed_tab_notice'] ?? '' ); ?>" class="large-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Testo Lampeggiante Barra Titolo</label></th>
                            <td><input type="text" name="wpinact_settings[strings_it][tab_alert_title]" value="<?php echo esc_attr( $it['tab_alert_title'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Titolo Popup Sessione Scaduta (No-Redirect)</label></th>
                            <td><input type="text" name="wpinact_settings[strings_it][loggedout_popup_title]" value="<?php echo esc_attr( $it['loggedout_popup_title'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Pulsante "Accedi di nuovo" (No-Redirect)</label></th>
                            <td><input type="text" name="wpinact_settings[strings_it][btn_login_again]" value="<?php echo esc_attr( $it['btn_login_again'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Pulsante "Chiudi" (No-Redirect)</label></th>
                            <td><input type="text" name="wpinact_settings[strings_it][btn_close_popup]" value="<?php echo esc_attr( $it['btn_close_popup'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                    </table>
                </div>

                <!-- PANNELLO 5: MESSAGGI INGLESE -->
                <div id="wpinact-tab-messages-en" class="wpinact-tab-panel" style="display:none;">
                    <h3>Custom Popup Messages (English)</h3>
                    <p class="description">Messages displayed when the active WordPress language is English.</p>

                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label>Popup Title</label></th>
                            <td><input type="text" name="wpinact_settings[strings_en][modal_title]" value="<?php echo esc_attr( $en['modal_title'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Main Message</label></th>
                            <td><textarea name="wpinact_settings[strings_en][modal_message]" rows="3" class="large-text"><?php echo esc_textarea( $en['modal_message'] ?? '' ); ?></textarea></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Countdown Label</label></th>
                            <td><input type="text" name="wpinact_settings[strings_en][countdown_label]" value="<?php echo esc_attr( $en['countdown_label'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>"Stay Logged In" Button</label></th>
                            <td><input type="text" name="wpinact_settings[strings_en][btn_stay_login]" value="<?php echo esc_attr( $en['btn_stay_login'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>"Log Out Now" Button</label></th>
                            <td><input type="text" name="wpinact_settings[strings_en][btn_logout_now]" value="<?php echo esc_attr( $en['btn_logout_now'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Inactivity Logout Notice (Login / Popup)</label></th>
                            <td><input type="text" name="wpinact_settings[strings_en][loggedout_notice]" value="<?php echo esc_attr( $en['loggedout_notice'] ?? '' ); ?>" class="large-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Closed Tab Notice (Login / Popup)</label></th>
                            <td><input type="text" name="wpinact_settings[strings_en][closed_tab_notice]" value="<?php echo esc_attr( $en['closed_tab_notice'] ?? '' ); ?>" class="large-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Flashing Tab Title Text</label></th>
                            <td><input type="text" name="wpinact_settings[strings_en][tab_alert_title]" value="<?php echo esc_attr( $en['tab_alert_title'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>Expired Popup Title (No-Redirect)</label></th>
                            <td><input type="text" name="wpinact_settings[strings_en][loggedout_popup_title]" value="<?php echo esc_attr( $en['loggedout_popup_title'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>"Log In Again" Button (No-Redirect)</label></th>
                            <td><input type="text" name="wpinact_settings[strings_en][btn_login_again]" value="<?php echo esc_attr( $en['btn_login_again'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                        <tr>
                            <th scope="row"><label>"Close" Button (No-Redirect)</label></th>
                            <td><input type="text" name="wpinact_settings[strings_en][btn_close_popup]" value="<?php echo esc_attr( $en['btn_close_popup'] ?? '' ); ?>" class="regular-text" /></td>
                        </tr>
                    </table>
                </div>

                <!-- PANNELLO 6: RUOLI UTENTE -->
                <div id="wpinact-tab-roles" class="wpinact-tab-panel" style="display:none;">
                    <h3><?php echo $is_it ? 'Ruoli Utente da Monitorare' : 'Target User Roles'; ?></h3>
                    <p class="description">
                        <?php echo $is_it
                            ? 'Seleziona quali ruoli utente sono soggetti alla disconnessione automatica. I ruoli deselezionati mantengono la durata standard di WordPress.'
                            : 'Select which user roles are subject to inactivity logout. Unchecked roles retain standard session durations.'; ?>
                    </p>

                    <fieldset style="margin-top:15px;">
                        <?php
                        $selected_roles = (array) ( $settings['selected_roles'] ?? [] );
                        foreach ( $roles as $role_key => $role_data ) :
                            $checked = in_array( $role_key, $selected_roles, true );
                            $role_name = isset( $role_data['name'] ) ? ( function_exists( 'translate_user_role' ) ? translate_user_role( $role_data['name'] ) : $role_data['name'] ) : $role_key;
                            ?>
                            <label style="display:block;margin-bottom:8px;font-size:14px;">
                                <input type="checkbox" name="wpinact_settings[selected_roles][]" value="<?php echo esc_attr( $role_key ); ?>" <?php checked( $checked ); ?> />
                                <strong><?php echo esc_html( $role_name ); ?></strong>
                                <span style="color:#646970;font-size:12px;">(<?php echo esc_html( $role_key ); ?>)</span>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                </div>

                <!-- PANNELLO 7: LOG ATTIVITÀ -->
                <div id="wpinact-tab-log" class="wpinact-tab-panel" style="display:none;">
                    <?php
                    $activity_logs = class_exists( __NAMESPACE__ . '\ActivityLogger' ) ? ActivityLogger::get_logs() : [];
                    $log_max_val   = max( 10, min( 500, (int) ( $settings['log_max_entries'] ?? 200 ) ) );
                    $event_labels  = [
                        'logout_auto'       => [
                            'label' => $is_it ? 'Logout Automatico' : 'Auto Logout',
                            'bg'    => '#fde8e8',
                            'color' => '#9b1c1c',
                        ],
                        'logout_closed_tab' => [
                            'label' => $is_it ? 'Logout Scheda Chiusa' : 'Closed Tab Logout',
                            'bg'    => '#ffedd5',
                            'color' => '#9a3412',
                        ],
                        'logout_manual'     => [
                            'label' => $is_it ? 'Logout Manuale Popup' : 'Manual Popup Logout',
                            'bg'    => '#e0e7ff',
                            'color' => '#3730a3',
                        ],
                        'session_postponed' => [
                            'label' => $is_it ? 'Sessione Rinviata' : 'Session Postponed',
                            'bg'    => '#dcfce7',
                            'color' => '#166534',
                        ],
                    ];
                    ?>
                    <h3><?php echo $is_it ? 'Storico Logout Automatici e Sessioni Rinviate' : 'Automatic Logout &amp; Postponed Session Log'; ?></h3>
                    <p class="description">
                        <?php echo $is_it
                            ? 'Registra gli ultimi eventi di disconnessione (automatica, da scheda chiusa o manuale da popup) e i rinvii ("Rimani connesso") con l\'utente coinvolto. Accessibile solo agli amministratori con permesso manage_options.'
                            : 'Records recent logout events (automatic, closed-tab, or manual popup) and postponed sessions ("Stay Logged In") along with the involved user. Accessible only to administrators with manage_options capability.'; ?>
                    </p>

                    <table class="form-table" role="presentation" style="margin-bottom:16px;">
                        <tr>
                            <th scope="row"><?php echo $is_it ? 'Registrazione Log' : 'Activity Logging'; ?></th>
                            <td>
                                <label for="enable_activity_log">
                                    <input type="checkbox" id="enable_activity_log" name="wpinact_settings[enable_activity_log]" value="1" <?php checked( ! empty( $settings['enable_activity_log'] ) ); ?> />
                                    <strong><?php echo $is_it ? 'Abilita lo storico di logout e sessioni rinviate' : 'Enable logout and postponed session history log'; ?></strong>
                                </label>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="log_max_entries"><?php echo $is_it ? 'Numero massimo righe log' : 'Maximum log rows'; ?></label>
                            </th>
                            <td>
                                <input type="number" id="log_max_entries" name="wpinact_settings[log_max_entries]" value="<?php echo esc_attr( (string) $log_max_val ); ?>" min="10" max="500" step="10" class="small-text" />
                                <span><?php echo $is_it ? 'righe (es. 100, 200 o 300 — massimo 500)' : 'rows (e.g. 100, 200, or 300 — max 500)'; ?></span>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="log_retention_days"><?php echo $is_it ? 'Conservazione log' : 'Log retention'; ?></label></th>
                            <td>
                                <input type="number" id="log_retention_days" name="wpinact_settings[log_retention_days]" value="<?php echo esc_attr( (string) (int) ( $settings['log_retention_days'] ?? 30 ) ); ?>" min="0" max="365" class="small-text" />
                                <span><?php echo $is_it ? 'giorni (0 = nessun limite di tempo, vale solo il numero massimo di righe). Le righe più vecchie vengono eliminate automaticamente ogni giorno.' : 'days (0 = no time limit, only the maximum rows apply). Older rows are deleted automatically every day.'; ?></span>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="log_ip_mode"><?php echo $is_it ? 'Indirizzo IP nel log' : 'IP address in log'; ?></label></th>
                            <td>
                                <?php $ip_mode = (string) ( $settings['log_ip_mode'] ?? 'anonymized' ); ?>
                                <select id="log_ip_mode" name="wpinact_settings[log_ip_mode]">
                                    <option value="anonymized" <?php selected( $ip_mode, 'anonymized' ); ?>><?php echo $is_it ? 'Anonimizzato (consigliato)' : 'Anonymized (recommended)'; ?></option>
                                    <option value="full" <?php selected( $ip_mode, 'full' ); ?>><?php echo $is_it ? 'Completo' : 'Full'; ?></option>
                                    <option value="none" <?php selected( $ip_mode, 'none' ); ?>><?php echo $is_it ? 'Non salvare' : 'Do not store'; ?></option>
                                </select>
                                <p class="description"><?php echo $is_it ? 'Cambiando questa opzione verso un livello più restrittivo, gli IP già salvati vengono anonimizzati o rimossi subito.' : 'Switching to a stricter level immediately anonymizes or removes the IPs already stored.'; ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="log_ip_source"><?php echo $is_it ? 'Origine dell’IP' : 'IP source'; ?></label></th>
                            <td>
                                <?php $ip_src = (string) ( $settings['log_ip_source'] ?? 'remote_addr' ); ?>
                                <select id="log_ip_source" name="wpinact_settings[log_ip_source]">
                                    <option value="remote_addr" <?php selected( $ip_src, 'remote_addr' ); ?>>REMOTE_ADDR (<?php echo $is_it ? 'predefinito, sicuro' : 'default, safe'; ?>)</option>
                                    <option value="cloudflare" <?php selected( $ip_src, 'cloudflare' ); ?>>Cloudflare (CF-Connecting-IP)</option>
                                    <option value="x_forwarded_for" <?php selected( $ip_src, 'x_forwarded_for' ); ?>>X-Forwarded-For (<?php echo $is_it ? 'ultimo valore' : 'last value'; ?>)</option>
                                </select>
                                <p class="description"><?php echo $is_it ? 'Cambiala solo se il sito è dietro proxy/CDN fidato: gli header possono essere falsificati se il server è raggiungibile direttamente.' : 'Change it only if the site is behind a trusted proxy/CDN: headers can be forged if the server is directly reachable.'; ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php echo $is_it ? 'Privacy e dati' : 'Privacy &amp; data'; ?></th>
                            <td>
                                <label for="log_strip_query">
                                    <input type="checkbox" id="log_strip_query" name="wpinact_settings[log_strip_query]" value="1" <?php checked( ! empty( $settings['log_strip_query'] ) ); ?> />
                                    <?php echo $is_it ? 'Non salvare i parametri dopo “?” negli URL delle pagine (possono contenere dati personali)' : 'Do not store URL parameters after “?” (they may contain personal data)'; ?>
                                </label><br />
                                <label for="delete_data_on_uninstall">
                                    <input type="checkbox" id="delete_data_on_uninstall" name="wpinact_settings[delete_data_on_uninstall]" value="1" <?php checked( ! empty( $settings['delete_data_on_uninstall'] ) ); ?> />
                                    <?php echo $is_it ? 'Elimina impostazioni e log quando il plugin viene disinstallato' : 'Delete settings and logs when the plugin is uninstalled'; ?>
                                </label>
                                <p class="description"><?php echo $is_it ? 'Il plugin aggiunge testo alla Privacy Policy di WordPress e supporta Esporta/Cancella dati personali (Strumenti → Privacy).' : 'The plugin adds text to the WordPress Privacy Policy guide and supports Export/Erase Personal Data (Tools → Privacy).'; ?></p>
                            </td>
                        </tr>
                    </table>

                    <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin:14px 0;padding:12px 14px;background:#fff;border:1px solid #c3c4c7;border-radius:6px;">
                        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:12px;">
                            <strong>
                                <?php
                                printf(
                                    esc_html( $is_it ? 'Eventi memorizzati: %d / %d' : 'Stored events: %d / %d' ),
                                    count( $activity_logs ),
                                    (int) $log_max_val
                                );
                                ?>
                            </strong>
                            <label for="wpinact-log-filter" style="display:inline-flex;align-items:center;gap:6px;">
                                <span><?php echo esc_html( $is_it ? 'Filtra:' : 'Filter:' ); ?></span>
                                <select id="wpinact-log-filter">
                                    <option value="all"><?php echo esc_html( $is_it ? 'Tutti gli eventi' : 'All events' ); ?></option>
                                    <option value="logouts"><?php echo esc_html( $is_it ? 'Solo Logout (Auto, Scheda Chiusa, Manuale)' : 'Logouts Only (Auto, Closed Tab, Manual)' ); ?></option>
                                    <option value="logout_auto"><?php echo esc_html( $is_it ? 'Logout Automatico' : 'Auto Logout' ); ?></option>
                                    <option value="logout_closed_tab"><?php echo esc_html( $is_it ? 'Logout Scheda Chiusa' : 'Closed Tab Logout' ); ?></option>
                                    <option value="logout_manual"><?php echo esc_html( $is_it ? 'Logout Manuale Popup' : 'Manual Popup Logout' ); ?></option>
                                    <option value="session_postponed"><?php echo esc_html( $is_it ? 'Sessioni Rinviate ("Rimani connesso")' : 'Postponed Sessions ("Stay Logged In")' ); ?></option>
                                </select>
                            </label>
                        </div>

                        <?php if ( ! empty( $activity_logs ) ) : ?>
                            <div id="wpinact-clear-log-controls" style="display:flex;align-items:center;gap:8px;">
                                <button type="button" id="wpinact-clear-log-arm" class="button button-secondary">
                                    <?php echo esc_html( $is_it ? 'Svuota Log' : 'Clear Log' ); ?>
                                </button>
                                <button type="submit" id="wpinact-clear-log-confirm" form="wpinact-clear-logs-form" class="button button-primary" style="display:none;background:#d63638;border-color:#b32d2e;">
                                    <?php echo esc_html( $is_it ? 'Conferma Svuota Log' : 'Confirm Clear Log' ); ?>
                                </button>
                                <button type="button" id="wpinact-clear-log-cancel" class="button button-secondary" style="display:none;">
                                    <?php echo esc_html( $is_it ? 'Annulla' : 'Cancel' ); ?>
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if ( empty( $activity_logs ) ) : ?>
                        <div style="background:#fff;border:1px solid #c3c4c7;border-radius:6px;padding:24px;text-align:center;color:#50575e;">
                            <?php echo esc_html( $is_it ? 'Nessun evento registrato finora nello storico.' : 'No activity events recorded yet.' ); ?>
                        </div>
                    <?php else : ?>
                        <div style="overflow-x:auto;background:#fff;border:1px solid #c3c4c7;border-radius:6px;">
                            <table id="wpinact-log-table" class="widefat striped" style="border:0;">
                                <thead>
                                    <tr>
                                        <th><?php echo esc_html( $is_it ? 'Data e Ora' : 'Date &amp; Time' ); ?></th>
                                        <th><?php echo esc_html( $is_it ? 'Evento' : 'Event' ); ?></th>
                                        <th><?php echo esc_html( $is_it ? 'Utente' : 'User' ); ?></th>
                                        <th><?php echo esc_html( $is_it ? 'Ruolo' : 'Role' ); ?></th>
                                        <th><?php echo esc_html( $is_it ? 'Pagina' : 'Page' ); ?></th>
                                        <th>IP</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $date_format = (string) get_option( 'date_format', 'Y-m-d' );
                                    $time_format = (string) get_option( 'time_format', 'H:i:s' );
                                    foreach ( $activity_logs as $entry ) :
                                        if ( ! is_array( $entry ) ) {
                                            continue;
                                        }
                                        $evt_key  = sanitize_key( (string) ( $entry['event'] ?? '' ) );
                                        $evt_meta = $event_labels[ $evt_key ] ?? [
                                            'label' => $evt_key,
                                            'bg'    => '#f1f5f9',
                                            'color' => '#334155',
                                        ];
                                        $ts       = isset( $entry['time'] ) ? (int) $entry['time'] : 0;
                                        $dt_str   = $ts > 0 ? wp_date( $date_format . ' ' . $time_format, $ts ) : '—';
                                        $u_login  = (string) ( $entry['user_login'] ?? '' );
                                        $u_id     = isset( $entry['user_id'] ) ? (int) $entry['user_id'] : 0;
                                        $u_roles  = (string) ( $entry['roles'] ?? '' );
                                        $page_url = (string) ( $entry['page_url'] ?? '' );
                                        $ip_addr  = (string) ( $entry['ip'] ?? '' );
                                        ?>
                                        <tr data-event="<?php echo esc_attr( $evt_key ); ?>">
                                            <td style="white-space:nowrap;"><?php echo esc_html( $dt_str ); ?></td>
                                            <td>
                                                <span style="display:inline-block;padding:2px 8px;border-radius:10px;font-size:12px;font-weight:600;background:<?php echo esc_attr( $evt_meta['bg'] ); ?>;color:<?php echo esc_attr( $evt_meta['color'] ); ?>;">
                                                    <?php echo esc_html( $evt_meta['label'] ); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <strong><?php echo esc_html( $u_login ?: '—' ); ?></strong>
                                                <?php if ( $u_id > 0 ) : ?>
                                                    <span style="color:#646970;font-size:12px;">(#<?php echo esc_html( (string) $u_id ); ?>)</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo esc_html( $u_roles ?: '—' ); ?></td>
                                            <td style="max-width:300px;word-break:break-all;">
                                                <?php if ( '' !== $page_url ) : ?>
                                                    <a href="<?php echo esc_url( $page_url ); ?>" target="_blank" rel="noopener noreferrer">
                                                        <?php echo esc_html( $page_url ); ?>
                                                    </a>
                                                <?php else : ?>
                                                    —
                                                <?php endif; ?>
                                            </td>
                                            <td style="white-space:nowrap;font-family:monospace;font-size:12px;"><?php echo esc_html( $ip_addr ?: '—' ); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <div style="margin-top:25px;padding-top:15px;border-top:1px solid #dcdcde;display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                    <?php
                    $btn_label = $is_it ? 'Salva Modifiche' : 'Save Changes';
                    submit_button( esc_html( $btn_label ), 'primary', 'submit', false );
                    ?>
                    <button type="button" class="button button-secondary wpinact-open-test-popup">
                        <span class="dashicons dashicons-visibility" style="vertical-align:text-top;margin-right:4px;"></span>
                        <?php echo esc_html( $is_it ? 'Prova Popup' : 'Test Popup' ); ?>
                    </button>
                </div>
            </form>

            <form id="wpinact-clear-logs-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:none;">
                <input type="hidden" name="action" value="wpinact_clear_logs" />
                <?php wp_nonce_field( 'wpinact_clear_logs_action', 'wpinact_clear_logs_nonce' ); ?>
            </form>
        </div>

        <!-- SCRIPT JAVASCRIPT PER TAB, VALIDAZIONI, ANTEPRIMA POPUP E TEST SUONO -->
        <script>
        (function() {
            function initTabs() {
                var tabLinks = document.querySelectorAll('.wpinact-nav-tabs .nav-tab');
                var tabPanels = document.querySelectorAll('.wpinact-tab-panel');

                function showTab(targetId) {
                    tabLinks.forEach(function(link) {
                        if (link.getAttribute('data-tab') === targetId) {
                            link.classList.add('nav-tab-active');
                        } else {
                            link.classList.remove('nav-tab-active');
                        }
                    });

                    tabPanels.forEach(function(panel) {
                        if (panel.id === targetId) {
                            panel.style.display = 'block';
                        } else {
                            panel.style.display = 'none';
                        }
                    });

                    if (window.history && window.history.replaceState) {
                        window.history.replaceState(null, null, '#' + targetId);
                    }
                }

                tabLinks.forEach(function(link) {
                    link.addEventListener('click', function(e) {
                        e.preventDefault();
                        var target = this.getAttribute('data-tab');
                        if (target) {
                            showTab(target);
                        }
                    });
                });

                var hash = window.location.hash ? window.location.hash.substring(1) : '';
                if (hash && document.getElementById(hash)) {
                    showTab(hash);
                }
            }

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', initTabs);
            } else {
                initTabs();
            }

            var timeoutInput = document.getElementById('timeout_minutes');
            var warningInput = document.getElementById('warning_minutes');
            var warningDesc  = document.getElementById('wpinact-warning-description');
            var isIt         = <?php echo $is_it ? 'true' : 'false'; ?>;

            if (timeoutInput && warningInput) {
                var msgWarning = isIt
                    ? "L'avviso popup deve essere inferiore al timeout totale di logout di almeno 1 minuto (oppure imposta 0 per disattivarlo)."
                    : "Warning popup must be at least 1 minute less than total logout timeout (or set 0 to disable).";

                var msgTimeoutMin = isIt
                    ? "Il tempo totale di logout deve essere di almeno 1 minuto."
                    : "Total logout timeout must be at least 1 minute.";

                function validateLimits() {
                    var tVal = timeoutInput.value.trim();
                    var t = parseInt(tVal, 10);
                    if (isNaN(t) || t < 1) {
                        t = 1;
                    }

                    var maxWarning = Math.max(0, t - 1);
                    warningInput.max = maxWarning;

                    if (tVal !== '' && parseInt(tVal, 10) < 1) {
                        timeoutInput.setCustomValidity(msgTimeoutMin);
                    } else {
                        timeoutInput.setCustomValidity('');
                    }

                    var wVal = warningInput.value.trim();
                    var w = parseInt(wVal, 10);

                    if (wVal === '' || isNaN(w)) {
                        warningInput.setCustomValidity('');
                    } else if (w < 0) {
                        warningInput.setCustomValidity(isIt ? "Il valore non può essere negativo." : "Value cannot be negative.");
                    } else if (w === 0) {
                        warningInput.setCustomValidity('');
                    } else if (w > maxWarning) {
                        warningInput.setCustomValidity(msgWarning);
                    } else {
                        warningInput.setCustomValidity('');
                    }

                    if (warningDesc && !isNaN(w) && w >= 0) {
                        if (w === 0) {
                            warningDesc.innerHTML = isIt
                                ? '<span style="color:#2271b1;font-weight:600;">Avviso popup disattivato (0):</span> L&apos;utente verrà disconnesso direttamente dopo ' + t + ' minuti senza mostrare alcun popup di avviso.'
                                : '<span style="color:#2271b1;font-weight:600;">Warning popup disabled (0):</span> User will be logged out directly after ' + t + ' minutes without any modal popup.';
                        } else if (t <= 1 && w > 0) {
                            warningDesc.innerHTML = isIt
                                ? '<span style="color:#d63638;font-weight:600;">Attenzione:</span> Con un timeout totale di 1 minuto non è possibile mostrare l&apos;avviso popup prima del logout. Imposta 0 per disattivare l&apos;avviso.'
                                : '<span style="color:#d63638;font-weight:600;">Warning:</span> With 1 minute total timeout, popup warning cannot be shown before logout. Set 0 to disable.';
                        } else if (w > maxWarning) {
                            warningDesc.innerHTML = isIt
                                ? '<span style="color:#d63638;font-weight:600;">Attenzione:</span> L&apos;avviso popup (' + w + ' min) deve essere inferiore al timeout totale (' + t + ' min) di almeno 1 minuto. Massimo consentito: ' + maxWarning + ' min (oppure imposta 0 per disattivarlo).'
                                : '<span style="color:#d63638;font-weight:600;">Warning:</span> Warning popup (' + w + ' min) must be at least 1 minute less than total timeout (' + t + ' min). Maximum allowed: ' + maxWarning + ' min (or set 0 to disable).';
                        } else {
                            var diff = Math.max(1, t - w);
                            warningDesc.innerHTML = isIt
                                ? 'Con ' + t + ' minuti di logout e avviso a ' + w + ' minuti, il popup mostrerà un conteggio di ' + diff + ' minuti rimanenti prima del logout. <em>(Imposta 0 per disattivare l&apos;avviso popup)</em>.'
                                : 'With ' + t + ' m logout and warning at ' + w + ' m, popup will countdown ' + diff + ' minutes remaining. <em>(Set 0 to disable the warning popup)</em>.';
                        }
                    }
                }

                timeoutInput.addEventListener('input', validateLimits);
                timeoutInput.addEventListener('change', validateLimits);
                timeoutInput.addEventListener('keyup', validateLimits);

                warningInput.addEventListener('input', validateLimits);
                warningInput.addEventListener('change', validateLimits);
                warningInput.addEventListener('keyup', validateLimits);

                validateLimits();
            }

            // Live Popup Preview Logic
            var previewOverlay = document.getElementById('wpinact-live-preview-overlay');
            var previewTriggers = document.querySelectorAll('.wpinact-preview-trigger');
            var btnStateWarning = document.getElementById('wpinact-preview-state-warning');
            var btnStateLoggedOut = document.getElementById('wpinact-preview-state-loggedout');
            var previewState = 'warning';

            var previewStrings = <?php echo wp_json_encode( [
                'warningTitle'       => $active_strings['modal_title'] ?? '',
                'warningMessage'     => $active_strings['modal_message'] ?? '',
                'btnStayLogin'       => $active_strings['btn_stay_login'] ?? '',
                'btnLogoutNow'       => $active_strings['btn_logout_now'] ?? '',
                'loggedoutTitle'     => $active_strings['loggedout_popup_title'] ?? ( $is_it ? 'Sessione scaduta' : 'Session Expired' ),
                'loggedoutMessage'   => $active_strings['loggedout_notice'] ?? '',
                'btnLoginAgain'      => $active_strings['btn_login_again'] ?? ( $is_it ? 'Accedi di nuovo' : 'Log In Again' ),
                'btnClosePopup'      => $active_strings['btn_close_popup'] ?? ( $is_it ? 'Chiudi' : 'Close' ),
            ] ); ?>;

            function getCheckedVal(name, fallback) {
                var el = document.querySelector('input[name="wpinact_settings[' + name + ']"]:checked');
                return el ? el.value : fallback;
            }

            function getPreviewIconSvg(design, isExpired) {
                if (isExpired) {
                    return '<svg viewBox="0 0 24 24" width="26" height="26" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>';
                }
                if (design === 'modern_banner') {
                    return '<svg viewBox="0 0 24 24" width="24" height="24" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg>';
                }
                if (design === 'minimal_clean') {
                    return '<svg viewBox="0 0 24 24" width="22" height="22" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>';
                }
                if (design === 'radial_ring') {
                    return '<svg viewBox="0 0 24 24" width="24" height="24" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path><polyline points="12 8 12 12 15 14"></polyline></svg>';
                }
                if (design === 'split_hero') {
                    return '<svg viewBox="0 0 24 24" width="28" height="28" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"><path d="M5 22h14"></path><path d="M5 2h14"></path><path d="M17 22v-4.172a2 2 0 0 0-.586-1.414L12 12l-4.414 4.414A2 2 0 0 0 7 17.828V22"></path><path d="M7 2v4.172a2 2 0 0 0 .586 1.414L12 12l4.414-4.414A2 2 0 0 0 17 6.172V2"></path></svg>';
                }
                if (design === 'digital_blocks') {
                    return '<svg viewBox="0 0 24 24" width="22" height="22" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>';
                }
                if (design === 'floating_glass') {
                    return '<svg viewBox="0 0 24 24" width="26" height="26" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 9.9-1"></path></svg>';
                }
                return '<svg viewBox="0 0 24 24" width="24" height="24" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>';
            }

            var backdropOpacityInput = document.getElementById('backdrop_opacity');
            var backdropOpacityReadout = document.getElementById('wpinact-backdrop-opacity-readout');
            var audioLoopInput = document.getElementById('audio_loop_interval_minutes');

            if (audioLoopInput) {
                var msgLoopMin = isIt
                    ? "L'intervallo di loop dell'avviso sonoro deve essere di almeno 5 minuti."
                    : "The audio alert loop interval must be at least 5 minutes.";
                function validateAudioLoopInterval() {
                    var val = parseInt(audioLoopInput.value, 10);
                    if (!isNaN(val) && val < 5) {
                        audioLoopInput.setCustomValidity(msgLoopMin);
                    } else if (!isNaN(val) && val > 60) {
                        audioLoopInput.setCustomValidity(isIt ? "Valore massimo consentito: 60 minuti." : "Maximum allowed value: 60 minutes.");
                    } else {
                        audioLoopInput.setCustomValidity('');
                    }
                }
                audioLoopInput.addEventListener('input', validateAudioLoopInterval);
                audioLoopInput.addEventListener('change', validateAudioLoopInterval);
                validateAudioLoopInterval();
            }

            function getBackdropOpacityValue() {
                if (!backdropOpacityInput) return 35;
                var val = parseInt(backdropOpacityInput.value, 10);
                if (isNaN(val)) return 35;
                return Math.max(0, Math.min(90, val));
            }

            function applyBackdropOpacityToOverlay(overlayEl, opacityPct) {
                if (!overlayEl) return;
                overlayEl.style.setProperty('--wpinact-backdrop-opacity', (opacityPct / 100).toFixed(2));
                if (opacityPct === 0) {
                    overlayEl.style.setProperty('--wpinact-backdrop-blur', '0px');
                } else {
                    overlayEl.style.removeProperty('--wpinact-backdrop-blur');
                }
            }

            function updateBackdropReadout() {
                if (!backdropOpacityReadout) return;
                var op = getBackdropOpacityValue();
                var tr = 100 - op;
                backdropOpacityReadout.textContent = isIt
                    ? ('Opacità: ' + op + '% (Trasparenza: ' + tr + '%)')
                    : ('Opacity: ' + op + '% (Transparency: ' + tr + '%)');
            }

            function updateLivePreview() {
                if (!previewOverlay) return;
                var design = getCheckedVal('popup_design', 'classic_card');
                var mode = getCheckedVal('popup_color_mode', 'auto');
                if (mode === 'auto') {
                    mode = (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light';
                }
                var theme = mode === 'dark'
                    ? getCheckedVal('popup_dark_theme', 'dark_blue')
                    : getCheckedVal('popup_light_theme', 'classic_blue');

                var stateClass = previewState === 'loggedout' ? 'wpinact-state-loggedout' : 'wpinact-state-warning';
                previewOverlay.className =
                    'wpinact-overlay wpinact-is-preview wpinact-visible ' +
                    stateClass + ' ' +
                    'wpinact-design-' + design + ' ' +
                    'wpinact-mode-' + mode + ' ' +
                    'wpinact-theme-' + theme;

                applyBackdropOpacityToOverlay(previewOverlay, getBackdropOpacityValue());
                updateBackdropReadout();

                var titleEl = document.getElementById('wpinact-preview-title');
                var msgEl = document.getElementById('wpinact-preview-message');
                var secBtn = document.getElementById('wpinact-preview-btn-secondary');
                var priBtn = document.getElementById('wpinact-preview-btn-primary');
                var iconEl = document.getElementById('wpinact-preview-icon');

                if (previewState === 'loggedout') {
                    if (titleEl) titleEl.textContent = previewStrings.loggedoutTitle;
                    if (msgEl) msgEl.textContent = previewStrings.loggedoutMessage;
                    if (secBtn) secBtn.textContent = previewStrings.btnClosePopup;
                    if (priBtn) priBtn.textContent = previewStrings.btnLoginAgain;
                    if (iconEl) iconEl.innerHTML = getPreviewIconSvg(design, true);
                } else {
                    if (titleEl) titleEl.textContent = previewStrings.warningTitle;
                    if (msgEl) msgEl.textContent = previewStrings.warningMessage;
                    if (secBtn) secBtn.textContent = previewStrings.btnLogoutNow;
                    if (priBtn) priBtn.textContent = previewStrings.btnStayLogin;
                    if (iconEl) iconEl.innerHTML = getPreviewIconSvg(design, false);
                }
            }

            previewTriggers.forEach(function(input) {
                input.addEventListener('change', updateLivePreview);
            });

            if (backdropOpacityInput) {
                backdropOpacityInput.addEventListener('input', updateLivePreview);
                backdropOpacityInput.addEventListener('change', updateLivePreview);
            }

            if (btnStateWarning && btnStateLoggedOut) {
                btnStateWarning.addEventListener('click', function() {
                    previewState = 'warning';
                    btnStateWarning.className = 'button button-primary button-small';
                    btnStateLoggedOut.className = 'button button-secondary button-small';
                    updateLivePreview();
                });
                btnStateLoggedOut.addEventListener('click', function() {
                    previewState = 'loggedout';
                    btnStateLoggedOut.className = 'button button-primary button-small';
                    btnStateWarning.className = 'button button-secondary button-small';
                    updateLivePreview();
                });
            }

            updateLivePreview();

            var testSoundBtn = document.getElementById('wpinact-test-sound');
            var presetSelect = document.getElementById('audio_sound_preset');
            var previewAudioCtx = null;

            function playPreviewTone(ctx, freqStart, freqEnd, startOffset, duration, type, peakGain) {
                var now = ctx.currentTime + startOffset;
                var osc = ctx.createOscillator();
                var gain = ctx.createGain();
                osc.type = type || 'sine';
                osc.frequency.setValueAtTime(freqStart, now);
                if (freqEnd && freqEnd !== freqStart) {
                    osc.frequency.exponentialRampToValueAtTime(freqEnd, now + duration);
                }
                gain.gain.setValueAtTime(0.0001, now);
                gain.gain.linearRampToValueAtTime(peakGain || 0.07, now + 0.03);
                gain.gain.exponentialRampToValueAtTime(0.0001, now + duration);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(now);
                osc.stop(now + duration + 0.02);
            }

            function playSelectedPreviewSound() {
                var AudioCtx = window.AudioContext || window.webkitAudioContext;
                if (!AudioCtx) return;
                try {
                    if (!previewAudioCtx) {
                        previewAudioCtx = new AudioCtx();
                    }
                    if (previewAudioCtx.state === 'suspended') {
                        previewAudioCtx.resume();
                    }
                    var preset = (presetSelect && presetSelect.value) ? presetSelect.value : 'soft_chime';
                    if (preset === 'warm_bell') {
                        playPreviewTone(previewAudioCtx, 440.0, 440.0, 0.0, 0.55, 'sine', 0.07);
                        playPreviewTone(previewAudioCtx, 659.25, 659.25, 0.04, 0.50, 'sine', 0.035);
                    } else if (preset === 'gentle_marimba') {
                        playPreviewTone(previewAudioCtx, 392.0, 392.0, 0.0, 0.22, 'triangle', 0.07);
                        playPreviewTone(previewAudioCtx, 587.33, 587.33, 0.18, 0.30, 'sine', 0.06);
                    } else if (preset === 'calm_droplet') {
                        playPreviewTone(previewAudioCtx, 698.46, 523.25, 0.0, 0.32, 'sine', 0.065);
                        playPreviewTone(previewAudioCtx, 523.25, 523.25, 0.22, 0.28, 'sine', 0.04);
                    } else if (preset === 'classic_chime') {
                        playPreviewTone(previewAudioCtx, 587.33, 587.33, 0.0, 0.16, 'sine', 0.07);
                        playPreviewTone(previewAudioCtx, 880.0, 880.0, 0.15, 0.32, 'sine', 0.07);
                    } else {
                        playPreviewTone(previewAudioCtx, 523.25, 523.25, 0.0, 0.24, 'sine', 0.06);
                        playPreviewTone(previewAudioCtx, 659.25, 659.25, 0.14, 0.28, 'sine', 0.055);
                        playPreviewTone(previewAudioCtx, 783.99, 783.99, 0.28, 0.36, 'sine', 0.045);
                    }
                } catch (e) {}
            }

            if (testSoundBtn && presetSelect) {
                testSoundBtn.addEventListener('click', playSelectedPreviewSound);
            }

            // Full-screen Test Popup in wp-admin
            var testPopupButtons = document.querySelectorAll('.wpinact-open-test-popup');
            var activeTestOverlay = null;
            var activeTestBanner = null;
            var activeTestInterval = null;
            var TEST_RING_CIRCUMFERENCE = 326.73;

            function readFormString(key, fallback) {
                var lang = isIt ? 'it' : 'en';
                var el = document.querySelector('[name="wpinact_settings[strings_' + lang + '][' + key + ']"]');
                if (el && el.value && el.value.trim() !== '') {
                    return el.value;
                }
                return fallback || '';
            }

            function closeTestPopup() {
                if (activeTestInterval) {
                    clearInterval(activeTestInterval);
                    activeTestInterval = null;
                }
                if (activeTestOverlay && activeTestOverlay.parentNode) {
                    activeTestOverlay.parentNode.removeChild(activeTestOverlay);
                }
                if (activeTestBanner && activeTestBanner.parentNode) {
                    activeTestBanner.parentNode.removeChild(activeTestBanner);
                }
                activeTestOverlay = null;
                activeTestBanner = null;
                document.removeEventListener('keydown', onTestPopupKeydown);
            }

            function onTestPopupKeydown(e) {
                if (e.key === 'Escape') {
                    closeTestPopup();
                }
            }

            function openTestPopup() {
                closeTestPopup();

                var design = getCheckedVal('popup_design', 'classic_card');
                var mode = getCheckedVal('popup_color_mode', 'auto');
                if (mode === 'auto') {
                    mode = (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light';
                }
                var theme = mode === 'dark'
                    ? getCheckedVal('popup_dark_theme', 'dark_blue')
                    : getCheckedVal('popup_light_theme', 'classic_blue');
                var opacityPct = getBackdropOpacityValue();
                var isExpired = (previewState === 'loggedout');

                var overlay = document.createElement('div');
                overlay.id = 'wpinact-test-modal-overlay';
                overlay.className =
                    'wpinact-overlay wpinact-visible ' +
                    (isExpired ? 'wpinact-state-loggedout' : 'wpinact-state-warning') + ' ' +
                    'wpinact-design-' + design + ' ' +
                    'wpinact-mode-' + mode + ' ' +
                    'wpinact-theme-' + theme;
                overlay.setAttribute('role', 'dialog');
                overlay.setAttribute('aria-modal', design === 'bottom_bar' ? 'false' : 'true');
                applyBackdropOpacityToOverlay(overlay, opacityPct);

                overlay.innerHTML =
                    '<div class="wpinact-modal-box">' +
                        '<div class="wpinact-modal-header">' +
                            '<div class="wpinact-modal-icon">' + getPreviewIconSvg(design, isExpired) + '</div>' +
                            '<div class="wpinact-header-text">' +
                                '<h2 id="wpinact-test-title" class="wpinact-title"></h2>' +
                            '</div>' +
                        '</div>' +
                        '<div class="wpinact-modal-body">' +
                            '<p id="wpinact-test-message" class="wpinact-message"></p>' +
                            '<div class="wpinact-countdown-container">' +
                                '<span id="wpinact-test-countdown-label" class="wpinact-countdown-label"></span>' +
                                '<div class="wpinact-ring-wrapper" aria-hidden="true">' +
                                    '<svg class="wpinact-ring-svg" viewBox="0 0 120 120">' +
                                        '<circle class="wpinact-ring-bg" cx="60" cy="60" r="52"></circle>' +
                                        '<circle id="wpinact-test-ring-fg" class="wpinact-ring-fg" cx="60" cy="60" r="52"></circle>' +
                                    '</svg>' +
                                    '<div id="wpinact-test-ring-timer" class="wpinact-ring-timer">--:--</div>' +
                                '</div>' +
                                '<div class="wpinact-digital-blocks" aria-hidden="true">' +
                                    '<span id="wpinact-test-digit-min" class="wpinact-digit-cell">--</span>' +
                                    '<span class="wpinact-digit-sep">:</span>' +
                                    '<span id="wpinact-test-digit-sec" class="wpinact-digit-cell">--</span>' +
                                '</div>' +
                                '<div id="wpinact-test-timer" class="wpinact-timer-display">--:--</div>' +
                                '<div class="wpinact-progress-track">' +
                                    '<div id="wpinact-test-progress" class="wpinact-progress-fill"></div>' +
                                '</div>' +
                            '</div>' +
                        '</div>' +
                        '<div class="wpinact-modal-footer">' +
                            '<button type="button" id="wpinact-test-btn-secondary" class="wpinact-btn wpinact-btn-secondary"></button>' +
                            '<button type="button" id="wpinact-test-btn-primary" class="wpinact-btn wpinact-btn-primary"></button>' +
                        '</div>' +
                    '</div>';

                var banner = document.createElement('div');
                banner.className = 'wpinact-test-banner';
                var bannerText = document.createElement('span');
                bannerText.textContent = isIt
                    ? 'Popup di prova — nessuna disconnessione verrà eseguita'
                    : 'Test popup — no logout will be performed';
                var bannerClose = document.createElement('button');
                bannerClose.type = 'button';
                bannerClose.textContent = isIt ? 'Chiudi prova' : 'Close test';
                bannerClose.addEventListener('click', closeTestPopup);
                banner.appendChild(bannerText);
                banner.appendChild(bannerClose);

                document.body.appendChild(overlay);
                document.body.appendChild(banner);
                activeTestOverlay = overlay;
                activeTestBanner = banner;

                var titleEl = document.getElementById('wpinact-test-title');
                var msgEl = document.getElementById('wpinact-test-message');
                var labelEl = document.getElementById('wpinact-test-countdown-label');
                var secBtn = document.getElementById('wpinact-test-btn-secondary');
                var priBtn = document.getElementById('wpinact-test-btn-primary');

                if (isExpired) {
                    if (titleEl) titleEl.textContent = readFormString('loggedout_popup_title', previewStrings.loggedoutTitle);
                    if (msgEl) msgEl.textContent = readFormString('loggedout_notice', previewStrings.loggedoutMessage);
                    if (secBtn) secBtn.textContent = readFormString('btn_close_popup', previewStrings.btnClosePopup);
                    if (priBtn) priBtn.textContent = readFormString('btn_login_again', previewStrings.btnLoginAgain);
                } else {
                    if (titleEl) titleEl.textContent = readFormString('modal_title', previewStrings.warningTitle);
                    if (msgEl) msgEl.textContent = readFormString('modal_message', previewStrings.warningMessage);
                    if (labelEl) labelEl.textContent = readFormString('countdown_label', isIt ? 'Disconnessione automatica tra:' : 'Automatic logout in:');
                    if (secBtn) secBtn.textContent = readFormString('btn_logout_now', previewStrings.btnLogoutNow);
                    if (priBtn) priBtn.textContent = readFormString('btn_stay_login', previewStrings.btnStayLogin);

                    var tMin = timeoutInput ? parseInt(timeoutInput.value, 10) : 30;
                    var wMin = warningInput ? parseInt(warningInput.value, 10) : 15;
                    var totalSec = (!isNaN(tMin) && !isNaN(wMin) && wMin > 0 && tMin > wMin) ? (tMin - wMin) * 60 : 300;
                    var remaining = totalSec;

                    var timerEl = document.getElementById('wpinact-test-timer');
                    var ringTimerEl = document.getElementById('wpinact-test-ring-timer');
                    var ringFgEl = document.getElementById('wpinact-test-ring-fg');
                    var digitMinEl = document.getElementById('wpinact-test-digit-min');
                    var digitSecEl = document.getElementById('wpinact-test-digit-sec');
                    var progEl = document.getElementById('wpinact-test-progress');

                    function renderTestCountdown() {
                        var mins = Math.floor(remaining / 60);
                        var secs = remaining % 60;
                        var mStr = (mins < 10 ? '0' : '') + mins;
                        var sStr = (secs < 10 ? '0' : '') + secs;
                        var fmt = mStr + ':' + sStr;
                        if (timerEl) timerEl.textContent = fmt;
                        if (ringTimerEl) ringTimerEl.textContent = fmt;
                        if (digitMinEl) digitMinEl.textContent = mStr;
                        if (digitSecEl) digitSecEl.textContent = sStr;
                        var ratio = totalSec > 0 ? Math.max(0, Math.min(1, remaining / totalSec)) : 0;
                        if (progEl) progEl.style.width = (ratio * 100) + '%';
                        if (ringFgEl) ringFgEl.style.strokeDashoffset = String(TEST_RING_CIRCUMFERENCE * (1 - ratio));
                    }

                    renderTestCountdown();
                    activeTestInterval = setInterval(function() {
                        remaining = remaining > 0 ? remaining - 1 : totalSec;
                        renderTestCountdown();
                    }, 1000);

                    var audioChk = document.getElementById('enable_audio_alert');
                    if (audioChk && audioChk.checked) {
                        playSelectedPreviewSound();
                    }
                }

                if (secBtn) secBtn.addEventListener('click', closeTestPopup);
                if (priBtn) priBtn.addEventListener('click', closeTestPopup);
                overlay.addEventListener('click', function(e) {
                    if (e.target === overlay) {
                        closeTestPopup();
                    }
                });
                document.addEventListener('keydown', onTestPopupKeydown);
            }

            testPopupButtons.forEach(function(btn) {
                btn.addEventListener('click', openTestPopup);
            });

            var logFilter = document.getElementById('wpinact-log-filter');
            if (logFilter) {
                logFilter.addEventListener('change', function() {
                    var val = logFilter.value;
                    var rows = document.querySelectorAll('#wpinact-log-table tbody tr');
                    rows.forEach(function(row) {
                        var evt = row.getAttribute('data-event') || '';
                        var show = (val === 'all') ||
                            (val === 'logouts' && (evt === 'logout_auto' || evt === 'logout_closed_tab' || evt === 'logout_manual')) ||
                            (evt === val);
                        row.style.display = show ? '' : 'none';
                    });
                });
            }

            var clearArmBtn = document.getElementById('wpinact-clear-log-arm');
            var clearConfirmBtn = document.getElementById('wpinact-clear-log-confirm');
            var clearCancelBtn = document.getElementById('wpinact-clear-log-cancel');
            if (clearArmBtn && clearConfirmBtn && clearCancelBtn) {
                clearArmBtn.addEventListener('click', function() {
                    clearArmBtn.style.display = 'none';
                    clearConfirmBtn.style.display = 'inline-block';
                    clearCancelBtn.style.display = 'inline-block';
                });
                clearCancelBtn.addEventListener('click', function() {
                    clearConfirmBtn.style.display = 'none';
                    clearCancelBtn.style.display = 'none';
                    clearArmBtn.style.display = 'inline-block';
                });
            }
        })();
        </script>
        <?php
    }
}
