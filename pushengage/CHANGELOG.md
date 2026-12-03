# Changelog

All notable changes to the PushEngage plugin will be documented in this file.

### 4.3.2
* NEW: WhatsApp cart reminders are now opt-in — shoppers choose at checkout (classic checkout, and block checkout on WooCommerce 8.9 or later), and you decide whether the box starts ticked. Daily per-number limits protect your WhatsApp sender from abuse.
* Improved: Security hardening across the plugin — your PushEngage API key now stays on the server, previews and links are sanitized, and post permissions are checked before a push is saved or sent. We recommend updating.
* Improved: Disconnecting the plugin revokes its API key from WordPress itself, so the key is not left active on PushEngage.
* Improved: Debug logs are kept in a private folder, phone numbers in them are masked, and they are removed when the plugin is uninstalled.
* Fix: Dashboard requests keep working on sites using plain permalinks and in tabs left open overnight.

### 4.3.1
* Improved: Clearer, more polished wording across the dashboard, onboarding and plan messages.
* Fix: A temporary sign-in error no longer looks like a revoked API key, and Reconnect keeps a working key connected.
* New: LedgerPort joins our recommended plugins, to sync WooCommerce orders to QuickBooks Online.

### 4.3.0
* NEW: Segments and Audience Groups on the Free plan, within your plan's limit, and you can target them from the composer, post editor and Gutenberg panel.
* NEW: API Keys page in Settings to view and revoke connected keys, plus an admin notice with one-click Reconnect when your API key stops working.
* Improved: Your site no longer disconnects itself on a temporary error, and the dashboard skips requests it knows will fail.
* Fix: Resolved issues with WooCommerce checkout, the duplicate chat widget prompt, usage metrics and onboarding segment setup.

### 4.2.11
* Improved: Abilities API fixes and improvements — AI assistants can now save notification drafts, target saved audience groups or segments when sending, and get clearer, more accurate error messages.
* Improved: Minor bug fixes and enhancements.

### 4.2.10
* Fix: Tools page — the Abilities detail drawer no longer extends past the screen edge on mobile.
* Improved: Documented the official PushEngage MCP server for Claude, Cursor, ChatGPT, and other MCP-compatible AI assistants.
* Improved: Refreshed customer count copy on the dashboard onboarding prompt and the About page.

### 4.2.9
* NEW: Tools page — explore PushEngage's AI toolkit (WordPress Abilities, MCP, Skills, and the Chrome extension) with live status detection for the Abilities API and MCP Adapter plugin.
* NEW: Dashboard Strategies card now highlights your site's AI readiness — set up the MCP Adapter in a click, or open live usage details once agents are connected.
* Improved: PushEngage abilities now declare the unified `public` exposure flag introduced in WordPress 7.1 and are grouped by domain for AI clients.
* Improved: Tested up to WordPress 7.1.

### 4.2.8
* NEW: Workflows — Manage your automation workflows directly in WordPress with powerful analytics, revenue tracking, and one-click campaign management.
* Improved: Reorganized the PushEngage admin menu for faster navigation across Push Broadcasts, Drip, Triggers, and the new Workflows screen.

### 4.2.7

* Improved: Web SDK script URL now includes the plugin version as a query parameter for reliable cache-busting after updates.

### 4.2.6

* Improved: Strict origin validation on the onboarding account-connection handler.
* Improved: Customer-supplied WhatsApp checkout fields are no longer shortcode-evaluated.
* Improved: Hardened SSL detection and outbound URL validation against spoofed headers and malformed URLs.
* Improved: Stored WhatsApp access tokens now use authenticated AES-256-GCM encryption; existing tokens migrate automatically on the next save.
* Improved: WhatsApp Cloud API credentials are sent via the Authorization header instead of the request URL.
* Improved: Added capability checks, input allowlists, and tabnabbing protections across admin screens.
* Changed: Minimum required PHP version is now 7.4.

### 4.2.5

* NEW: Role-based post-editor access — non-admin users in selected roles can now use the PushEngage metabox.
* NEW: Audience filter — date-based operators for attribute predicates for parity with App Dashboard.
* Fix: Auto-push notifications now respect the dashboard's "Default Expiry for Notifications" setting.
* Improved: Typo and grammar fixes across plugin source strings.
* Improved: Hardened overall plugin security and reliability.

### 4.2.4

* Fix: Optimized response structure for paginated results in Abilities API endpoints.
* Improved: Strengthened overall plugin security and reliability.

### 4.2.3

* Fix: Optimized the Abilities API integration so AI assistant and MCP responses follow the output schema.
* Fix: Auto-push allowed post types duplicate results in response.
* Improved: Strengthened overall plugin security and reliability.
* Tested up to WordPress 7.0.

### 4.2.2

* NEW: WordPress Abilities API support — PushEngage now registers 25 abilities for AI assistants and MCP servers, covering plugin info, push notifications, segments, audience groups, analytics, auto-push settings, WooCommerce push automation campaigns, WhatsApp status, and debug logs.
* NEW: Verified compatibility with WordPress 7.0 and the new abilities framework.
* Improved: iOS web push notification reliability for subscribers on Safari 16.4+ and iPadOS 16.4+.
* Improved: Browser notification delivery optimization across Chrome, Firefox, Safari, and Edge.
* Improved: Click-to-chat button targeting in the multichannel chat widget — show or hide on specific pages, posts, or device types.
* Improved: Cart abandonment recovery reliability for high-volume WooCommerce stores.

### 4.2.1

* Added a new Chat Widget Analytics feature for tracking widget and Channel Interactions.
* Enhancements in PushEngage WP Admin screens for better visibility and usability.
* Minor bug fixes and performance improvements.

### 4.2.0

* Added a multichannel Chat widget enabling users to start conversations across multiple platforms.
* Added filter for WooCommerce Order Push Notification dynamic replacement variables.
* Minor bug fixes and performance improvements.

### 4.1.6

* Added new attributes and subscriber fields UI.
* Added support for using shortcodes in WhatsApp templates.
* Minor bug fixes and improvements.

### 4.1.5

* Added WooCommerce Automation page, new UI for consistency in managing WooCommerce Integrations.
* Added a new tags filter for push broadcast notifications list.
* Added a Separator in the PushEngage admin menu to categorize admin screens and settings.
* Minor bug fixes and performance improvements.

### 4.1.4.1

* Minor bug fixes and improvements.

### 4.1.4

* Added a feature that gives the option to use AI-based text generation for notification title and message.
* Minor bug fixes and improvements added to enhance performance.

### 4.1.3

* Improved onboarding process.
* Improved WooCommerce order notification process.

### 4.1.2

* Added WhatsApp Notification support for WooCommerce.
* Improved onboarding flow

### 4.1.1.1

* Added Onboarding wizard progress tracker in Dashboard.
* Updated the Dashboard Page to highlight WooCommerce Integration features.
* Minor bug fixes and improvements.

### 4.1.1

* Added Enhancements for the onboarding wizard to save onboarding progress.
* Updated WooCommerce order updates to make it compatible with legacy order table.

### 4.1.0

* Added new onboarding wizard for new sites that enhances PushEngage setup experience.
* Added WooCommerce Integration to send order updates Push Notifications.
* Enabled Goal tracking feature for free plan users.
* Added Goal tracking support for WooCommerce order update Push Notifications.
* Added Auto push setting in pre-publish checklist of products.

### 4.0.12

* Updated PushEngage Dashboard screen layout when site is not connected.
* Added conditional load for performance optimization.
* Updated use of PushEngage version constant for admin scripts.

### 4.0.11

* Updated PushEngage WP Admin menu position for better access.
* Updated Integration submenu to enhance WooCommerce Integration.
* Fixed minor UI bugs in the PushEngage Settings Page.

### 4.0.10

* Added PushEngage settings in pre-publish checklist.
* Improved onboarding flow.
* Masked the API key on the settings page.
* Fixed an issue where notifications for scheduled posts were not sent when published by third-party plugins.
* Fixed Integrations menu item active state style.

### 4.0.9

* Added new "Trigger" menu to create and manage Triggered Campaigns from plugin.
* Added integration for WooCommerce cart and browse abandonment campaigns.
* Added trigger notifications template for cart and browse abandonment triggers.
* Added support for WooCommerce product categories in audience segments selection.
* Added video library link and video docs links in plugin.
* Optimized data for WPCode integration snippets in PushEngage plugin.

### 4.0.8.1

* Resolved JSON encoding error in multi-byte string processing for enhanced reliability.
* Improved error handling for service-worker registration to ensure seamless functionality.
* Added detailed error messages for troubleshooting in the case of notification sending failure.

### 4.0.8

* Added the option to install the WPCode plugin via PushEngage plugin dashboard.
* Implemented configurable options to trigger browse and cart abandonment campaigns for WooCommerce and EDD through WPCode plugin.
* Added a setting to show/hide PushEngage overview widget in WP Dashboard.
* Updated PushEngage Admin menu label from "Campaigns" to "Push Broadcasts".

### 4.0.7.1

* Removed the PushEngage subscription popup modal from WordPress admin pages.

### 4.0.7

* Added subscription management widget.
* Improved popup modals and widgets preview.
* Improved plugin review notice flow.
* Updated PushEngage sdk init script.

### 4.0.6

* Added Push Broadcast templates.
* Added handling for empty UTM parameters on post editor screen.
* Added checks to prevent double notification sending in the Gutenberg post editor screen.
* Improved default service worker implementation and flow to fix the issue.
* Fixed special character encoding issue in the notification title and message on post editor screen.
* Fixed empty notification message issue on post editor screen.

### 4.0.5.1

* Fixed performance issue in Post Editor.
* Fixed notification preview style conflict.

### 4.0.5

* Added support for selecting post types for auto push campaigns.
* Added support for custom UTM parameters on the Post Editor screen.
* Added Windows 11 notification preview.
* Added support to test sending notifications on the Post Editor screen.
* Added iOS web notification preview.
* Added notification preview on the Post editor screen.
* Added PushEngage menu in the WordPress admin bar.
* Added PushEngage overview widget to display stats and recent notifications on the WordPress Dashboard.
* Added notice and alert message to collect plugin reviews.
* Added a quick link menu widget inside the PushEngage plugin page.
* Added an email verification warning message in the onboarding flow.
* Added Plan label tag for pro features.
* Added admin notice and alert message to display service worker access permission issues.
* Improved Windows 10 notification preview.
* Improved macOS Chrome notification preview.
* Improved iOS web notification preview.
* Improved PushEngage metabox interface on the Post Editor screen.
* Fixed missing error code in the onboarding error message.
* Changed the default notification title from blog title to post title for auto push campaigns.
* Changed the action button URL to be optional on the Post Editor screen.
* Removed Windows 8 notification preview.

### 4.0.4.1

* Disable quick install option in all popup modals for https site.

### 4.0.4

* Fix the issue of the PushEngage error modal appearing on the Post Editor screen.

### 4.0.3

* Improved onboarding flow with new enhancements.
* Introduced a suggestion for cleaning up inactive subscribers.
* Disabled push notification sending in the post editor if notification limit exceeds the free plan limit.
* Updated the user interface in the campaigns, audience, and analytics sections to handle cases when no data is found.
* Corrected a spelling mistake in certain places.
* Resolved the issue of low tooltip contrast on all pages.
* Removed the countdown timer from the upgrade offer alert.
* Included a support document for Safari settings on the page.
* Enhanced responsiveness of CTA buttons for different screen sizes.
* Added description and help link to popup modals and widgets screen.
* Updated texts and documentation links in all upgrade modals and alerts.
* Blurred quick stats if the site is not properly configured in the dashboard.

### 4.0.2

* Fixed: Spacing conflict in the classic editor.
* Fixed: Allowed pasting longer notification title and message in the post editor.
* Fixed: Resolved PHP warning when the allow_url_fopen directive is disabled.
* Fixed: Corrected CTR calculation for the smart A/B notification.

### 4.0.1

* Resolved an issue regarding PushEngage section in post editor appears to hide other sections.

### 4.0.0

* Added setup wizard process for plugin.
* Enhanced push notification creation flow.
* Autoresponder campaign functionality added.
* Added Analytics for the subscriber, notification, and opt-in data.
* Segment and audience group management tools.
* Improved auto segmentation using WordPress categories.
* Advanced push notification options on the post editor.
* Default and advanced setting management.
* Support for popup modals, widgets, and targeting rules.

### 3.2.3

* Fixed DOING_CRON variable fatal error in PHP version 8.0.

### 3.2.2

* Fixed wp-cli fatal errors in PHP version 8.0.
* Fixed development mode warnings and notices.
* Removed welcome notification UI.

### 3.2.1

* Plugin tested up to wordpress version 5.8.

### 3.2.0

* Added category segmentation feature.

### 3.1.1

* Plugin tested up to wordpress version 5.7.

### 3.1.0

* No longer to add manually service worker for HTTPS website.
* No longer to whitelist manually pushengage script in the WP Rocket.

### 3.0.1

* Stability and performance improvements.

### 3.0.0

* Added url auto segmentation feature.

### 2.0.5

* Fixed some backward compatibility issue.

### 2.0.4

* Fixed script namespace conflict issue.

### 2.0.3

* Fixed big image blur issue.

### 2.0.2

* Fixed scheduled post issue and multiple send issue.

### 2.0

* Security & Performance Fixes.

### 1.5.8

* Improved PushEngage WordPress plugin performance and now, accepting timezone in ISO format.

### 1.5.7

* Updated Readme.txt and user experience of plugin page.

### 1.5.6

* Removed FCM Settings tab. PushEngage now use VAPID for web Push Notifications.

### 1.5.5

* Fixed auto push in edit post page. Now if the page is edited and auto push is enabled, automatically web push notification will be sent to subscribers.

### 1.5.4

* Support PushEngage Notification for all wordpress post types. Now the web push notification will be sent to subscribers, when-ever user publishes any post types.

### 1.5.3

* Support for wordpress 5.0 and 5.0.1. PushEngage web push notification is made adapatable to the new changes from wordpress to improve the customer experience.

### 1.5.2

* Improved performance and fixed UI issues in subscription popup page. The page loading speed has been improved.

### 1.5.1

* Fixed subscripton dailog box issues to improve the subscribers experience and hence the improved subscription rate.

### 1.5.0

* Increased plugin performance. Handled PHP notices and warnings. Support for notification big image. Support for disables subscription popup option on load.

### 1.4.9

* Optimized the plugin and changes for new wordpress version to improve the customer user experience.

### 1.4.8

* Incorporated update site information in general settings tab.

### 1.4.7

* Remove single step optin from http site. Now single step optin is supported only for https sites.

### 1.4.6

* Plugin tested up to WordPress version 4.1.8 to improve the user experience with PushEngage web push notifications.

### 1.4.5

* Incorporated large safari popup with segments, large safari popup and quick install option in subsciption dialogbox tab.

### 1.4.4

* Fixed issues in general settings.

### 1.4.3

* Fixed issues with subscription dailogbox.

### 1.4.2

* Fixed notification title issue while sending post notification.

### 1.4.1

* Fixed slow page loading issue.

### 1.4.0

* Fixed wordpress compatibility issues.

### 1.3.9

* Fixed issue in scheduled notification with segments.

### 1.3.8

* Fixed auto push functionality in general settings section.

### 1.3.7

* Updated new plugin design and functionality.

### 1.3.6

* Improved page speed and API response.

### 1.3.5

* Updated plug-in description and tags

### 1.3.4

* UTM parameter settings are incorporated in general settings.

### 1.3.3

* Fixed special characters issue while sending the notification.

### 1.3.2

* Support for wordpress version 4.7

### 1.3.1

* Fixed issue while posting printing an array.

### 1.3.0

* Require interaction of a notification option is now available in general settings.

### 1.2.9

* Updated require interaction functionality while creating notification.

### 1.2.8

* Fixed display send notification checkbox issue in scheduled notification section.

### 1.2.7

* Fixed issue in save draft checkbox display issue.

### 1.2.6

* Updated dashboard page user interface.

### 1.2.5

* HTTPS installation issues fixed.

### 1.2.4

* Fixed notification issue while saving the post as draft.

### 1.2.3

* Fixed notification issue in New Post section.

### 1.2.2

* Resolved HTTPS issue and fixed minor issues.

### 1.2.1

* Fixed CSS issue. Incorporated advanced options for new notification section(Segments, Scheduled, User Interarction and Expiry)

### 1.2

* This version upgrades the dashboard with several new features.  Also, fixed a CSS Bug. Recommend to upgrade immediately.

### 1.1

* This version fixes some minor issues in plugin. Upgrade immediately.

### 1.0

* Initial release.
