# WP Inactivity Logout Pro

[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://github.com/PeopleInside/wp-inactivity-logout-pro/blob/main/LICENSE)
[![WordPress](https://img.shields.io/badge/WordPress-Tested%20up%20to%207.2-21759b.svg)](https://wordpress.org/)
[![PHP Version](https://img.shields.io/badge/PHP-8.3%2B-8892bf.svg)](http://php.net/)
[![GitHub Stars](https://img.shields.io/github/stars/PeopleInside/wp-inactivity-logout-pro.svg?style=social&label=Star)](https://github.com/PeopleInside/wp-inactivity-logout-pro/stargazers)

Automatic inactivity logout with server-side closed-tab protection, customizable countdown warning popup, and full bilingual support (IT/EN).

## 🛡️ Description

WP Inactivity Logout Pro protects WordPress user sessions across all roles (administrators, editors, customers, and subscribers).

Unlike traditional plugins that only work via JavaScript while the browser tab is open, WP Inactivity Logout Pro introduces a **dual security barrier**:

1. **Client-Side Engine**: Continuously monitors user activity (mouse, keyboard, touch, scroll) without displaying a popup while the user is active, syncing activity to the server via throttled keepalive requests. If the user becomes truly inactive, it displays a countdown popup synchronized across all open tabs via `BroadcastChannel` and `localStorage`, complete with a customizable local audio chime and flashing tab title alert.
2. **Server-Side Closed-Tab Guard**: Records the last active timestamp. If a user closes the browser or tab and returns after the allowed time (e.g., 30 minutes), the session is immediately destroyed server-side on `init` using the native `wp_logout()` API, avoiding 500 errors or redirect loops.

## ✨ Key Features

- **Continuous Activity Detection**: No premature popups or WordPress `wp-auth-check` session-expired prompts while the user is actively working.
- **Customizable Warning & Countdown**: Set the logout time (e.g., 30 min) and the countdown warning (e.g., after 15 min).
- **8 Popup & Banner Designs + Auto Dark Mode & Backdrop Transparency**: Pick from 8 distinct popup and non-blocking bottom-bar layouts (with distinct icons, circular/digital timers, and softer backdrop blur), defaulting to Auto OS Light/Dark mode with customizable White Template and Dark Mode palettes, adjustable backdrop opacity (default 35%, 0%–90%), and a full-screen **Test Popup** button in Settings.
- **Return to Previous Page on Re-Login**: Automatically redirects users back to the exact screen they were on after signing back in from the session-expired screen.
- **Optional Popup-Only Logout (No Redirect)**: Optional setting (disabled by default) to display a logged-out popup without redirecting away from the page.
- **Local Gentle Audio Alerts & 5-Minute Loop Mode**: Choose from 5 built-in non-stressful local sound presets, preview them in Settings, configure repeat count (default: 3 times), and repeat in loop every 5–60 minutes (enabled by default, enforcing a minimum 5-minute pause between cycles).
- **Tab Title & Desktop Alerts**: Flashes the browser tab title (including same-origin iframe environments like WordPress Playground) without altering the site favicon, with optional Desktop Browser Notifications.
- **Disable with 0**: Set warning minutes to 0 to completely disable the popup and perform a direct logout.
- **Validity Check**: The warning value cannot be greater than or equal to the total logout time.
- **Activity & Logout Log Tab**: Administrator-only (`manage_options`) history tracking automatic, closed-tab, and manual logouts plus postponed sessions ("Stay Logged In") with user details, filtering, and configurable row retention (10–500, default 200).
- **Closed-Tab Protection**: Total security if the user closes the window and leaves the PC unattended.
- **Fluid Tab Navigation**: 100% working admin tabs with integrated native JavaScript.
- **Automatic Bilingual**: If WordPress is in English, the plugin and messages are in English; if in Italian, they are in Italian.
- **PHP 8.3+ / 8.5 Ready**: requires PHP 8.3 or newer, compatible with PHP 8.3, 8.4 and 8.5.
- **Security Hardened**: Cryptographic nonces, strict sanitization, `manage_options` permission checks, per-session inactivity tracking, and secure native logout via `wp_logout()`.
- **Privacy Controls**: log retention with automatic purge, IP anonymization, WordPress export/erase personal data tools, clean uninstall.
- **Conflict Detection**: warns when other plugins/code manage idle logout, sessions or the login cookie lifetime.
- **Automatic Updates**: The plugin automatically checks for new releases on GitHub and allows you to update directly from your WordPress dashboard.

## 📦 Installation

1. Download the latest `wp-inactivity-logout-pro.zip` file from the Releases section.
2. In your WordPress admin panel, go to **Plugins > Add New > Upload Plugin**.
3. Select the zip file and click **Install Now**, then **Activate**.
4. Go to **Settings > Inactivity Logout** to configure timeout and messages.

## 🔄 Automatic Updates

This plugin integrates with GitHub for automatic updates. When a new tag (release) is published in this repository, a GitHub Action automatically generates the versioned ZIP file. Users with the plugin installed will receive the update notification directly in their WordPress dashboard, leveraging the native WordPress cron system.

## ⚠️ Disclaimer

This software is provided **"AS IS"**, without any warranty. While it has been tested and reasonable efforts are made to ensure security and reliability, no guarantees are provided. As an open project, anyone may contribute or report issues, but this does not imply endorsement or liability from the maintainers.

**You use this software entirely at your own risk.** The authors and contributors are not liable for any damages, data loss, or unexpected behavior resulting from its use, modification, or distribution. Always review and test the code independently before deploying it in critical or production environments.

## 📜 License

This project is distributed under the MIT License. See the [LICENSE](LICENSE) file for details.
