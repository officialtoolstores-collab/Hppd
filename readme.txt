=== HTML Professional Product Description Sync ===
Contributors: Urii (original.trading)
Tags: woocommerce, product description, mobile, content sync, webhook, WPML
Requires at least: 6.2
Tested up to: 6.6
Requires PHP: 7.4
Stable tag: 1.8.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

== Description ==
HTML Product Description Sync for WooCommerce allows you to maintain **dual versions** of each product description – one for desktop (PC/Responsive) and one optimized for **mobile**. It automatically serves the appropriate version based on device, enhancing user experience on mobile devices without sacrificing desktop content quality.

The plugin can connect to an **external content service** (Original Trading content platform) to fetch professional HTML descriptions for your products. You can search for a product in the external database, request a detailed description (and optional short description, specifications, and images), and have it delivered to your store via webhook. The fetched content is then stored in your product’s fields, including an optional short description (WooCommerce excerpt) and a “Specifications” tab content. All external media (images, videos) can be **localized** (downloaded to your media library) automatically, so your product page is self-contained.

**Key Features:**
- Separate **PC and Mobile** product descriptions with automatic device detection and switching.
- Optionally generate or fetch a **Short Description** (WooCommerce excerpt) for each product from the external service.
- **Specifications Tab**: import HTML specifications and display them in a separate tab on the product page.
- Import product **images/gallery** from the external content service and set the first image as the product’s featured image.
- Fully integrated with WooCommerce – all content is stored as part of the product, so if you deactivate the plugin, your last saved descriptions remain.
- Compatible with WPML and Polylang for multilingual stores. The plugin will map incoming content to the corresponding translated product (if the external service provides content in multiple languages).
- Respects WordPress security and performance guidelines: external requests use the WordPress HTTP API with proper sanitation, and all incoming HTML is sanitized (unsafe tags stripped) before saving.

**Important:** The plugin itself is free, but the content service (Original Trading Content platform) is a **paid service**. You will need an API token and a subscription or credits on the service to fetch product descriptions. Without an API token, you can still use the plugin’s dual description functionality manually (entering your own PC and mobile content).

== Installation ==
1. **Upload and Activate:** Install the plugin through the WordPress plugins screen (search for "HTML Product Description Sync"), or upload the plugin ZIP file via **Plugins > Add New** and activate it.
2. **Requirements:** Make sure WooCommerce is installed and activated. This plugin requires WooCommerce (version 7.0 or higher) and WordPress 6.2 or higher. Also, ensure your PHP version is 7.4 or above.
3. After activation, go to **WooCommerce > HTML Product Page Sync** settings (under the WooCommerce menu in wp-admin).
4. **Configure API Token:** In the settings page, input your API Token (Bearer) obtained from the Original Trading content service (see “Getting Started with the External Service” below). Check “Status” to enable the integration and save changes.
5. Adjust other settings as needed:
   - *Log Level:* By default, set to “error” or “info”. For debugging, you can use “debug” to log detailed information to the error log.
   - *Module Control Language:* If your site is multilingual, you can specify which language is used to control plugin operations and incoming content.
   - *Appearance – Specs zebra gray:* Choose the background color for alternating rows in the Specifications table on product pages.
   - *Incoming Media options:* enable or disable downloading **Specifications HTML** and **Main product images** from the external service by default. (You can still toggle these per-request in the product editor.)
   - *Also localize videos:* If enabled, the plugin will download any videos (mp4/webm) included in the HTML content to your media library. Only enable if your hosting supports storing larger video files.
6. Click **Save Changes**.

== Usage ==
Once the plugin is configured, you can use it while editing WooCommerce products:
1. **Dual Descriptions Meta Box:** Edit any product and scroll down to find “**Device Descriptions (PC / Mobile) & Loader**” meta box. There you will see two text areas for **PC Description** and **Mobile Description**. You can manually enter or paste different content for each device variant. Make sure to check “Enable PC description override” and/or “Enable Mobile description override” to use these custom fields on the frontend. (If a particular box is unchecked or left empty, the plugin will fall back to the default WooCommerce description for that device.)
   - *Previewing:* To preview how your custom descriptions look, you can append `?force_device=pc` or `?force_device=mobile` to the product page URL in your browser to simulate that device type:contentReference[oaicite:10]{index=10}:contentReference[oaicite:11]{index=11}.
2. **Specifications Tab:** In the same meta box, there is a field **Specifications (HTML)** with a WordPress editor. You can paste or compose HTML (like a table of product specs) here. Check “Enable Specifications tab override” to add a “Specifications” tab on the product page. The content will be sanitized and displayed in a new tab after the Description tab.
3. **Fetching from External Service:** Below the manual fields, you will see a section **“Download description from <COT>”** (COT = Content Original Trading):
   - **Search product:** Use the search bar to find your product in the external content database. Start typing a product name or model; after 2 or more characters, a suggestion list will appear. Select the appropriate item from the list. You can click **Preview** next to an item to open the external content page in a new tab:contentReference[oaicite:12]{index=12}:contentReference[oaicite:13]{index=13}.
   - **Select content to download:** Choose which elements to import by toggling the checkboxes:
     - *Short description:* if checked, the service will generate a summary (excerpt) and the plugin will set it as the WooCommerce short description (excerpt) for the product.
     - *Specifications (HTML):* if checked, and if the service provides a specifications section, it will be imported into the Specifications tab field.
     - *Images/Thumbs:* if checked, the main product images from the external content will be downloaded to your media library. The first image will become the product’s featured image, and others will be added to the product gallery.
   - **Download description:** Click the **Download description** button. If your API token is set and the module is enabled, the request will be sent to the external service:contentReference[oaicite:14]{index=14}. You’ll see a status message below the button.
     - If successful (`Request accepted`), the content is being fetched. Within a few seconds, the external service will push the content to your site (via webhook) and the plugin will populate the fields. You may need to **refresh the product editor page** after a moment to see the new content filled in (PC Description, Mobile Description, etc., plus images in the gallery).
     - If there’s an error (e.g., no credits, or no connection), you’ll see an error message in red. Check that your API token is correct and that you have enough credits on the service.
4. **Save Product:** After the external content is loaded (or you’ve manually edited the descriptions), update/save the product. The custom descriptions and specs (if enabled) will now display on the product page on the front-end. The plugin will automatically serve the PC or Mobile version depending on the visitor’s device, and add the Specifications tab if available.

== Frequently Asked Questions ==
**Q1: Do I need an account to use this plugin’s content download feature?**  
Yes. You need an account on the Original Trading content platform. In the plugin settings, you must enter the API token associated with your account. The plugin itself is free to use (you can manually set dual descriptions without any account), but fetching content from the external service requires purchasing a content package or subscription on that platform.

**Q2: What happens if I activate the plugin without an API token?**  
The plugin’s manual dual-description functionality will still work. You can provide PC and mobile descriptions yourself. However, the “Download description” feature will be disabled. In the product editor meta box, the download button will be grayed out with a note to enable the module and set an API token:contentReference[oaicite:15]{index=15}.

**Q3: Is the content fetched automatically for all products?**  
No. You choose when to fetch content for a specific product by using the meta box on the product edit page. The plugin does not automatically overwrite any product data without your request. This ensures you have control over which products use the external content.

**Q4: How does the plugin decide which description to show?**  
The plugin uses device detection. By default, it tries to detect mobile browsers (using user agent and an optional Mobile_Detect library). Mobile visitors will see the Mobile Description (if provided and enabled), while desktop and tablet visitors see the PC Description. You can also force a preview by adding `?force_device=mobile` or `?force_device=pc` to the URL when viewing the product as an admin.

**Q5: Will the dual descriptions show in product edit previews or other areas?**  
In the WordPress admin Product edit screen, you will always see the standard content editor (which reflects the main description field). The plugin’s custom descriptions are separate fields. On the front-end product page, the Description tab is overridden by the PC or Mobile content. Other areas (like short description on archive pages) remain unchanged unless you explicitly fetched a short description (which populates the WooCommerce excerpt field).

**Q6: Does this plugin support multiple languages?**  
Yes. The plugin is WPML/Polylang compatible. If your site has translated products, the external service’s content can be mapped to each translation. For example, if you request a description for product ID 100 in French, the plugin will attempt to find the corresponding French translation of that product in WooCommerce and update its fields. You should ensure the “Module control language” setting is set to your default language (or leave blank to use site default). The plugin’s interface is translation-ready (with .po/.mo files included for several languages).

**Q7: What about SEO – is duplicate content an issue?**  
Using separate mobile/desktop HTML content does not create duplicate URLs, so it should not harm SEO. The plugin adds a `<meta name="robots" content="noindex">` tag when you use the `force_device` parameter to avoid those previews being indexed:contentReference[oaicite:16]{index=16}. The content itself is served at the same URL; only the HTML differs based on device. It’s similar to responsive design techniques, but here you have full control to tailor content per device.

== Screenshots ==
1. **Settings Page – HTML Product Description Sync:** Allows input of API Token and toggling features like short descriptions, spec imports, and image localization.
2. **Product Editor Meta Box:** Shows the dual description fields (PC & Mobile), Specifications HTML field, and the “Download description from COT” interface for searching and importing external content.

== Changelog ==
= 1.8.0 =
* Initial release on WordPress.com Marketplace (based on existing plugin version 1.8.0).
* Dual descriptions for WooCommerce products (PC and Mobile).
* Integration with Original Trading content service for on-demand product descriptions (short/full), specs, and images via API/webhook.
* WPML compatibility for content updates in different languages.
* Automatic media localization: download images (and videos if enabled) to local library.
* Added Specifications tab feature.

== Upgrade Notice ==
= 1.8.0 =
Please configure your API token in the settings to use the content download features. This update ensures compliance with marketplace guidelines (proper sanitization, text domain changes, etc.). It is recommended to refresh permalinks after activation if you experience 404 issues on product pages (due to new REST API endpoint for webhooks).
