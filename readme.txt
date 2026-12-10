=== Inquiry Warden ===
Contributors: dolytro
Tags: contact form, contact form 7, form monitoring, form testing, email deliverability
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Check that your contact forms are still on the page and complete, and get an alert when one breaks.

== Description ==

A contact form can stop working without anyone noticing: a plugin update breaks it, the mail server rejects the message, or a spam filter eats it. Inquiry Warden tests your forms and tells you when something goes wrong, before you lose enquiries.

[Documentation](https://inquirywarden.com/docs)

= What it does =

* **Form tests** – loads the page that holds your form and checks that the page answers and that the form, its fields and its submit button are there. Run it on demand, on a schedule, or after a WordPress, plugin or theme update, with automatic retests after a failure. The test does not send the form, so it cannot prove that a submission succeeds.
* **Inbox** – keeps a copy of submissions on your site, with search, notes, export and import.
* **Email checks** – send a test email and look up your domain's SPF, DKIM, DMARC and MX records. For Contact Form 7, it also records whether each notification email was handed to WordPress for sending. This does not prove that the email arrived.
* **Alerts** – by email, or by a webhook you configure (for example Slack or Discord), with alert rules, quiet hours and escalation.
* **Recovery** – if a submission cannot be saved to your database, it is queued and retried, and listed on the Recovery screen if it still fails.
* **Issue detection** – looks for quiet problems, such as far fewer submissions than usual or a much slower page.
* **Logs and analytics** – a history of tests, alerts and submissions on your own site.
* **Troubleshooting guide** – explains common causes of a broken form and how to fix them.
* **Access control** – choose what each WordPress role may see and do.
* **Public status page** – optional and off by default, shown with the `[inquiry_warden_status]` shortcode.

Scheduled tests run on WP-Cron, so they only run when your site receives visits, or when your server calls `wp-cron.php` regularly.

= Works with =

Contact Form 7, WPForms, Fluent Forms, Ninja Forms, Forminator, Gravity Forms, Formidable Forms, SureForms, JetFormBuilder, MetForm, WS Form and Elementor Forms (Elementor Pro). Recording of notification emails is available for Contact Form 7 only. Other form builders can be added through the adapter API (see the developer reference in the documentation).

= Privacy =

**Submissions from your supported forms are saved in your site's database as soon as the plugin is active, and are kept until you delete them.** You can set automatic deletion under Inquiry Warden > Settings. Visitor IP addresses and browser details are not stored unless you turn that on. Passwords and card numbers are never stored.

Deleting the plugin keeps its data, unless you first tick "Delete all plugin data when the plugin is deleted" in the settings.

Your data is not sent to any outside service unless you set up one of those listed under External services. The plugin adds no ads and no front-end output by default.

The optional conversion tracking (off by default) counts form views as one number per form per day. It sets no cookies and honours Do Not Track and Global Privacy Control. To count a visitor only once, a salted hash of the IP address and browser details is kept for 30 minutes; the address itself is not stored.

== External services ==

Nothing below is used until an administrator turns it on.

1. **Inquiry Warden real-browser testing service** (by Dolytro). Optional, and not yet available from the admin screens: a connection can only be made through the plugin's REST API, with a service address, a pairing code and explicit consent. Pairing sends the site URL, a random site ID, the plugin version and the pairing code. After pairing, the service can fetch test jobs and return test results through signed REST requests. No visitor or submission data is sent. [Terms](https://inquirywarden.com/terms) and [Privacy Policy](https://inquirywarden.com/privacy).
2. **Webhook alerts**. Optional. Alerts are sent only to the webhook address an administrator enters, and contain no visitor data. Slack-style and Discord webhooks receive a text message with the problem, the form name and a link to your admin screen. A generic webhook receives JSON that also includes your site name and URL, and the alert's ID, type, severity, status, times and count. For Slack see its [Terms](https://slack.com/terms-of-service) and [Privacy Policy](https://slack.com/trust/privacy/privacy-policy); for Discord its [Terms](https://discord.com/terms) and [Privacy Policy](https://discord.com/privacy).

The email check's DNS lookup uses your server's normal DNS resolver and no third-party service.

== Installation ==

1. Install Inquiry Warden from Plugins > Add New, or upload the zip.
2. Activate it.
3. Open Inquiry Warden in the admin menu. Your forms are listed there. Run your first test.

== Frequently Asked Questions ==

= Does it send my form submissions anywhere? =

No. Submissions and test results are stored in your own database.

= Do I need an account? =

No. You do not need an account to use this plugin.

= Is there a Pro version? =

Inquiry Warden Pro is an optional, separate add-on. This plugin is complete without it and has no locked features.

== Developer API ==

Register custom checks and form builder adapters with `inqw_register_check()` and the `inqw_register_adapters` filter. Events such as `form.tested` and `alert.opened` are available as `inqw_event_<name>` actions. The REST API lives under `/wp-json/inquiry-warden/v1/` and uses normal WordPress authentication, with these exceptions: `track/view` and `public-status` are public (each does something only when its feature is turned on), and `worker/job`, `worker/result` and `cloud/verify` require a signed request from a paired service.

== Third-party code and assets ==

* Inter font (latin subset, `assets/fonts/inter-latin.woff2`) by The Inter Project Authors, licensed under the SIL Open Font License 1.1 (GPL-compatible for bundling). Source: https://github.com/rsms/inter. The licence text ships in `assets/fonts/LICENSE.txt`.
* The admin styles are compiled from the SCSS files in `assets/scss/`, which are included in the plugin. No scripts or styles are loaded from outside your site.

== Screenshots ==

1. Overview: which forms are healthy, which are failing, and the latest tests.
2. Forms: every form found in your form builders, with its page, submissions and health.
3. Inbox: submissions saved on your site, with search and filters.
4. A single submission with its values and delivery timeline.
5. Settings: visitor privacy and data retention.
6. Troubleshooting: step-by-step checklists for common form and email problems.

== Changelog ==

= 1.0.0 =
* First public release.
