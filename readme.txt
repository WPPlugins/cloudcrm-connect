=== CloudCRM Connect ===
Tags: crm, contact-form, product-catalog, orders
Requires at least: 6.8
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.0.5
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Connect WordPress to CloudCRM for contact forms, product catalogs, quote requests, and guest checkout.

== Description ==

CloudCRM Connect displays the products and services you publish for your WordPress website. Visitors can submit contact and quote requests or place orders through the guest shop. Check connection and transfer status from the WordPress dashboard.

The plugin requires a CloudCRM account with Digitalwerk Oberland. Features depend on the CloudCRM plan and permissions granted to the website. Contact requests and tickets are available from the Smart plan, and website orders from the Pro plan. The guest shop handles orders in EUR for Germany, using the shipping and payment options approved in CloudCRM.

== External services ==

= CloudCRM =

The plugin connects via HTTPS to https://cloudcrm.dwoberland.de/api/v1/connect/index.php. An administrator establishes the connection with a website API key. Status checks and catalog requests use credentials assigned to that website. When a visitor submits an enabled form or places an order, their contact, quote, or order details are sent to CloudCRM, including addresses and items needed for the transaction. CloudCRM returns published catalog data, order calculations, and processing confirmations.

* [CloudCRM and Digitalwerk Oberland](https://www.digitalwerk-oberland.de/cloudcrm)
* [Privacy policy](https://www.digitalwerk-oberland.de/datenschutz.php)
* [Terms and conditions](https://www.digitalwerk-oberland.de/agb.php)

= Stripe =

If the merchant has configured and enabled online payment for the website, the buyer can select Stripe at checkout. CloudCRM creates a Stripe Checkout session using the order reference, email address, items, and amount. The buyer enters payment details on Stripe’s own checkout page.

* [Stripe](https://stripe.com/)
* [Privacy policy](https://stripe.com/privacy)
* [Legal terms](https://stripe.com/legal)

== Installation ==

1. Prepare a website with HTTPS, WordPress 6.8 or later, and PHP 8.1 or later with Sodium and Mbstring.
2. Install and activate CloudCRM Connect from the WordPress Plugins screen.
3. In CloudCRM, open **Unternehmen → API-Zugriff → CloudCRM Connect**, enter the exact HTTPS address of your WordPress website, and create a website API key.
4. In WordPress, open **Connect → Verbindung**, enter the website API key, and check the connection.
5. Approve the website and required modules in CloudCRM. Refresh the connection status in WordPress and enable the modules.
6. Add the blocks or shortcodes `[cloudcrm_contact]`, `[cloudcrm_catalog]`, `[cloudcrm_quote]`, and `[cloudcrm_shop]` to your pages.

WP-Cron must run regularly to retry pending transfers and clean up expired data.

== Privacy ==

Forms and the cart use a required session with a maximum lifetime of 24 hours. After processing is confirmed, the plugin keeps the operation ID, hash, and result for reconciliation. Personal data in the local transfer payload is removed at that point. Data from failed transfers is cleaned up after 30 days when WP-Cron is running. The WordPress privacy tools include local personal data in exports and erasure. Data sent to CloudCRM is managed there. Uninstalling the plugin removes local credentials. The website API key can be revoked in CloudCRM.

== Frequently Asked Questions ==

= Where can I find support and plugin information? =

Open **Connect → Support** for published helpCRM articles. For support requests, create a ticket in CloudCRM. **Connect → Sicherheit** shows the connection status and available evidence of Sentinel enforcement at the CloudCRM API gateway.

A signed status check for an existing CloudCRM connection is scheduled every five minutes using WP-Cron. **Connect → Sicherheit** shows the last run, the next scheduled check, and the age of the Sentinel evidence. WordPress administrators see a warning in the dashboard if the connection needs attention. If automatic WP-Cron spawning is disabled, the hosting scheduler must run the pending WordPress events.


== Changelog ==

= 1.0.5 =
* Place Support directly before Information in the WordPress admin navigation.
* Open helpCRM articles in a new tab so the WordPress admin screen stays open.

= 1.0.4 =
* Show the actual WP-Cron invocation independently of the last automatic Connect check.
* Add a Support tab and contextual links to published helpCRM articles.

= 1.0.3 =
* Use plugin-specific identifiers and migrate existing local settings and transfers.
* Add signed WP-Cron connection checks, Sentinel status and WordPress dashboard warnings.
* Improve recovery when local pairing credentials are missing or unreadable.

= 1.0.0 =
* Initial stable release with a contact form, product and service catalog, quote requests, and guest checkout.
* Fixed CloudCRM service address with connection, transfer, and security status.
* Plugin information with contact, license, help, and privacy links.
