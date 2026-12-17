=== WP Inactivity Logout Pro ===
Contributors: PeopleInside
Tags: logout, inactivity, security, session, closed tab, inactivity logout, auto logout
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.1.3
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
* **Disable with 0**: Set warning minutes to 0 to completely disable the popup and perform a direct logout.
* **Validity Check**: The warning value cannot be greater than or equal to the total logout time.
* **Closed-Tab Protection**: Total security if the user closes the window and leaves the PC unattended.
* **Fluid Tab Navigation**: 100% working admin tabs with integrated native JavaScript.
* **Automatic Bilingual**: If WordPress is in English, the plugin and messages are in English; if in Italian, they are in Italian.
* **PHP 8.5 Ready**: 100% compatible with PHP 8.0, 8.1, 8.2, 8.3, 8.4, and 8.5.
* **Zero Vulnerabilities**: Cryptographic nonces, strict sanitization, `manage_options` permission checks, and secure native logout via `wp_logout()`.
* **Automatic Updates**: Receive updates directly from your WordPress dashboard when a new release is published on GitHub.

== Installation ==

1. Download the `wp-inactivity-logout-pro.zip` file from the Releases section on GitHub.
2. In your WordPress admin panel, go to **Plugins > Add New > Upload Plugin**.
3. Select the zip file and click **Install Now**, then **Activate**.
4. Go to **Settings > Inactivity Logout** to configure timeout and messages.

== Disclaimer ==

This software is provided "AS IS", without any warranty. While it has been tested and reasonable efforts are made to ensure security and reliability, no guarantees are provided. As an open project, anyone may contribute or report issues, but this does not imply endorsement or liability from the maintainers.

You use this software entirely at your own risk. The authors and contributors are not liable for any damages, data loss, or unexpected behavior resulting from its use, modification, or distribution. Always review and test the code independently before deploying it in critical or production environments.

== Changelog ==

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
