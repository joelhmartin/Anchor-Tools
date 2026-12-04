# Email branding: one site-wide setting for every Anchor Tools email

Owner request 2026-12-03 (TMJ): "all of anchor tools should have an email setting that lets us
build a default header for all the different anchor tools."

## Problem (checked against main @ f1a0dda)

Five modules send email and none share branding:

| Module | Today |
|---|---|
| Announcements | Shared shell (`Anchor_Email_Shell`); its own logo/reply-to/footer address in `anchor_announcements_settings` |
| Agreements | Shared shell (`Notifier`), no branding of its own: gets the shell defaults |
| Events | Its own shell + its own "Email Appearance" (`anchor_events_settings`: `email_logo_url`, `email_background_color`, `email_card_color`, `email_heading_color`, `email_text_color`, `email_button_color`), applied by `apply_email_appearance()` / `{brand_*}` tokens |
| Library | Plain-text `wp_mail()` (Uploads.php:125, Users.php:154, Ajax/Sharing.php:241) |
| Compliance | Plain-text `wp_mail()` (class-dsar.php:335, :361) |

WooCommerce emails (incl. Shipping's, WooCommerce Subscriptions') use WooCommerce's own
`woocommerce_email_*` options, which are separate again.

## Design

1. **One store:** `Anchor_Email_Brand` (option `anchor_email_brand`, autoload off): logo
   (attachment id, or URL), background, card, heading, text and button colours, button text
   colour, mailing address, reply-to, a team list, and "Apply to WooCommerce emails".
2. **One screen:** Settings > Anchor Tools > **Email** tab (manage_options), logo picked from the
   media library. No native dialogs.
3. **Precedence everywhere:** a module's own non-empty setting > site brand > stock default. A
   module setting becomes an override; the module's settings screen says "Leave empty to use the
   site email settings".
4. **Consumers:**
   - `Anchor_Email_Shell` takes its default logo and colours from the brand (so Agreements and
     Announcements follow it).
   - Announcements falls back to the brand for logo, reply-to and mailing address; when a send
     starts, the team list gets ONE copy ("[Copy] subject"), never one per recipient.
   - Events' effective appearance falls back to the brand for logo and colours (both the
     literal-recolour path and the `{brand_*}`/`{logo}` tokens).
   - Library and Compliance send through a new `Anchor_Email_Shell::send_text()` primitive:
     plain text becomes escaped, linkified HTML inside the branded shell.
   - "Apply to WooCommerce emails" copies logo + colours into the `woocommerce_email_*` options
     on save (one-way; WooCommerce keeps its own screen).
5. **Seeding:** the first time the store is read with no option saved, it is seeded from what the
   site already has: Announcements logo/reply-to/address, then Events logo/colours, then the
   Customizer logo. Nothing a site already sends changes on upgrade, because module settings
   stay in force as overrides.

## Out of scope

- Per-module BCC rules (Events keeps its own CC/BCC; WooCommerce plan-email BCC stays in the TMJ theme).
- Editing WooCommerce email templates; only its own branding options are written.
- Moving From name/address (WP Mail SMTP forces it on most sites).
