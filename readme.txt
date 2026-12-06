=== RHR WooCommerce Incomplete Order Tracker ===
Contributors: Rubel Hasan Rokib
Requires at least: 6.2
Requires PHP: 7.4
Requires WooCommerce: 7.0
Stable tag: 3.3.2
License: GPLv2 or later
Plugin URI: https://rubelhasanrokib.com/rhr-incomplete-order-tracker/
Author URI: https://rubelhasanrokib.com/


Version 3.3.2 | By Rubel Hasan Rokib

Tracks incomplete WooCommerce checkouts with a recovery dashboard, checks customer delivery success rate on Steadfast / Pathao / RedX, provides floating Call/WhatsApp buttons, and blocks repeat orders.

Installation:
1. Plugins > Add New > Upload Plugin.
2. Upload the ZIP and activate.
3. Admin menu > Incomplete Orders.

Notes:
Browser/device identity is represented by a persistent cryptographically random browser token, not a hardware fingerprint. Clearing cookies, using another browser/device, or privacy tooling can change the token. No IP/shared Wi-Fi blocking is used.


= 3.3.0 =
* Courier: Steadfast daily fraud-search limit (10/day) is detected and shown clearly instead of "login failed"; auto-check stops at 7 per day so manual checks still work; expired session re-login only when really logged out; password-change request from Steadfast shown in admin.
* Courier Score shows "Error / check again" (not "New") when the courier could not be reached; such results are cached only 30 minutes.
* New block message design: one clean card with title, product name, shop number and colourful Call / WhatsApp buttons; theme-proof, responsive, no bullets, new editable title.
* Old default block texts are upgraded automatically.

= 3.2.0 =
* Checkout is never disabled in advance: every normal order goes straight to the Thank You page.
* A repeat order of the same product is stopped only when the customer clicks the order button; the message names the product and shows the shop's Call / WhatsApp number.
* Normal shop carts: the already-ordered product is removed from the cart, so the other products can be ordered right away.
* "Blocked customers" list shows only people who actually tried to order the same product again (with attempts); completed orders are kept as hidden protection history. Unblock / Block from the list.
* Works without the mbstring PHP extension (shared hosting).

= 3.1.0 =
* Order Blocker blocks per product: the same customer cannot order the same product again, but can order a different product. Optional: same category, or the whole store. Optional block duration in days.
* New strong device fingerprint (canvas + WebGL GPU + fonts + screen + system): a repeat buyer is recognised even with another name, another phone number, cleared cookies or Incognito.
* One block record per order with product names and how the person was identified.
* Admins are now tracked and blocked by default so you can test while logged in (setting can switch it off).
* No lead is created while the order is being submitted; a buyer can never be left in Incomplete.
* CartFlows thank-you pages detected; checkout product changes re-run the block check (jQuery events).

= 3.0.1 =
* Purchased customers are removed from the tracker completely (no "Ordered Later" list); only a recovery counter is kept for the dashboard.
* Second order is blocked as soon as the first order is placed (any payment method / status, incl. pending). Failed payment releases the block. Admins are never blocked.
* Blocked message always shows a number (Contact Number, else floating Call/WhatsApp number).
* Customers who already ordered are not saved as incomplete leads again.
* Address capture keeps area/city/district, ignores a pre-selected district, and is sent even if the visitor leaves immediately.
* Blocked-state click guard now only touches order submit buttons (no effect on links, pixels or other scripts).
* Full order sync once after update.

= 3.0.0 =
* New: dashboard (KPIs, 14-day chart, traffic source, top abandoned products, follow-up pipeline, device and peak hours).
* New: Courier success-rate check (Steadfast, Pathao, RedX) with your own merchant login + store order history; Courier Score column on leads and WooCommerce Orders, order meta box, auto-check for new orders.
* New: filters, search, pagination, bulk actions, CSV export, call follow-up status and notes, WhatsApp recovery template, Ordered Later and Recovered tabs.
* New: traffic attribution (Facebook / TikTok / Google / UTM), device, browser, IP, repeat-customer and hot-lead tags.
* New: capture rule, valid Bangladeshi number filter, Bangla digits and labels, ignore admin test checkouts, Order Blocker mode.
* Fix: purchased customers stayed in Incomplete when phone format differed; late tracking request after an order created a new lead; draft orders of Block checkout; leads lost on cached pages (expired nonce); Delete action created an order; Incomplete tab showed all statuses; same-model phones blocked; hard-coded WhatsApp text; missing version number.
* Change: data is kept on plugin delete unless "Delete all data on uninstall" is enabled.

= 1.0.12 =
* Fixed independent Left/Right positioning for Phone and WhatsApp floating buttons.
* Fixed responsive admin header overflow and mobile layout stability.
* Preserved existing tracker, blocker and contact functionality.
