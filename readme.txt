=== Anchor Schema ===
Contributors: anchorcorps
Tags: schema, json-ld, openai, faq, localbusiness
Requires at least: 5.8
Tested up to: 6.7
Stable tag: 3.45.3
License: GPLv2 or later

Generate, upload, validate, edit, and serve JSON-LD schema with AI or your own files. Includes debug logging to Kinsta error log.

== Anchor Events Manager ==
Anchor Tools now includes an Events Manager module authored by Anchor Corps. Enable it in Anchor Tools Settings > Modules.

Features:
- Event custom post type with date/time, location, and registration controls
- Event Categories, Tags, and Types taxonomies
- Shortcodes: [events_list], [event_calendar], [featured_events]
- Internal registration with CSV export and email notifications

Usage:
1. Enable the module in Anchor Tools Settings > Modules.
2. Add events under the new Events menu.
3. Use [events_list] or [event_calendar] in pages or posts.

== Changelog ==

= 3.56.1 =
* Translate: the labels of a card or menu entry are translated one by one. Sent as one sentence, words could move from one label into another.
* Translate: email and web addresses in a sentence are kept exactly as written. An address with a line break allowed in it could come back with its first part translated.
* Translate: Kinsta stored pages that were only a stand-in, whatever their headers said. After a short interruption at Google, visitors kept getting the English or half translated page. Such pages are no longer stored.
* Translate: on a network with sites in sub-directories, links from translated pages to another site of the network no longer lead to a missing page. They go to that site's own translation, or stay as they are when it has none.

= 3.56.0 =
* Translate: translated pages are listed in their own sitemap (/anchor-translate-sitemap.xml), which robots.txt points to. Private, noindex, cart, checkout and account pages are left out.
* Translate: popups and mega menus are translated with the page, within the same spending limits.
* Translate: fixed cases where text excluded from translation was still sent to Google when the page's HTML was broken.
* Translate: failed attempts to reach Google no longer use up the daily limit.

= 3.55.0 =
* Translate: rebuilt. Each language has its own addresses (/es/about/) that search engines can index, and translations follow the English page, so only the English page is ever edited. Only new or changed text is sent to Google.
* Translate: spending limits (20,000 characters a day after a one-time 300,000), with usage, cost and problems shown on the settings screen.
* Translate: carts, logged-in pages and other private pages are never sent to Google. If anything goes wrong the visitor gets the English page.
* Nothing changes on sites where Translate is off.

= 3.54.5 =
* Fix: the store finder and location maps start when Google Maps is held back by the consent banner (they stayed empty since 3.54.0).
* Fix: the X on popups, gallery lightboxes and social feed videos closes them when the click lands on the icon.

= 3.54.4 =
* Compliance: fixed visitors sometimes getting another visitor's region. On cache-friendly pages the banner asks the site which region the visitor is in, and some hosts (Kinsta) cached that answer for an hour, so whoever asked first decided it for everyone: US visitors could get the strict EU banner with the blurred page, and EU visitors could get the US notice. Every ask now uses a one-off address, which hosts don't cache.

= 3.54.3 =
* Compliance: the bottom banner now sits on one line on desktop, like the owner's reference: a short message, Accept All, a Customize link, and a close (X) button in its top-right corner. On phones the message sits above Accept All and Customize, with the X in the corner. The default US message is now "We use cookies to run this site and measure our ads. You can opt out under Customize."; sites still showing the old default message get the new one on update, and sites that wrote their own keep it. The EU/UK message is unchanged and may take two lines.
* Compliance: the X (and the Escape key) on the banner counts as Accept All for US visitors. For visitors in the EU, UK and other strict regions it does NOT count as consent: it closes the banner and records "necessary only", exactly like Reject All.

= 3.54.2 =
* Compliance: for visitors in opt-out regions (the US), the banner now shows only Customize and Accept All. The "Do Not Sell or Share My Personal Information" opt-out is in the preferences panel behind Customize, now always under that exact wording (cached pages used to show it as "Reject All" there). Strict regions (EU, UK) keep Customize, Reject All and Accept All, all the same size.
* Compliance: after a choice, the way back into the cookie settings is now a small link at the end of the site footer instead of a floating button, so it can no longer end up under a chat launcher or accessibility button. It reads "Cookie Settings" in strict regions (EU, UK) and "Your Privacy Choices" with the California opt-out icon (the blue toggle with a check and an X) in opt-out regions, where it is the alternative opt-out link the California rules allow and shows on every page. It takes the footer's own text colour; a page without a footer gets it at the very end. It is left out on pages that already carry the [anchor_consent_link] or [anchor_do_not_sell] shortcode, and that shortcode gets the same "Your Privacy Choices" label and icon in opt-out regions unless the site gave it its own wording. Every site moves to the footer link on update; the floating button is still available under Compliance → Appearance → Re-open control. The label can be changed under Compliance → Content ("Choices Label").
* Compliance: the banner (and the floating button, when chosen) now also steers clear of chat launchers whose visible button sits inside an empty wrapper or a shadow root, such as DearDoc's, which it used to miss.

= 3.54.1 =
* Compliance: the consent banner is now a slim strip centred at the bottom of the page (the new "Tab" layout), instead of the large card in the bottom-left corner. It holds the short message, Accept All, Customize and, for US visitors, the full "Do Not Sell or Share My Personal Information" link (in strict regions, Reject All, the same size as Accept All). On phones it spans the width with the buttons on a second row. Sites still on the old default (floating card, bottom left) switch to the tab on update; sites that picked another layout keep it, and the card stays available under Compliance → Appearance.
* Compliance: the banner and the re-open button no longer cover other fixed buttons such as the Anchor accessibility button, chat bubbles, "Text us" buttons or sticky call bars. On wide screens the banner moves sideways between them; on phones it sits just above them. The re-open button moves to the other corner, or above the widget when both corners are taken. This applies to every bottom layout.
* Compliance: the preference center no longer breaks the page while a plugin update is half applied (the close button's icon falls back to a plain × when the shared icon file is not loaded yet).

= 3.54.0 =
* Compliance: pages stay cacheable. With the new "Page caching" setting (Compliance → Advanced, on by default, existing sites included), every visitor who has not chosen yet gets the same strict page: Google Consent Mode defaults denied, tracking scripts blocked, the strict banner copy. Kinsta's page cache can keep and replay it, so first visits and ad landing traffic no longer bypass the cache. In the browser, a small uncached request (`GET /wp-json/anchor-compliance/v1/posture`, answered from the edge country header only, never the paid IP lookup) tells the page where the visitor is: outside the strict regions it switches to the opt-out notice, unblocks the scripts and grants Consent Mode right away (the head of the page starts the request, and the answer is remembered for the rest of the visit); inside them nothing changes and nothing fires before consent. A Global Privacy Control signal still keeps analytics and marketing off. Pages for visitors who already chose, or whose browser sent Sec-GPC, are still sent no-store. Turn the setting off to go back to per-visitor pages and no-store on every undecided visit; the `anchor_compliance_no_cache` filter works as before. After updating, purge each site's page cache once.
* Compliance: a choice the visitor makes while the page is still learning their region is final, even when the browser blocks cookies; a late answer never grants what they rejected. A preference panel opened during that wait stays open.
* Compliance: each consent record now stores the posture the visitor was actually shown (strict, or opt-out after the page relaxed), next to the country, so the log proves what the visitor saw.
* Compliance: the Google Consent Mode `wait_for_update` default is now 1000 ms (was 500), so tags wait for the opt-out grant on a cached first page. Sites that saved their Compliance settings keep the value they saved.
* Compliance: opting out of marketing (Reject, Do Not Sell, a Global Privacy Control signal, or saving preferences with marketing off) now puts the page's original phone numbers back. Numbers that a call-tracking script (CallTrackingMetrics, Anchor Call Tracking, any other) already swapped on that page used to stay swapped. The original of every number and `tel:` link is remembered as the page first showed it and written back, and kept there while the visitor stays opted out; other scripts can call `AnchorConsent.restoreNumbers()`.
* Compliance: Anchor Call Tracking (the dashboard's `/tracking/anchor-tracking.js`) is in the service list as Marketing, so it is blocked before consent where consent is required. Its browser storage keys are listed in the cookie policy, and on an opt-out they are deleted along with the cookies; services can now declare browser-storage keys as well as cookies.
* Compliance: other scripts can rely on a documented consent API (version 2): `window.AnchorCompliancePosture` from the page head on every page, an `anchor-consent-ready` event, `AnchorConsent.has()` as the current state, and an `anchor-consent-change` event for every change, including the switch to the opt-out notice for visitors outside the strict regions.

= 3.53.2 =
* Events: Reply-To takes a list of addresses, so a reply to a confirmation, reminder or roster email can go to a whole team. Separate addresses with commas, in Events → Settings → Email and in each event's own "Who these emails come from" box. The Reply-To name goes on the first address. An event's own list replaces the site-wide one; anything that is not an address is dropped and the editor is told which.
* Announcements: the Reply-to setting takes a comma-separated list too.

= 3.53.1 =
* Every icon-only close, remove, dismiss, clear and previous/next button in the plugin is now an SVG icon (Font Awesome Free xmark and chevrons, inlined, so no icon font is downloaded) instead of the text characters ×, ‹, ›, ← and →: Gallery (lightbox, theater, side panel, inline player, admin), Universal Popups, Accessibility widget, Events (lightbox, gallery, calendar, admin and manager), Agreements checkout, Compliance preferences, CTM Forms thank-you popup, Library file manager, Post Display slider, Quick Edit, Reviews slider, Social Feed, Store Locator, Code Snippets and Announcements. They come from one shared source, includes/class-anchor-icons.php (PHP Anchor_Icons::svg(), JS window.AnchorIcons through the 'anchor-icons' script handle). Text links such as "← Back" and breadcrumb separators are unchanged.
* Universal Popups: a video card ([anchor_popup]) opens its popup again on pages that have the card but not the popup's trigger class. Since the "skip popups whose trigger isn't on the page" check, those cards did nothing when clicked.

= 3.53.0 =
* Anchor Gallery, "Featured + Thumbs" layout: new "Thumbnails Visible" setting (default 3) shows that many thumbnail cards across under the featured item, with no scrollbar. Drag the strip with the mouse (it snaps to a card), or use the prev/next arrows, which hide when everything fits and disable at either end. A click that ends a drag no longer opens a video.
* Anchor Gallery: the Title Position setting now applies to the Featured + Thumbs layouts too, so the featured title can be hidden. When shown, it uses the page's text colour on a transparent background instead of a fixed dark panel.

= 3.52.0 =
* Store Locator: the search bar also matches part of a centre or doctor name (e.g. "gunn", "st lou"), one bar instead of two; typed cities/ZIPs fall back to Places when the Geocoding API is not enabled on the key.

= 3.51.0 =
* Removed the Anchor Slider module (`[anchor_slider]`). It had no sliders or embeds on any live site (sweep of 98 sites, 2026-12-09); Anchor Gallery covers sliders and carousels (slider, carousel, card carousel layouts). Sites that had the module switched on simply stop loading it; slider posts already in the database are left untouched.

= 3.50.5 =
* Anchor Blocks: new "Load CSS early (above the fold)" setting per block. Ticked blocks have their CSS printed in the page <head> (on pages whose content contains them) instead of the footer, so a hero or banner at the top of the page no longer loads unstyled and jumps into place (layout shift). Off by default; existing blocks are unchanged.

= 3.50.4 =
* Emails: the shared email layout (Announcements, Agreements notices) no longer draws a coloured bar across the top. The header is the logo, centred above a thin divider, and with no logo set it uses the site logo from the Customizer.
* Announcements > Settings: the logo is uploaded or picked from the media library instead of typed as a URL. The Brand color field is gone (it only coloured the removed bar).
* Announcements: "Send now" confirms on the button itself (first click shows "Click again to send to N people", second click sends) instead of a browser pop-up.

= 3.50.3 =
* Account portal: order cards now show what was bought (the product name, plus "+ N more" for multi-item orders) above the order number, instead of only the number. The order drawer title shows the name too. "1 items" now reads "1 item".

= 3.50.2 =
* Popups: a fly-in no longer disappears when another popup is closed or when the visitor clicks elsewhere on the page. It closes only from its own X (or Escape when no other popup is open). Before, closing an opt-in popup also closed the fly-in beside it, so visitors never saw it.

= 3.50.1 =
* Events: Amount paid and Paid by now also work on events whose WooCommerce product was linked by hand (for example one product with several ticket types). Those events show a Ticket sold dropdown to pick which ticket was bought. Manual sale orders show "Source: Manual" in WooCommerce instead of Unknown.

= 3.50.0 =
* Events: record a sale that was paid outside the website. Add attendee has two new optional fields, Amount paid and Paid by. Fill them in and the seat gets a completed WooCommerce order for that amount, so the sale shows in your orders and revenue reports. Nothing is charged and no receipt is emailed. Leave them blank for a free seat. To catch up a seat you already added by hand, open it with Edit, enter the amount and the payment date, and save. Refunding the order in WooCommerce releases the seat.

= 3.45.3 =
* Library: a folder can have an "Available until" date. After that day, people who can only view it lose access to it and everything inside it, enforced on the server. Admins and managers keep access, and the files and watch history stay. Set it from the folder's menu.
* Events: "Keep session recordings (days)" on the event. Above 0, saving creates a Library folder for the event, with a subfolder per online session that closes that many days after its session. Only people registered for the event can open it. The room links to it, and the roster gets a Recording views panel showing how much of each recording each registrant played.

= 3.45.2 =
* Popups: new "Row" tile style for video cards (thumbnail left, title and subtitle right), plus Card Title and Card Subtitle fields. Colours inherit from the page and can be set with the --up-row-* CSS variables.

= 3.45.1 =
* Events: the livestream room now records attendance. The event console shows each registrant's sessions and time in the room (once a minute while the room is open and visible during a session), with a CSV export. It shows presence on the page, not proof of watching.

= 3.45.0 =
* Library: moving things is much easier. Drag any file, folder, link or video onto a folder in the list, a folder in the sidebar, a path crumb at the top, or Home. Drag a whole selection at once. You can also use Move to... (a folder picker with a New folder button), or cut and paste. Every move shows "Moved N items to ..." with an Undo button. Links and videos can be moved too, and the page stays in the folder you are in instead of jumping.
* Library: mistakes are never silent now. Every error shows a message, a failed Permissions load can no longer wipe a folder's access (Save stays off until it loads), and folder downloads that cannot be built tell you why instead of opening a blank page.
* Library: uploads are sturdier. Big drops go up in batches, you can upload a whole folder, and any file that was skipped (too big, wrong type) is named. Clients get Download in the menu, and "Copy share link" is now "Copy link". Several server-side fixes make moves, renames, deletes and permissions more reliable.

= 3.44.14 =
* Library: Duplicate on a top-level folder works (it silently did nothing). Folders can be copied or pasted to the top level; files, links and videos say "Only folders can go at the top level". Copy errors now show a message, Ctrl/Cmd+D and V work at the top level, and Duplicate from search results copies beside the original.

= 3.44.13 =
* Events: the "Pay in full / monthly payments" choice follows the ticket the buyer picks. A ticket that gets the pay-in-full saving shows "Pay in full ($750 off)"; any other ticket, or no single ticket picked yet, shows plain "Pay in full". Each plan option shows the picked ticket's monthly amount. Works in the event registration form and in WooCommerce product forms that use Woocommerce::plan_choice().

= 3.44.12 =
* Popups: "Fade and zoom" is now the default entrance effect for Modal and Theater popups. Any popup without a saved choice (every popup created before 3.44.10) gets it. To keep a popup appearing instantly, set its Entrance effect to None.

= 3.44.11 =
* Events: each ticket tier has a "Pay-in-full discount" checkbox (ticked by default, so existing tiers are unchanged). An unticked tier is charged its full price even when paid in full, and the "Pay in full" option reads "save $750 on Dentist" when the saving reaches only some tiers. Themes drawing their own plan picker can use Payment_Plans::scope().

= 3.44.10 =
* Popups: an "Entrance effect" setting for the Modal and Theater styles: None (default, unchanged), Fade in, Fade and zoom, or Fade and slide up. The same animation plays in reverse when the popup is closed with the X, Esc or the backdrop. Visitors with reduced motion turned on see it appear instantly.

= 3.44.9 =
* Events: an optional "Display dates" field in Date & Time (both event forms). When set (e.g. "February – June 2027") it is shown instead of the computed dates on the event card, single page, registration date picker and choose-a-date rows; status, sorting, schema, emails and admin keep the real dates. Dates under a main event use the main event's value. Themes can read it with anchor_event_display_dates( $post_id ).

= 3.44.8 =
* Popups: "When the video ends" now works on Vimeo. The Vimeo player reports progress as playProgress / finish (its older event names) in reply to the popup's messages, so the fade-out and hold-last-frame settings never fired there. Both naming sets are now handled.

= 3.44.6 =
* Events: a pay-in-full discount per seat (Tickets panel, beside the ticket tiers). When the ticket product offers a payment plan, buyers who choose "Pay in full" are charged the ticket price minus the discount. The plan's own price is set on the product as before (e.g. a 3-payment plan at 66.67% off charges a third of the ticket price each month), so configure it to total what you intend. A date with no amount of its own uses its main event's. With a single ticket type, the payment choice now states each option's amount ("Pay in full: $6,545 (save $750)", "3 monthly payments of $2,431.67").

= 3.44.4 =
* Events: when an event's ticket product has a WooCommerce Subscriptions payment plan (e.g. "3 monthly payments"), the event registration form offers "Pay in full" or the plan, and Register / Add to cart applies the choice. The plan was unreachable from the event page because WooCommerce Subscriptions only reads it at add-to-cart.

= 3.44.3 =
* Events: a WooCommerce Subscriptions installment plan (a subscription with an end date, e.g. "3 monthly payments") no longer creates a new seat and re-sends registration emails on every renewal payment; the first order holds the seat. Open-ended subscriptions renew seats as before. Override with the `anchor_events_renewal_creates_seats` filter.

= 3.44.2 =
* Events: attendee answers ticked "Include in admin email" now appear in WooCommerce's "New order" admin email (grouped by event and attendee) instead of the plugin's organizer notice, which looked like the registrant's confirmation.

= 3.44.1 =
* Events: a session with no start or end time is a whole day: its schema subEvent and feed entry are date-only instead of 00:00–23:59.

= 3.44.0 =
* Events: a course date (occurrence) switched to "Multi-session series" now uses its own sessions. Its schema lists one subEvent per session instead of one block from the first to the last day.
* Events: the app feed adds `sessions` (start, end, all_day, label per session day) so the member app marks only the session days.
* Events: the event page's Sessions table shows formatted dates and merges a multi-day session into one line.

= 3.43.0 =
* Events: an event sold through linked WooCommerce products (no ticket tiers of its own) is priced from those products. It used to publish a $0 Offer, so the member app and the page's schema both called it free.
* Events: the app feed adds `registration.price_max`, the highest ticket price, so the app can show the range instead of only the cheapest ticket.

= 3.42.0 =
* Library: members can save videos in the member app to watch offline. New routes `GET /videos/{id}` (with `?sizes=1` for the sizes Vimeo offers) and `GET /videos/{id}/download`, which re-check access on every call. Listings mark videos `downloadable`. Nothing changes until a Vimeo token is set.
* Library settings: a write-only "Vimeo token for app downloads" field. Use a token with only the public, private and video_files scopes.
* One shared Vimeo client for the Library and Webinars (Webinars thumbnails use the same token).

= 3.41.0 =
* Events: branded member-app sign-in. The app's connect link now opens /app-connect/ in the site's own theme (sign in through My Account, then an Allow / Cancel screen) instead of the WordPress admin login and Application Passwords screen. The core approval screen redirects there for the listed app schemes; nothing changes on sites without "Member app URL schemes".
* Events: app feed summaries drop shortcodes, including ones from plugins that are not active.

= 3.40.0 =
* Shipping: add a tracking number to an order by hand (UPS, FedEx or USPS) for packages shipped without a label from here. UPS numbers are tracked like labels made here (shipped email on first scan, complete on delivery); FedEx and USPS get a tracking link, show as Shipped, and send the shipped email straight away. Back-filling a completed, cancelled or refunded order never emails the customer. Hand-entered numbers are removed, never voided (or auto-voided) at the carrier, and survive cancelling the order. Mixed orders complete when their UPS packages are delivered; the poller only spends its batch on carriers it can ask.

= 3.39.4 =
* Events: the console Registered list has a search box that matches any column (name, email, phone, status, ticket, answers, source, order, date; several words narrow it) and click-to-sort column headers (Party sorts as a number).

= 3.39.3 =
* Emails panel: View shows the email as it would be sent now; Sent counts only emails this system sent.

= 3.39.2 =
* Events: the registrant Emails panel is laid out in fixed columns with compact Send buttons that a theme cannot restyle; the click-again-to-confirm state is visible.

= 3.39.1 =
* Events: the role panel no longer breaks a date's edit screen.
* Events: unchanged email templates are no longer posted or stored as overrides (fixes copies of the defaults being saved, and a firewall 403 on saves that never touched a template).
* Events: `<style>` blocks (responsive `@media` rules) in email templates are kept instead of being stripped to visible text.
* Events: the email preview has Desktop / Tablet / Mobile widths.
* Events: a registrant's Emails panel now lists every email the event has for them (Order receipt, Registration confirmation, each Reminder, and Cancellation notice for cancelled seats) instead of a send history. Each row shows Not sent / Sent with the date, Delivered / Opened / Clicked when Mailgun reports them, View for the latest copy, and Send / Send again to mail today's version on demand. Emails switched off for the event show "Off for this event". Reminder log entries now record their offset.
* Mail log import skips login, verification, one-time and security code emails.

= 3.39.0 =
* Events: every email sent to a registrant is logged on their seat (wp-admin roster and front-end console) with delivery, open and click status from Mailgun webhooks, a View link and a Resend button. WooCommerce customer emails for event orders are logged too.
* Events: `wp anchor-events email-log import-wpml` backfills a registrant's past emails from WP Mail Logging (dry-run by default).
* Events: dates inherit the main event's emails; an empty field on a date means "use the main event's", typing overrides that field, and a reset icon clears it. Saving the main event no longer overwrites or deletes a date's email settings.
* Events: the console lists a main event as one expandable item with its dates nested; `limit="-1"` lists every event.
* Events: Delete, Cancel seat and gallery Clear all use a click-twice confirm instead of a browser dialog.

= 3.38.3 =
* Events: attendee questions can be marked "Include in admin email"; ticked answers are listed as "Question: answer" under each attendee in the admin and organizer notifications.
* Events: an order's seats are always listed in the order they were entered.

= 3.38.2 =
* Events checkout: attendee questions are full-width rows, so text and multi-choice questions line up; the billing prefill no longer writes the buyer's name into the first question.

= 3.38.1 =
* Library: restore the phone layout from File Manager 2.16.3 (folder tree folds behind "Browse folders", stacked rows, swipeable section nav, "Open in new tab" for PDFs on iPhone).

= 3.38.0 =
* Events: read-only REST feed for the member app (`anchor-events/v1` events, categories, me) with Prerequisites-aware visibility, ETag/304 and Vary: Authorization. "App categories" setting picks which categories the app shows; hide-from-archive events still appear in the app.
* Events: "Member app URL schemes" setting. When set, the Application Passwords approval screen only hands passwords to the listed app (no third-party callbacks) and refuses administrator accounts.
* Library: new module (off by default) that folds in the Anchor Private File Manager 2.17.0 (same tables, options, shortcodes and AJAX actions) and adds a read-only REST API for the member app with signed, Range-capable file links. Inert while the old plugin is active; deactivate the plugin, then enable the module. Rollback: disable the module first, then reactivate the plugin. Text domain is now anchor-schema; the plugin's `.env` Vimeo token is no longer read.

= 3.37.8 =
* Webinars: YouTube videos (URL or ID) alongside Vimeo, with watch-time and watched-% tracking for both.
* Webinars: form registrations without accounts. An Anchor Forms webhook (signed) registers the visitor; [anchor_webinar_registered] shows their webinar from a personal ?r= link; Analytics lists registrants with time watched, % watched and UTM source. Per webinar opt-in: "Form registrants can watch".

= 3.37.7 =
* Shipping: Shop Manager can refund a paid order in full through its payment gateway (money back, items restocked, labels voided); on paid orders Cancel reads "Cancel without refund".

= 3.37.6 =
* Shipping: Shop Manager order view tidied — two independent columns, readable label status, the create form folds behind "Create another label" once a label exists, one Print button (prints the preview in place), 4x6 label preview without browser PDF chrome, full totals breakdown.

= 3.37.5 =
* Shipping: insurance/signature chosen (and paid for) at checkout are fixed on every label for the order, even after a settings change; each locked option says why.
* Shipping: insurance fee follows UPS's declared-value shape (flat to $300, then per $100 of the whole value); new "fee for values $100.01–$300" setting.

= 3.37.4 =
* Shipping: customer tracking card on the order page (expected delivery, latest scan, progress steps); expected date in the My Account orders column.
* Shipping: no browser dialogs — Void / Complete / Cancel / bulk confirm with a second click; refused voids are noted on the order.

= 3.37.3 =
* Shipping: labels only for orders placed on or after the date label printing started (new "Labels for orders placed on or after" setting, recorded on first use). Older orders leave Needs label and offer "Create a label anyway".

= 3.37.2 =
* Shipping: Tracking column in My Account → Orders (tracking link + status per package; a dash when none).

= 3.37.1 =
* Shop Manager: the order status pill sits beside the order number and carries a per-status class (asm-status-{status}) for theme colouring.

= 3.37.0 =

Shipping (module 1.1.0): UPS tracking with a 2-hourly poller that completes orders on delivery and
auto-voids unused labels after 10 days. Customers get a "shipped" email on the first carrier scan,
and tracking shows in My Account. WooCommerce's New order email carries a Create-label button (a
separate Ready-to-ship email goes only to inbox addresses that do not receive New order). New
front-end Shop Manager console, shortcode [shop_manager]: order tabs and search, order view with
label panel, print, mark completed and cancel; a Products tab for price, sale, stock, weight and
default box; bulk labels merged into one PDF. UPS address validation warns on questionable
addresses. Live UPS checkout rates are included as a method that is not attached to any shipping
zone until you add it.

= 3.36.3 =

Events: "Choose any" attendee questions (multi-choice dropdown of checkboxes, with a write-in
beside an "Other" choice). Answers are stored as one readable string, so the roster, CSV export
and emails show them like any other answer.

= 3.36.2 =

Events: the roster CSV export has a Coupons column (the order's applied coupon codes, read in one
batched query), after Order Date.

= 3.36.1 =

Agreements: signing the agreement at checkout no longer reloads the checkout, so hosted card
fields (Global Payments) keep what the buyer typed; the consent checkbox in the signing pop-up
is styled consistently across themes.

= 3.36.0 =

Shipping: a new module (off until enabled in Settings > Anchor Tools). Creates, prints,
emails and voids UPS labels for WooCommerce orders, by hand from the order screen or
automatically on payment (behind a setting, off by default), with optional insurance and
signature at checkout. Defaults to the UPS sandbox; non-production sites are always
sandboxed. A label UPS may have billed is never lost or bought twice: anything uncertain
is flagged for a person and needs an explicit void confirmation before a replacement.

= 3.35.1 =

Compliance: the consent-log and privacy-request tables now declare their ID column the
way MariaDB reports it, so the table installer no longer runs a needless ALTER TABLE
on every run. No data or behaviour change. Also fixes a test-suite leak.

= 3.35.0 =

Agreements: a new module (off until enabled in Settings > Anchor Tools). Products can
require a signed agreement at checkout (draw or type a signature); each signature
is stored against the exact document version signed, with a private signed-copy page,
links in customer order emails, a Signed documents account tab, an order metabox, a
Signatures list with CSV export, and an optional staff email. Block checkout is refused
for orders that need a signature.

Events: a "Use external signup form" checkbox. Events that take sign-ups on an external
form get no roster, registration emails, seats, waitlist counts or native-only settings.

= 3.34.1 =

* Fix: email subjects are plain text. Event titles and the site name reached
  subjects entity-encoded ("Laser &#038; Regenerative", "Bob&#039;s"); events
  emails, the free-registration organizer notice and Announcements subjects now
  decode them (#42).

= 3.34.0 =

Announcements: a new module (off until enabled in Settings > Anchor Tools).

* Compose a branded email with the shared email builder (Design and HTML tabs,
  token palette, live preview) and send it from the site through wp_mail(), so
  any mail provider works (Mailgun, Postmark, SES, plain SMTP).
* Target recipients with AND/OR rules: user role, account created, profile
  field, specific people or pasted addresses, WooCommerce purchases (date range,
  order status, guests included), number of orders, total spent, course enrolled
  or completed, event registered. Rules with an unavailable or unfilled
  condition fail closed and sending refuses until they are fixed.
* Send now, schedule, pause, resume or cancel; background batches every minute,
  at-most-once delivery, unsubscribes re-checked at send time, and a mailing
  address required before anything sends.
* Self-hosted open and click tracking and one-click unsubscribe (List-Unsubscribe
  headers), per-recipient and per-link reports with CSV export, an Unsubscribed
  screen, and privacy export and erase.
* New shared email kit in includes/email/ (tokens, sanitizer, shell, builder).

= 3.33.0 =

Courses: navigation inside a course.

* Lesson pages show a course outline sidebar (modules, done, current and locked
  steps, and course progress) and a previous/next bar with the neighbouring
  step titles. On phones the outline is a collapsible section above the lesson.
* Quizzes are steps inside their course, at /courses/<course>/quiz/<quiz>/,
  in the same layout as lessons, with the same access and progression rules.
  The course page links to each quiz step instead of rendering the quiz inline.
* An unfinished attempt offers "Resume quiz" with its saved answers and timer;
  starting again returns the open attempt instead of a second one. The outline
  and the course page mark such a quiz "In progress", after closing any attempt
  that ran past its time limit under the quiz's own expiry rule.
* The default course and lesson templates are complete pages on any theme and
  inherit the theme's fonts and colours; themes re-skin them through the
  --anchor-courses-* custom properties (COURSES.md).

= 3.32.1 =

Fixes found by the end-to-end suite (green for the first time since 3.24.0):

* Events Manager: the front-end `[event_manager]` form fataled for a signed-in
  manager in 3.31.0 and 3.32.0 (the Access section called an admin-only
  WordPress function). Do not run those two versions on a site that uses the
  front-end manager; update straight to 3.32.1.
* Events Manager: a group parent event rendered the "Choose a date" picker twice
  on the plugin's default single-event template (since 3.24.0). Themes that
  render their own picker were not affected.
* Compliance: a per-element consent opt-out, `data-anchor-consent-exempt`, for a
  `<script>` or `<iframe>` that IS the service the visitor asked for. Honoured
  by the output rewrite and the front-end iframe guard; never by `<img>`
  pixels; text inside another attribute's value does not count. The events
  module's hosted stream player carries it, so an entitled attendee's room no
  longer shows an "Accept & Load" placeholder in strict posture while the rest
  of the page stays gated.

= 3.32.0 =

Anchor Courses - Phase 5 (module still ships OFF; enable it under Anchor Tools
Settings > Modules):

* REST API under `anchor-courses/v1`: course catalogue and curriculum (published
  items only), learner progress / lesson start + complete / quiz attempts, and
  admin reporting (learners, completions, credits - capped, with `total` and
  `truncated`). Every service error maps through one status table (see
  COURSES.md); unpublished lessons answer 404 `no_lesson`.
* dataLayer analytics: course and lesson events are queued per subject and
  flushed to the page; off by default, toggle `anchor_courses_analytics_enabled`.
* Live-session lesson type: a lesson can point at an Events Manager event and
  renders its schedule plus the room link through the events module's own read
  API. Trashed or deleted events read as "Live session unavailable."
* Stream pre-work veto: a course can require its earlier lessons before the
  learner may enter an event's livestream (`anchor_events_can_access_stream`);
  deny-only, enrolled learners only, staff exempt.
* WooCommerce: map any product or variation to one or more courses (drafts
  allowed; `none` opts a variation out). Paid orders grant the course role via
  the single enrol path; guest checkout creates a no-mail account only for
  course orders; a course that was not grantable at purchase is granted when
  it becomes so. Refunds revoke per order line - a role survives while another
  paid line on the order still carries the course; amount-only full refunds
  revoke every line.
* Session times in live-session lessons and in event confirmation, reminder and
  roster emails now render in the same zone as the room: the event's own
  timezone when the events setting "Timezone behavior" is set to the event, the
  site timezone otherwise (the default, so nothing changes until you opt in).
* COURSES.md documents the whole module; a test keeps its hook list in sync
  with the code.

Known limitations (documented in COURSES.md): the grants map holds one record
per course per user, so when two separate orders grant the same course a refund
of the first still revokes it.

= 3.31.0 =

Events Manager - hosted livestream rooms and a role per event:

* Every plugin-registered event now mints a WordPress role, `anchor_event_{id}`
  ("Event: title", no capabilities), and grants it to confirmed attendees along
  with a no-mail account. The role is the entitlement other modules read (the
  file manager, course prerequisites). Existing attendees receive it via the
  new "Grant role to current attendees" button on the event's Basics panel; the
  roster gains Grant / Revoke / add-by-email, and a "Reconcile roles" action
  removes seat-derived grants whose seat is gone (manual grants are never
  touched). Untick "Give confirmed attendees the event role" to stop future
  grants for one event.
* Hosted room at `<event>/live/` (noindex, no-store, theme-overridable at
  `events/live-event.php`) with a countdown that switches to the stream at
  session time. Embeds are provider-agnostic (Vimeo, YouTube, Zoom, raw
  iframe). Sessions carry a modality (in person / virtual) and an optional
  per-session embed; tiers carry a modality; "In-person tickets include the
  stream" defaults on. Legacy virtual events on Vimeo, YouTube or Zoom get a
  room automatically; Teams and Meet keep the plain join link.
* Emails: `{room_link}` carries a one-click sign-in for the recipient's own
  account only (never staff, never another attendee); the default virtual CTA
  becomes the room link. Reminder, confirmation and buyer emails updated.
* Prerequisites: an event can require roles (other event roles or course
  completion roles); ineligible visitors see "not eligible" below
  closed / full / sold-out.
* Entitlement fixes from review: seat-owner identity (never the buyer's
  customer id) decides who keeps a role; a refund of one seat cannot strip a
  colleague's or a comp; `set_role()` no longer strips event roles; retired
  virtual tiers keep their frozen modality; YouTube playlist URLs are refused.

Anchor Courses - a new module (off until enabled in Anchor Tools > Modules):

* Courses, lessons and quizzes with a drag-and-drop curriculum; sequential or
  free progression; per-lesson completion modes (view, manual, quiz pass).
* Holding the course role `anchor_course_{id}` IS enrolment: grant it from the
  Learners tab, wp-admin, WP-CLI or `anchor_courses_enroll_user()`; a completion
  role `anchor_course_{id}_completed` is the prerequisite currency. Completed
  learners keep access; expiry ends access for unfinished courses.
* Quizzes: server-side grading, attempt limits and retry delay per course, a
  timer pinned at attempt start and enforced on save and submit, autosave with
  conflict detection, ownership on every REST route.
* Once-only completion pipeline: completion role, CE credit and an HTML
  certificate (race-free numbering, random verification token, public
  verification page rendering the name as it was at issue), with per-effect
  tracking, admin Repair / Reset / Undo completion actions, and a
  `course_recompleted` hook for re-completions. Per-course certificate templates
  via the course's template slug (`certificate-{slug}.php`, theme-overridable).
* Lesson bodies are off the core REST API and out of search and sitemaps; one
  content guard gates them in templates, feeds and excerpts.
* Learners tab (batch-loaded columns, pagination, add by email), user-profile
  tab, enrolment management, shared admin notices. Developer doc:
  `anchor-courses/COURSES.md`. Live-session lesson controls are present but
  disabled until the events adapter ships.
* Database: five tables, migrations 1.0.0-1.3.0; opt-in uninstall removes
  tables, roles and grant records.

Known: the Playwright end-to-end suite did not run for this release (wp-env
unavailable in the build environment); PHPUnit ran green at 2342 tests.


= 3.30.1 =

* The organizer email (site default and the per-event override) now takes a
  comma-separated list, split by the same helper that handles Cc/Bcc, so the
  "New event registration", "Seats released" and roster digest notices can go
  to more than one inbox. The settings field is a text input with a list
  placeholder instead of a single-address email input. One address still works
  exactly as before.
* Fixed the Tickets / Pricing table on the front-end events manager collapsing
  every tier row into a stack of block cells. The storefront ticket line and the
  editor's tier `<tr>` share the class `anchor-event-ticket-row`, and the
  storefront's `display:flex` rule was unscoped; it is now scoped to the
  storefront wrapper (`.anchor-event-ticket-rows`). wp-admin was unaffected.

= 3.30.0 =

* The ticket row's quantity field is now a −/+ stepper instead of a bare number
  box. The input itself is unchanged — same class, same `data-tier`, same
  min/max from the seat layer — so the buttons are a progressive enhancement
  over it and the field still works alone if the script never binds. The
  buttons are `aria-hidden` and out of the tab order on purpose: the input is
  already labelled and keyboard-operable, so exposing two more controls for one
  value would only add noise for assistive tech.

= 3.29.0 =

* New: `[event_registration id="N" dates="inline"]` renders every live date of a
  multi-date event as its own bookable block — price, quantity and add-to-cart —
  instead of a picker linking out to each date's page. A landing page that has
  already sold the course can now take the order where the visitor is, rather
  than sending them to a second page to find the quantity box. The default
  (`dates="list"`) is unchanged, so no existing parent page shifts behaviour.

= 3.28.2 =

* Fix: the Attendees page for a multi-date event rendered EVERY date's panel
  stacked on the page, not just the one whose tab was selected — the active
  date's full roster, every other date's summary + add form + "Show
  attendees" link, all in date order regardless of which tab was clicked.
  Only the active date's panel renders now; every other tab contributes a
  tab link and nothing else.

= 3.28.1 =

* Attendees page for multi-date events: the all-dates export links sit on the tab bar next to the date tabs; the separate "All dates" card is gone.

= 3.28.0 =

* Events Manager — the front-end attendee console for a multi-date event
  (an offering/recurring group parent, including a draft/pending/private
  date that still holds seats) is now tabbed one date per child, real links
  switching between them; the active date's panel shows the same
  summary/add-form/Registered-list a single event's roster has always shown.
  A page-level "All dates" export covers every date in one CSV with a
  leading Date column.

= 3.27.0 =

Events Manager — new event statuses:

* Two new manual-only statuses, alongside Cancelled: **Postponed** and
  **Moved online**. A postponed event sells nothing — same as cancelled —
  because the original date is off and no new one is known yet; every
  seat-selling path (`bookability()`, the manual roster add, and the free
  registration form) now refuses it the same way, and a direct/stale POST is
  refused too. A moved-online event stays fully bookable: it still happens,
  on the same date, just virtually.
* The JSON-LD for a postponed or moved-online event emits `EventPostponed` /
  `EventMovedOnline` for `eventStatus`. A postponed (or re-postponed) event
  also gets a `previousStartDate`, captured once — from the front-end
  console, the wp-admin metabox, and now a direct REST `PATCH` to the event's
  status meta too, which previously bypassed the capture entirely.

Events Manager — schema & SEO:

* New filter `anchor_events_schema_node( $node, $event_id )` — runs on every
  JSON-LD node this module assembles (single events, group children, and
  both group-parent/multisession header nodes) just before it is returned.
  Return the (possibly decorated) node array.
* New filter `anchor_events_emit_canonical( $emit, $seo_plugin_active )` —
  this module's own fallback `<link rel="canonical">` on a
  `?anchor_events_month=` calendar URL now stays silent by default whenever
  Yoast, Rank Math, All in One SEO or SEOPress is detected active, since each
  already emits/filters its own canonical for the same URL. A site running
  none of those is unaffected. See EVENTS.md.

Events Manager — shortcodes:

* `[events_list]`'s taxonomy-filter attribute is renamed `event_type` (it was
  named `type`, which read as the *_anchor_event_type* single/offering/
  recurring enum but silently ran a tax_query against the unrelated Event
  Types taxonomy instead). `type=` is kept as a deprecated alias — an
  existing shortcode keeps working unchanged — and now triggers a
  `_doing_it_wrong()` notice (visible only under `WP_DEBUG`) pointing at
  `event_type=`.

Events Manager — admin & console:

* **Closed occurrences** panel on the Events settings tab. A soft-closed
  group-child date whose seats have since all been cancelled/refunded used
  to have no terminal state at all — excluded from every listing forever,
  with no way to remove it. The new panel lists every one and lets you
  delete it; delete is refused while the occurrence still holds an active
  (confirmed/pending/waitlist) seat.
* Recurrence rows can now carry their own `end_date` (via a new `span_days`
  rule key), `tier_id`, and `label`, the same fields a hand-authored
  offering row has. There is no admin UI for these yet — set them via REST,
  a filter, or direct meta — but a value set that way now survives a
  front-end console re-save of a locked recurring event, and a generated
  occurrence is no longer forced to sell every one of the parent's ticket
  tiers regardless of its own date.
* The `event_series` term a group parent auto-mints (`group-{parent_id}`)
  is now noindexed; the taxonomy and its archive stay public and functional
  for a hand-curated series.
* The registrants metabox's attendee table (name, email, guest count) is
  now gated behind the same module capability as the Roster screen and the
  Export button, instead of the looser `edit_post` WordPress applies to the
  metabox itself.
* The front-end console's event title and content, and a manual roster
  add's / the free registration form's attendee name, phone and answers, no
  longer lose a literal backslash on save — they were being unslashed and
  then handed to a WordPress write function (`wp_insert_post()`,
  `update_post_meta()`) that unslashes its input again internally. A value
  saved before this fix is not recoverable; it round-trips correctly from
  the next save.
* The ticket-tiers repeater now ships a hidden `anchor_event_tiers_present`
  marker (mirroring the existing attendee-questions marker), so a save can
  tell "every tier row was deliberately removed" from "this form never
  posted the tiers table at all" — the latter is now a no-op instead of
  silently clearing an event's tiers.

Events Manager — registration:

* A manual roster add now refuses a **cancelled or postponed** event the
  same way it already refused a closed registration window — same "Allow
  over capacity" checkbox to add anyway, logged as `capacity_overfill` with
  reason `status_cancelled` / `status_postponed`.
* New filter `anchor_events_auto_append_registration( true, $post_id )` —
  return `false` to suppress the automatic `[event_registration]` append on
  save. A theme can also opt out wholesale with
  `add_theme_support( 'anchor-events-registration' )`, declaring that it
  renders its own registration UI; either one stops the shortcode being
  appended, and the shortcode itself now renders at most once per event per
  request as a backstop against a double copy of the tag.

Events Manager — WooCommerce / checkout:

* Add-to-cart capacity checks are now cart-wide, not per-line: adding more
  seats for an event already in the cart is compared against what actually
  remains, on both the plugin's own "Register / Add to cart" AJAX endpoint
  and WooCommerce's own add-to-cart validation. A line that is over capacity
  (a stale cart, or a capacity reduction after the add) is now clamped to
  what remains, or removed, instead of left permanently invalid with only a
  notice. The AJAX endpoint's quantity field also enforces its published
  cap (20) server-side; it was previously only an HTML `max` attribute.
  When one event has several lines in the cart (two ticket tiers, say),
  the remaining seats are allocated across those lines in cart order rather
  than each line being compared to the full remainder.
* A ticket tier's sale-window ("Sales open"/"Sales closed") messaging and
  the checks behind it now compare dates in the site's own timezone instead
  of mixing a site-time value with a UTC-parsed one — every boundary used to
  be off by the site's UTC offset.

Events Manager — emails & reminders:

* An order covering more than one event now sends **one confirmation email
  per enabled event**, each gated and built against that event's own
  Confirmation switch and template, rather than resolving a single "primary"
  event for the whole order. A mixed order (confirmation on for event A, off
  for event B) used to silence B's buyer entirely because A was chosen as
  primary. The manual "Resend confirmation" order action follows the same
  per-event rule and now logs one skipped/sent line per event.
* The retry queue's drain now reads the `Outcome` its sender returns instead
  of inferring one from the attempt counter, so a deliberate skip (email
  type switched off, no address, the seat no longer eligible) is retired
  quietly instead of logging an `email_retry_undeliverable` error.
* An abandoned reminder (3 failed attempts) is now distinguishable from a
  reminder simply superseded by a nearer offset; the Upcoming Sends panel
  reports the former as "Failed after 3 attempts" instead of "Past — not
  sent".
* The per-event reminder-override scan is now capped at 500 rows
  (filterable via `anchor_events_reminder_override_scan_limit`), with a
  `reminder_scan_truncated` log entry when the cap is hit, instead of
  running an unbounded query every hour.
  The largest override is found by its own one-row query, so an event
  outside the capped page can no longer be missed.
* A **postponed** event no longer sends or retries reminders for its seats.
  The hourly sweep's "date is off" guard and the queued-retry eligibility
  guard both checked `cancelled` only, so a postponed event with confirmed
  seats kept mailing "…is coming up" for a date that was no longer happening;
  both now call the same `status_is_closed()` check `bookability()` and the
  registration guards already use. Reminders resume automatically once the
  event is no longer postponed. **Moved online** is unaffected — it keeps
  sending, since the event still happens on the same date.

Events Manager — front-end assets:

* Baseline CSS for classes that previously had zero rules in `frontend.css`:
  the single/archive event template containers, the event-series list
  parts, and the WooCommerce ticket/checkout wrapper and state classes
  (sold out, waitlist, closed, upcoming, and the cart error/success
  messages) — layout and spacing only, no colour beyond the existing
  neutral custom properties, no font-family.
* The plugin's minified JS source maps now carry the real source filename
  and full `sourcesContent`, instead of a source named "0" with nothing
  behind it — the maps were unusable in devtools before this.

Events Manager — breaking change for custom code:

* The `anchor_events_seat_status_changed` action no longer fires when a
  status "change" is actually a no-op (e.g. clicking Cancel again on an
  already-cancelled seat). Code that relied on it firing unconditionally on
  every Cancel click, note included, must now check the seat's prior status
  itself if it needs that signal.
* WooCommerce's `send_customer_confirmation()` gained a third parameter,
  `$event_id` — it now builds and sends one confirmation per event rather
  than one combined email for the whole order. A subclass or copy of this
  method must be updated to the new per-event signature.

= 3.26.0 =

Events Manager — access change on WooCommerce sites:

* Every surface that shows or acts on attendee and customer data now resolves
  one capability in one place. On a site with WooCommerce active that capability
  is `manage_woocommerce` (Shop Manager and Administrator hold it); on a site
  without WooCommerce it stays `edit_others_posts`. This already governed the
  Roster screen; it now also governs the `[event_registrants_list]` and
  `[event_manager]` shortcodes and the console's save handler, every "Export CSV"
  link and the export itself, the order actions (Resync order / Mark reviewed /
  Resend confirmation) and their needs-review notice, and the event error log.
* **On a WooCommerce site, a stock Editor loses those screens.** Previously the
  front-end console showed an Editor the same attendee names and emails the
  Roster screen refused them. If your site runs events from a role that does not
  hold `manage_woocommerce`, map the module to your own capability in one line:

      add_filter( 'anchor_events_capability', fn() => 'manage_event_roster' );

  The filter also receives whether WooCommerce is active as its second argument.
  Sites without WooCommerce are unaffected.
* The CSV export now refuses any id that is not a live `event` post — a trashed
  or deleted event no longer exports its attendee list — and the manual seat
  actions (edit / cancel, and the edit panels that show a seat) accept only a
  seat belonging to the event whose link opened them.

Events Manager — breaking change for custom code:

* `Anchor\Events\Registrations::update_status()` and the email senders
  (`send_reminder_email()`, `send_roster_email()`, `send_cancellation_email()`,
  and the WooCommerce buyer/organizer senders) now return an
  `Anchor\Events\Outcome` object instead of a bool. An Outcome is always truthy,
  so `if ( $reg->update_status( ... ) )` will now always take the true branch —
  custom code must use `->is_sent()` / `->is_skipped()` / `->is_failed()`.
  `sent` = it happened, `skipped` = deliberately not done (an email type
  switched off, nothing to send, a status a seat already holds), `failed` = it
  was attempted and rejected. Only `failed` flags an order for review or queues
  a retry.
* Event meta saved before 3.26.0 could lose backslashes (the values were passed
  to `update_post_meta()` already unslashed). Backslashes eaten by those earlier
  saves are not recoverable; values round-trip correctly from the next save.
* `Anchor\Events\WooCommerce::reconcile_order()` has lost its `$clear_review`
  parameter — "Resync order" no longer wipes an order's needs-review flags, it
  re-evaluates them like every other pass and drops only what it re-checked and
  found satisfied, so a refund discrepancy nobody has read survives a resync.
  ("Mark reviewed" still clears everything.) Custom code passing `$seed_flags`
  positionally must drop the now-absent fourth argument.
* A seat move refused only by a ticket-tier quota now reports the reason
  `tier_full` (the event-level shortage keeps `capacity_full`); custom code
  branching on `->reason() === 'capacity_full'` should also handle `tier_full`.
* The `anchor_events_registration_fields` filter is gone. The free registration
  form now asks the event's own Attendee questions and keys each answer by its
  question key, so extra fields are added in that UI rather than in code. Custom
  code hooking the filter no longer runs and must be re-created as questions.

Events Manager — emails:

* The organizer notices (new registration, seats released) now obey the event's
  own Confirmation and Cancellation switches, exactly as the buyer's
  confirmation already did. Turning Confirmation off on an event previously
  silenced the attendee but still mailed the organizer.
* New settings: **Confirmation subject** (`confirmation_subject`), **Refund
  subject** (`refund_subject`) and **Refund email intro** (`refund_intro`). The
  unused `notify_attendee` setting has been retired.
* The shipped default email template now uses the `{brand_bg}`,
  `{brand_surface}`, `{brand_heading}`, `{brand_text}`, `{brand_button}`,
  `{brand_button_text}` and `{logo}` tokens, so the Email Appearance colours and
  logo reach installs that never edited a template. A template you have already
  customised is untouched — the builder shows a notice telling you which tokens
  to add if you want to opt back in.
* The `{join_button}` token is retired: it drew a second button no field
  controlled. It now expands to nothing, so an old saved template that still
  contains it renders cleanly instead of printing the literal token.
* Moving a seat off the waitlist now emails the attendee their confirmation —
  it previously told nobody. The organizer's "New registration" notice is not
  repeated: that seat registered once, when it was created.
* New filter `anchor_events_default_email_template( $html, $type )` — override
  the shipped default body for one email type (`confirmation`, `reminder`,
  `cancellation`, `roster`) without touching the other three.

Events Manager — seats and reminders:

* The seat status transitions `cancelled → waitlist` and `failed → waitlist` are
  now legal. Reviving a seat on an event that is full and has a waitlist puts it
  on the waitlist instead of refusing the transition outright.
* The seat statuses `attended` and `no_show` are read-only rather than gone. A
  site that ran an earlier version may hold seats stored as either; they are
  counted in the roster summary under their own labels and can be moved on to
  Confirmed or Cancelled. Nothing writes them — they are not offered in the
  seat status select and no new seat can be created in either state — and no
  migration rewrites the stored values.
* Reminder offsets are capped at 366 days. A stored offset larger than that is
  clamped when the settings are saved, so a scan can no longer be asked to look
  further ahead than the reminder horizon it actually walks.

