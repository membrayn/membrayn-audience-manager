=== Membrayn Audience Manager ===
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 0.3.0
License: GPLv2 or later

Free, self-hosted forms, enquiries and customer records for WordPress. Modular, privacy-conscious, no subscriptions.

== Description ==

Phase 1a (forms, entries, contacts) and Phase 2 (client-ready layer) of the roadmap:

* Drag-and-drop form builder with templates
* Fields: text, email, phone, number, URL, paragraph, dropdown (single or multi), radio, checkboxes, date, time, file upload, hidden, HTML, consent
* Conditional logic, multi-step forms, multi-column layouts
* Custom confirmation message or redirect
* Shortcode `[membrayn_form id="1"]` and a Gutenberg block (works inside Elementor via the shortcode widget)
* Entries inbox: search, filters, status, assignment, notes, bulk actions, CSV export
* Contacts created automatically and deduplicated by email, with an activity timeline
* Email notifications with merge tags and conditional rules, SMTP settings, and an email log
* Honeypot, timing check, per-IP rate limit, optional Turnstile, reCAPTCHA v2 or hCaptcha
* Form import and export (JSON), duplication, preview
* Role for client staff (inbox only), data retention setting, WordPress privacy export and erase tools
* Internal event bus: listen with `add_action( 'mam_event_entry_created', ... )`

Client-ready layer (0.2.0):

* Webhooks: send each entry as signed JSON to Zapier, Make, n8n or your own endpoint. Queued through WP-Cron, 3 attempts, delivery log with manual retry
* Status page: environment checks, error log and copyable diagnostics (no secrets or submitted data)
* WhatsApp: optional "Send details on WhatsApp" button after submission, and a `[membrayn_whatsapp]` shortcode
* Branding: custom menu name, icon and admin footer text
* Private updater: GitHub Releases channel with optional read-only token, plus a backup reminder on the update screen

Phase 1b hardening (0.3.0):

* File upload field: per-field extension allowlist and size limit, real content-type check, executable types always blocked, unguessable storage names, files moved only after the whole submission validates
* Uploaded files are never linked publicly: staff download them through an authenticated, nonce-protected handler. Files are deleted with their entry, contact or retention cleanup
* CAPTCHA choice per form: Cloudflare Turnstile, Google reCAPTCHA v2 (checkbox) or hCaptcha
* Elementor widget (Elementor 3.5 or newer) alongside the shortcode and block

Not yet included: conversion analytics beyond the dashboard (see roadmap).

== Installation ==

1. Upload the plugin zip under Plugins > Add New > Upload Plugin and activate.
2. Open Audience Manager > Settings and set up email sending (SMTP recommended).
3. Create a form from a template, then place it with the shortcode or block.

== Developer notes ==

* Tables: mam_forms, mam_contacts, mam_entries, mam_activity, mam_email_log, mam_webhook_log
* Webhook requests carry X-Membrayn-Signature: sha256=HMAC of the raw body using the endpoint's signing secret
* Webhook logs hold submitted data, so they are purged after 30 days at most
* Releases for the updater need a tag like v0.2.1 and an asset named membrayn-audience-manager.zip (top-level folder membrayn-audience-manager/)
* Filter `mam_form_templates` adds starter templates.
* Secrets (SMTP password, Turnstile secret) are encrypted with libsodium using the WordPress salts. This protects database dumps, not a server where wp-config.php is also exposed.
* Uploads live in wp-content/uploads/membrayn-forms/. Apache is protected by .htaccess. On Nginx, add a rule denying that path (the Status page reminds you)
* Notification emails and webhooks carry the file name only, never the file or a public link
