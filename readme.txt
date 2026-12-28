=== WP Inactivity Logout Pro ===
Contributors: PeopleInside
Tags: logout, inactivity, security, session, closed tab, inactivity logout, auto logout
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.1.7
License: MIT License
License URI: https://github.com/PeopleInside/wp-inactivity-logout-pro/blob/main/LICENSE
Plugin URI: https://github.com/PeopleInside/wp-inactivity-logout-pro
Author URI: https://github.com/PeopleInside

Automatic inactivity logout with server-side closed-tab protection, customizable countdown warning popup, and full bilingual support (IT/EN).

== Description ==

WP Inactivity Logout Pro protects WordPress user sessions across all roles (administrators, editors, customers, and subscribers).

Unlike traditional plugins that only work via JavaScript while the browser tab is open, WP Inactivity Logout Pro introduces a **dual security barrier**:

1. **Client-Side Engine**: Continuously monitors user activity (mouse, keyboard, touch, scroll) without displaying a popup while the user is active. If the user becomes truly inactive, it displays a countdown popup synchronized across all open tabs via BroadcastChannel and localStorage.
2. **Server-Side Closed-Tab Guard**: Records the last active timestamp. If a user closes the browser or tab and returns after the allowed time (e.g., 30 minutes), the session is immediately destroyed server-side on `init` using the native `wp_logout()` API, avoiding 500 errors or redirect loops.

== Key Features ==

* **Continuous Activity Detection**: No premature popups while the user is interacting with the page.
* **Customizable Warning & Countdown**: Set the logout time (e.g., 30 min) and the countdown warning (e.g., after 15 min).
* **8 Popup & Banner Designs + Light/Dark Palettes**: Choose from 8 distinct modal and non-blocking bottom-bar layouts with custom icons, timer styles (circular ring, digital blocks, split hero), backdrop blur levels, and Light/Dark themes (Auto OS mode by default, including Dark Blue and Dark Orange).
* **Return to Previous Page on Re-Login**: Automatically restores the exact screen where the user was located when logged out after signing back in.
* **Optional Popup-Only Logout (No Redirect)**: Optional mode (disabled by default) to notify users of session expiration via popup without redirecting away from the current page.
* **Disable with 0**: Set warning minutes to 0 to completely disable the popup and perform a direct logout.
* **Validity Check**: The warning value cannot be greater than or equal to the total logout time.
* **Activity & Logout Log Tab**: Administrator-only log (`manage_options`) tracking automatic, closed-tab, and manual logouts plus postponed sessions with the involved user, event filter, and configurable max rows (10–500, default 200).
* **Closed-Tab Protection**: Total security if the user closes the window and leaves the PC unattended.
* **Fluid Tab Navigation**: 100% working admin tabs with integrated native JavaScript.
* **Automatic Bilingual**: If WordPress is in English, the plugin and messages are in English; if in Italian, they are in Italian.
* **PHP 8.3+ / 8.5 Ready**: requires PHP 8.3 or newer, compatible with PHP 8.3, 8.4 and 8.5.
* **Security Hardened**: Cryptographic nonces, strict sanitization, `manage_options` permission checks, per-session inactivity tracking, and secure native logout via `wp_logout()`.
* **Automatic Updates**: Receive updates directly from your WordPress dashboard when a new release is published on GitHub.

== Installation ==

1. Download the `wp-inactivity-logout-pro.zip` file from the Releases section on GitHub.
2. In your WordPress admin panel, go to **Plugins > Add New > Upload Plugin**.
3. Select the zip file and click **Install Now**, then **Activate**.
4. Go to **Settings > Inactivity Logout** to configure timeout and messages.

== Disclaimer ==

This software is provided "AS IS", without any warranty. While it has been tested and reasonable efforts are made to ensure security and reliability, no guarantees are provided. As an open project, anyone may contribute or report issues, but this does not imply endorsement or liability from the maintainers.

You use this software entirely at your own risk. The authors and contributors are not liable for any damages, data loss, or unexpected behavior resulting from its use, modification, or distribution. Always review and test the code independently before deploying it in critical or production environments.

== Privacy ==

The activity log (optional) stores date/time, event, username, role, page URL and, depending on your settings, an anonymized/full/no IP address. Rows are deleted automatically after the configured retention (default 30 days). The plugin registers WordPress personal-data export/erase tools and a Privacy Policy suggestion, and removes its data on uninstall (configurable).

== Changelog ==

= 1.1.7 =
* New: Audio alert loop is now enabled by default with a configurable minimum interval of 5 minutes (at least 5 minutes must pass between alert cycles).
* New: Reduced default modal backdrop opacity to 35% with lighter blur so underlying page content remains visible, plus a new Backdrop Transparency/Opacity slider (0%–90%) in Settings.
* New: Added "Test Popup" buttons in Settings to open a full-screen preview popup using live unsaved settings (design, colors, backdrop opacity, texts, countdown, and sound).

= 1.1.6 =
* Change: minimum required PHP version is now 8.3. Tested up to WordPress 7.2.
* Security: the last-activity timestamp is now stored per login session (inside the native session token) instead of per user, so each device expires independently and an active device can no longer keep another (or a stolen) session alive.
* Security: only real page navigations refresh the server-side timer; AJAX/REST polling from other plugins no longer keeps an idle session alive (filter `wpinact_request_counts_as_activity`).
* Security: activity-log anti-flooding (rate limit per user/event) and the "Stay logged in" log entry is limited to targeted roles.
* Security: updater hardened - `Update URI` header, download URLs pinned to this repository, optional SHA-256 verification when GitHub publishes the asset digest, site URL no longer sent in the User-Agent, filesystem override limited to cron/WP-CLI.
* New: log privacy settings - retention in days with daily automatic purge, IP anonymized/full/none (applied to existing rows too), IP source (REMOTE_ADDR / Cloudflare / X-Forwarded-For), strip URL query strings.
* New: WordPress Privacy tools integration (policy text, personal data export and erase) and `uninstall.php` cleanup (optional).
* New: conflict detector - warns administrators when other plugins/code manage logout-on-idle, sessions, or the login cookie lifetime (`auth_cookie_expiration`, `session_token_manager`).
* Fix: logout reason is now shown also with "Home page" and "Custom URL" redirects (popup on the destination page, `wpinact_status` added to custom URLs).
* Fix: manual "Log Out Now" no longer shows the "logged out due to inactivity" message.
* Fix: custom popup texts with apostrophes or `&` were displayed double-escaped.
* Fix: "Log In Again" always opens the WordPress login screen (it ignored custom external URLs).
* Fix: the countdown now syncs the server before showing the warning (avoids early server-side expiry with very short timeouts).
* Fix: already logged-out tabs get a clean response to the logout request; `customer` role added to the default targeted roles for new installs.

= 1.1.5 =
* Fix: The browser tab title now always returns to the original page title after choosing "Stay logged in" (and in every other case that closes the warning popup, including activity from other tabs or frames), instead of staying stuck on the expiry alert.

= 1.1.4 =
* New: Added 8 distinct popup & banner designs (Classic Card, Modern Banner, Minimal Clean, Radial Neon Ring, Split Hero Panel, Digital Split Blocks, Floating Glass, and non-blocking Bottom Bar) with distinct icons, timer displays, and backdrop blur levels, plus live interactive preview.
* New: Set Auto (System/OS) as the default color mode, with Light Mode (White Template, 5 palettes) and Dark Mode (5 palettes including Dark Blue and Dark Orange).
* New: Added cyclic audio alert loop option (N chimes followed by N silent beats continuously until dismissed).
* New: Added support for flashing the outer browser tab title in same-origin iframe environments (such as WordPress Playground), pulsing visual attention indicator, and optional Desktop Browser Notifications.
* New: Automatically preserves the user's current page (`redirect_to`) so logging back in from the session-expired screen returns them directly to where they left off.
* New: Added optional "Popup-only logout without redirect" setting (disabled by default) with an explicit security warning that restricted pages may remain visible in the browser until refreshed.
* New: Added an administrator-only Activity Log tab (`manage_options`) recording automatic, closed-tab, and manual logouts plus postponed sessions ("Stay Logged In"), with event filtering, clear-log action, and configurable row limit (default 200, up to 500).
* Fix: Kept the site's original favicon unchanged when flashing the browser tab title alert.
* Tested up to WordPress 7.2.

= 1.1.3 =
* Fix: Removed the `auth_cookie_expiration` override that caused active users in wp-admin to be logged out by WordPress core (`wp-auth-check`) 30 minutes after login.
* Fix: Added automatic throttled server keepalive during real client activity and excluded passive WordPress Heartbeat pings from resetting server-side inactivity.
* Fix: Pre-unlocked browser AudioContext on user gesture so warning sounds play reliably, and fixed countdown deadline alignment across background/throttled tabs.
* New: Configurable audio repeat count (default 3 times) and 5 built-in gentle local chime presets with a live preview button in Settings.
* New: Browser tab title flashing with live countdown and dynamic warning favicon badge during the inactivity modal.
* Tested up to WordPress 7.2.

= 1.1.2 =
* Self-update improvement

= 1.1.1 =
* Self-update improvement

= 1.0.9 =
* Fix: the GitHub package host allowlist now includes the release CDN host, which could silently block the download of the update package.
* Change: GitHub release cache reduced from 12 to 2 hours, so new releases are detected sooner.
* Tested up to WordPress 7.1.4.

= 1.0.8 =
* Fix: Added full compatibility with User Switching plugin (`switch_to_user` and `switch_back_user` hooks), preventing unintended logouts when switching between user accounts while preserving strict inactivity security.

= 1.0.7 =
* Fix: Resolved settings validation bug where changing total timeout and warning popup was blocked by previous saved values instead of live UI inputs.
* Fix: Dynamic real-time calculation ensuring warning popup is at least 1 minute less than total inactivity timeout (minimum 1 minute or 0 to disable).
* Tested up to WordPress 7.1.3.

= 1.0.6 =
* Changing readme from Italian to English.

= 1.0.5 =
* Improved README with GitHub style and repository links.
* Integrated automatic update system via GitHub Releases.
* Added GitHub Actions workflow for automatic versioned ZIP generation on every new tag.
* Corrected license to MIT License in all headers.

= 1.0.4 =
* Initial public release with server-side and client-side protection.
