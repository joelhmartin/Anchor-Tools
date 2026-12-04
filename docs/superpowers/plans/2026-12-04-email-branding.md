# Email Branding Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** One site-wide email branding setting (logo, colours, address, reply-to, team list) that every Anchor Tools module's emails use by default, with an optional push into WooCommerce's email options.

**Architecture:** A core store class `Anchor_Email_Brand` in `includes/email/` plus an admin tab class. `Anchor_Email_Shell` reads it for defaults and gains a `send_text()` primitive. Modules resolve "own non-empty setting > brand > stock" at render time; nothing is copied between options except the one-time seed and the explicit WooCommerce push.

**Tech Stack:** PHP 8.1, WordPress options/Settings tabs (`anchor_settings_tabs` filter), jQuery + `wp.media`, PHPUnit (WP test suite), Playwright (wp-env).

**Spec:** `docs/superpowers/specs/2026-12-04-email-branding-design.md`

## Global Constraints

- Text domain `anchor-schema`. `update_option( ..., false )` (autoload off) for every new option.
- Enqueue source `.js`/`.css` only; never commit `*.min.*`.
- No `alert()`/`confirm()`/`prompt()`. Every save shows its result on the page (notice or inline message).
- Capability for the Email tab: `manage_options`. Nonce on every save.
- Precedence: module's own non-empty value > brand > stock default. Empty string / 0 means "not set".
- Hex colours via `sanitize_hex_color()`; invalid input falls back to the stock default, never to an empty style.
- Version: release **3.51.0**.

## Review Focus

1. **Existing site upgrades:** a site with Events colours + logo set and no brand option must render event emails byte-identical to before. Test in Task 4.
2. **Logo attachment deleted after being chosen:** brand logo must fall back to the URL / Customizer logo, never `<img src="">`. Test in Task 1.
3. **Announcement team copy on a 2,000-recipient send:** exactly one copy, sent once even if the queue tick runs repeatedly. Test in Task 3.
4. **Library/Compliance text containing `<script>` or a raw URL:** escaped, URL clickable, no HTML injection. Test in Task 5.
5. **WooCommerce push with WooCommerce inactive:** the checkbox is hidden and save does not fatal. Test in Task 2.

---

### Task 1: Brand store + shell defaults + `send_text()`

**Files:**
- Create: `includes/email/class-anchor-email-brand.php`
- Modify: `includes/email/class-anchor-email-shell.php` (defaults from brand; add `send_text`)
- Modify: `anchor-tools.php` (require the new file after the shell, around line 71)
- Test: `tests/test-email-brand.php`, `tests/test-email-kit.php`

**Interfaces:**
- Produces:
  - `Anchor_Email_Brand::OPTION = 'anchor_email_brand'`
  - `Anchor_Email_Brand::defaults(): array` keys: `logo_id` (0), `logo_url` (''), `background` ('#f4f5f5'), `card` ('#ffffff'), `heading` ('#1f2a28'), `text` ('#1f2a28'), `button` ('#1a4f48'), `button_text` ('#ffffff'), `footer_address` (''), `reply_to` (''), `team_emails` (''), `sync_woocommerce` (false)
  - `Anchor_Email_Brand::get(): array` — defaults merged with the stored option (seeding first if none is stored) plus a resolved `logo` key: attachment URL if `logo_id` is an existing image, else `logo_url`, else Customizer `custom_logo` URL, else ''.
  - `Anchor_Email_Brand::save( array $raw ): array` — sanitized, stored, returned.
  - `Anchor_Email_Brand::team_emails(): string[]` — valid addresses from the comma/newline list.
  - `Anchor_Email_Brand::seed(): void` — runs only when the option is absent (see Step 3).
  - `Anchor_Email_Shell::send_text( $to, string $subject, string $text, array $headers = [] ): bool`
  - Filter `anchor_email_brand` on `get()`'s return.

- [ ] **Step 1: Write failing tests** in `tests/test-email-brand.php`:
  - `test_defaults_when_nothing_stored_and_nothing_to_seed`: `get()['button'] === '#1a4f48'`, `get()['logo'] === ''`.
  - `test_save_sanitizes`: `save(['button'=>'red','team_emails'=>"a@x.com, nope\nb@x.com"])` → `button === '#1a4f48'`; `team_emails()` === `['a@x.com','b@x.com']`; option autoload is `'no'` or `'off'`.
  - `test_logo_prefers_attachment_then_url_then_custom_logo`: with an image attachment id → its URL; delete the attachment → `logo_url`; clear `logo_url` with `custom_logo` theme mod set → that URL.
  - `test_seed_from_announcements_then_events`: set `anchor_announcements_settings` `logo_url`/`reply_to`/`footer_address` and `anchor_events_settings` `email_logo_url`/`email_button_color='#153B37'`, delete the brand option, call `get()` → logo from Announcements, `button === '#153b37'`, `reply_to` from Announcements; option now stored.
  - `test_seed_runs_once`: after seeding, change the Events colour → `get()['button']` unchanged.
  In `tests/test-email-kit.php`:
  - `test_shell_defaults_follow_the_brand`: save brand `background '#101010'`, `card '#202020'`, logo URL → `render(['body'=>'x'])` contains `#101010`, `#202020` and the logo URL; explicit `logo_url` arg still wins.
  - `test_send_text_wraps_escapes_and_links`: capture via `pre_wp_mail`; `send_text('a@x.com','S',"Hi <script>x</script>\nhttps://example.com/p")` → message contains `&lt;script&gt;`, `<a href="https://example.com/p"`, `<br`, and the headers contain `Content-Type: text/html` and, when brand `reply_to` is set, `Reply-To:`.

- [ ] **Step 2: Run** `composer test -- --filter 'Email_Brand|Email_Kit'` — expect failures (class not found / missing assertions).

- [ ] **Step 3: Implement `Anchor_Email_Brand`.** Seed order for each key (first non-empty wins): Announcements (`logo_id`, `logo_url`, `reply_to`, `footer_address`), then Events (`email_logo_url` → `logo_url`; `email_background_color` → `background`, `email_card_color` → `card`, `email_heading_color` → `heading`, `email_text_color` → `text`, `email_button_color` → `button`), then stock. Colours stored lower-case.

- [ ] **Step 4: Shell.** `render()` defaults `logo_url` to `Anchor_Email_Brand::get()['logo']` (replaces `default_logo_url()`'s body; keep the method and its filter `anchor_email_default_logo_url` applied to that value), and uses brand `background` for the page and `card` for the 600px table. `send_text()`: `wpautop( make_clickable( esc_html( $text ) ) )` as body, footer = site name + brand `footer_address` (omitted when empty), headers `Content-Type: text/html; charset=UTF-8` + `Reply-To` from brand when set and no Reply-To passed in `$headers`.

- [ ] **Step 5: Run** the same filter — PASS; then full `composer test`.

- [ ] **Step 6: Commit** `feat(email): site-wide email brand store, shell defaults, send_text()`.

---

### Task 2: Email settings tab + WooCommerce push

**Files:**
- Create: `includes/email/class-anchor-email-brand-admin.php`, `includes/email/assets/brand-admin.js`
- Modify: `anchor-tools.php` (require + `new Anchor_Email_Brand_Admin()` in admin)
- Modify: `anchor-announcements/src/Admin/SettingsPage.php` + delete `anchor-announcements/assets/settings.js` (reuse `brand-admin.js`)
- Test: `tests/test-email-brand-admin.php`

**Interfaces:**
- Consumes: `Anchor_Email_Brand::get/save`.
- Produces: tab key `email` on `anchor_settings_tabs` priority 14; `admin_post_anchor_email_brand_save`; `Anchor_Email_Brand_Admin::push_to_woocommerce( array $brand ): void`; JS picker driven by `data-anchor-logo-picker` on a wrapper holding `input[data-role=id]`, `input[data-role=url]`, `img[data-role=preview]`, `button[data-role=choose]`, `button[data-role=remove]`.

- [ ] **Step 1: Write failing tests:**
  - `test_tab_registered_for_admins`: `apply_filters('anchor_settings_tabs', [])` has `email` with label `Email`.
  - `test_save_requires_capability_and_nonce`: as an editor → `wp_die` (expect `WPDieException`); as admin with nonce → option saved and redirect URL carries `updated=1`.
  - `test_push_to_woocommerce_writes_options`: with WooCommerce active, `push_to_woocommerce(['logo'=>'https://x.com/l.png','button'=>'#123456','background'=>'#eeeeee','card'=>'#ffffff','text'=>'#222222'])` → `woocommerce_email_header_image` = URL, `woocommerce_email_header_alignment` = `center`, `woocommerce_email_header_image_width` = `200`, `woocommerce_email_base_color` = `#123456`, `woocommerce_email_background_color` = `#eeeeee`, `woocommerce_email_body_background_color` = `#ffffff`, `woocommerce_email_text_color` = `#222222`.
  - `test_save_pushes_only_when_ticked`: saving with `sync_woocommerce` unticked leaves `woocommerce_email_header_image` untouched.
  - `test_render_hides_woocommerce_box_without_woocommerce`: with `class_exists('WooCommerce')` false (filter `anchor_email_brand_has_woocommerce` returning false), rendered tab HTML lacks `sync_woocommerce`.
- [ ] **Step 2: Run** `composer test -- --filter Email_Brand_Admin` — FAIL.
- [ ] **Step 3: Implement the tab.** Fields in this order with these labels: Logo (picker; "Shown at the top of every email, up to 200px wide. A PNG works in every inbox; SVG does not show in Gmail."), Page background, Card background, Heading colour, Text colour, Button colour, Button text colour (`type="color"` + hex text), Mailing address (textarea; "Printed in the footer of announcements and other branded emails."), Reply-to, Team emails ("Gets one copy of each announcement when it goes out. Comma or one per line."), "Apply to WooCommerce emails" checkbox ("Copies the logo and colours into WooCommerce > Settings > Emails when you save."). Below the form a live preview: `<iframe sandbox srcdoc>` of `Anchor_Email_Shell::render()` with sample body, refreshed after save. Success notice "Email settings saved." (plus " WooCommerce emails updated." when pushed).
- [ ] **Step 4: Generalize the picker** into `brand-admin.js` (same behaviour as `anchor-announcements/assets/settings.js`, driven by the data attributes above, supports several pickers on one page). Announcements SettingsPage enqueues it and its logo row uses the data attributes; its description becomes "Leave empty to use the site email logo (Settings > Anchor Tools > Email)."
- [ ] **Step 5: Run** filter + full `composer test` — PASS.
- [ ] **Step 6: Commit** `feat(email): Email settings tab with logo picker and WooCommerce push`.

---

### Task 3: Announcements follow the brand + one team copy

**Files:**
- Modify: `anchor-announcements/src/Support/Settings.php`, `anchor-announcements/src/Rendering/Renderer.php`, `anchor-announcements/src/Sending/Mailer.php`, `anchor-announcements/src/Sending/Queue.php`, `anchor-announcements/src/Content/AnnouncementPostType.php`
- Test: `tests/test-announcements-module.php`, `tests/test-announcements-render.php`, `tests/test-announcements-queue.php` (create if absent)

**Interfaces:**
- Consumes: `Anchor_Email_Brand::get()`, `Anchor_Email_Brand::team_emails()`.
- Produces: `Settings::effective(): array` (own non-empty value else brand, for `logo_url`, `reply_to`, `footer_address`); post meta `PT::META_TEAM_COPY = '_aa_team_copy_sent'`.

- [ ] **Step 1: Failing tests:**
  - `test_effective_settings_fall_back_to_brand`: Announcements settings empty, brand has logo/reply_to/address → `effective()` returns them; set Announcements `reply_to` → it wins.
  - `test_render_uses_brand_logo_when_own_is_empty`.
  - `test_preflight_accepts_brand_address`: Announcements `footer_address` empty, brand address set → `Queue::preflight()` is `true` (today it errors "Add your mailing address").
  - `test_start_sends_one_team_copy`: brand `team_emails` = `t1@x.com, t2@x.com`, audience 3 people → after `Queue::start()` + two tick runs, captured mail to the team = exactly 1 message, subject starts `[Copy] `, To contains both addresses; `_aa_team_copy_sent` set; the copy has no tracking pixel and no personal unsubscribe token.
  - `test_no_team_copy_without_team_emails`.
- [ ] **Step 2: Run** `composer test -- --filter Announcements` — FAIL.
- [ ] **Step 3: Implement.** Renderer, Mailer headers and Queue preflight read `Settings::effective()`. In `Queue::start()` after state becomes `sending`: if `team_emails()` non-empty and `_aa_team_copy_sent` empty → render with the first queued recipient's name/email tokens (untracked, empty token, same as `test_send()`), send to the team list with `[Copy] ` prefix, then set the meta. Send failure is logged on the meta as `failed` (not retried).
- [ ] **Step 4: Run** — PASS; full suite.
- [ ] **Step 5: Commit** `feat(announcements): use site email brand; one team copy per send`.

---

### Task 4: Events appearance falls back to the brand

**Files:**
- Modify: `anchor-events-manager/anchor-events-manager.php` — `email_logo_row()` (~16974), `email_brand_tokens()` (~17022), `recolor_email_literals()` (~16920), the "Email Appearance" settings fields (~12345-12400)
- Test: `tests/test-events-email-brand-fallback.php`

**Interfaces:**
- Consumes: `Anchor_Email_Brand::get()`.
- Produces: `private function email_appearance( array $settings ): array` — returns `$settings` with `email_logo_url` and the five `email_*_color` keys filled from the brand where the Events value is empty. Every appearance path calls it first.

- [ ] **Step 1: Failing tests:**
  - `test_events_own_appearance_is_unchanged`: Events logo + colours set, brand set to different values → confirmation HTML identical to the HTML rendered with the brand option deleted (byte compare).
  - `test_events_empty_appearance_uses_brand`: Events appearance keys empty, brand logo + button `#123456` → confirmation HTML contains the brand logo URL and `#123456`.
  - `test_brand_tokens_follow_brand`: a template using `{brand_button}` and `{logo}` with Events keys empty → brand values.
  - `test_no_brand_no_events_keeps_stock`: both empty → stock literals (`#111`) and no logo row.
- [ ] **Step 2: Run** `composer test -- --filter Events_Email_Brand` — FAIL.
- [ ] **Step 3: Implement `email_appearance()`** and call it at the top of `apply_email_appearance()` and `email_brand_tokens()`. Field descriptions in Email Appearance: "Leave empty to use the site email settings (Settings > Anchor Tools > Email)."
- [ ] **Step 4: Run** Events email tests (`--filter 'Events_Email|Email_Templates|Woocommerce_Confirmation'`) — PASS; full suite.
- [ ] **Step 5: Commit** `feat(events): email appearance falls back to the site email brand`.

---

### Task 5: Library and Compliance send branded email

**Files:**
- Modify: `anchor-library/src/Uploads.php:125`, `anchor-library/src/Users.php:154`, `anchor-library/src/Ajax/Sharing.php:241`, `anchor-compliance/includes/class-dsar.php:335,361`
- Test: `tests/test-library-delivery.php` (or new `tests/test-library-emails.php`), `tests/test-compliance-dsar.php`

**Interfaces:**
- Consumes: `Anchor_Email_Shell::send_text()`.

- [ ] **Step 1: Failing tests** (capture with `pre_wp_mail`): each of the five sends produces `Content-Type: text/html` and a body containing the brand logo URL; the DSAR verification link is a clickable `<a href>` with the exact verify URL (`&` encoded as `&amp;` in the attribute); a share message containing `<b>` arrives escaped.
- [ ] **Step 2: Run** `composer test -- --filter 'Library|Dsar'` — FAIL.
- [ ] **Step 3: Replace** each `wp_mail( $to, $subject, $text )` with `Anchor_Email_Shell::send_text( $to, $subject, $text )`, keeping return-value handling as is (Users.php still maps false to its `WP_Error`).
- [ ] **Step 4: Run** — PASS; full suite.
- [ ] **Step 5: Commit** `feat(library,compliance): branded HTML email via send_text()`.

---

### Task 6: Browser check, release, TMJ rollout

**Files:**
- Create: `e2e/email-brand.spec.js`
- Modify: `anchor-tools.php` (Version 3.51.0), `readme.txt` (changelog), `CLAUDE.md` (Core Classes: one line on `Anchor_Email_Brand`)

- [ ] **Step 1: E2E** `email brand tab saves and previews`: log in as admin, open Settings > Anchor Tools > Email, set button colour `#123456`, save → page shows "Email settings saved.", preview iframe `srcdoc` contains `#123456`; no `dialog` event fires during the run.
- [ ] **Step 2: Run** `npx playwright test e2e/email-brand.spec.js` — PASS; full `composer test` green.
- [ ] **Step 3: Version + changelog, commit, PR** (file count stated in the body; CodeRabbit ON: multi-module change).
- [ ] **Step 4: After merge + tag + release:** install on TMJ Live (backup `/tmp/tmjintl-backups/Anchor-Tools-3.50.5-<date>`), open the Email tab and confirm it seeded the TMJ logo (attachment 1120508), reply-to education@, La Mesa address. Owner decision recorded in the PR: clear Events' own `email_logo_url` (currently the icon-only `TMJ-LOGO@4x.png`) so event emails use the full logo. Send one test of each email type to jmartin@ only (announcement test, event confirmation via Email_Preview, a Library share to a staff account). Tick "Apply to WooCommerce emails" only after the owner confirms (TMJ's WooCommerce header was set by hand 2026-12-03 and matches).
