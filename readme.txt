=== Uketori Connector ===
Contributors: kozoinnovation
Tags: forms, contact forms, webhook, notifications, gutenberg
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Forward submissions from your existing WordPress forms to Uketori or place a Uketori form in your site.

== Description ==

Uketori is a service for receiving and routing inquiries. A Uketori account is required to connect this plugin. Managing linked forms, notification destinations, receiver access and billing takes place in Uketori.

The connector detects Contact Form 7, Elementor Forms, WPForms, Gravity Forms, Ninja Forms, MW WP Form and Snow Monkey Forms. It sends final submissions only for forms linked and enabled in Uketori. Use the Uketori Form block or the [uketori_form] shortcode to place a published Uketori form.

For Contact Form 7, the connector forwards a submission only when Contact Form 7 reports success. If email fails and the visitor sees an error, Uketori does not save the inquiry or send a notification. A successful retry is forwarded once.

== Installation ==

1. In WordPress, open **Plugins → Add New** and install and activate Uketori Connector.
2. Open **Settings → Uketori Connector** and use the connection button or enter a one-time code issued in Uketori.
3. Set up forwarding for detected forms in the Uketori WordPress management page. Use **Sync now** if your site cannot accept the Uketori wake-up request.
4. To place a Uketori form, select it in the Uketori Form block or use the shortcode `[uketori_form id="your-form-id"]`.

== External services and privacy ==

* The connector communicates with [Uketori](https://uketori.app/) after a site administrator consents by connecting the site. It sends the site address, name, plugin and WordPress versions, and detected form IDs, titles and field definitions for synchronization. It sends the answers, uploaded files, timestamped operational reports and identifiers from linked forms when a visitor completes a submission. Uketori receives those inquiries and routes them to the destinations selected by the customer. [Uketori Terms](https://uketori.app/terms) and [Privacy Policy](https://uketori.app/privacy).
* Files from linked forms are uploaded to Uketori's private [Supabase Storage](https://supabase.com/storage) using signed upload URLs. WordPress sends the files only when a linked form has an attachment. The data sent to Supabase includes the file bytes, file type, and a generated object identifier. [Supabase Terms](https://supabase.com/terms) and [Privacy Policy](https://supabase.com/privacy).
* Selecting a Uketori Form block or shortcode loads Uketori's embed script so visitors can use the embedded form. A visitor's input to the embedded form is processed by Uketori.
* WordPress stores a temporary copy when delivery encounters a transient error. The plugin deletes that copy after successful delivery, a permanent failure, five total failed attempts or the next cleanup after the 24-hour deadline. On sites with little traffic or with WP-Cron disabled, configure system cron to run WordPress scheduled tasks regularly so deletion and retries are not delayed. Deactivation and uninstall also remove retry copies.

== Changelog ==

= 1.0.2 =
* Prevent duplicate inquiries when a visitor retries after a Contact Form 7 email failure.

= 1.0.1 =
* Attachments are forwarded only from each form plugin's own upload record in its own upload directory, and only for files received with the current submission. Submitted text that names a file is never treated as an attachment.
* Attachment contents are checked against their file type before forwarding.
* The connector schedules no background tasks until the site is connected, and creates its retry tables when a site connects.

= 1.0.0 =
* Initial connector release.
