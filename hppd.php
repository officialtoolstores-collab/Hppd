<?php
/**
* Plugin Name: HTML Product Page Sync
* Plugin URI:  https://wordpress.org/plugins/hppd/
* Description: WooCommerce plugin that adds responsive product descriptions. Connects to an external service for single description requests, receives webhooks with HTML, and can localize media. WPML/Polylang-ready.
* Version:	1.8.0
* Author:	Urii
* Author URI:  https://content.original.trading/
* License:	GPL-2.0-or-later
* License URI: https://www.gnu.org/licenses/gpl-2.0.html
* Text Domain: hppd
* Domain Path: /languages
* Requires at least: 6.2
* Requires PHP: 7.4
* Tested up to: 6.6
* WC requires at least: 7.0
* WC tested up to: 9.2
*/

if (!defined('ABSPATH')) exit;

// Exit if WooCommerce is not active

$wc_plugin = trailingslashit(WP_PLUGIN_DIR) . 'woocommerce/woocommerce.php';

if ( !in_array($wc_plugin, wp_get_active_and_valid_plugins())

	&& !in_array($wc_plugin, wp_get_active_network_plugins())) {

	return;

}


	add_action('before_woocommerce_init',
	function ()
	{

		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {

			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(

				'custom_order_tables',

				__FILE__,

				true // "true" = compatible

			);

		}

	}
	);

	
	
	class hppd_Module
{
	const OPT_GROUP = 'hppd_options';
	const MENU_SLUG = 'hppd-settings';
	const REST_NS = 'html-description/v1';
	const REST_WEBHOOK = 'webhook';
	const NONCE_TABLE = 'hppd_nonce';
	const WINDOW_SEC = 300;
	// Fixed endpoint for receiving requests
	const API_URL_POST = 'https://content.original.trading/index.php?route=api/connect_my_store';
	// Base for catalog GET endpoints (search / manufacturers/...)
	const API_URL_BASE = 'https://content.original.trading/index.php';
	// Base for Media Downloads
	const API_IMG_BASE = 'https://content.original.trading/';	
	
	private $defaults = [

		'status'			=> 0,

		'api_token'		=> '',

		'short_desc_req' => 0,

		'log_level'		=> 'info',
		
		'allow_video_local' => 1,

		'request_type'	=> 'descriptions',

		'remote_asset_base' => 'https://content.original.trading/',

		'control_locale'	=> '',

		'tokens_left'		=> null,

		'specs_css' => '',

		'load_specs'		=> 1, // request + accept specs HTML

		'load_thumbs'	=> 1,
		];	
	
		/**
		 * Boots the module by registering activation hooks, i18n, admin UI, REST routes,
		 * AJAX handlers, WooCommerce filters/tabs, and optional Mobile_Detect loader.
		 *
		 * @return void
		 */
	public function __construct()
	{

		 
		register_activation_hook(__FILE__, [$this, 'activate']);
		add_action('init', [$this, 'i18n']);		// Settings
		add_action('admin_menu',  [$this, 'admin_menu']);
		add_action('admin_init',  [$this, 'register_settings']);
		add_action('hppd_run_localization', [$this, 'run_localization_job'], 10, 2);
		add_action('wp_ajax_hppd_usage_tokens', [$this, 'ajax_usage_tokens']);
		add_action('wp', [$this, 'hppd_maybe_attach_slider_script']); // Front-end conditional

		// REST webhook
		add_action('rest_api_init',

			function ()
			{

				register_rest_route(self::REST_NS, '/' . self::REST_WEBHOOK, [

						'methods'  => WP_REST_Server::CREATABLE,

						'callback' => [$this, 'handle_webhook'],

						'permission_callback' => [$this, 'rest_webhook_permission'],

						'args'				=> $this->webhook_args_schema(),

					]);

			});
		add_filter('plugin_action_links_' . plugin_basename(__FILE__), [$this, 'plugin_action_links']);		add_filter('the_content', [$this, 'filter_product_content'], 99);
		add_filter('woocommerce_product_tabs', [$this, 'override_description_tab'], 20);
		add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
		/* Frontend: Specifications tab */

		add_filter('woocommerce_product_tabs', [$this, 'add_specifications_tab'], 25);
		// Metabox + remote loader UI
		add_action('add_meta_boxes',	[$this, 'add_product_metabox']);
		add_action('save_post_product', [$this, 'save_product_meta'], 10, 3);
		// Admin - ajax
		add_action('wp_ajax_hppd_remote_search',	[$this, 'ajax_remote_search']);
		add_action('wp_ajax_hppd_remote_download', [$this, 'ajax_remote_download']);
	}



	/**
	 * Defines the REST payload schema for incoming webhook requests.
	 * Centralized to keep validation consistent across handlers.
	 *
	 * @return array Array compatible with register_rest_route() 'args'.
	 */

	private function webhook_args_schema(): array
	{

		return [

			'request_id' => [

				'required'		=> false,

				'type'			=> 'string',

				'sanitize_callback' => 'sanitize_text_field',

				'validate_callback' =>

				static function ($v)
				{

					// UUID v1–v5

					return is_string($v) &&

					preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $v);

				},

			],

			'short_desc' => ['required' => false, 'type' => 'string'],

			'product_id' => [

				'required'		=> false,

				'type'			=> 'integer',

				'sanitize_callback' => 'absint',

			],
			'server_product_id'	=> ['required' => false, 'type' => 'integer', 'sanitize_callback' => 'absint'],
			// languge

			'language_code' => [

				'required'		=> false,

				'type'			=> 'string',

				'sanitize_callback' => 'sanitize_text_field',

			],
			

			'callback_url' => [

				'required'		=> false,

				'type'			=> 'string',

				'sanitize_callback' =>

				static function ($v)
				{

					$v = trim((string)$v);

					return filter_var($v, FILTER_VALIDATE_URL) ? $v : '';

				},

			],
			// all html content - base64

			'pc_description_html_b64'  => ['required' => false, 'type' => 'string'],

			'mob_description_html_b64' => ['required' => false, 'type' => 'string'],

			'specs_html_b64'			=> ['required' => false, 'type' => 'string'],

		];

	}
	
	/**
	 * Authorization callback for the webhook endpoint.
	 * Allows bearer-authenticated requests, or "guest" requests within a pending window.
	 *
	 * @param WP_REST_Request $req Incoming request object.
	 * @return true|WP_Error True if authorized, WP_Error otherwise.
	 */
	public function rest_webhook_permission( WP_REST_Request $req )
	{
		$opts = $this->get_opts();

		if ( empty( $opts['status'] ) ) {

			return new WP_Error( 'hppd_disabled', 'Module is disabled.', [ 'status' => 403 ] );

		}		$raw = (string) $req->get_body();

		$data = json_decode($raw, true);

		if (is_array($data) && isset($data['event']) && $data['event'] === 'connect_my_store.verify') {

			$this->log('debug', 'webhook: permission verify-handshake', [

					'challenge_snip' => substr((string)($data['challenge'] ?? ''), 0, 8),

				]);

			return true;

		}		$request_id = '';

		if (is_array($data)) {

			$request_id = (string)($data['request_id'] ?? $data['x_request_id'] ?? '');

		}		$pending = $request_id ? $this->get_pending_request_row( $request_id ) : null;

		$guest_ok = $pending ? $this->guest_window_ok( $pending ) : false;
		

		$expected_token = (string) ( $opts['api_token'] ?? '' );

		$bearer_token = '';

		$hdr_auth	= (string) $req->get_header( 'authorization' );

		if ( $hdr_auth && preg_match( '/Bearer\s+(.+)/i', $hdr_auth, $m ) ) {

			$bearer_token = trim( (string) $m[1] );

		}

		$token_ok = ( $expected_token !== '' ) && (

			( $bearer_token !== '' && hash_equals( $expected_token, $bearer_token ) )

		);
		

		if ( $guest_ok || $token_ok ) {

			$this->log( 'debug', 'webhook: permission ok', [

					'request_id' => $request_id,

					'path'		=> $token_ok ? 'hmac' : 'guest',

					'bearer'	=> $this->redact_token( $bearer_token ),

				]);

			return true;

		}
		

		$this->log( 'error', 'webhook: permission denied', [

				'request_id'	=> $request_id,

				'guest_ok'	=> $guest_ok ? 1 : 0,

				'token_ok'	=> $token_ok ? 1 : 0,

				'expected_tok' => $this->redact_token( $expected_token ),

				'got_bearer'	=> $this->redact_token( $bearer_token ),

			]);
		return new WP_Error( 'hppd_unauthorized', 'Unauthorized.', [ 'status' => 403 ] );

	}

	/**
	 * Returns the plugin’s default CSS for the “Specifications” tab.
	 *
	 * Scopes all rules under the #tab-hppd_specs container to avoid collisions
	 * with theme/CMS styles and includes a compact ≤640px responsive tweak.
	 *
	 * @return string CSS block to be printed inline.
	 */	
	private function default_specs_css(): string {
	return <<<'CSS'
	/* HPPD Specifications — default styles */
	#tab-hppd_specs{
	--hppd-specs-zebra:#f3f4f6;
	--hppd-specs-white:#fff;
	--hppd-specs-br:#e2e8f0;
	--hppd-specs-head:#f3f4f6;
	--hppd-specs-text:#0f172a;
	--hppd-specs-muted:#475569;
	}
	#tab-hppd_specs .hppd-specs__group{
	width:100%; table-layout:fixed;
	border-collapse:separate; border-spacing:0;
	border:1px solid var(--hppd-specs-br); border-radius:12px;
	background:#fff; overflow:hidden; margin:18px 0;
	box-shadow:0 1px 4px rgba(16,24,40,.06);
	position:relative;
	}
	#tab-hppd_specs .hppd-specs__group thead{ position:relative; }
	#tab-hppd_specs .hppd-specs__group thead::before{
	content:""; position:absolute; inset:0;
	background:var(--hppd-specs-head);
	border-bottom:1px solid var(--hppd-specs-br);
	border-radius:12px 12px 0 0; z-index:0;
	}
	#tab-hppd_specs .hppd-specs__group thead td{
	position:relative; z-index:1;
	background:transparent !important;
	padding:14px 16px; font-weight:700; font-size:16px; color:var(--hppd-specs-text);
	}
	#tab-hppd_specs .hppd-specs__group tbody tr:nth-child(odd) td{ background:var(--hppd-specs-white); }
	#tab-hppd_specs .hppd-specs__group tbody tr:nth-child(even) td{ background:var(--hppd-specs-zebra); }
	#tab-hppd_specs .hppd-specs__group tbody td{
	padding:12px 16px; border-bottom:1px solid var(--hppd-specs-br);
	font-size:15px; line-height:1.45; color:#1f2937; vertical-align:top; word-break:break-word;
	}
	#tab-hppd_specs .hppd-specs__group tbody tr:last-child td{ border-bottom:none; }
	#tab-hppd_specs .hppd-specs__group tbody td:first-child{
	font-weight:600; color:var(--hppd-specs-muted);
	}
	@media (max-width:640px){
	#tab-hppd_specs .hppd-specs__group tbody tr{ display:block; }
	#tab-hppd_specs .hppd-specs__group tbody td{ display:block; width:auto; }
	#tab-hppd_specs .hppd-specs__group tbody td:first-child{ border-bottom:0; }
	}
	CSS;
	}

	/**
	 * Resolves the effective CSS for the “Specifications” tab.
	 *
	 * Loads custom CSS from plugin options (key: 'specs_css'); if empty, falls back
	 * to {@see self::default_specs_css()}. The final CSS is passed through
	 * {@see self::sanitize_css_block()} before output.
	 *
	 * @return string Sanitized CSS ready for rendering.
	 */
	private function get_specs_css(): string {
		$opts = $this->get_opts();
		$css  = trim((string)($opts['specs_css'] ?? ''));
		if ($css === '') $css = $this->default_specs_css();
		return $this->sanitize_css_block($css); // 
	}

	/**
	 * Enqueue admin assets for the plugin on specific WooCommerce admin screens.
	 *
	 * Loads plugin admin styles and localizes data for the admin script only on:
	 *  - The plugin settings screen: `woocommerce_page_{self::MENU_SLUG}`.
	 *  - Product edit screens (`post.php` / `post-new.php`) when the post type is `product`.
	 * @hook admin_enqueue_scripts
	 *
	 * @param string $hook The current admin page hook suffix passed by WordPress.
	 * @return void
	 */
	public function enqueue_admin_assets($hook)
	{
		$is_settings_page = ($hook === 'woocommerce_page_' . self::MENU_SLUG);
		$is_product_edit  = in_array($hook, ['post.php', 'post-new.php'], true);
		if ($is_product_edit) {
			$screen = function_exists('get_current_screen') ? get_current_screen() : null;
			if (!$screen || $screen->post_type !== 'product') $is_product_edit = false;
		}
		if (!$is_settings_page && !$is_product_edit) return;

		$base_url = plugin_dir_url(__FILE__)  . 'assets/';
		$base_dir = plugin_dir_path(__FILE__) . 'assets/';

		
		$css_file = 'hppd.css';
		

		$ver_css  = file_exists($base_dir . $css_file) ? filemtime($base_dir . $css_file) : '1.0.0';
		

		wp_enqueue_style ('hppd', $base_url . $css_file, [], $ver_css);

	}


	/**
	 * Attach inline slider script only if _hppd_description contains `.slider`.
	 */
	public function hppd_maybe_attach_slider_script(): void
	{
		if ( ! function_exists('is_product') || ! is_product() ) return;

		$pid = get_queried_object_id();
		if ( ! $pid ) return;

		// Read ONLY _hppd_description (per requirement)
		$html = (string) get_post_meta($pid, '_hppd_description', true);
		if ($html === '') return;

		// Check for class="... slider ..." (quotes agnostic), or a defensive fallback for `.slider`
		if (preg_match('/class\s*=\s*(["\'])[^\1]*\bslider\b[^\1]*\1/i', $html) || strpos($html, '.slider') !== false) {
			add_action('woocommerce_after_single_product', [$this, 'hppd_print_slider_inline_script'], 99);
		}
	}

	/**
	 * Prints a compact inline script:
	 * - Autoplay starts only when the slider is sufficiently visible in viewport (IO-based).
	 * - Pauses on hover and when the tab is hidden.
	 * - Supports manual Prev/Next and keyboard arrows, with autoplay reset after manual nav.
	 * - Safe if multiple `.slider` instances exist on the page.
	 */
	public function hppd_print_slider_inline_script(): void
	{ 
	?><script>
	(function(){
	  // ======= CONFIG (edit if needed) =======
	  var AUTOPLAY_DELAY = 4000;		// ms between slides
	  var VIEWPORT_START = 0.6;		// start autoplay when >= 60% visible
	  var VIEWPORT_STOP  = 0.25;		// stop autoplay when <= 25% visible

	  function initSliders(root){
		(root || document).querySelectorAll('.slider').forEach(function(slider){
		if (slider.dataset.sliderInited === '1') return; // prevent double init
		slider.dataset.sliderInited = '1';

		var slides = slider.querySelectorAll('.slide');
		var i = 0;
		if (slides.length) slides[i].classList.add('active');

		var prev = slider.querySelector('.prev');
		var next = slider.querySelector('.next');

		function show(n){
			if (!slides.length) return;
			slides[i].classList.remove('active');
			i = (n + slides.length) % slides.length;
			slides[i].classList.add('active');
		}

		// Manual controls + reset autoplay timing
		function resetAutoplay(){ stop(); start(); }
		if (prev) prev.addEventListener('click', function(){ show(i - 1); resetAutoplay(); });
		if (next) next.addEventListener('click', function(){ show(i + 1); resetAutoplay(); });

		// Autoplay state
		var timer = null, running = false;
		var visible = false;				// controlled by IntersectionObserver
		var hovered = false;
		var hidden  = document.hidden;

		function canPlay(){
			if (slides.length <= 1) return false;
			if (hidden) return false;
			if (hovered) return false;
			return visible;
		}
		function start(){
			if (running || !canPlay()) return;
			running = true;
			timer = setInterval(function(){ show(i + 1); }, AUTOPLAY_DELAY);
		}
		function stop(){
			running = false;
			if (timer) { clearInterval(timer); timer = null; }
		}

		// Pause on hover
		slider.addEventListener('mouseenter', function(){ hovered = true;  stop(); });
		slider.addEventListener('mouseleave', function(){ hovered = false; start(); });

		// Page visibility
		document.addEventListener('visibilitychange', function(){
			hidden = document.hidden;
			if (hidden) stop(); else start();
		});

		// Viewport visibility
		if ('IntersectionObserver' in window) {
			var io = new IntersectionObserver(function(entries){
			entries.forEach(function(entry){
				var ratio = entry.intersectionRatio;
				var wasVisible = visible;
				if (!wasVisible && ratio >= VIEWPORT_START) { visible = true;  start(); }
				else if (wasVisible && ratio <= VIEWPORT_STOP) { visible = false; stop(); }
			});
			}, { root: null, threshold: [0, VIEWPORT_STOP, VIEWPORT_START, 1] });
			io.observe(slider);
		} else {
			// Fallback: treat as visible when IO is unavailable
			visible = true;
		}

		// Keyboard navigation
		if (!slider.hasAttribute('tabindex')) slider.setAttribute('tabindex','0');
		slider.addEventListener('keydown', function(e){
			if (e.key === 'ArrowLeft')  { e.preventDefault(); show(i - 1); resetAutoplay(); }
			if (e.key === 'ArrowRight') { e.preventDefault(); show(i + 1); resetAutoplay(); }
		});

		start();
		});
	  }

	  if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function(){ initSliders(document); });
	  } else {
		initSliders(document);
	  }

	  // Optional: initialize sliders added later by dynamic builders
	  if ('MutationObserver' in window) {
		var mo = new MutationObserver(function(muts){
		muts.forEach(function(m){
			m.addedNodes && m.addedNodes.forEach(function(n){
			if (n.nodeType === 1 && (n.matches && (n.matches('.slider') || n.querySelector && n.querySelector('.slider')))) {
				initSliders(n);
			}
			});
		});
		});
		mo.observe(document.body, { childList: true, subtree: true });
	  }
	})();
	</script><?php
	}



	 /**
	 * Sanitizes rich HTML payload for product descriptions.
	 * Removes dangerous tags, sanitizes inline and <style> CSS, and applies kses allowlist.
	 *
	 * @param string $html Raw HTML fragment.
	 * @return string Safe HTML fragment.
	 */
	public function sanitize_html_payload(string $html): string
	{

		$html = (string)$html;
		// 0) Hard - drop obviously dangerous elements regardless of allowlist

		$html = preg_replace('~</?(script|iframe|object|embed|link|meta|base|form)\b[^>]*>~i', '', $html);
		// 1) Sanitize content of each < style>...</style > block

		$html = preg_replace_callback('~<style\b([^>]*)>(.*?)</style>~is',

			function ($m)
			{

				$attrs	= $m[1] ?? '';

				$css		= $m[2] ?? '';
				$css		= $this->sanitize_css_block($css);
				// Rebuild sanitized < style > tag (keep only safe attrs)

				$safe_attrs = [];

				if (preg_match('~\btype=(["\'])(.*?)\1~i', $attrs, $am) && in_array(strtolower($am[2]), ['text/css', ''], true)) {

					$safe_attrs[] = 'type="text/css"';

				}

				if (preg_match('~\bmedia=(["\'])(.*?)\1~i', $attrs, $mm)) {

					$media = trim($mm[2]);

					if ($media !== '') $safe_attrs[] = 'media="' . esc_attr($media) . '"';

				}

				$attr_str = $safe_attrs ? ' ' . implode(' ', $safe_attrs) : '';
				return '<style' . $attr_str . '>' . $css . '</style>';

			}, $html);
		// Sanitize inline style attributes using the same CSS sanitizer

		$html = preg_replace_callback('~\sstyle=(["\'])(.*?)\1~is',

			function ($m)
			{

				$clean = $this->sanitize_css_block($m[2] ?? '');

				return ' style="' . esc_attr($clean) . '"';

			}, $html);		// 2) Allowed tags / attrs (containers, text, images, and < style > )

		$allowed = [

			'section'	=> ['class' => true, 'id' => true, 'style' => true],

			'div'	=> ['class' => true, 'id' => true, 'style' => true],

			'span'	=> ['class' => true, 'id' => true, 'style' => true],

			'p'	=> ['class' => true, 'id' => true, 'style' => true],

			'h1'	=> ['class' => true, 'id' => true, 'style' => true],

			'h2'	=> ['class' => true, 'id' => true, 'style' => true],

			'h3'	=> ['class' => true, 'id' => true, 'style' => true],

			'h4'	=> ['class' => true, 'id' => true, 'style' => true],

			'h5'	=> ['class' => true, 'id' => true, 'style' => true],

			'h6'	=> ['class' => true, 'id' => true, 'style' => true],

			'strong' => ['class' => true, 'style' => true],

			'b'	=> ['class' => true, 'style' => true],

			'em'	=> ['class' => true, 'style' => true],

			'i'	=> ['class' => true, 'style' => true],

			'small'  => ['class' => true, 'style' => true],

			'sup'	=> ['class' => true, 'style' => true],

			'sub'	=> ['class' => true, 'style' => true],

			'ul'	=> ['class' => true, 'id' => true, 'style' => true],

			'ol'	=> ['class' => true, 'id' => true, 'style' => true],

			'li'	=> ['class' => true, 'id' => true, 'style' => true],

			'br'	=> [],

			'picture'	=> ['class' => true, 'id' => true, 'style' => true],

			'source'	=> ['class' => true, 'id' => true, 'srcset' => true],
			
			'video'	=> ['class' => true,
			'id' => true,
			'srcset' => true,
			'src'=>true,
			'width'=>true,
			'height'=>true,
			'loop'=>true,
			'mute'=>true,
			'poster'=>true,
			'tabindex'=>true,
			'autoplay'=>true,
			],

			'img' => [

				'src'		=> true,

				'srcset'		=> true,

				'sizes'		=> true,

				'data-src'	=> true,

				'data-srcset'  => true,

				'alt'		=> true,

				'class'		=> true,

				'id'			=> true,

				'width'		=> true,

				'height'		=> true,

				'title'		=> true,

				'loading'	=> true,

				'style'		=> true,

			],

			'style'  => ['type' => true, 'media' => true],

		];
		// 3) Neutralize javascript: / vbscript: inside inline style url()

		$html = preg_replace('~url\((["\']?)\s*(javascript|vbscript):.*?\)~i', 'url()', $html);
		// 4) Final pass through kses

		return wp_kses($html, $allowed);

	}
	
	/**
	 * Sanitizes CSS content inside <style> or inline style attributes.
	 * Strips comments, disallows unsafe @-rules and functions, and normalizes url() values.
	 *
	 * @param string $css CSS string to sanitize.
	 * @return string Sanitized CSS.
	 */
	private function sanitize_css_block(string $css): string
	{

		$css = (string)$css;
		// Strip control chars and comments

		$css = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $css);

		$css = preg_replace('~/\*.*?\*/~s', '', $css);
		// Disallow risky at - rules

		$css = preg_replace('/@(?:import|charset|namespace)\b[^;{]*[;{]/i', '', $css);
		// Remove dangerous properties / values

		$css = preg_replace('/\bexpression\s*\([^)]*\)/i', '', $css);

		$css = preg_replace('/\bbehaviou?r\s*:\s*[^;]+;?/i', '', $css);

		$css = preg_replace('/-moz-binding\s*:\s*[^;]+;?/i', '', $css);
		// Allow only https: or absolute root - relative paths; block data: / javascript: / vbscript: / http:

		$css = preg_replace_callback('/url\(\s*([^)]+)\s*\)/i',

			function ($m)
			{

				$u = trim($m[1], " \t\n\r\0\x0B\"'");

				if (stripos($u, 'javascript:') === 0 || stripos($u, 'vbscript:') === 0 || stripos($u, 'data:') === 0) {

					return 'url()';

				}

				if (stripos($u, 'https://') === 0 || (isset($u[0]) && $u[0] === '/')) {

					return 'url(' . $u . ')';

				}

				// http: and any other scheme — drop

				return 'url()';

			}, $css);		// Keep @media rules and normal declarations

		return trim($css);

	}


	private function hppd_rewrite_srcset_preserve(string $srcset, callable $mapUrl): string {
	    $i = 0; $len = strlen($srcset); $out = '';
	    while ($i < $len) {
	        
	        $sep = '';
	        while ($i < $len) {
	            $ch = $srcset[$i];
	            if ($ch !== ' ' && $ch !== "\t" && $ch !== "\n" && $ch !== "\r" && $ch !== "\f" && $ch !== ',') break;
	            $sep .= $ch; $i++;
	        }
	        $out .= $sep;
	        if ($i >= $len) break;


	        $url = '';
	        while ($i < $len) {
	            $ch = $srcset[$i];
	            if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r" || $ch === "\f" || $ch === ',') break;
	            $url .= $ch; $i++;
	        }

	        
	        $desc = '';
	        $j = $i;
	        while ($j < $len && $srcset[$j] !== ',') { $desc .= $srcset[$j]; $j++; }
	        $i = $j; 


	        $new = $mapUrl($url);
	        if (is_string($new) && $new !== '') $url = $new;

	        $out .= $url . $desc; // повертаємо все 1:1
	    }
	    return $out;
	}

	/**
	 * Sanitizes specifications HTML (table-focused and stricter).
	 * Disallows media/links and keeps only table-related, typographic tags.
	 *
	 * @param string $html Raw specs HTML.
	 * @return string Safe specs HTML.
	 */
	public function sanitize_specs_html_payload(string $html): string
	{

		$html = (string)$html;
		// Drop comments and dangerous elements bluntly

		$html	= preg_replace('~<!--.*?-->~s', '', $html);

		$html	= preg_replace('~</?(script|iframe|object|embed|link|meta|base|style)\b[^>]*>~i', '', $html);
		$allowed = [

			'table'	=> ['class' => true],

			'thead'	=> ['class' => true],

			'tbody'	=> ['class' => true],

			'tr'	=> ['class' => true],

			'th'	=> ['colspan' => true, 'rowspan' => true, 'scope' => true, 'class' => true],

			'td'	=> ['colspan' => true, 'rowspan' => true, 'class' => true],

			'caption' => ['class' => true],

			'span'	=> ['class' => true],

			'strong'  => [],

			'h3'  => [],

			'h4'  => [],

			'h2'  => [],

			'em'	=> [],

			'b'		=> [],

			'p'		=> [],

			'i'		=> [],

			'small'	=> [],

			'sup'	=> [],

			'section' => ['class' => true],
		];
		// No < a > , < img > , or other media / tags inside specs by design

		return wp_kses($html, $allowed);

	}	

	/**
	 * Plugin activation callback.
	 * Initializes default options and creates required database tables.
	 *
	 * @global wpdb $wpdb
	 * @return void
	 */
	public function activate()
	{
		$opts = get_option(self::OPT_GROUP);
		if (!is_array($opts)) {
			update_option(self::OPT_GROUP, $this->defaults);
		} else {
			update_option(self::OPT_GROUP, array_merge($this->defaults, $opts));
		}
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		
		$table	= $wpdb->prefix . self::NONCE_TABLE;
		$sql	= "CREATE TABLE IF NOT EXISTS `$table` (
		`request_id` varchar(100) NOT NULL,
		`processed_at` datetime DEFAULT NULL,
		PRIMARY KEY (`request_id`)
		) $charset;";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta($sql);
		
		$table2  = $wpdb->prefix . 'hppd_requests';
		$sql2	= "CREATE TABLE IF NOT EXISTS `$table2` (
		`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		`request_id` VARCHAR(64) NOT NULL,
		`wc_product_id` BIGINT UNSIGNED NOT NULL,
		`server_product_id` BIGINT UNSIGNED DEFAULT 0,
		`language_id` INT UNSIGNED DEFAULT 0,
		`language_code` VARCHAR(16) DEFAULT '',
		`status` VARCHAR(24) DEFAULT 'queued',
		`response_code` INT DEFAULT NULL,
		`response_body` LONGTEXT NULL,
		`created_at` DATETIME NOT NULL,
		`updated_at` DATETIME NOT NULL,
		PRIMARY KEY (`id`),
		KEY `request_id` (`request_id`),
		KEY `wc_product_id` (`wc_product_id`)
		) $charset;";
		dbDelta($sql2);
		$opts = (array) get_option(self::OPT_GROUP, []);
		if (empty($opts['specs_css'])) {
			$opts['specs_css'] = $this->default_specs_css();
			update_option(self::OPT_GROUP, array_merge($this->defaults, $opts));
		}
		
	}

	/**
	 * Loads the plugin text domain for translations.
	 *
	 * @return void
	 */
	public function i18n()
	{
		load_plugin_textdomain('hppd', false, dirname(plugin_basename(__FILE__)) . '/languages');
	}
	
	/**
	 * Registers the plugin submenu page under WooCommerce.
	 *
	 * @return void
	 */
	public function admin_menu()
	{
		add_submenu_page(
			'woocommerce',
			__('HTML Product Page SYNC', 'hppd'),
			__('HTML Product Page SYNC', 'hppd'),
			'manage_woocommerce',
			self::MENU_SLUG,
			[$this, 'render_settings']
		);
	}	


	/**
	 * Registers settings, sections, and fields for the admin settings screen.
	 *
	 * @return void
	 */
	public function register_settings()
	{
		register_setting(self::OPT_GROUP, self::OPT_GROUP, [
				'type' => 'array',
				'sanitize_callback' => [$this, 'sanitize_options'],
			]);
		add_settings_section('hppd_main', __('General', 'hppd'), '__return_false', self::MENU_SLUG);
		add_settings_section('hppd_lang', __('Languages', 'hppd'),

			function()
			{
				echo '<p>'.esc_html__('Select the module control language, and which store languages are accepted in incoming updates.', 'hppd').'</p>';
			}, self::MENU_SLUG);
		add_settings_section('hppd_media', __('Incoming media', 'hppd'),

			function()
			{
				echo '<p>'.esc_html__('Media localization options for incoming HTML.', 'hppd').'</p>';
			}, self::MENU_SLUG);
		add_settings_section('hppd_ui', __('Appearance', 'hppd'), '__return_false', self::MENU_SLUG);
		// specs color

		$this->add_field('specs_gray', __('Specs zebra gray', 'hppd'), 'color', 'hppd_ui');

		//status checkbox

		$this->add_field('status',	__('Status', 'hppd'),			'checkbox', 'hppd_main');
		$this->add_field('api_token',  __('API Token (Bearer)', 'hppd'), 'password', 'hppd_main');
		$this->add_field('log_level',  __('Log level', 'hppd'),		'select',	'hppd_main', ['choices'=>['off'=>'off','error'=>'error','info'=>'info','debug'=>'debug']]);
		$this->add_field('control_locale', __('Module control language', 'hppd'), 'select', 'hppd_lang', [
				'choices' => $this->choices_locales_with_labels(),
			]);
		$this->add_field('short_desc_req', __('Create short description', 'hppd'), 'checkbox', 'hppd_ui');
		$this->add_field('allow_video_local', __('Also localize videos (mp4/webm/mov/m4v)', 'hppd'), 'checkbox', 'hppd_media');
		// NEW checkboxes

		$this->add_field('load_specs',	__('Download Specifications (HTML)', 'hppd'), 'checkbox', 'hppd_media');
		$this->add_field('load_thumbs', __('Download main product images (Set the first thumb as featured)', 'hppd'), 'checkbox', 'hppd_media');
	}	


	/**
	 * Helper to register a single settings field with a renderer.
	 *
	 * @param string $key	Option key within the plugin options array.
	 * @param string $label	Human-readable label.
	 * @param string $type	Renderer type (checkbox|password|select|color|multicheck|text).
	 * @param string $section Settings section slug.
	 * @param array  $extra	Extra configuration for the renderer.
	 * @return void
	 */
	private function add_field($key, $label, $type, $section, $extra = [])
	{
		add_settings_field($key, $label,

			function () use ($key, $type, $extra)
			{
				$this->render_field($key, $type, $extra);
			}, self::MENU_SLUG, $section);
	}
	
	/**
	 * Renders the "Usage" tab with tokens KPI and last 100 request rows.
	 * Includes a small AJAX script to refresh live token balance.
	 *
	 * @global wpdb $wpdb
	 * @return void
	 */
	private function render_usage_tab(): void
	{

		global $wpdb;

		$table	= $wpdb->prefix . 'hppd_requests';

		$rows		= $wpdb->get_results("SELECT * FROM {$table} ORDER BY id DESC LIMIT 100", ARRAY_A) ?: [];
		$nonce	= wp_create_nonce('hppd_usage_tokens');

		$ajax		= admin_url('admin-ajax.php');
		$fmt_status =
		function($s)
		{

			$sl = strtolower((string)$s);

			if (in_array($sl, ['delivered','done','ok'], true)) return [__('Delivered','hppd'),'green'];

			if (in_array($sl, ['processing','queued','queue'], true)) return [__('Processing','hppd'),'amber'];

			if (in_array($sl, ['failed','error'], true)) return [__('Failed','hppd'),'red'];

			return [$s ?: '—','grey'];

		};

		?>
		
		
		<div class="hppd-card" style="margin-bottom:16px">

			<div class="hppd-toolbar">

				<div class="hppd-kpis">

					<div class="hppd-kpi">

						<h3>

							<?php esc_html_e('Tokens left', 'hppd'); ?>

						</h3>

						<div id="hppd-tokens-value" class="big">

							…

						</div>

					</div>

				</div>
				<div class="hppd-actions">

					<a href="https://content.original.trading/plans" target="_blank" class="button button-primary hppd-btn" >

						<?php esc_html_e('Buy tokens', 'hppd'); ?>

					</a>

					<a href="#" id="hppd-refresh-tokens" class="button hppd-btn">

						<?php esc_html_e('Refresh', 'hppd'); ?>

					</a>

				</div>

			</div>
			<p class="hppd-top-note">

				<?php esc_html_e('Latest 100 requests sent from this site.', 'hppd'); ?>

			</p>
			<div class="hppd-table-wrap">

				<table class="hppd-table hppd-table--responsive hppd-table--zebra">

					<thead>

						<tr>

							<th>

								#

							</th>

							<th>

								<?php esc_html_e('Date', 'hppd'); ?>

							</th>

							<th>

								<?php esc_html_e('Product', 'hppd'); ?>

							</th>

							<th>

								<?php esc_html_e('Server Product', 'hppd'); ?>

							</th>

							<th>

								<?php esc_html_e('Language', 'hppd'); ?>

							</th>

							<th>

								<?php esc_html_e('Status', 'hppd'); ?>

							</th>

							<th>

								<?php esc_html_e('HTTP', 'hppd'); ?>

							</th>

						</tr>

					</thead>

					<tbody>

						<?php

						if (!$rows): ?>

						<tr>

							<td colspan="7">

								<?php esc_html_e('No requests yet.', 'hppd'); ?>

							</td>

						</tr>

						<?php else:

						foreach ($rows as $r):

						$edit = $r['wc_product_id'] ? admin_url('post.php?post='.(int)$r['wc_product_id'].'&action=edit') : '';

						[$label,$cls] = $fmt_status($r['status']); ?>

						<tr>

							<td data-label="#">

								<?php echo (int)$r['id']; ?>

							</td>

							<td data-label="<?php esc_attr_e('Date','hppd'); ?>">

								<div>

									<?php echo esc_html($r['created_at']); ?>

								</div>

								<div class="hppd-subtle">

									<?php echo esc_html($r['updated_at']); ?>

								</div>

								<div class="hppd-micro">

									req: <?php echo esc_html($r['request_id']); ?>

								</div>

							</td>

							<td data-label="<?php esc_attr_e('Product','hppd'); ?>">

								<?php echo $edit ? '<a href="'.esc_url($edit).'">#'.(int)$r['wc_product_id'].'</a>' : '—'; ?>

							</td>

							<td data-label="<?php esc_attr_e('Server Product','hppd'); ?>">

								<?php echo $r['server_product_id'] ? (int)$r['server_product_id'] : '—'; ?>

							</td>

							<td data-label="<?php esc_attr_e('Language','hppd'); ?>">

								<span class="hppd-badge grey">

									<?php echo esc_html($r['language_code'] ?: $r['language_id']); ?>

								</span>

							</td>

							<td data-label="<?php esc_attr_e('Status','hppd'); ?>">

								<span class="hppd-badge <?php echo esc_attr($cls); ?>">

									<?php echo esc_html($label); ?>

								</span>

							</td>

							<td data-label="<?php esc_attr_e('HTTP','hppd'); ?>">

								<?php echo $r['response_code'] !== null ? (int)$r['response_code'] : '—'; ?>

							</td>

						</tr>

						<?php endforeach; endif; ?>

					</tbody>

				</table>

			</div>

		</div>
		<script>
			(function(){
					const ajax = "<?php echo esc_js($ajax); ?>";
					const nonce = "<?php echo esc_js($nonce); ?>";
					const el = document.getElementById('hppd-tokens-value');
					const btn = document.getElementById('hppd-refresh-tokens');

					function loadTokens() {
						if (el) el.textContent = '…';
						fetch(ajax, {
								method:'POST',
								headers:{
									'Content-Type':'application/x-www-form-urlencoded'
								},
								body: new URLSearchParams({ action:'hppd_usage_tokens', _ajax_nonce: nonce })
							})
						.then(r=>r.json())
						.then(res=>{
								if (res && res.success) {
									el.textContent = String(res.data.tokens);
								}
								else {
									el.textContent = '—'; alert((res && res.data && res.data.message) ? res.data.message : 'Error');
								}
							})
						.catch(()=>{ if (el) el.textContent = '—'; });
					}


					btn && btn.addEventListener('click', function(e){ e.preventDefault(); loadTokens(); });
				})();
		</script>

		<?php

	}

	
	/**
	 * Renders the plugin settings UI with tabs (Settings / Usage).
	 * Prints form fields, webhook copy utility, and contextual help.
	 *
	 * @return void
	 */
	public function render_settings()
	{

		if (!current_user_can('manage_woocommerce')) return;
		$active = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'settings';

		if (!in_array($active, ['settings','usage'], true)) $active = 'settings';
		$opts	= $this->get_opts();

		$webhook= rest_url(self::REST_NS . '/' . self::REST_WEBHOOK);

		?>

		<div class="wrap hppd-wrap">

			<h1>

				<?php esc_html_e('HTML Product Page SYNC', 'hppd'); ?>

			</h1>

			<div class="hppd-tabs">

				<a class="hppd-tab <?php echo $active === 'settings'?'active':''; ?>" href="<?php echo esc_url( add_query_arg(['tab'=>'settings']) ); ?>">

					<?php esc_html_e('Settings', 'hppd'); ?>

				</a>

				<a class="hppd-tab <?php echo $active === 'usage'?'active':''; ?>" href="<?php echo esc_url( add_query_arg(['tab'=>'usage']) ); ?>">

					<?php esc_html_e('Usage', 'hppd'); ?>

				</a>

			</div>
			<?php

			if ($active === 'settings'): ?>

			<form method="post" action="options.php" class="hppd-form-root">

				<?php settings_fields(self::OPT_GROUP); ?>
				<div class="hppd-sections">

					<section class="hppd-card" aria-labelledby="hppd-gen">

						<h2 id="hppd-gen">

							<?php esc_html_e('General', 'hppd'); ?>

						</h2>

						<div class="hppd-form">

							<div class="hppd-form-row">

								<label>

									<?php esc_html_e('Status', 'hppd'); ?>

								</label>

								<div class="hppd-control">

									<?php $this->render_field('status','checkbox',[]); ?>

									<p class="desc">

										<?php esc_html_e('Turns the module on/off.', 'hppd'); ?>

									</p>

								</div>

							</div>

							<div class="hppd-form-row">

								<label>

									<?php esc_html_e('API Token (Bearer)', 'hppd'); ?>

								</label>

								<div class="hppd-control">

									<?php $this->render_field('api_token','password',[]); ?>

									<p class="desc">

										<?php esc_html_e('Used for queueing and token checks. Stored locally in WP.', 'hppd'); ?>

									</p>

								</div>

							</div>

							<div class="hppd-form-row">

								<label>

									<?php esc_html_e('Log level', 'hppd'); ?>

								</label>

								<div class="hppd-control">

									<?php $this->render_field('log_level','select',['choices'=>['off'=>'off','error'=>'error','info'=>'info','debug'=>'debug']]); ?>

									<p class="desc">

										<?php esc_html_e('Choose how verbose the plugin logs should be.', 'hppd'); ?>

									</p>

								</div>

							</div>

							<div class="hppd-form-row">

								<label>

									<?php esc_html_e('Webhook endpoint', 'hppd'); ?>

								</label>

								<div class="hppd-control">

									<div class="hppd-copy">

										<input id="hppd-webhook" type="text" readonly value="<?php echo esc_attr($webhook); ?>">

										<button type="button" class="button" id="hppd-copy-webhook">

											<?php esc_html_e('Copy', 'hppd'); ?>

										</button>

									</div>

									<p class="inline-help">

										<?php esc_html_e('Provide this URL to the service to receive updates.', 'hppd'); ?>

									</p>

								</div>

							</div>

						</div>

					</section>
					<section class="hppd-card" aria-labelledby="hppd-lang">

						<h2 id="hppd-lang">

							<?php esc_html_e('Languages', 'hppd'); ?>

						</h2>

						<div class="hppd-form">

							<div class="hppd-form-row">

								<label>

									<?php esc_html_e('Module control language', 'hppd'); ?>

								</label>

								<div class="hppd-control">

									<?php $this->render_field('control_locale','select',['choices'=>$this->choices_locales_with_labels()]); ?>

									<p class="desc">

										<?php esc_html_e('UI language for the module logic & default mapping.', 'hppd'); ?>

									</p>

								</div>

							</div>
						</div>

					</section>
					<section class="hppd-card" aria-labelledby="hppd-media">

						<h2 id="hppd-media">

							<?php esc_html_e('Incoming media', 'hppd'); ?>

						</h2>

						<div class="hppd-form">

							<div class="hppd-form-row">

								<label>

									<?php esc_html_e('Also localize videos (mp4/webm/mov/m4v)', 'hppd'); ?>

								</label>

								<div class="hppd-control">

									<?php $this->render_field('allow_video_local','checkbox',[]); ?>

									<p class="desc">

										<?php esc_html_e('Enable only if your hosting allows storing video files.', 'hppd'); ?>

									</p>

								</div>

							</div>

							<div class="hppd-form-row">

								<label>

									<?php esc_html_e('Download Specifications (HTML)', 'hppd'); ?>

								</label>

								<div class="hppd-control">

									<?php $this->render_field('load_specs','checkbox',[]); ?>

									<p class="desc">

										<?php esc_html_e('Accept and store ready-to-render specifications HTML.', 'hppd'); ?>

									</p>

								</div>

							</div>

							<div class="hppd-form-row">

								<label>

									<?php esc_html_e('Download main product image (first thumb as featured)', 'hppd'); ?>

								</label>

								<div class="hppd-control">

									<?php $this->render_field('load_thumbs','checkbox',[]); ?>

									<p class="desc">

										<?php esc_html_e('When thumbs are provided, set the first as featured and others in gallery.', 'hppd'); ?>

									</p>

								</div>

							</div>
							<div class="hppd-form-row">
							
							<label>
								<?php esc_html_e('Create short description', 'hppd'); ?>
							</label>

							<div class="hppd-control">

								<?php $this->render_field('short_desc_req','checkbox',[]); ?>

								<p class="desc">

									<?php esc_html_e('This will ask the service to generate a short description from the most important product features.', 'hppd'); ?>

								</p>

							</div>

						</div>
						</div>

					</section>
					<section class="hppd-card" aria-labelledby="hppd-ui">
					  <h2 id="hppd-ui"><?php esc_html_e('Appearance', 'hppd'); ?></h2>
					  <div class="hppd-form">
					  <label for="hppd-specs-css"><?php esc_html_e('Specifications CSS', 'hppd'); ?></label>
						<div class="hppd-form">
						
						<div class="hppd-control">
							<textarea id="hppd-specs-css"
										name="<?php echo esc_attr(self::OPT_GROUP); ?>[specs_css]"
										rows="16"
										style="width:100%;max-width:100%;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,'Liberation Mono',monospace;"><?php
								echo esc_textarea( (string)($opts['specs_css'] ?? $this->default_specs_css()) );
							?></textarea>
							<p class="desc"><?php esc_html_e('This CSS is printed on the product page inside the Specifications tab.', 'hppd'); ?></p>
						</div>
						</div>
					  </div>
					</section>
					<?php
					  $cm = wp_enqueue_code_editor(['type' => 'text/css']);
					  if ($cm) {
						wp_add_inline_script(
						'code-editor',
						'jQuery(function(){ if (document.getElementById("hppd-specs-css")) { wp.codeEditor.initialize("hppd-specs-css", ' . wp_json_encode($cm) . ' ); } });'
						);
					  }
					?>

				</div>
				<div class="hppd-savebar">

					<?php submit_button(); ?>

				</div>

			</form>

			<?php else: ?>

			<?php $this->render_usage_tab(); ?>

			<?php endif; ?>

		</div>
		<script>

			(function(){

					const btn = document.getElementById('hppd-copy-webhook');

					const inp = document.getElementById('hppd-webhook');

					btn && btn.addEventListener('click', function(){

							if (!inp) return;

							inp.select();

							try {

								navigator.clipboard ? navigator.clipboard.writeText(inp.value) : document.execCommand('copy');

								btn.classList.add('button-primary');

								btn.textContent = '<?php echo esc_js(__('Copied', 'hppd')); ?>';

								setTimeout(()=>{ btn.classList.remove('button-primary'); btn.textContent='<?php echo esc_js(__('Copy', 'hppd')); ?>'; }, 1400);

							} catch(e){

							}

						}, false);

				})();

		</script>

		<?php

	}
	
	
	/**
	 * Validates and normalizes plugin options before saving.
	 *
	 * @param array $input Raw options from the settings form.
	 * @return array Sanitized options array.
	 */
	public function sanitize_options($input)
	{
		$out = $this->get_opts();
		$out['status'] = empty($input['status']) ? 0 : 1;
		$out['api_token'] = isset($input['api_token']) ? trim((string)$input['api_token']) : '';
		$out['log_level'] = in_array($input['log_level'] ?? 'info', ['off','error','info','debug'], true) ? $input['log_level'] : 'info';
		$out['short_desc_req'] = empty($input['short_desc_req']) ? 0 : 1;
		$ctrl = sanitize_text_field($input['control_locale'] ?? '');
		$out['control_locale'] = $ctrl ?: get_locale();
		$out['allow_video_local'] = empty($input['allow_video_local']) ? 0 : 1;
		$out['load_specs'] = empty($input['load_specs'])  ? 0 : 1;

		$out['load_thumbs'] = empty($input['load_thumbs']) ? 0 : 1;
		if (empty($out['request_type'])) $out['request_type'] = 'descriptions';
		$raw_css = isset($input['specs_css']) ? (string)$input['specs_css'] : '';
		$out['specs_css'] = $this->sanitize_css_block($raw_css);
		
		return $out;
	}

	
	/**
	 * Adds a "Settings" link to the plugin action links row.
	 *
	 * @param string[] $links Existing action links.
	 * @return string[] Modified links with settings item.
	 */
	public function plugin_action_links( $links )
	{

		$url = admin_url('admin.php?page=' . self::MENU_SLUG);

		$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html__('Settings', 'hppd') . '</a>';

		return $links;

	}

	/**
	 * Enqueues an async job to localize media inside HTML for a product.
	 * Prefers Action Scheduler; falls back to WP-Cron.
	 *
	 * @param int	$product_id Target WooCommerce product ID.
	 * @param string $request_id Related request identifier for logging.
	 * @return void
	 */
	private function enqueue_localization_job(int $product_id, string $request_id): void
	{

		
		

		if (function_exists('as_enqueue_async_action')) {

			

			as_enqueue_async_action('hppd_run_localization', [

					'product_id' => $product_id,

					'request_id' => $request_id,

				], 'hppd');

			$this->log('info', 'loc: enqueued via Action Scheduler', ['pid'=>$product_id,'req'=>$request_id]);
			return;

		}

		
		wp_schedule_single_event(time() + 1, 'hppd_run_localization', [$product_id, $request_id]);

		$this->log('info', 'loc: scheduled via wp-cron', ['pid'=>$product_id,'req'=>$request_id]);

	}
	
	/**
	 * Worker that localizes media (downloads & rewrites URLs) for PC/Mobile HTML
	 * previously stored in pending meta. Marks idempotency and updates statuses.
	 *
	 * @param int	$product_id Product ID to update.
	 * @param string $request_id Optional request id for idempotency/logging.
	 * @return void
	 */
	public function run_localization_job($product_id, $request_id = ''): void
	{
		delete_post_meta($product_id, '_hppd_media_seq');
		$pid = (int)$product_id;
		if ($pid <= 0) return;

		$opts		= $this->get_opts();
		$allow_video = !empty($opts['allow_video_local']);

		$pc_raw  = (string) get_post_meta($pid, '_hppd_loc_pending_pc',  true);
		

		$this->log('info', 'loc: start', [
			'pid'	=> $pid,
			'req'	=> (string)$request_id,
			'pc_len'  => strlen($pc_raw),
			
		]);

		$t0 = microtime(true);
		try {
			if ($pc_raw !== '') {
				$pc_loc = $this->localize_media_in_html($pc_raw, $pid, $allow_video);
				update_post_meta($pid, '_hppd_description', $pc_loc);
				update_post_meta($pid, '_hppd_enable_pc', 1);
			}


			delete_post_meta($pid, '_hppd_loc_pending_pc');


			if (!empty($request_id)) {
				$this->mark_idempotent($request_id);
			}
			$this->set_request_status($request_id, 'Delivered');

			$this->log('info', 'loc: done', [
				'pid' => $pid,
				'dt'  => sprintf('%.3fs', microtime(true) - $t0),
			]);
		} catch (\Throwable $e) {
			$this->log('error', 'loc: failed', ['pid' => $pid, 'err' => $e->getMessage()]);
			$this->set_request_status($request_id, 'failed run_localization_job');
		}
	}

	/**
	 * Renders a settings field control according to its type.
	 *
	 * @param string $key	Option key.
	 * @param string $type  Control type.
	 * @param array  $extra Extra config (choices, hint, etc.).
	 * @return void
	 */
	private function render_field($key, $type, $extra)
	{
		$opts = $this->get_opts();
		$val  = $opts[$key] ?? ($this->defaults[$key] ?? '');
		switch ($type) {
			case 'checkbox':
			printf('<label><input type="checkbox" name="%s[%s]" value="1" %s/> %s</label>',
				esc_attr(self::OPT_GROUP), esc_attr($key), checked(1, $val, false), esc_html__('Enabled', 'hppd'));
			break;
			case 'password':
			printf('<input type="password" class="regular-text" name="%s[%s]" value="%s"/>',
				esc_attr(self::OPT_GROUP), esc_attr($key), esc_attr($val));
			break;
			case 'select':
			$choices = $extra['choices'] ?? [];
			echo '<select name="'.esc_attr(self::OPT_GROUP).'['.esc_attr($key).']">';
			foreach ($choices as $k=>$label) {
				printf('<option value="%s" %s>%s</option>', esc_attr($k), selected($k,$val,false), esc_html($label));
			}
			echo '</select>';
			break;
			case 'color':

			$safe = function_exists('sanitize_hex_color') ? sanitize_hex_color($val) : $val;

			printf('<input type="color" name="%s[%s]" value="%s"/>',

				esc_attr(self::OPT_GROUP), esc_attr($key), esc_attr($safe ?: '#f6f7fa'));

			break;			case 'multicheck':
			$choices = $extra['choices'] ?? [];
			$hint	= $extra['hint'] ?? '';
			$cur	= is_array($val) ? $val : [];
			foreach ($choices as $k=>$label) {
				$checked = in_array($k, $cur, true) ? 'checked' : '';
				printf(
					'<label style="display:inline-block;margin-right:12px;"><input type="checkbox" name="%s[%s][]" value="%s" %s/> %s</label>',
					esc_attr(self::OPT_GROUP), esc_attr($key), esc_attr($k), $checked, esc_html($label)
				);
			}
			if ($hint) echo '<p class="description">'.esc_html($hint).'</p>';
			break;
			default:
			printf('<input type="text" class="regular-text" name="%s[%s]" value="%s"/>',
				esc_attr(self::OPT_GROUP), esc_attr($key), esc_attr($val));
		}
	}
	
	
	/**
	 * Returns merged plugin options with defaults and locale fallback.
	 *
	 * @return array Options array.
	 */
	private function get_opts()
	{
		$opts = (array)get_option(self::OPT_GROUP, []);
		$opts = array_merge($this->defaults, $opts);
		if (empty($opts['control_locale'])) $opts['control_locale'] = get_locale();
		return $opts;
	}

	 /**
	 * Updates plugin options by merging a partial patch with existing values.
	 *
	 * @param array $patch Partial options array to merge.
	 * @return void
	 */
	private function update_opts_partial(array $patch): void
	{

		$opts = $this->get_opts();

		update_option(self::OPT_GROUP, array_merge($opts, $patch));

	}


	/**
	 * Gets cached "tokens_left" value from options, if present.
	 *
	 * @return int|null Tokens left or null if unknown.
	 */
	private function get_tokens_left_cached(): ?int
	{

		$opts = $this->get_opts();

		if (!array_key_exists('tokens_left', $opts)) return null;

		if ($opts['tokens_left'] === '' || $opts['tokens_left'] === null) return null;

		return (int)$opts['tokens_left'];

	}


	/**
	 * Builds a map of available locales to human-readable labels.
	 *
	 * @param bool $ensure_common Whether to ensure a set of common locales exists.
	 * @return array Map of locale => label.
	 */
	private function choices_locales_with_labels($ensure_common = false)
	{
		$locales = $this->get_available_locales($ensure_common);
		$labels  = [];
		foreach ($locales as $loc) $labels[$loc] = $this->label_for_locale($loc);
		return $labels ?: [ get_locale() => $this->label_for_locale(get_locale()) ];
	}


	/**
	 * Resolves available locales from WPML/Polylang or falls back to site locale.
	 *
	 * @param bool $ensure_common Whether to add a set of common locales.
	 * @return string[] List of locale codes.
	 */
	private function get_available_locales()
	{
		$out = [];
		// WPML
		if (function_exists('apply_filters')) {
			$langs = apply_filters('wpml_active_languages', NULL);
			if (is_array($langs)) {
				foreach ($langs as $l) {
					if (!empty($l['default_locale'])) $out[] = $l['default_locale'];
					elseif (!empty($l['locale']))	$out[] = $l['locale'];
				}
			}
		}
		// Polylang
		if (function_exists('pll_languages_list')) {
			$pl = pll_languages_list(['fields'=>'locale']);
			if (is_array($pl)) $out = array_merge($out, $pl);
		}
		// Core fallback
		if (!$out) {
			$site = get_locale();
			if ($site) $out[] = $site;
		}

		return array_values(array_unique(array_filter($out)));
	}


	/**
	 * Provides a human-readable label for a locale code.
	 *
	 * @param string $loc Locale code (e.g., en_US).
	 * @return string Human label.
	 */
	private function label_for_locale($loc)
	{
		$map = [
			'en_US' => 'English (United States)',
			'uk_UA' => 'Українська',
			'ru_RU' => 'Русский',
			'fr_FR' => 'Français',
			'de_DE' => 'Deutsch',
			'nl_NL' => 'Nederlands',
			'it_IT' => 'Italiano',
			'es_ES' => 'Español',
			'pl_PL' => 'Polski',
		];
		return $map[$loc] ?? $loc;
	}

	/**
	 * Saves per-product meta: PC/Mobile descriptions and Specifications HTML.
	 * Applies nonce checks, capability checks, and sanitization.
	 *
	 * @param int	$post_id Post ID.
	 * @param WP_Post $post	Post object.
	 * @param bool	$update  Whether this is an update.
	 * @return void
	 */
	public function save_product_meta($post_id, $post, $update)
	{

		// protections

		if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;

		if ($post->post_type !== 'product') return;

		if (!current_user_can('edit_post', $post_id)) return;
		// nonce from metabox

		if (

			!isset($_POST['hppd_meta_nonce']) ||

			!wp_verify_nonce($_POST['hppd_meta_nonce'], 'hppd_save_meta_'.$post_id)

		) {

			return;

		}
		// save PC / Mobile

		if (isset($_POST['hppd_description'])) {

			$pc = (string) wp_unslash($_POST['hppd_description']);

			update_post_meta($post_id, '_hppd_description', $this->sanitize_html_payload($pc));

		}
		

		if (isset($_POST['hppd_specs_html'])) {

			$specs_raw = (string) wp_unslash($_POST['hppd_specs_html']);

			$specs = $this->sanitize_specs_html_payload($specs_raw);

			if ($specs === '') {
				delete_post_meta($post_id, '_hppd_specs_html'); 
				
			} else {

				update_post_meta($post_id, '_hppd_specs_html', $specs);

			}

		}
		update_post_meta($post_id, '_hppd_enable_pc',	isset($_POST['hppd_enable_pc']) ? 1 : 0);
		update_post_meta($post_id, '_hppd_enable_specs', isset($_POST['hppd_enable_specs']) ? 1 : 0);

	}

	/**
	 * Updates HTTP status/body for a previously logged request.
	 *
	 * @global wpdb $wpdb
	 * @param string	$request_id Request id to update.
	 * @param int|null $code		HTTP status code.
	 * @param string|null $body	Response body (truncated is fine).
	 * @return void
	 */
	private function log_outgoing_request_row(string $request_id, int $wc_product_id, int $server_product_id, string $language_code)
	{
		global $wpdb;
		$table = $wpdb->prefix . 'hppd_requests';
		$wpdb->insert($table, [
				'request_id'		=> $request_id,
				'wc_product_id'	=> $wc_product_id,
				'server_product_id' => $server_product_id,
				'language_code'	=> $language_code,
				'status'			=> 'queued',
				'created_at'		=> current_time('mysql'),
				'updated_at'		=> current_time('mysql'),
			], ['%s','%d','%d','%s','%s','%s','%s']);
	}

	private function update_outgoing_request_http(string $request_id, int $code = null, string $body = null)
	{
		global $wpdb;
		$table = $wpdb->prefix . 'hppd_requests';
		$wpdb->update($table, [
				'response_code' => $code,
				'response_body' => $body,
				'updated_at'	=> current_time('mysql'),
			], ['request_id' => $request_id], ['%d','%s','%s'], ['%s']);
	}
	
	/**
	 * Redacts a sensitive token for safe logging (keeps first/last 4 chars).
	 *
	 * @param string $s Token string.
	 * @return string Redacted representation.
	 */
	private function redact_token($s)
	{

		$t = (string)$s;

		$len = strlen($t);

		if ($len <= 8) return $len ? str_repeat('*', $len) : '';

		return substr($t, 0, 4) . '…' . substr($t, - 4);

	}

	/**
	 * Produces a safe length-limited preview of a string with ellipsis.
	 *
	 * @param string $s	Input string.
	 * @param int	$limit Max width in characters.
	 * @return string Snippet.
	 */
	private function snip($s, $limit = 400)
	{

		$s = (string)$s;

		if (function_exists('mb_strimwidth')) return mb_strimwidth($s, 0, $limit, '…', 'UTF-8');

		return substr($s, 0, $limit) . (strlen($s) > $limit ? '…' : '');

	}
	
	/**
	 * Fetches a queued/processing request row by request id.
	 *
	 * @global wpdb $wpdb
	 * @param string $request_id Request identifier.
	 * @return array|null Row array or null if not pending.
	 */
	private function get_pending_request_row(string $request_id)
	{
		global $wpdb;
		$table = $wpdb->prefix . 'hppd_requests';
		$rid	= substr(trim($request_id), 0, 64);
		if ($rid === '') return null;
		$row = $wpdb->get_row(
			$wpdb->prepare("SELECT * FROM $table WHERE request_id = %s LIMIT 1", $rid),
			ARRAY_A
		);
		if (!$row) return null;
		
		if (!in_array($row['status'], ['queued','processing'], true)) return null;
		return $row;
	}

	/**
	 * Updates the status field for a logged request row.
	 *
	 * @global wpdb $wpdb
	 * @param string $request_id Request identifier.
	 * @param string $status	New status value.
	 * @return void
	 */
	private function set_request_status(string $request_id, string $status): void
	{
		global $wpdb;
		$table = $wpdb->prefix . 'hppd_requests';
		$wpdb->update(
			$table,
			['status' => $status, 'updated_at' => current_time('mysql')],
			['request_id' => substr($request_id, 0, 64)],
			['%s','%s'],
			['%s']
		);
	}

	/**
	 * Decodes a base64 string if it looks valid; otherwise returns original value.
	 *
	 * @param mixed $val Value to inspect and maybe decode.
	 * @return string Decoded or original string.
	 */
	private function maybe_decode_b64($val)
	{
		if (!is_string($val) || $val === '') return (string)$val;
		$s = preg_replace('/\s+/', '', $val);
		if ($s !== '' && (strlen($s) % 4) === 0 && preg_match('~^[A-Za-z0-9+/=]+$~', $s)) {
			$dec = base64_decode($s, true);
			if ($dec !== false && strpos($dec, '<') !== false) return $dec;
		}
		return $val;
	}
	
	/**
	 * Extracts PC/Mobile HTML from webhook payload (handles *_b64 and fallback keys).
	 *
	 * @param array $arr Payload fragment.
	 * @return string pc_html
	 */
	private function extract_incoming_html_fields(array $arr): string
	{
		$pc = $arr['pc_description_html_b64'] ?? null;
		
		if ($pc !== null)  $pc = $this->maybe_decode_b64($pc);
		
		return (string)($pc ?? '');
	}

	/**
	 * Builds the outgoing request payload to the remote service.
	 * Includes selected items, language mapping, flags, and callback URL.
	 *
	 * @param int[] $wc_ids Product IDs to request for.
	 * @param array $opts	Plugin options.
	 * @param array $extra  Extra fields (request_id, selected_query, flags, etc.).
	 * @return array Payload ready for JSON encoding.
	 */
	private function build_outgoing_payload(array $wc_ids, array $opts, array $extra = [])
	{
		$items		= [];
		
		$this->log('debug', '[extra CHECK in build_outgoing_payload]', print_r($extra, true));

		$specs_ordered = array_key_exists('flag_specs', $extra)

		? (int) !!$extra['flag_specs']

		: (!empty($opts['load_specs']) ? 1 : 0);
		$thumbs_ordered = array_key_exists('flag_thumbs', $extra)

		? (int) !!$extra['flag_thumbs']

		: (!empty($opts['load_thumbs']) ? 1 : 0);
		$short_desc_req = array_key_exists('flag_short_desc', $extra)

		? (int) !!$extra['flag_short_desc']

		: (!empty($opts['short_desc_req']) ? 1 : 0);
		foreach ($wc_ids as $id) {
			$product = wc_get_product($id);
			if (!$product) continue;
			
			$language_code = $this->get_product_lang_code($id) ?: get_locale();
			$one			= [
				'product_id'	=> (int)$id, // WC product ID
				'language_code' => (string)$language_code,
				'product_name'  => $product->get_name(),
				'short_desc_req'=> $short_desc_req,
				'specs_ordered'  => $specs_ordered,
				'thumbs_ordered' => $thumbs_ordered,
				'server_product_id' => $extra['server_product_id'],
			];
			if (!empty($extra['selected_query'])) $one['selected_query'] = (string)$extra['selected_query'];
			if (!empty($extra['selected_map']))	$one['selected_map'] = $extra['selected_map'];
			$items[] = $one;
		}
		$idemp = (string)($extra['request_id'] ?? wp_generate_uuid4());
		$payload = [
			'store_id'		=> (int)get_current_blog_id(),
			'timestamp'		=> time(),
			'idempotency_key' => $idemp,
			'request_id'	=> $idemp,
			'platform'		=> 'woocommerce',
			'short_desc_req' => $short_desc_req,
			'callback_url'	=> rest_url(self::REST_NS . '/' . self::REST_WEBHOOK),
			'request_type'	=> ($specs_ordered || $thumbs_ordered)

			? 'descriptions_media'

			: ($opts['request_type'] ?: 'descriptions'),
			'server_product_id' => $extra['server_product_id'],
			'domain'		=> parse_url(home_url(), PHP_URL_HOST),
			'items'			=> $items,
		];

		if (count($wc_ids) === 1) $payload['wc_product_id'] = (int)$wc_ids[0];
		return $payload;
	}

	/**
	 * Prepares HTTP request args for wp_remote_post: headers, body, timeout.
	 *
	 * @param array $payload JSON-serializable payload.
	 * @param array $opts	Plugin options.
	 * @return array Args for wp_remote_post/wp_remote_request.
	 */
	private function request_args(array $payload, array $opts)
	{
		$body	= wp_json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		$headers = [
			'Content-Type'	=> 'application/json',
			'Authorization'	=> 'Bearer ' . $opts['api_token'],
			'X-Idempotency-Key' => $payload['idempotency_key'] ?? wp_generate_uuid4(),
		];
		return [
			'timeout' => 30,
			'headers' => $headers,
			'body'	=> $body,
		];
	}
	
	/**
	 * Queries remote controller for current token/quota balance using Bearer auth.
	 *
	 * @return array Result array: ['ok'=>bool, 'tokens'=>int, 'raw'=>array] or ['ok'=>false, 'error'=>string].
	 */
	private function fetch_tokens_from_service(): array
	{

		$opts = $this->get_opts();

		if (empty($opts['api_token'])) {

			$this->log('error', 'usage: GET tokens — no_api_token');

			return ['ok'=>false, 'error'=>'no_api_token'];

		}
		$url	= add_query_arg(['route' => 'api/connect_my_store/get_user_token'], self::API_URL_BASE);

		$headers = [

			'Accept'		=> 'application/json',

			'Authorization' => 'Bearer ' . $opts['api_token'],

		];
		

		$this->log('debug', 'usage: GET tokens call', [

				'url'	=> $url,

				'auth'  => 'Bearer ' . $this->redact_token($opts['api_token']),

			]);
		$resp	= wp_remote_get($url, ['timeout'=>20, 'headers'=>$headers, 'redirection'=>1]);
		if (is_wp_error($resp)) {

			$this->log('error', 'usage: GET tokens http_error', ['err'=>$resp->get_error_message()]);

			return ['ok'=>false, 'error'=>$resp->get_error_message()];

		}
		$code = (int) wp_remote_retrieve_response_code($resp);

		$body = (string) wp_remote_retrieve_body($resp);
		

		$this->log('debug', 'usage: GET tokens response', [

				'code'	=> $code,

				'body_snip' => $this->snip($body, 400),

			]);
		if ($code < 200 || $code >= 300) {

			$this->log('error', 'usage: GET tokens bad_http', ['code'=>$code]);

			return ['ok'=>false, 'error'=>'HTTP '.$code];

		}

		if ($body === '' || $body[0] === '<') {

			$this->log('error', 'usage: GET tokens bad_response_shape');

			return ['ok'=>false, 'error'=>'bad_response'];

		}
		$json = json_decode($body, true);

		if (!is_array($json)) {

			$this->log('error', 'usage: GET tokens bad_json');

			return ['ok'=>false, 'error'=>'bad_json'];

		}
		

		if (!empty($json['success']) && isset($json['tokens_left'])) {

			$tokens = (int)$json['tokens_left'];

			$this->log('info', 'usage: tokens_ok', ['tokens'=>$tokens]);

			return ['ok'=>true, 'tokens'=>$tokens, 'raw'=>$json];

		}
		

		if (isset($json['quota_left'])) {

			$tokens = (int)$json['quota_left'];

			$this->log('info', 'usage: tokens_ok (quota_left)', ['tokens'=>$tokens]);

			return ['ok'=>true, 'tokens'=>$tokens, 'raw'=>$json];

		}
		$this->log('error', 'usage: tokens_missing_field', ['keys'=>implode(',', array_keys($json))]);

		return ['ok'=>false, 'error'=>'no_tokens_field'];

	}

	/* ================= Webhook ================= */
	/**
	 * Handles inbound webhook: verifies request, idempotency, routes flat/items payload,
	 * saves short description, stores specs/thumbs, defers media localization, and responds.
	 *
	 * @param WP_REST_Request $req Request object.
	 * @return WP_REST_Response Response with status (accepted/duplicate/error).
	 */
	public function handle_webhook(WP_REST_Request $req)
	{

		$opts = $this->get_opts();

		if (empty($opts['status'])) {

			return new WP_REST_Response(['error'=>'hppd disabled'], 400);

		}
		

		$raw = $req->get_body();

		$data= json_decode($raw, true);
		$hdrs_raw = $req->get_headers(); // ['authorization'=>..., 'x - request - id'=>..., ...]

		$hdrs_log = [];

		foreach ((array)$hdrs_raw as $k => $v) {

			$vv = is_array($v) ? implode(',', $v) : (string)$v;

			if (strtolower($k) === 'authorization' && preg_match('/Bearer\s+(.+)/i', $vv, $m)) {

				$vv = 'Bearer ' . $this->redact_token($m[1]);

			}

			$hdrs_log[$k] = $vv;

		}

		$this->log('debug', 'webhook: incoming', [

				'raw_len'  => strlen((string)$raw),

				'raw_snip' => $this->snip($raw, 400),

				'headers'  => $hdrs_log,

			]);
		if (!is_array($data)) {

			$this->log('error', 'webhook: bad_payload_json');

			return new WP_REST_Response(['error'=>'bad_payload'], 400);

		}
		if (isset($data['event']) && $data['event'] === 'connect_my_store.verify') {

			$challenge = (string)($data['challenge'] ?? '');

			$domain = (string)($data['domain'] ?? '');

			if ($challenge === '') {

				$this->log('error', 'verify: missing_challenge', ['domain'=>$domain]);

				return new WP_REST_Response(['ok'=>false, 'error'=>'missing_challenge'], 200);

			}
			$tok = (string)($opts['api_token'] ?? '');

			if ($tok === '') {

				$this->log('error', 'verify: no_api_token', ['domain'=>$domain]);

				return new WP_REST_Response([

						'ok'		=> false,

						'challenge' => $challenge,

						'error'	=> 'no_api_token',

					], 200);

			}
			$sig = hash_hmac('sha256', $challenge, $tok, false); // hex

			$this->log('info', 'verify: ok', ['domain'=>$domain]);

			return new WP_REST_Response([

					'ok'		=> true,

					'challenge' => $challenge,

					'sig'		=> $sig,

				], 200);

		}
		

		$request_id = (string)$data['request_id'];

		if ($request_id === '') {

			$this->log('error', 'webhook: missing_request_id');

			return new WP_REST_Response(['error'=>'missing_request_id'], 400);

		}

		$this->log('debug', 'webhook: request_id resolved', ['request_id' => $request_id]);
		// === 2) Request - Id -> Idempotency check (not duplicate post if already recived) ===

		$dup = !$this->check_idempotency($request_id);

		$this->log('debug', 'webhook: idempotency check', ['request_id'=>$request_id,'duplicate'=>$dup?1:0]);

		if ($dup) {

			return new WP_REST_Response(['status'=>'duplicate'], 200);

		}
		

		$pending = $this->get_pending_request_row($request_id);		

		$payloads= [];

		$has_flat= (

			isset($data['pc_description_html_b64']) ||

			isset($data['specs_html_b64']) ||

			isset($data['short_desc_b64']) ||

			isset($data['thumbs'])

		);		
		if ($has_flat) {

			$payloads[] = $data;

			$this->log('debug', 'webhook: payload mode flat', ['count'=>1]);

		} elseif (!empty($data['items']) && is_array($data['items'])) {

			foreach ($data['items'] as $it) {

				if (is_array($it)) $payloads[] = array_merge($data, $it);

			}

			$this->log('debug', 'webhook: payload mode items', ['count'=>count($payloads)]);

		} else {

			$this->log('error', 'webhook: no_content');

			return new WP_REST_Response(['error'=>'no_content'], 400);

		}
		

		$deferred_any = false;	

		$updated_any = false;	

		$scheduled_for = [];	
		foreach ($payloads as $p) {

			

			$pid		= $p['product_id'];
			
			$payload_lang = (string)$p['language_code'];

			$this->log('debug', 'webhook: resolve product', [

					'request_id' => $request_id,

					'pid_raw'	=> (int)$pid,

					'lang'		=> $payload_lang,

				]);

			if ($pid <= 0) {

				$this->log('info', 'webhook: skip, empty pid', ['request_id'=>$request_id]); continue;

			}

			$short_src = $p['short_desc_b64'] ?? null;
			if ($short_src !== null && $short_src !== '') {
				
				$short_src = preg_replace('/\s+/', '', $short_src);
				
				$short_raw = (string) base64_decode($short_src, true);

				$short_html = $this->sanitize_html_payload($short_raw);

				if ($short_html !== '') {

					wp_update_post(['ID' => (int)$pid, 'post_excerpt' => $short_html]);

					$this->log('debug', 'webhook: short_desc saved (excerpt)', ['pid'=>$pid,'len'=>strlen($short_html)]);

				} else {

					$this->log('error', 'webhook: short_desc decode/sanitize empty', ['pid'=>$pid]);

				}

			}			
			

			$pc_html = $this->extract_incoming_html_fields($p);

			$this->log('debug', 'webhook: extracted html', [

					'pid'	=> (int)$pid,

					'pc_len'  => strlen((string)$pc_html),
					
					'data'  => $pc_html,

					

				]);

			/* === NEW: Specifications HTML & Thumbs list === */
			// 1) SPECIFICATIONS (HTML)

			$did_specs = false;

			if (!empty($opts['load_specs']) && isset($p['specs_html_b64'])) {

				$specs_html_raw = (string)$this->maybe_decode_b64($p['specs_html_b64']); // ready - to - render HTML from service
				
				$specs_html = $this->sanitize_specs_html_payload($specs_html_raw);
				
				if ($specs_html !== '') {
					
					update_post_meta($pid, '_hppd_specs_html', $specs_html);
					
					update_post_meta($pid, '_hppd_enable_specs', 1);

					$did_specs = true;
					
					$this->log('debug', 'webhook: specs HTML saved', [
						'pid' => $pid, 'len' => strlen($specs_html), 'enabled' => 1
					]);

				}

			}
			// 2) IMAGES / THUMBS (list of image URLs)

			$did_thumbs = false;
			

			$thumbs_raw = [];

			if (!empty($p['thumbs']) && is_array($p['thumbs'])) {

				$thumbs_raw = $p['thumbs'];

			} elseif (!empty($p['images']) && is_array($p['images'])) {

				$thumbs_raw = $p['images'];

			} 
			if (!empty($thumbs_raw)) {

				

				$base_url = rtrim((string)($opts['remote_asset_base'] ?: self::API_IMG_BASE), '/') . '/';
				$set_featured = !empty($opts['load_thumbs']);

				

				$first = (string)reset($thumbs_raw) ?: null;
				$res = $this->set_product_gallery_from_urls(

					(int)$pid,

					(array)$thumbs_raw,

					$base_url,

					$set_featured ? $first : null,

					true 
					

				);
				if (!empty($res['gallery_ids'])) {

					$did_thumbs = true;

					$this->log('debug', 'webhook: thumbs set', [

							'pid'		=> $pid,

							'featured_id' => $res['featured_id'],

							'count'		=> count($res['gallery_ids']),

							'errors'	=> $res['errors'],

						]);

				}

			}

			if (isset($p['short_desc']) && !empty($opts['short_desc_req']) && $p['short_desc'] !== '') {

				$short_raw = (string) $p['short_desc'];

				$short_clean = $this->sanitize_html_payload($short_raw);

				if ($short_clean !== '') {

					wp_update_post(['ID' => (int)$pid, 'post_excerpt' => $short_clean]);

					delete_post_meta($pid, '_hppd_short_description');

					delete_post_meta($pid, '_hppd_enable_short');

					$this->log('debug', 'webhook: short_desc saved (excerpt-flag)', [

							'pid' => (int)$pid,

							'len' => strlen($short_clean),

						]);

				}

			}

			// ===== we postpone localization if localize_media = 1 =====

			// We store raw HTML in pending - meta

			if ($pc_html !== '')  update_post_meta($pid, '_hppd_loc_pending_pc',  $this->sanitize_html_payload($pc_html));


			if (empty($scheduled_for[$pid])) {

				$this->set_request_status($request_id, 'Processing');

				$this->enqueue_localization_job($pid, $request_id);

				$scheduled_for[$pid] = 1;

			}
		}
		// === 8) Completion ===

		// If there are pending requests, we immediately respond with OK and transfer the request to "processing"
		$this->log('info', 'webhook: accepted, deferred', ['request_id'=>$request_id]);

		return new WP_REST_Response(['status'=>'accepted','deferred'=>1], 200);
	}

	/**
	 * Returns true if the request id was not yet processed (i.e., not found).
	 *
	 * @global wpdb $wpdb
	 * @param string $request_id Idempotency key.
	 * @return bool True if unique, false if already processed.
	 */
	private function check_idempotency($request_id)
	{
		if (!$request_id) return true;
		global $wpdb;
		$table = $wpdb->prefix . self::NONCE_TABLE;
		$rid	= substr((string)$request_id, 0, 100);
		if (!$rid) return true;
		$exists = $wpdb->get_var($wpdb->prepare("SELECT request_id FROM $table WHERE request_id = %s", $rid));
		return !$exists;
	}

	/**
	 * Marks a request id as processed in the idempotency table.
	 *
	 * @global wpdb $wpdb
	 * @param string $request_id Idempotency key.
	 * @return void
	 */
	private function mark_idempotent($request_id)
	{
		if (!$request_id) return;
		global $wpdb;
		$table = $wpdb->prefix . self::NONCE_TABLE;
		$rid	= substr((string)$request_id, 0, 100);
		if (!$rid) return;
		$wpdb->insert($table, ['request_id'=>$rid, 'processed_at'=>current_time('mysql')], ['%s','%s']);
	}

 
	/**
	 * Derives a product's locale from WPML/Polylang when available, falling back to site locale.
	 *
	 * @param int $product_id Product ID.
	 * @return string Locale code (e.g., en_US).
	 */
	private function get_product_lang_code($product_id)
	{
		if (function_exists('apply_filters')) {
			$details = apply_filters('wpml_post_language_details', null, $product_id);
			if (is_array($details) && !empty($details['locale'])) {
				return $details['locale'];
			}
		}
		if (function_exists('pll_get_post_language')) {
			$loc = pll_get_post_language($product_id, 'locale');
			if ($loc) {
				return $loc;
			}
		}
		return get_locale();
	}

	
	/**
	 * Filters the product content to swap in device-specific description when enabled.
	 *
	 * @param string $content Original post content.
	 * @return string Modified content if a variant is enabled, otherwise original.
	 */
	public function filter_product_content($content)
	{
		if (!is_singular('product')) return $content;		$pid	= get_the_ID();
		$en_pc = (int)get_post_meta($pid, '_hppd_enable_pc', true);
		$pc = get_post_meta($pid, '_hppd_description', true);

		if ($en_pc && $pc) return $pc;
		return $content;
	}
	
	/**
	 * Replaces or adds the "Description" tab to render device-specific HTML via callback.
	 *
	 * @param array $tabs WooCommerce tabs array.
	 * @return array Modified tabs.
	 */
	public function override_description_tab( $tabs )
	{

		

		if ( ! function_exists('is_product') || ! is_product() ) return $tabs;
		global $product;

		$pid = $product ? $product->get_id() : get_the_ID();

		$pc  = get_post_meta($pid, '_hppd_description', true);

		$has_custom = ($pc !== '');

		

		if ( isset($tabs['description']) ) {

			$tabs['description']['callback'] = [$this, 'render_description_tab'];

			return $tabs;

		}
		

		if ( $has_custom ) {

			$tabs['description'] = [

				'title'	=> __( 'Description', 'woocommerce' ),

				'priority' => 10,

				'callback' => [$this, 'render_description_tab'],

			];

		}
		return $tabs;

	}

	/**
	 * Validates a remote URL for media localization.
	 * Requires HTTPS, allowlisted host (with optional wildcard), and non-private IP resolution.
	 *
	 * @param string $url Candidate URL.
	 * @return bool True if allowed.
	 */
	private function is_allowed_remote_url(string $url): bool
	{

		

		if (strpos($url, '//') === 0) {

			$url = 'https:' . $url;

		}
		$parts = wp_parse_url($url);

		$scheme= strtolower($parts['scheme'] ?? '');

		if ($scheme !== 'https') {

			return false;

		}
		

		$host = strtolower(rtrim((string)($parts['host'] ?? ''), '.'));

		if ($host === '') {

			return false;

		}

		if (function_exists('idn_to_ascii')) {

			$ascii = idn_to_ascii($host, 0, INTL_IDNA_VARIANT_UTS46);

			if ($ascii) {

				$host = strtolower($ascii);

			}

		}
		

		$opt_base = (string)($this->get_opts()['remote_asset_base'] ?? '');

		$opt_host = $opt_base ? parse_url($opt_base, PHP_URL_HOST) : null;

		$site_host	= parse_url(home_url('/'), PHP_URL_HOST);
		$raw_allowed = apply_filters('hppd_allowed_hosts', [

				'content.original.trading',

				'original.trading',

				$opt_host,

				$site_host,
			]);
		$allowed	= [];

		foreach ((array)$raw_allowed as $h) {

			if (!$h) continue;

			$h = strtolower(rtrim((string)$h, '.'));

			if (function_exists('idn_to_ascii')) {

				$ascii = idn_to_ascii($h, 0, INTL_IDNA_VARIANT_UTS46);

				if ($ascii) $h = strtolower($ascii);

			}

			$allowed[$h] = true;

		}

		if (!$allowed) {

			return false; 

		}
		

		$host_allowed = false;

		foreach (array_keys($allowed) as $allow) {

			if ($allow === $host) {

				$host_allowed = true; break;

			}
			

			if (strpos($allow, '*.') === 0) {

				$suffix = substr($allow, 1); // ".example.com"

				if (substr($host, - strlen($suffix)) === $suffix) {

					$host_allowed = true; break;

				}

			}
			

			if ($allow[0] === '.' && substr($host, - strlen($allow)) === $allow) {

				$host_allowed = true; break;

			}

			if (strpos($allow, '.') !== false) {

				$dot_allow = '.' . $allow;

				if (substr($host, - strlen($dot_allow)) === $dot_allow) {

					$host_allowed = true; break;

				}

			}

		}
		if (!$host_allowed) {

			return false;

		}
		

		

		

		if (!apply_filters('hppd_check_private_ip_even_for_allowlist', true, $host)) {

			return true;

		}
		

		$ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);

		if (filter_var($ip, FILTER_VALIDATE_IP)) {

			foreach ([

					'10.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16',

					'172.16.0.0/12', '192.168.0.0/16', '::1/128', 'fc00::/7', 'fe80::/10'

				] as $cidr) {

				if ($this->ip_in_cidr($ip, $cidr)) return false;

			}

		}
		return true;

	}
	
	/**
	 * Checks whether an IP address belongs to a given CIDR range (IPv4/very rough IPv6).
	 *
	 * @param string $ip	IP address.
	 * @param string $cidr CIDR range, e.g., "10.0.0.0/8".
	 * @return bool True if inside the subnet.
	 */
	private function ip_in_cidr(string $ip, string $cidr): bool
	{

		if (strpos($cidr, ':') !== false) {

			

			[$subnet, $mask] = explode('/', $cidr, 2);

			return stripos($ip, rtrim($subnet, ':')) === 0;

		}

		[$subnet, $mask] = explode('/', $cidr, 2);

		$mask = (int)$mask;

		$ip_long	= ip2long($ip);

		$net_long  = ip2long($subnet);

		$mask_long = - 1 << (32 - $mask);

		return ($ip_long & $mask_long) === ($net_long & $mask_long);

	}

	/**
	 * Renders the Description tab content choosing mobile/pc variant if enabled.
	 * Falls back to the default content filter.
	 *
	 * @return void
	 */
	public function render_description_tab()
	{
		global $post;
		$pid = $post ? $post->ID : 0;
		if (!$pid) {

			the_content(); return;

		}
		$en_pc = (int)get_post_meta($pid, '_hppd_enable_pc', true);		
		$pc = get_post_meta($pid, '_hppd_description', true);

		if ($en_pc && $pc) {
			echo apply_filters('the_content', $pc); return;
		}
		the_content();
	}	

	/**
	 * Adds a "Specifications" tab when specs HTML is present and enabled for the product.
	 *
	 * @param array $tabs WooCommerce tabs array.
	 * @return array Modified tabs.
	 */
	public function add_specifications_tab( $tabs )
	{

		

		if ( ! function_exists('is_product') || ! is_product() ) {

			return $tabs;

		}
		global $product;

		$pid = $product ? $product->get_id() : get_the_ID();

		if ( ! $pid ) {

			return $tabs;

		}
		$en_specs = (int) get_post_meta($pid, '_hppd_enable_specs', true);

		$specs_html = get_post_meta($pid, '_hppd_specs_html', true);

		if (!$en_specs || !$specs_html) return $tabs;
		

		$tabs['hppd_specs'] = [

			'title'	=> __('Specifications', 'hppd'),

			'priority' => 20, 

			'callback' => [ $this, 'render_specifications_tab' ],

		];
		return $tabs;

	}

	/**
	 * Outputs the Specifications tab markup.
	 * Prints a single inline <style> block (once) and echoes sanitized specs HTML.
	 *
	 * @return void
	 */
	public function render_specifications_tab()
	{

		if ( ! function_exists('is_product') || ! is_product() ) return;

		global $product;

		$pid = $product ? $product->get_id() : get_the_ID();

		if ( ! $pid ) return;
		$specs_html = (string) get_post_meta($pid, '_hppd_specs_html', true);

		if ($specs_html === '') return; // if empty - we don't render anything at all
		// color from admin (validate hex)

		$opts = $this->get_opts();

		$zebra= isset($opts['specs_gray']) ? (string)$opts['specs_gray'] : '#f3f4f6';

		if ( ! preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $zebra) ) $zebra	= '#f3f4f6';
		

		static $printed = false;

		if (!$printed) {

			echo '<style id="hppd-specs-css">' . $this->get_specs_css() . '</style>';

			$printed = true;

		}
		echo $specs_html; 

	}

	/**
	 * Registers the product metabox for PC/Mobile descriptions, specs editor, and remote loader.
	 *
	 * @return void
	 */
	public function add_product_metabox()
	{
		add_meta_box(
			'hppd_device_descriptions',
			__('HTML Professional Product Description & Loader', 'hppd'),
			[$this, 'render_product_metabox'],
			'product',
			'normal',
			'default'
		);
	}

	/**
	 * Determines whether a pending request can be accepted as "guest" (no bearer)
	 * based on a short time window from creation/update timestamps.
	 *
	 * @param array $pending_row Row from local request table.
	 * @return bool True if window is still open.
	 */
	private function guest_window_ok(array $pending_row): bool
	{
		
		$ts = strtotime($pending_row['updated_at'] ?: $pending_row['created_at'] ?: '');
		if ($ts <= 0) return false;
		return (time() - $ts) <= (int)self::WINDOW_SEC; 
	}

	/**
	 * Renders the product metabox UI: PC/Mobile textareas, specs WP editor, and remote search/download panel.
	 *
	 * @param WP_Post $post Current product post object.
	 * @return void
	 */
	public function render_product_metabox($post)
	{
		$pc = get_post_meta($post->ID, '_hppd_description', true);
		
		$en_pc	= (int) get_post_meta($post->ID, '_hppd_enable_pc', true);
		
		$en_specs = (int) get_post_meta($post->ID, '_hppd_enable_specs', true);

		// NEW: short description content

		$specs_admin = get_post_meta($post->ID, '_hppd_specs_html', true);
		
		wp_nonce_field('hppd_save_meta_'.$post->ID, 'hppd_meta_nonce');
		$ajax_nonce = wp_create_nonce('hppd_remote_' . $post->ID);
		$opts		= $this->get_opts();
		$apiEnabled = $opts['status'] && !empty($opts['api_token']);
		?>



		<div class="hppd-flex">
			<div class="hppd-col">
				<p style="margin:6px 0;">
				  <label>
					<input type="checkbox" name="hppd_enable_pc" value="1" <?php checked($en_pc, 1); ?>/>
					<?php esc_html_e('Enable PC/Responsive description override', 'hppd'); ?>
				  </label>
				</p>
				<textarea id="hppd_description" name="hppd_description" spellcheck="false">
					<?php echo esc_textarea($pc); ?>
				</textarea>
				<p class="hppd-help">
					<?php esc_html_e('Tip: add ?force_device=pc to product URL to preview PC variant.', 'hppd'); ?>
				</p>
			</div>

		</div>

		<div class="hppd-col" style="flex:1 1 100%;min-width:320px">
		  <label for="hppd_specs_html"><strong><?php esc_html_e('Specifications (HTML)', 'hppd'); ?></strong></label>
		  <p style="margin:6px 0;">
		  <label>
			<input type="checkbox" name="hppd_enable_specs" value="1" <?php checked($en_specs, 1); ?>/>
			<?php esc_html_e('Enable Specifications tab override', 'hppd'); ?>
		  </label>
		</p>
		  <?php
			wp_editor(
			$specs_admin,				
			'hppd_specs_html',		// editor ID
			[
				'textarea_name' => 'hppd_specs_html',
				'media_buttons' => true,
				'teeny'		=> false,
				'textarea_rows' => 12,
				'quicktags'	=> true,
			]
			);
		  ?>
		  <p class="hppd-help">
			<?php esc_html_e('Build/paste a table. Zebra styling is applied automatically on the product page.', 'hppd'); ?>
		  </p>
		</div>



		<div class="hppd-box">
			<h3>
				<?php esc_html_e('Download description from <COT>', 'hppd'); ?>
			</h3>

			<div class="hppd-row">
				<label>
					<strong>
						<?php esc_html_e('Search product', 'hppd'); ?>:
					</strong>
				</label>
				<div class="hppd-suggest">
					<input type="text" id="hppd-remote-search" placeholder="<?php esc_attr_e('Type name of product', 'hppd'); ?>" autocomplete="off"/>
					<div class="hppd-suggest-list" id="hppd-remote-suggest">
					</div>
				</div>
				<input type="hidden" id="hppd-selected-product-id" value="0"/>
				<span class="hppd-note">
					<?php esc_html_e('Pick a product from suggestions', 'hppd'); ?>
				</span>
			</div>
			<div class="hppd-row">
  <label><strong><?php esc_html_e('What to download', 'hppd'); ?>:</strong></label>

  <label>
	<input type="checkbox" id="hppd-flag-short"
	<?php checked( !empty($opts['short_desc_req']) ); ?> />
	<?php esc_html_e('Short description', 'hppd'); ?>
  </label>

  <label>
	<input type="checkbox" id="hppd-flag-specs"
	<?php checked( !empty($opts['load_specs']) ); ?> />
	<?php esc_html_e('Specifications (HTML)', 'hppd'); ?>
  </label>

  <label>
	<input type="checkbox" id="hppd-flag-thumbs"
	<?php checked( !empty($opts['load_thumbs']) ); ?> />
	<?php esc_html_e('Images/Thumbs', 'hppd'); ?>
  </label>
</div>


			<div class="hppd-row">
				<button type="button" class="button button-primary" id="hppd-download-btn" <?php echo $apiEnabled ? '' : 'disabled'; ?>>
					<?php esc_html_e('Download description', 'hppd'); ?>
				</button>
				<span class="hppd-note">
					<?php
					if (!$apiEnabled) {
						esc_html_e('Enable module and set API Token in settings.', 'hppd');
					} else {
						esc_html_e('Sends a request with Bearer API token to content.original.trading.', 'hppd');
					}
					?>
				</span>
			</div>

			<div class="hppd-status" id="hppd-download-status">
			</div>
		</div>


		
		<script>
			(function(){
					const pid = <?php echo (int)$post->ID; ?>;
					const ajax = "<?php echo esc_js(admin_url('admin-ajax.php')); ?>";
					const nonce = "<?php echo esc_js($ajax_nonce); ?>";

					const q = document.getElementById('hppd-remote-search');
					const box = document.getElementById('hppd-remote-suggest');
					const chosen = document.getElementById('hppd-selected-product-id');
					const btn = document.getElementById('hppd-download-btn');
					const status = document.getElementById('hppd-download-status');

					function htmlEscape(s){
						return s.replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[m]));
					}

					// Debounced search
					let t=null;
					q.addEventListener('input', function(){
							const val = q.value.trim();
							chosen.value = '0';
							if (t) clearTimeout(t);
							if (!val || val.length < 2) {
								box.style.display='none'; box.innerHTML=''; return;
							}
							t = setTimeout(function(){
									fetch(ajax, {
											method:'POST',
											headers:{
												'Content-Type':'application/x-www-form-urlencoded'
											},
											body: new URLSearchParams({ action:'hppd_remote_search', _ajax_nonce:nonce, q:val, current_pid:pid })
										}).then(r=>r.json()).then(data=>{
											if (!Array.isArray(data)) {
												box.style.display='none'; box.innerHTML=''; return;
											}
											box.innerHTML = data.map(it => '<div class="hppd-suggest-item" data-id="'+it.id+'" title="'+htmlEscape(it.text)+'">'+htmlEscape(it.text)+'</div><a href="'+it.href+'" target="blanc"><span class="prv_btn" style="">Preview</span></a>').join('');
											box.style.display = data.length ? 'block':'none';
										}).catch(()=>{ box.style.display='none'; box.innerHTML=''; });
								}, 2000);
						});

					box.addEventListener('click', function(e){
							const el = e.target.closest('.hppd-suggest-item');
							if (!el) return;
							chosen.value = el.getAttribute('data-id') || '0';
							q.value = el.textContent || '';
							box.style.display='none';
							box.innerHTML='';
						});

					document.addEventListener('click', function(e){
							if (!box.contains(e.target) && e.target!==q) {
								box.style.display='none';
							}
						});

					// Download
					btn && btn.addEventListener('click', function(){
							status.className = 'hppd-status';
							status.textContent = '<?php echo esc_js(__('Sending request…','hppd')); ?>';

							const payload = {
								action: 'hppd_remote_download',
								_ajax_nonce: nonce,
								current_pid: pid,
								selected_product_id: document.getElementById('hppd-selected-product-id').value || '0',
								selected_query: q.value || '',
									flag_short_desc: document.getElementById('hppd-flag-short')?.checked ? 1 : 0,
								  flag_specs:	document.getElementById('hppd-flag-specs')?.checked ? 1 : 0,
								  flag_thumbs:	document.getElementById('hppd-flag-thumbs')?.checked ? 1 : 0
							};

							btn.disabled = true;
							fetch(ajax, {
									method:'POST',
									headers:{
										'Content-Type':'application/x-www-form-urlencoded'
									},
									body: new URLSearchParams(payload)
								}).then(r=>r.json()).then(res=>{
									btn.disabled = false;
									if (res && res.success) {
										status.className = 'hppd-status ok';
										status.innerHTML = (res.data && res.data.message) ? res.data.message : '<?php echo esc_js(__('Request accepted. Description will update after processing.','hppd')); ?>';
									} else {
										const m = (res && res.data && res.data.message) ? res.data.message : '<?php echo esc_js(__('Error sending request.','hppd')); ?>';
										status.className = 'hppd-status err';
										status.innerHTML = m;
									}
								}).catch(()=>{
									btn.disabled = false;
									status.className = 'hppd-status err';
									status.textContent = '<?php echo esc_js(__('Could not connect to service.','hppd')); ?>';
								});
						});
				})();
		</script>
		<?php
	}
	
	/**
	 * Increments and returns a per-product serial for naming imported media files.
	 *
	 * @param int $post_id Product ID.
	 * @return int Next sequence number.
	 */
	private function next_media_seq(int $post_id): int
	{

		$n = (int) get_post_meta($post_id, '_hppd_media_seq', true);

		$n++;

		update_post_meta($post_id, '_hppd_media_seq', $n);

		return $n;

	}

	/**
	 * Maps MIME type to a file extension for imported media.
	 *
	 * @param string $mime MIME type.
	 * @return string File extension (without dot).
	 */
	private function ext_from_mime(string $mime): string
	{

		$map = [

			'image/jpeg' => 'jpg',

			'image/png'  => 'png',

			'image/webp' => 'webp',

			'image/gif'  => 'gif',

			'image/avif' => 'avif',

			'video/mp4'  => 'mp4',

			'video/webm' => 'webm',

		];

		$mime= strtolower(trim($mime));

		return $map[$mime] ?? 'bin';

	}

	/**
	 * Builds a deterministic media filename: woo_product_{slug}_{id}_{seq}.{ext}
	 *
	 * @param int	$post_id Product ID.
	 * @param string $ext	File extension.
	 * @param string $kind	Media kind hint (img|video).
	 * @return string Preferred filename.
	 */
	private function build_preferred_filename(int $post_id, string $ext, string $kind = 'img'): string
	{

		$slug = (string) get_post_field('post_name', $post_id);

		$slug = $slug !== '' ? sanitize_title($slug) : 'product';

		$ext  = strtolower(preg_replace('~[^a-z0-9]+~i', '', $ext ?: 'bin'));

		$seq  = $this->next_media_seq($post_id);

		return "woo_product_{$slug}_{$post_id}_{$seq}.{$ext}";

	}	

	/**
	* Localize all media URLs in an HTML fragment and strip anything that cannot be
	* safely localized. No remote links are left in the result — if a resource
	* cannot be fetched, the corresponding attribute/tag is removed or nulled.
	*
	* Rules:
	* - HTTPS only, host must be allow-listed by is_allowed_remote_url().
	* - Images: jpg/jpeg/png/gif/webp/avif; Videos: mp4/webm.
	* - Enforce size & MIME checks (declared + probed) on download.
	* - Convert relative/ protocol-relative URLs to absolute using remote_asset_base.
	* - Rewrite src/srcset/data-src/poster/CSS url()/preload <link as="image"> to local URLs.
	* - Final sweep removes any leftover external URLs.
	*/
	private function localize_media_in_html($html, $attach_to_post_id, $allow_video = true)
	{

		if (!is_string($html) || $html === '') return $html;
		// Ensure media helpers are available

		if (!function_exists('media_sideload_image')) {

			require_once ABSPATH . 'wp-admin/includes/media.php';

			require_once ABSPATH . 'wp-admin/includes/file.php';

			require_once ABSPATH . 'wp-admin/includes/image.php';

		}
		$t0 = microtime(true);

		$site				= rtrim(home_url('/'), '/');

		$opts				= $this->get_opts();

		$base				= self::API_IMG_BASE;
		// Strict allow - lists for types we will import

		$allowed_mime_images = ['image/jpeg','image/png','image/webp','image/gif','image/avif'];

		$allowed_mime_video  = ['video/mp4','video/webm'];
		$img_ext			= ['jpg','jpeg','png','gif','webp','avif'];

		$video_ext			= ['mp4','webm']; // ignore other containers
		$stats				= ['downloaded_images'=>0,'downloaded_videos'=>0,'errors'=>0,'maps'=>[]];

		$cache				= []; // remote_abs_url => local_url (dedupe)
		// --- Helpers -------------------------------------------------------------
		$get_ext			=

		function($url)
		{

			$p = parse_url($url, PHP_URL_PATH) ?: '';

			return strtolower(pathinfo($p, PATHINFO_EXTENSION));

		};
		// Resolve to absolute:

		// - keep data: untouched (but we drop it as src / URL later where unsafe)

		// - https:// stays

		// - //example.com → https://example.com

		// - / path → remote base + / path

		// - relative → remote base + relative

		$absolutize =

		function($url) use ($base)
		{

			$u = trim(html_entity_decode((string)$url, ENT_QUOTES));

			if ($u === '' || stripos($u, 'data:') === 0) return $u;

			if (preg_match('#^https?://#i', $u)) return $u;

			if (strpos($u, '//') === 0) return 'https:' . $u;

			if ($u[0] === '/') return rtrim($base, '/') . $u;

			return rtrim($base, '/') . '/' . ltrim($u, '/');

		};
		// Keep a sample of mappings for debug logs

		$log_map =

		function($type, $old, $new) use ( & $stats)
		{

			if ($old === $new) return;

			if (count($stats['maps']) < 50) $stats['maps'][] = ['type'=>$type,'old'=>$old,'new'=>$new];

		};
		// Download + import via core helpers. Returns local URL or throws.

		$download_and_attach =

		function(string $abs, array $allowed_mime, int $max, string $kind) use ($attach_to_post_id, $get_ext)
		{

			[$tmp,$mime] = $this->hppd_fetch_to_tmp($abs, $allowed_mime, $max);
			// ext from URL || MIME

			$ext	= $get_ext($abs) ?: $this->ext_from_mime($mime);

			$name	= $this->build_preferred_filename($attach_to_post_id, $ext, $kind);
			$att_id = $this->hppd_import_attachment($tmp, $mime, $attach_to_post_id, $name);

			$url	= wp_get_attachment_url($att_id);

			if (!$url) throw new RuntimeException('failed to get attachment URL');

			return $url;

		};
		/**

		* The only decision point:

		*  - Return a LOCAL URL (downloaded & imported) on success.

		*  - Return empty string on failure or disallowed → caller will remove attribute/tag.

		*  - Never pass a remote URL back to the output.

		*/

		$process_url =

		function($raw_url, $kind = 'attr') use ( & $cache, $site, $absolutize, $get_ext, $img_ext, $video_ext, $allowed_mime_images, $allowed_mime_video, $download_and_attach, $log_map, & $stats)
		{

			$abs = $absolutize($raw_url);
			// We do not keep data: as sources for external loads

			if ($abs === '' || stripos($abs, 'data:') === 0) return '';
			// Already local to this site → keep as is

			if (stripos($abs, $site) === 0) return $abs;
			// HTTPS with allow - listed host only

			if (!$this->is_allowed_remote_url($abs)) {

				$this->log('error', 'loc blocked (allowlist)', ['url'=>$abs]);

				return '';

			}
			if (isset($cache[$abs])) return $cache[$abs];
			$ext = $get_ext($abs);
			
			$this->log('debug', 'loc abs url', ['url'=>$abs]);
			try {

				if (in_array($ext, $img_ext, true)) {

					$new = $download_and_attach($abs, $allowed_mime_images, 10_000_000, 'img');

					$stats['downloaded_images']++;

					$cache[$abs] = $new;

					$log_map($kind, $abs, $new);

					return $new;

				}

				if (in_array($ext, $video_ext, true)) {

					$new = $download_and_attach($abs, $allowed_mime_video, 50_000_000, 'video');

					$stats['downloaded_videos']++;

					$cache[$abs] = $new;

					$log_map($kind, $abs, $new);

					return $new;

				}

			} catch (\Throwable $e) {

				$stats['errors']++;

				$this->log('error', 'loc error', ['url'=>$abs,'err'=>$e->getMessage()]);

			}
			// Never fall back to remote

			return '';

		};
		
		// --- Rewriters -----------------------------------------------------------
		// 1) srcset / data - srcset → rebuild list, keep only localized candidates

		$html = preg_replace_callback(
		    '/\b(data-)?srcset\s*=\s*([\'"])(.*?)\2/si',
		    function ($m) use ($process_url) {
		        $prefix = $m[1] ? 'data-' : '';
		        $q = $m[2];
		        $orig = $m[3];

		        $rewritten = $this->hppd_rewrite_srcset_preserve($orig, function($u) use ($process_url) {
		            // локалізуємо; якщо не вдалось — лишаємо оригінальний URL
		            $new = $process_url($u, 'srcset');
		            return ($new !== '') ? $new : $u;
		        });

		        return $prefix . 'srcset=' . $q . $rewritten . $q;
		    },
		    $html
		);

		// 2) src / data - src / poster (quoted variants) — drop attribute on failure

		$html = preg_replace_callback(

			'/\b((?:src|data-src|poster))\s*=\s*(?:"|\')+(?!data:)([^"\']+)(?:"|\')/i',

			function($m) use ($process_url)
			{

				$new = $process_url($m[2], 'attr');

				return $new === '' ? '' : ' ' . $m[1] . '="' . $new . '"';

			},

			$html

		);
		// 2b) src / data - src / poster (unquoted) — normalize to quoted or drop

		$html = preg_replace_callback(

			'/\b((?:src|data-src|poster))\s*=\s*(?!["\'])(?!data:)([^>\s]+)/i',

			function($m) use ($process_url)
			{

				$new = $process_url($m[2], 'attr');

				return $new === '' ? '' : ' ' . $m[1] . '="' . $new . '"';

			},

			$html

		);
		// 3) CSS url(...) — replace with local or blank url()

		$html = preg_replace_callback('/url\(\s*([\'"]?)(?!data:)([^)\'"]+)\1\s*\)/i',

			function($m) use ($process_url)
			{

				$q	= $m[1] ?: '';

				$new = $process_url($m[2], 'css');

				return $new === '' ? 'url()' : 'url(' . $q . $new . $q . ')';

			}, $html);
		// 4) < link rel = "preload" as = "image" href = "…" > — drop the tag if cannot localize

		$html = preg_replace_callback(

			'/<link\b[^>]*\brel=([\'"])preload\1[^>]*\bas=([\'"])image\2[^>]*\bhref=([\'"])([^\'"]+)\3[^>]*>/i',

			function($m) use ($process_url)
			{

				$new = $process_url($m[4], 'preload');

				return $new === '' ? '' : str_replace($m[4], $new, $m[0]);

			},

			$html

		);
		// --- Final sweep: make sure NO external URLs slipped through -------------
		// a) src / data - src / poster with absolute URLs → keep only if local

		$html = preg_replace_callback(

			'/\b((?:src|data-src|poster))\s*=\s*([\'"])(https?:\/\/[^"\']+)\2/i',

			function($m) use ($site)
			{

				return (stripos($m[3], $site) === 0) ? $m[0] : '';

			},

			$html

		);
		// b) srcset / data - srcset → keep only local / root - relative entries

		$html = preg_replace_callback('/\b(data-)?srcset\s*=\s*([\'"])(.*?)\2/si',

			function($m) use ($site)
			{

				$q	= $m[2]; $val	= $m[3];

				$parts = preg_split('/\s*,\s*/', trim($val));

				$keep  = [];

				foreach ($parts as $cand) {

					if ($cand === '') continue;

					if (preg_match('/^(\S+)(\s+.*)?$/', $cand, $p)) {

						$u	= $p[1]; $desc = $p[2] ?? '';

						if (stripos($u, $site) === 0 || strpos($u, '/') === 0) $keep[] = $u . $desc;

					}

				}

				return $keep ? (($m[1] ? 'data-' : '') . 'srcset=' . $q . implode(', ', $keep) . $q) : '';

			}, $html);
		// c) css url(https://…) → keep only if local, otherwise blank url()

		$html = preg_replace_callback('/url\(\s*([\'"])?(https?:\/\/[^)\'"]+)\1?\s*\)/i',

			function($m) use ($site)
			{

				return (stripos($m[2], $site) === 0) ? $m[0] : 'url()';

			}, $html);
		// --- Stats & return ------------------------------------------------------
		$this->log('debug', 'loc: summary', [

				'post' => $attach_to_post_id,

				'dt'	=> sprintf('%.3fs', microtime(true) - $t0),

				'downloads' => ['images'=>$stats['downloaded_images'],'videos'=>$stats['downloaded_videos']],

				'errors' => $stats['errors'],

				'maps_sample' => $stats['maps'],

			]);
		return $html;

	}

	/**
	 * Downloads a remote file to a temporary location with strict constraints:
	 * HTTPS, allowlist host, redirects, size, and MIME validation (declared + probed).
	 *
	 * @param string $url		Absolute URL.
	 * @param array  $allowed_mime Allowed MIME types.
	 * @param int	$max_bytes	Maximum allowed size in bytes.
	 * @return array Two-item array [tmp_path, real_mime].
	 *
	 * @throws RuntimeException On validation or network errors.
	 */
	private function hppd_fetch_to_tmp(string $url, array $allowed_mime, int $max_bytes = 10_000_000): array
	{

		if (!$this->is_allowed_remote_url($url)) {

			throw new RuntimeException('URL not allowed');

		}

		$tmp = wp_tempnam($url);

		if (!$tmp) {

			throw new RuntimeException('Cannot create temp file');

		}
		$res = wp_remote_get($url, [

				'timeout'	=> 15,

				'redirection' => 3,

				'stream'	=> true,	// write body to file

				'filename'	=> $tmp,	// target file

				'sslverify'	=> true,

				'headers'	=> ['User-Agent' => 'WP-HPPD/1.0'],

			]);

		if (is_wp_error($res)) {

			@unlink($tmp); throw new RuntimeException($res->get_error_message());

		}
		$code = (int) wp_remote_retrieve_response_code($res);

		$ctype = (string) wp_remote_retrieve_header($res, 'content-type');
		
		

		if ($code < 200 || $code >= 300) {

			@unlink($tmp); throw new RuntimeException('HTTP '.$code);

		}
		$size = @filesize($tmp) ?: 0;

		if ($size <= 0 || $size > $max_bytes) {

			@unlink($tmp); throw new RuntimeException('Too large');

		}
		$fi	= new finfo(FILEINFO_MIME_TYPE);

		$real = (string) $fi->file($tmp);
		$this->log('debug', 'hppd_fetch_to_tmp', ['url'=>$url,'code'=>$code, 'file name'=>$real]);
		// Require BOTH declared and probed MIME to be allowed

		if (!in_array(strtok($ctype, ';'), $allowed_mime, true) || !in_array($real, $allowed_mime, true)) {

			@unlink($tmp); throw new RuntimeException('MIME not allowed ('.$ctype.' / '.$real.')');

		}

		return [$tmp, $real];

	}

	/**
	 * Imports a previously downloaded temp file into the WordPress Media Library.
	 * Respects WP file type policy and returns the attachment ID.
	 *
	 * @param string $tmp			Path to temp file.
	 * @param string $mime			MIME type.
	 * @param int	$post_id		Parent post ID.
	 * @param string $preferred_name Preferred filename for the upload.
	 * @return int Attachment ID.
	 *
	 * @throws RuntimeException If media_handle_sideload fails.
	 */
	private function hppd_import_attachment(string $tmp, string $mime, int $post_id, string $preferred_name): int
	{

		require_once ABSPATH.'wp-admin/includes/file.php';

		require_once ABSPATH.'wp-admin/includes/media.php';

		require_once ABSPATH.'wp-admin/includes/image.php';
		$uploads = wp_get_upload_dir();

		$name	= wp_unique_filename($uploads['path'], sanitize_file_name($preferred_name));

		$file	= ['name'=>$name,'type'=>$mime,'tmp_name'=>$tmp,'error'=>0,'size'=>@filesize($tmp)];
		$check	= wp_check_filetype_and_ext($file['tmp_name'], $file['name']);
		$this->log('debug', 'hppd_import_attachment', ['name'=>$name,'file'=>$file, 'check'=>$check]);

		if (empty($check['ext']) || empty($check['type'])) {

			@unlink($tmp); throw new RuntimeException('File type not allowed by WP');

		}
		$att_id = media_handle_sideload($file, $post_id);

		if (is_wp_error($att_id)) {

			@unlink($tmp); throw new RuntimeException($att_id->get_error_message());

		}

		return (int)$att_id;

	}	

	/**
	* Set WooCommerce product gallery from a list of image URLs — with rules:
	* - 0 unique URLs: no changes
	* - 1 unique URL : set featured only; move previous featured to gallery
	* - >1 unique	: first = featured, rest -> gallery; move previous featured to gallery
	* Nothing is deleted. Existing gallery is preserved and deduped.
	*/
	private function set_product_gallery_from_urls(

		int $product_id,

		array $urls,

		?string $base_url = null,

		?string $featured = null, // ignored by new rules, kept for BC

		bool $fallback_first_as_featured = true	// kept for BC

	): array
	{

		if ($product_id <= 0 || empty($urls)) {

			return ['featured_id' => (int)get_post_thumbnail_id($product_id) ?: null, 'gallery_ids' => array_filter(array_map('intval', explode(',', (string)get_post_meta($product_id, '_product_image_gallery', true)))), 'errors' => ['Empty $product_id or $urls']];

		}
		// Ensure media libs available

		if (!function_exists('media_handle_sideload')) {

			require_once ABSPATH . 'wp-admin/includes/file.php';

			require_once ABSPATH . 'wp-admin/includes/media.php';

			require_once ABSPATH . 'wp-admin/includes/image.php';

		}
		// Normalize base URL (ensure trailing slash)

		if ($base_url) {

			$base_url = rtrim($base_url, '/') . '/';

		}
		$allowed_exts	= ['jpg','jpeg','png','gif','webp'];
		// Current state

		$existing_featured = (int) get_post_thumbnail_id($product_id);

		$existing_gallery = get_post_meta($product_id, '_product_image_gallery', true);

		$existing_ids = array_filter(array_map('intval', explode(',', (string)$existing_gallery)));
		$errors	= [];

		$seen_urls	= [];

		$queue		= [];
		// Resolve relative → absolute and dedupe by cleaned URL

		$resolve_url =
		static function(string $url) use ($base_url): string
		{

			$url = trim($url);

			if ($url === '') return '';

			if ($base_url && ((isset($url[0]) && $url[0] === '/') || !preg_match('#^https?://#i', $url))) {

				$url = ltrim($url, '/');

				$url = $base_url . $url;

			}

			$parts = wp_parse_url($url);

			if (!$parts || empty($parts['scheme']) || empty($parts['host'])) return '';

			$clean = $parts['scheme'].'://'.$parts['host'].(isset($parts['port'])?(':'.$parts['port']):'');

			$clean .= isset($parts['path']) ? $parts['path'] : '';

			return $clean;

		};
		$has_allowed_ext =
		static function(string $url) use ($allowed_exts): bool
		{

			$path = parse_url($url, PHP_URL_PATH) ?: '';

			$ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));

			return $ext && in_array($ext, $allowed_exts, true);

		};
		$sideload_image_to_product =
		function(string $abs_url, int $attach_to)
		{

			try {

				[$tmp,$mime] = $this->hppd_fetch_to_tmp($abs_url, ['image/jpeg','image/png','image/webp','image/gif'], 10_000_000);

				$ext	= pathinfo(parse_url($abs_url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION) ?: $this->ext_from_mime($mime);

				$name	= $this->build_preferred_filename($attach_to, $ext, 'img');

				$att_id = $this->hppd_import_attachment($tmp, $mime, $attach_to, $name);

				return (int)$att_id;

			} catch (\Throwable $e) {

				return new WP_Error('download_failed', $e->getMessage());

			}

		};
		// 1) Resolve & dedupe by URL; keep order

		foreach ($urls as $u) {

			$abs = $resolve_url((string)$u);

			if ($abs === '') {
				$errors[] = 'Skipped invalid URL: '.(string)$u; continue;
			}

			if (!$has_allowed_ext($abs)) {
				$errors[] = 'Skipped unsupported extension: '.esc_url($abs); continue;
			}

			if (isset($seen_urls[$abs])) continue;

			$seen_urls[$abs] = true;

			$queue[] = $abs;

		}
		$unique_count = count($queue);

		if ($unique_count === 0) {

			// Rule: 0 → no changes at all

			return ['featured_id' => $existing_featured ?: null, 'gallery_ids' => $existing_ids, 'errors' => array_values(array_unique($errors))];

		}
		// 2) Download images (in order). Map URL -> attachment ID

		$url_to_id = [];

		foreach ($queue as $abs_url) {

			$res = $sideload_image_to_product($abs_url, $product_id);

			if (is_wp_error($res)) {
				$errors[] = $res->get_error_message(); continue;
			}

			$url_to_id[$abs_url] = (int)$res;

		}
		// If first failed but others ok — try to promote next available as featured

		$ordered_new_ids = [];

		foreach ($queue as $abs_url) {

			if (isset($url_to_id[$abs_url])) $ordered_new_ids[] = $url_to_id[$abs_url];

		}

		if (empty($ordered_new_ids)) {

			// Nothing downloaded — keep state

			return ['featured_id' => $existing_featured ?: null, 'gallery_ids' => $existing_ids, 'errors' => array_values(array_unique($errors))];

		}
		// 3) Apply rules

		// Featured = first successfully downloaded

		$new_featured_id = (int)$ordered_new_ids[0];
		// Rule says we DO set the new featured even if there was an old one

		set_post_thumbnail($product_id, $new_featured_id);
		// Gallery assembly:

		// - Start with existing gallery as baseline

		$gallery_ids = $existing_ids;
		// - Move previous featured to gallery (if existed and differs)

		if ($existing_featured && $existing_featured !== $new_featured_id) {

			if (!in_array($existing_featured, $gallery_ids, true)) {

				$gallery_ids[] = $existing_featured;

			}

		}
		// - If > 1 unique: add the rest (except the one used as featured)

		if ($unique_count > 1) {

			$rest = array_slice($ordered_new_ids, 1);

			foreach ($rest as $att_id) {

				if (!in_array($att_id, $gallery_ids, true)) {

					$gallery_ids[] = (int)$att_id;

				}

			}

		}

		

		
		// Dedup & persist

		$gallery_ids = array_values(array_unique(array_filter(array_map('intval', $gallery_ids))));

		update_post_meta($product_id, '_product_image_gallery', implode(',', $gallery_ids));
		return [

			'featured_id' => $new_featured_id,

			'gallery_ids' => $gallery_ids,

			'errors'	=> array_values(array_unique($errors)),

		];

	}	

	/* ================= Logger ================= */

	private function log($level, $msg, $ctx = [])
	{
		$opt	= $this->get_opts();
		$levels = ['off'=>0,'error'=>1,'info'=>2,'debug'=>3];
		$current= $levels[$opt['log_level']] ?? 0;
		$lvl	= $levels[$level] ?? 0;
		if ($lvl > $current || $current === 0) return;
		if (!empty($ctx)) $msg .= ' ' . wp_json_encode($ctx, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		error_log('[hppd] ' . strtoupper($level) . ': ' . $msg);
	}	/* ==================== Admin AJAX for Search/Catalog/Download ==================== */
	public function ajax_remote_search()
	{
		if (!current_user_can('manage_woocommerce')) wp_send_json([]);
		check_ajax_referer('hppd_remote_' . (int)($_POST['current_pid'] ?? 0));
		$q = sanitize_text_field($_POST['q'] ?? '');
		if (strlen($q) < 2) wp_send_json([]);
		$json = $this->fetch_remote_catalog('api/connect_my_store/search', ['filter_name' => $q]);
		$items= [];
		if (is_array($json)) {
			if (!empty($json['data']) && is_array($json['data'])) {
				foreach ($json['data'] as $row) {
					$rid = (int)($row['product_id'] ?? 0);

					$name = (string)($row['name'] ?? '');

					$thumb = (string)($row['thumb'] ?? '');

					$href = (string)($row['href'] ?? '');
					if ($rid && $name !== '') $items[] = ['id'=>$rid, 'text'=>$name, 'thumb'=>$thumb, 'href'=>$href];
				}
			}
		}
		wp_send_json($items);
	}
	private function fetch_remote_catalog(string $route, array $query = [])
	{
		$url1			= add_query_arg(array_merge(['route' => $route], $query), self::API_URL_BASE);
		$route_fallback = preg_replace('~^api/~', 'api/', $route);
		$url2			= add_query_arg(array_merge(['route' => $route_fallback], $query), self::API_URL_BASE);
		$opts			= $this->get_opts();
		$headers		= ['Accept' => 'application/json'];
		if (!empty($opts['api_token'])) {
			$headers['Authorization'] = 'Bearer ' . $opts['api_token'];
		}
		$try =

		function($url) use ($headers)
		{
			$resp = wp_remote_get($url, ['timeout'=>20, 'headers'=>$headers, 'redirection' => 3]);
			if (is_wp_error($resp)) {
				$this->log('error', 'catalog GET error', ['url'=>$url,'err'=>$resp->get_error_message()]);
				return null;
			}
			$code = wp_remote_retrieve_response_code($resp);
			$body = wp_remote_retrieve_body($resp);
			$this->log('debug', 'catalog GET', [
					'url'  => $url,
					'code' => $code,
					'body_snip' => mb_substr((string)$body, 0, 300)
				]);
			if ($code >= 300 || $body === '' || $body[0] === '<') return null;
			$json = json_decode($body, true);
			return is_array($json) ? $json : null;
		};
		$json = $try($url1);
		if (!is_array($json) || (!isset($json['data']) && !isset($json['products']) && !isset($json[0]))) {
			$json2 = $try($url2);
			if (is_array($json2)) return $json2;
		}
		return $json;
	}
	public function ajax_usage_tokens()
	{

		if (!current_user_can('manage_woocommerce')) wp_send_json_error(['message'=>__('Permission denied','hppd')]);

		check_ajax_referer('hppd_usage_tokens');
		$opts = $this->get_opts();

		$this->log('debug', 'usage: ajax_tokens start', [

				'user_id' => get_current_user_id(),

				'enabled' => (int)!empty($opts['status']),

				'has_token' => (int)!empty($opts['api_token']),

			]);
		if (empty($opts['status']) || empty($opts['api_token'])) {

			$this->log('error', 'usage: ajax_tokens disabled_or_no_token');

			wp_send_json_error(['message'=>__('Enable module and set API Token in settings.', 'hppd')]);

		}
		$res = $this->fetch_tokens_from_service();
		if (!empty($res['ok'])) {

			$this->update_opts_partial(['tokens_left' => (int)$res['tokens']]);

			$this->log('info', 'usage: ajax_tokens ok', ['tokens'=>(int)$res['tokens']]);

			wp_send_json_success(['tokens'=>(int)$res['tokens']]);

		}
		$this->log('error', 'usage: ajax_tokens fail', ['error'=>$res['error'] ?? 'unknown']);

		wp_send_json_error(['message'=>__('Could not get tokens','hppd')]);

	}
	
	public function ajax_remote_download()
	{

		if (!current_user_can('manage_woocommerce')) wp_send_json_error(['message'=>__('Permission denied','hppd')]);
		$pid = (int)($_POST['current_pid'] ?? 0);

		check_ajax_referer('hppd_remote_' . $pid);
		$opts = $this->get_opts();

		if (empty($opts['status']) || empty($opts['api_token'])) {

			wp_send_json_error(['message'=>__('Enable module and set API Token in settings.', 'hppd')]);

		}
		$selected_pid = (int)($_POST['hppd-selected-product-id'] ?? 0); // server Product_id

		$selected_query = sanitize_text_field($_POST['selected_query'] ?? '');
		
		
		$language_code  = $this->get_product_lang_code($pid) ?: get_locale();		// 2) request_id
		$this->log('debug', '[POST CHECK in ajax_remote_download]', print_r($_POST, true));
		$request_id	= wp_generate_uuid4();
		$opts			= $this->get_opts();

		$extra		= [

			'selected_query'	=> (string)($_POST['selected_query'] ?? ''),

			'server_product_id'=> (int)($_POST['selected_product_id'] ?? 0),

			'request_id'		=> $request_id,

		];
		$this->log('debug', '[extra CHECK in ajax_remote_download]', print_r($extra, true));

		if (isset($_POST['flag_short_desc'])) $extra['flag_short_desc'] = (int) !! $_POST['flag_short_desc'];

		if (isset($_POST['flag_specs']))	$extra['flag_specs'] = (int) !! $_POST['flag_specs'];

		if (isset($_POST['flag_thumbs']))	$extra['flag_thumbs'] = (int) !! $_POST['flag_thumbs'];
		$payload = $this->build_outgoing_payload([(int)$_POST['current_pid']], $opts, $extra);
		

		$this->log_outgoing_request_row($request_id, $pid, (int)$payload['server_product_id'], $language_code);
		

		$args = $this->request_args($payload, $opts);

		$resp = wp_remote_post(self::API_URL_POST, $args);

		if (is_wp_error($resp)) {

			$this->update_outgoing_request_http($request_id, 0, $resp->get_error_message());

			wp_send_json_error(['message'=>__('Connection error','hppd')]);

		}
		$code = (int) wp_remote_retrieve_response_code($resp);

		$body = (string) wp_remote_retrieve_body($resp);

		$this->update_outgoing_request_http($request_id, $code, $body);
		$json = json_decode($body, true);
		// Save tokens_left (if backend returns it)

		if (is_array($json)) {

			if (isset($json['tokens_left'])) {

				$this->update_opts_partial(['tokens_left' => (int)$json['tokens_left']]);

			} elseif (isset($json['quota_left'])) {

				// backward compat

				$this->update_opts_partial(['tokens_left' => (int)$json['quota_left']]);

			}

		}
		if ($code >= 300) {

			$msg = (is_array($json) && !empty($json['error'])) ? $json['error'] : ('HTTP ' . $code);

			wp_send_json_error(['message'=>esc_html($msg)]);

		}
		$notice = '';

		if (is_array($json)) {

			if (isset($json['tokens_left'])) {

				$notice = sprintf(esc_html__('Request accepted. Tokens left: %d', 'hppd'), (int)$json['tokens_left']);

			} elseif (isset($json['quota_left'])) {

				$notice = sprintf(esc_html__('Request accepted. Free quota left: %d', 'hppd'), (int)$json['quota_left']);

			}

		}

		if (!$notice) $notice = __('Request accepted. Description will update after processing.', 'hppd');
		wp_send_json_success(['message'=>$notice, 'raw'=>$json]);

	}
}
new hppd_Module();
