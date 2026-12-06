# RHR WooCommerce Incomplete Order Tracker

**Version 3.3.2** · By [Rubel Hasan Rokib](https://rubelhasanrokib.com/) · Official page: [RHR Incomplete Order Tracker for WooCommerce](https://rubelhasanrokib.com/rhr-incomplete-order-tracker/)

Recover lost sales from WooCommerce checkouts. The plugin captures a customer's name, phone and address the moment they type it on the checkout page, shows every unfinished checkout in a recovery dashboard, checks the customer's courier delivery record, adds floating Call / WhatsApp buttons, and stops repeat or fake orders of the same product.

Built for Bangladeshi e-commerce stores (Bangla digits, BD phone validation, Steadfast / Pathao / RedX) and works on any WooCommerce site.

## Features

### Incomplete checkout capture
- Saves name, phone, email and full address instantly from the checkout form, even if the visitor leaves right away
- Lists only people who reached checkout and did not buy. A customer who completes the order is removed automatically
- Capture rules: phone only, phone + name, or phone + name + address
- Valid Bangladeshi number filter and Bangla digit support
- Works with classic checkout, Checkout Blocks and CartFlows
- One-click **Create Order** from a lead (lands in WooCommerce as Completed after phone confirmation)

### Recovery dashboard
- KPIs, 14-day chart, traffic source (Facebook / TikTok / Google / UTM), top abandoned products, device and peak hours
- Follow-up status, call notes, WhatsApp recovery message template
- Filters, search, pagination, bulk actions and CSV export
- Hot-lead and repeat-customer tags

### Repeat / fake order blocker
- Per-product blocking: the same customer cannot order the same product again but can order a different one
- Optional: block by category or whole store, with a block duration in days
- Recognises the same browser/device even with a new name or phone number
- The order is stopped only when the customer clicks the order button. Checkout is never disabled in advance
- Clean block message with the product name and the shop's Call / WhatsApp buttons
- "Blocked customers" list shows only real repeat attempts, with Unblock / Block actions

### Courier success-rate check
- Steadfast, Pathao and RedX using your own merchant API key and login
- Combined Courier Score on leads and on the WooCommerce Orders list, plus an order meta box
- Automatic check for new orders, with clear daily-limit and error messages

### Floating contact buttons
- Call and WhatsApp buttons with independent left / right position, responsive on mobile

## Requirements
- WordPress 6.2+
- WooCommerce 7.0+ (HPOS / Custom Order Tables compatible)
- PHP 7.4+

## Installation
1. Download the latest ZIP from [Releases](../../releases) (or this repository as ZIP).
2. WordPress admin → **Plugins → Add New → Upload Plugin**, choose the ZIP and activate.
3. Open **Incomplete Orders** in the admin menu and set up the tracker, blocker, courier and contact buttons.

## Privacy and security
- Device identity uses a random browser token plus browser signals, not a hardware ID. No IP / shared Wi-Fi blocking.
- Courier credentials are stored encrypted in the WordPress database.
- All admin actions are protected with nonces and capability checks; public endpoints are rate-limited.
- Data is kept when the plugin is deleted unless **Delete all data on uninstall** is enabled.

## Track every order and grow your store

Recovered orders are only half the job. If you also want your ads to see every real sale, I can set it up for you:

- [Meta Conversion API setup](https://rubelhasanrokib.com/meta-conversion-api/): send confirmed WooCommerce purchases to Facebook
- [Server-side tracking expert](https://rubelhasanrokib.com/server-side-tracking/): sGTM for Meta, TikTok and Google with deduplication
- [GA4 and Google Tag Manager setup](https://rubelhasanrokib.com/ga4-gtm/): full e-commerce tracking
- [Meta Ads management](https://rubelhasanrokib.com/meta-ads/): Facebook and Instagram sales campaigns
- [TikTok Ads management](https://rubelhasanrokib.com/tiktok-ads/): TikTok sales campaigns for e-commerce brands
- [Free WooCommerce Product Filter](https://rubelhasanrokib.com/woocommerce-product-filter-for-free/): my free AJAX filter plugin

Talk to me on [WhatsApp](https://wa.me/8801733518487) or see all services at [rubelhasanrokib.com](https://rubelhasanrokib.com/service/).

## বাংলায় সংক্ষেপে
চেকআউট পেজে কাস্টমার নাম, ফোন ও ঠিকানা লেখার সাথে সাথে প্লাগইনটি তথ্য সেভ করে রাখে। যারা অর্ডার শেষ করেনি শুধু তারাই Incomplete লিস্টে থাকে, ফোনে কনফার্ম করে এক ক্লিকে অর্ডার তৈরি করা যায়। একই কাস্টমার একই প্রোডাক্ট দ্বিতীয়বার অর্ডার করতে পারে না (ফেইক অর্ডার বন্ধ), Steadfast / Pathao / RedX থেকে কুরিয়ার সাকসেস রেট দেখা যায়, আর ওয়েবসাইটে Call ও WhatsApp বাটন যুক্ত হয়।

## Changelog
See [readme.txt](readme.txt).

## License
GPLv2 or later.
