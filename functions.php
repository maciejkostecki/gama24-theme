<?php
/**
 * Storefront Child theme functions.
 *
 * @package storefront-child
 */

/**
 * Note on stylesheet loading:
 * Storefront's parent theme already enqueues this child theme's style.css
 * automatically (see Storefront_inc/class-storefront.php -> child_scripts),
 * loading it AFTER the parent + WooCommerce CSS. So we do NOT enqueue it here
 * again — a second enqueue with the same handle would be a silent no-op.
 */

/**
 * Serve product catalog thumbnails UNCROPPED.
 *
 * By default WooCommerce hard-crops the `woocommerce_thumbnail` size (used in
 * shop/category loops) to a fixed aspect ratio, physically cutting pixels out
 * of the generated image file. Forcing crop => 0 makes WordPress scale each
 * image to fit inside the bounding box while preserving its aspect ratio, so
 * no part of the product image is lost — regardless of the original size.
 *
 * NOTE: this only affects images generated from now on. Existing thumbnails
 * must be regenerated once (see the README note / regenerate thumbnails).
 */
add_filter( 'woocommerce_get_image_size_thumbnail', 'storefront_child_uncropped_thumbnail' );
function storefront_child_uncropped_thumbnail( $size ) {
	$size['height'] = ''; // Let height follow each image's aspect ratio.
	$size['crop']   = 0;  // Scale to fit the width, never crop.
	return $size;
}

/*
 * Note: we deliberately do NOT touch the `gallery_thumbnail` size. It is a
 * fixed square that WordPress ratio-matches when picking an intermediate image
 * size; clearing its height triggers a fatal in wp_constrain_dimensions().
 * The small gallery nav thumbnails staying square is expected, and the child
 * theme CSS already fits their content with object-fit.
 */

/**
 * Force the WooCommerce "Product Categories" widget to render hierarchically.
 *
 * The accordion needs children nested inside their parent as <ul class="children">.
 * Without "Show hierarchy" the widget outputs a flat list of every category,
 * which is exactly what we're trying to avoid. Forcing it here means the widget
 * works as an accordion regardless of how the widget option is set.
 */
add_filter( 'widget_display_callback', 'storefront_child_force_category_hierarchy', 10, 2 );
function storefront_child_force_category_hierarchy( $instance, $widget ) {
	if ( isset( $widget->id_base ) && 'woocommerce_product_categories' === $widget->id_base ) {
		$instance['hierarchical'] = 1;
		$instance['dropdown']     = 0;
	}
	return $instance;
}

/**
 * Same intent for the block version (woocommerce/product-categories):
 * keep the hierarchy nested and always render the full top-level tree so the
 * accordion can collapse it, rather than only the current category's children.
 */
add_filter( 'render_block_data', 'storefront_child_force_category_block_hierarchy' );
function storefront_child_force_category_block_hierarchy( $block ) {
	if ( isset( $block['blockName'] ) && 'woocommerce/product-categories' === $block['blockName'] ) {
		$block['attrs']['isHierarchical']   = true;
		$block['attrs']['showChildrenOnly'] = false;
		$block['attrs']['isDropdown']       = false;
	}
	return $block;
}

/**
 * Enqueue the child theme's front-end script(s).
 */
add_action( 'wp_enqueue_scripts', 'storefront_child_scripts', 30 );
function storefront_child_scripts() {
	wp_enqueue_script(
		'storefront-child-category-accordion',
		get_stylesheet_directory_uri() . '/assets/js/category-accordion.js',
		array(),
		wp_get_theme()->get( 'Version' ),
		true
	);

	// Homepage slider: front page only, and only when there are slides to show.
	if ( storefront_child_show_homepage_slider() ) {
		wp_enqueue_script(
			'storefront-child-homepage-slider',
			get_stylesheet_directory_uri() . '/assets/js/homepage-slider.js',
			array(),
			wp_get_theme()->get( 'Version' ),
			true
		);
	}

	// Phone-order button: single product pages only.
	if ( function_exists( 'is_product' ) && is_product() ) {
		wp_enqueue_script(
			'storefront-child-phone-order',
			get_stylesheet_directory_uri() . '/assets/js/phone-order.js',
			array(),
			wp_get_theme()->get( 'Version' ),
			true
		);

		wp_add_inline_script(
			'storefront-child-phone-order',
			'window.storefrontChildPhoneOrder = ' . wp_json_encode( storefront_child_phone_order_js_data() ) . ';',
			'before'
		);

		if ( storefront_child_show_vibe_button() ) {
			// Version null: the URL already carries a query string, and the
			// file is Vibe's to cache-bust, not ours.
			wp_enqueue_script(
				'vibe-rental-button',
				'https://api.vibe.pl/button/render.js?uuid=' . STOREFRONT_CHILD_VIBE_UUID,
				array(),
				null,
				true
			);
		}
	}
}

/**
 * Data handed to assets/js/phone-order.js so it can repeat the open/closed
 * decision client-side. Same hours PHP used, so the two agree.
 *
 * The timezone is the site's own setting, but only when it is a real IANA
 * name: WordPress also allows a bare UTC offset ("+02:00"), which older
 * Intl.DateTimeFormat implementations reject as a timeZone. In that case fall
 * back to Europe/Warsaw, which is what the shop actually runs on.
 *
 * @return array
 */
function storefront_child_phone_order_js_data() {
	$tz = wp_timezone()->getName();

	return array(
		'timezone' => false !== strpos( $tz, '/' ) ? $tz : 'Europe/Warsaw',
		'hours'    => storefront_child_phone_order_hours(),
	);
}

/**
 * Which templates should render full-width, without Storefront's sidebar.
 *
 * Central list so the sidebar removal and the body class below always agree.
 * Add more conditional tags here (e.g. is_cart()) to extend the behavior.
 * Guarded with function_exists() because these are WooCommerce conditionals.
 *
 * @return bool True on pages that should drop the sidebar.
 */
function storefront_child_is_no_sidebar_page() {
	if ( ! function_exists( 'is_product' ) ) {
		return false; // WooCommerce inactive: nothing to do.
	}

	return is_product() || is_checkout() || is_cart();
}

/**
 * Remove the sidebar on full-width templates.
 *
 * Storefront attaches its sidebar to the `storefront_sidebar` action (see
 * inc/storefront-template-hooks.php: add_action( 'storefront_sidebar',
 * 'storefront_get_sidebar', 10 )). Detaching that callback drops the sidebar
 * entirely. The companion body class below then lets the child theme CSS
 * stretch the content column to full width — Storefront's content area is
 * otherwise a fixed ~74% and would leave the freed space empty.
 *
 * We hook `wp` (not an earlier hook) because conditional tags like is_checkout()
 * are only reliable once the main query has run.
 */
add_action( 'wp', 'storefront_child_remove_sidebar' );
function storefront_child_remove_sidebar() {
	if ( storefront_child_is_no_sidebar_page() ) {
		remove_action( 'storefront_sidebar', 'storefront_get_sidebar', 10 );
	}
}

/**
 * Tag those templates so the CSS can widen the content column once the sidebar
 * has been removed above.
 */
add_filter( 'body_class', 'storefront_child_no_sidebar_body_class' );
function storefront_child_no_sidebar_body_class( $classes ) {
	if ( storefront_child_is_no_sidebar_page() ) {
		$classes[] = 'storefront-child-no-sidebar';
	}
	return $classes;
}






/**
 * Remove "Raty Przelewy24" from the checkout payment list.
 *
 * The installments gateway (`p24-online-payments-303`) is a virtual gateway the
 * Przelewy24 plugin injects whenever the `p24_installments_show_as_payment_method`
 * option is 'yes' — see Installments::add_as_gateway() for the classic checkout
 * and Installments::add_as_gateway_in_block() for the block checkout.
 *
 * There is no admin toggle for it: the plugin declares that field (and the module
 * enable flag) as disabled + force_default + hide in
 * includes/Installments/Settings.php, and Module_Settings::set_defaults() re-forces
 * it to 'yes' on plugin activation, on every version update, and every time the
 * wc-settings section=installments screen is saved. Overwriting the option in the
 * database therefore does not stick, and patching the plugin would both be undone
 * by updates and break its own checksum integrity check
 * (includes/Integrity/checksums.php).
 *
 * So we short-circuit the read instead. A `pre_option_` filter makes every
 * get_option() call for that key return 'no', which is what both gateway
 * registration paths gate on.
 *
 * Deliberately scoped to the payment method only: `p24_installments_enabled`
 * is left alone, so the installments widget / simulator on product pages keeps
 * working.
 */
add_filter( 'pre_option_p24_installments_show_as_payment_method', 'storefront_child_disable_p24_installments' );
function storefront_child_disable_p24_installments() {
	return 'no';
}

/**
 * Belt and braces: drop the gateway by ID as well, in case it ever gets
 * registered by another path (e.g. restored from the cached payment methods
 * list). Priority 100 runs after the plugin's own filters, which sit at
 * default priority and at 1 respectively.
 */
add_filter( 'woocommerce_payment_gateways', 'storefront_child_unregister_p24_installments', 100 );
function storefront_child_unregister_p24_installments( $gateways ) {
	if ( ! is_array( $gateways ) ) {
		return $gateways;
	}

	return array_values( array_filter( $gateways, function( $gateway ) {
		return ! ( is_object( $gateway ) && isset( $gateway->id ) && 'p24-online-payments-303' === $gateway->id );
	} ) );
}

add_filter( 'woocommerce_available_payment_gateways', 'storefront_child_remove_p24_installments', 100 );
function storefront_child_remove_p24_installments( $gateways ) {
	if ( is_array( $gateways ) ) {
		unset( $gateways['p24-online-payments-303'] );
	}
	return $gateways;
}




/**
 * Add your custom functions below this line.
 */

/* ==========================================================================
   Phone orders on single product pages.

   Renders a "Zamów przez telefon" button beside the add-to-cart button. During
   business hours it is a tel: link; outside them it opens a Contact Form 7
   dialog that collects a callback number.

   Both states are always rendered. PHP picks the correct one up front (using
   the site's own timezone, so there is no flash of the wrong button and remote
   visitors are not judged by their own clock), and assets/js/phone-order.js
   re-evaluates on load against the shop's timezone. That second check exists
   so a full-page cache or CDN in front of the site cannot freeze the button in
   whichever state happened to be cached, and so a tab left open across 18:00
   corrects itself.
   ========================================================================== */

define( 'STOREFRONT_CHILD_PHONE_NUMBER', '+48173070844' );
define( 'STOREFRONT_CHILD_PHONE_FORM', '[contact-form-7 id="4713ba3" title="Zamowienie-telefoniczne"]' );

/**
 * Business hours, keyed by ISO-8601 day number (1 = Monday ... 7 = Sunday).
 *
 * Each value is array( open, close ) in 24h HH:MM, or null for a closed day.
 * Single source of truth: PHP reads this directly and the same array is handed
 * to the front-end script, so the two can never drift apart.
 *
 * @return array
 */
function storefront_child_phone_order_hours() {
	return apply_filters( 'storefront_child_phone_order_hours', array(
		1 => array( '10:00', '18:00' ),
		2 => array( '10:00', '18:00' ),
		3 => array( '10:00', '18:00' ),
		4 => array( '10:00', '18:00' ),
		5 => array( '10:00', '18:00' ),
		6 => array( '10:00', '13:00' ),
		7 => null,
	) );
}

/**
 * Are phone orders being taken right now?
 *
 * @return bool
 */
function storefront_child_phone_order_is_open() {
	$now   = new DateTimeImmutable( 'now', wp_timezone() );
	$hours = storefront_child_phone_order_hours();
	$today = (int) $now->format( 'N' );

	if ( empty( $hours[ $today ] ) ) {
		return false;
	}

	list( $open, $close ) = $hours[ $today ];
	$minutes              = (int) $now->format( 'G' ) * 60 + (int) $now->format( 'i' );

	return $minutes >= storefront_child_hhmm_to_minutes( $open )
		&& $minutes < storefront_child_hhmm_to_minutes( $close );
}

/**
 * "10:00" -> 600. Minutes since midnight.
 *
 * @param string $hhmm 24h time.
 * @return int
 */
function storefront_child_hhmm_to_minutes( $hhmm ) {
	$parts = explode( ':', $hhmm );
	return (int) $parts[0] * 60 + (int) ( isset( $parts[1] ) ? $parts[1] : 0 );
}

/**
 * Tracks whether the button has already been output for this request, so the
 * inline hook and the fallback hook below never both fire.
 *
 * @param bool|null $set Pass true to mark as rendered; null to read.
 * @return bool
 */
function storefront_child_phone_order_rendered( $set = null ) {
	static $rendered = false;
	if ( true === $set ) {
		$rendered = true;
	}
	return $rendered;
}

/**
 * Preferred position: inside <form class="cart">, immediately after the
 * add-to-cart button, which puts the two in the same flex row.
 *
 * Restricted to simple and external products on purpose:
 *
 * - variable: this hook lives in variation-add-to-cart-button.php, inside
 *   .woocommerce-variation-add-to-cart, which WooCommerce keeps hidden until a
 *   variation is selected — the phone button would vanish with it.
 * - grouped: the form wraps a product table, and turning it into a flex row
 *   would drag the table and the button side by side.
 *
 * Both fall through to the standalone position below instead.
 */
add_action( 'woocommerce_after_add_to_cart_button', 'storefront_child_phone_order_inline' );
function storefront_child_phone_order_inline() {
	global $product;

	if ( ! is_a( $product, 'WC_Product' ) || ! $product->is_type( array( 'simple', 'external' ) ) ) {
		return;
	}

	storefront_child_phone_order_rendered( true );
	get_template_part( 'template-parts/phone-order-button' );
}

/**
 * Fallback position: its own row directly under the add-to-cart area.
 *
 * Priority 31 sits between woocommerce_template_single_add_to_cart (30) and
 * woocommerce_template_single_meta (40). This is what renders the button for
 * variable and grouped products, and — the case that matters most — for
 * out-of-stock products, where there is no add-to-cart form at all and calling
 * is the only way left to order.
 */
add_action( 'woocommerce_single_product_summary', 'storefront_child_phone_order_standalone', 31 );
function storefront_child_phone_order_standalone() {
	if ( storefront_child_phone_order_rendered() ) {
		return;
	}

	storefront_child_phone_order_rendered( true );
	get_template_part( 'template-parts/phone-order-button', null, array( 'standalone' => true ) );
}

/**
 * Vibe "Wynajmij od X zł/mc" rental button.
 *
 * Vibe only ships one script, written for PrestaShop. render.js ignores where
 * it is included: it waits for an anchor matched by a selector stored on
 * Vibe's side for this shop — `#buy_block .box-cart-bottom > div:first-of-type`
 * — and inserts its button after it. So we print an empty element that matches.
 * If Vibe ever changes that selector, this markup must follow, or the button
 * silently stops appearing.
 *
 * The script then fetches the monthly rate for the current page URL and removes
 * the button when Vibe has none, so products Vibe doesn't know show nothing.
 */
define( 'STOREFRONT_CHILD_VIBE_UUID', '822594d9-cf1d-4f74-9605-a539fe4c9765' );

/**
 * In-stock products only: renting something that can't ship makes no sense.
 * Shared by the anchor and the enqueue so the script never loads without it.
 *
 * @return bool
 */
function storefront_child_show_vibe_button() {
	$product = wc_get_product( get_queried_object_id() );
	return $product && $product->is_in_stock();
}

/**
 * Priority 32: its own row under the add-to-cart area and the phone-order
 * fallback (31), above the product meta (40). Not inside <form class="cart">:
 * that row already holds two buttons, and on variable products it stays hidden
 * until a variation is chosen.
 */
add_action( 'woocommerce_single_product_summary', 'storefront_child_vibe_anchor', 32 );
function storefront_child_vibe_anchor() {
	if ( ! storefront_child_show_vibe_button() ) {
		return;
	}

	echo '<div id="buy_block" class="vibe-rental"><div class="box-cart-bottom"><div></div></div></div>';
}

/**
 * The dialog itself, rendered after the product summary.
 *
 * Two constraints pick this hook:
 *
 * 1. It must sit outside <form class="cart">. Contact Form 7 outputs a <form>
 *    of its own, and nested forms are invalid HTML — the browser drops the
 *    inner one, which would break submission entirely.
 * 2. It must sit inside the loop. Contact Form 7 records which post a form was
 *    embedded in via its _wpcf7_container_post hidden field, and
 *    WPCF7_ContactForm::form_hidden_fields() only fills that in when
 *    in_the_loop() is true. Rendered on wp_footer — after the loop has ended —
 *    it would be 0, and the [_post_title] / [_post_url] special mail tags
 *    would silently resolve to nothing.
 *
 * woocommerce_after_single_product_summary satisfies both: it fires inside
 * content-single-product.php's loop, after the .summary div has closed.
 * Priority 5 keeps it ahead of the upsell (15) and related products (20)
 * blocks.
 */
add_action( 'woocommerce_after_single_product_summary', 'storefront_child_phone_order_dialog', 5 );
function storefront_child_phone_order_dialog() {
	if ( ! storefront_child_phone_order_rendered() ) {
		return;
	}

	get_template_part( 'template-parts/phone-order-dialog' );
}

/**
 * Give the form's submit button Storefront's primary-button styling.
 *
 * Sending the callback request is the primary action inside the dialog, so it
 * should look exactly like "Dodaj do koszyka". Those colours are Customizer
 * settings (storefront_button_alt_background_color and friends) rather than
 * fixed values in the stylesheet, so copying hex codes into our SCSS would
 * drift the moment anyone changes the theme colours. Borrowing the classes
 * keeps the two in step permanently.
 *
 * Applied only around our own do_shortcode() call — see
 * template-parts/phone-order-dialog.php — so other Contact Form 7 forms on the
 * site keep their default appearance.
 *
 * @param string $html Rendered form markup.
 * @return string
 */
function storefront_child_phone_order_submit_classes( $html ) {
	return str_replace( 'wpcf7-submit', 'wpcf7-submit button alt', $html );
}


/* ==========================================================================
   Homepage slider.

   A banner carousel that sits directly below the primary navigation on the
   front page only, spanning the full container width — i.e. across both the
   content column and the sidebar, which the homepage keeps.

   Slides are a small custom post type rather than a hardcoded array or a
   Customizer section, so the shop owner can add, remove and reorder banners in
   wp-admin without a code change. Each slide is a featured image plus an
   optional destination URL; the artwork carries its own text, so there is no
   overlaid markup to fight the image on narrow screens.
   ========================================================================== */

/**
 * Register the "Slajdy" post type.
 *
 * `public => false` with `show_ui => true` is deliberate: slides are fragments
 * of the homepage, not pages of their own. That combination gives them an
 * admin screen while keeping them out of the front-end router, out of search
 * results, and out of the nav-menu picker — a visitor can never land on
 * /sc_slide/whatever.
 *
 * `page-attributes` is what supplies the numeric "Kolejność" field. The query
 * below orders by menu_order, so that field is how the banners are sequenced.
 *
 * The post type is left out of the REST API, which means WordPress serves it
 * with the classic editor. That is the desired screen here: a title, a
 * featured image and a URL, with no block canvas inviting body content that
 * the template would silently ignore.
 */
add_action( 'init', 'storefront_child_register_slide_post_type' );
function storefront_child_register_slide_post_type() {
	register_post_type(
		'sc_slide',
		array(
			'labels'               => array(
				'name'                  => __( 'Slajdy', 'storefront-child' ),
				'singular_name'         => __( 'Slajd', 'storefront-child' ),
				'menu_name'             => __( 'Slajdy', 'storefront-child' ),
				'add_new'               => __( 'Dodaj nowy', 'storefront-child' ),
				'add_new_item'          => __( 'Dodaj nowy slajd', 'storefront-child' ),
				'edit_item'             => __( 'Edytuj slajd', 'storefront-child' ),
				'new_item'              => __( 'Nowy slajd', 'storefront-child' ),
				'view_item'             => __( 'Zobacz slajd', 'storefront-child' ),
				'search_items'          => __( 'Szukaj slajdów', 'storefront-child' ),
				'all_items'             => __( 'Wszystkie slajdy', 'storefront-child' ),
				'not_found'             => __( 'Nie znaleziono slajdów.', 'storefront-child' ),
				'not_found_in_trash'    => __( 'Brak slajdów w koszu.', 'storefront-child' ),
				'featured_image'        => __( 'Grafika slajdu', 'storefront-child' ),
				'set_featured_image'    => __( 'Ustaw grafikę slajdu', 'storefront-child' ),
				'remove_featured_image' => __( 'Usuń grafikę slajdu', 'storefront-child' ),
				'use_featured_image'    => __( 'Użyj jako grafiki slajdu', 'storefront-child' ),
			),
			'public'               => false,
			'show_ui'              => true,
			'show_in_menu'         => true,
			'show_in_nav_menus'    => false,
			'publicly_queryable'   => false,
			'exclude_from_search'  => true,
			'has_archive'          => false,
			'rewrite'              => false,
			'query_var'            => false,
			'hierarchical'         => false,
			'menu_position'        => 21,
			'menu_icon'            => 'dashicons-images-alt2',
			'supports'             => array( 'title', 'thumbnail', 'page-attributes' ),
			'register_meta_box_cb' => 'storefront_child_slide_meta_boxes',
		)
	);
}

/**
 * The 3:1 banner crop the slider renders.
 *
 * Hard-cropped on purpose, so every slide is exactly the same shape and the
 * page does not change height as the carousel advances. This does not conflict
 * with storefront_child_uncropped_thumbnail() above: that filter targets
 * WooCommerce's `woocommerce_thumbnail` size for product images, which is a
 * different size entirely.
 *
 * Registered at `after_setup_theme` because the parent theme's
 * add_theme_support( 'post-thumbnails' ) runs there (see
 * storefront/inc/class-storefront.php); image sizes are only meaningful once
 * thumbnail support exists.
 */
add_action( 'after_setup_theme', 'storefront_child_register_slide_image_size', 20 );
function storefront_child_register_slide_image_size() {
	add_image_size( 'storefront_child_slide', 1200, 400, true );
}

/**
 * Offer the slide crop in the media library's size dropdown, so the size is
 * visible (and pickable) rather than existing only in code.
 */
add_filter( 'image_size_names_choose', 'storefront_child_slide_image_size_name' );
function storefront_child_slide_image_size_name( $sizes ) {
	$sizes['storefront_child_slide'] = __( 'Slajd (1200×400)', 'storefront-child' );
	return $sizes;
}

/**
 * Meta boxes for the slide edit screen.
 *
 * Wired through register_post_type()'s `register_meta_box_cb` rather than the
 * add_meta_boxes hook — same result, but it keeps the box's existence tied to
 * the post type that owns it.
 *
 * @param WP_Post $post Slide being edited.
 */
function storefront_child_slide_meta_boxes( $post ) {
	add_meta_box(
		'storefront-child-slide-url',
		__( 'Odnośnik slajdu', 'storefront-child' ),
		'storefront_child_slide_url_meta_box',
		'sc_slide',
		'normal',
		'high'
	);
}

/**
 * The destination-URL field.
 *
 * Optional: a slide with no URL renders as a plain image rather than as an
 * anchor with an empty href, which would be a focusable control that goes
 * nowhere.
 *
 * @param WP_Post $post Slide being edited.
 */
function storefront_child_slide_url_meta_box( $post ) {
	$url = get_post_meta( $post->ID, '_storefront_child_slide_url', true );

	wp_nonce_field( 'storefront_child_slide_url', 'storefront_child_slide_url_nonce' );
	?>
	<p>
		<label for="storefront-child-slide-url">
			<?php esc_html_e( 'Adres, do którego prowadzi slajd (opcjonalnie):', 'storefront-child' ); ?>
		</label>
	</p>
	<p>
		<input type="url" class="large-text code" id="storefront-child-slide-url"
			name="storefront_child_slide_url"
			value="<?php echo esc_attr( $url ); ?>"
			placeholder="<?php echo esc_attr( home_url( '/' ) ); ?>">
	</p>
	<p class="description">
		<?php esc_html_e( 'Zostaw puste, aby slajd nie był klikalny.', 'storefront-child' ); ?>
	</p>
	<?php
}

/**
 * Persist the destination URL.
 *
 * Bails on autosave and on a missing/invalid nonce, and re-checks the
 * capability against this specific post rather than trusting that only editors
 * reach the screen.
 *
 * @param int     $post_id Slide ID.
 * @param WP_Post $post    Slide.
 */
add_action( 'save_post_sc_slide', 'storefront_child_save_slide_url', 10, 2 );
function storefront_child_save_slide_url( $post_id, $post ) {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}

	if ( ! isset( $_POST['storefront_child_slide_url_nonce'] ) ) {
		return; // Not our form (quick edit, REST, programmatic insert).
	}

	$nonce = sanitize_key( wp_unslash( $_POST['storefront_child_slide_url_nonce'] ) );

	if ( ! wp_verify_nonce( $nonce, 'storefront_child_slide_url' ) ) {
		return;
	}

	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	$url = isset( $_POST['storefront_child_slide_url'] )
		? esc_url_raw( wp_unslash( $_POST['storefront_child_slide_url'] ) )
		: '';

	if ( '' === $url ) {
		delete_post_meta( $post_id, '_storefront_child_slide_url' );
	} else {
		update_post_meta( $post_id, '_storefront_child_slide_url', $url );
	}
}

/**
 * Show the banner itself in the Slajdy list table.
 *
 * The title alone is a poor index of a list of images, and the point of the
 * screen is picking which artwork goes where.
 */
add_filter( 'manage_sc_slide_posts_columns', 'storefront_child_slide_columns' );
function storefront_child_slide_columns( $columns ) {
	$new = array();

	foreach ( $columns as $key => $label ) {
		if ( 'title' === $key ) {
			$new['storefront_child_slide_image'] = __( 'Grafika', 'storefront-child' );
		}
		$new[ $key ] = $label;
	}

	return $new;
}

add_action( 'manage_sc_slide_posts_custom_column', 'storefront_child_slide_column_content', 10, 2 );
function storefront_child_slide_column_content( $column, $post_id ) {
	if ( 'storefront_child_slide_image' !== $column ) {
		return;
	}

	if ( has_post_thumbnail( $post_id ) ) {
		echo get_the_post_thumbnail( $post_id, array( 120, 40 ) );
	} else {
		echo '<em>' . esc_html__( 'Brak grafiki', 'storefront-child' ) . '</em>';
	}
}

/**
 * The slides to render, in display order.
 *
 * Slides without a featured image are dropped rather than rendered as an empty
 * frame — a half-filled draft in the list should not punch a hole in the
 * homepage.
 *
 * The result is cached for the request because two callers need it: the
 * enqueue below (to decide whether the script is needed at all) and the render
 * hook. It is also filterable, which is what makes the markup testable without
 * writing slides to the database.
 *
 * @return array List of array( image_id, title, url ).
 */
function storefront_child_get_homepage_slides() {
	static $slides = null;

	if ( null !== $slides ) {
		return $slides;
	}

	$slides = array();

	$posts = get_posts(
		array(
			'post_type'        => 'sc_slide',
			'post_status'      => 'publish',
			'numberposts'      => -1,
			'orderby'          => array(
				'menu_order' => 'ASC',
				'date'       => 'DESC',
			),
			'suppress_filters' => false,
		)
	);

	foreach ( $posts as $slide ) {
		$image_id = (int) get_post_thumbnail_id( $slide );

		if ( ! $image_id ) {
			continue;
		}

		$slides[] = array(
			'image_id' => $image_id,
			'title'    => $slide->post_title,
			'url'      => (string) get_post_meta( $slide->ID, '_storefront_child_slide_url', true ),
		);
	}

	/**
	 * Filter the homepage slides.
	 *
	 * @param array $slides List of array( image_id, title, url ).
	 */
	$slides = apply_filters( 'storefront_child_homepage_slides', $slides );

	return $slides;
}

/**
 * Should the slider render on this request?
 *
 * is_front_page() is true only for the static page set as the front page, so
 * the slider never appears on the blog index, the shop archive or anywhere
 * else. is_paged() excludes paginated views of that page, where a banner
 * repeated above page 2 of a listing is just noise.
 *
 * @return bool
 */
function storefront_child_show_homepage_slider() {
	return is_front_page()
		&& ! is_paged()
		&& (bool) storefront_child_get_homepage_slides();
}

/**
 * Print the slider directly below the primary navigation.
 *
 * `storefront_before_content` fires in the parent theme's header.php between
 * </header> and <div id="content">, which is exactly the gap under the nav bar.
 * Priority 5 puts the banner above the two callbacks the parent already hooks
 * there at 10 (storefront_header_widget_region and woocommerce_breadcrumb), so
 * it stays flush with the navigation.
 *
 * The template wraps itself in .col-full, so the slider spans the same width
 * as the content + sidebar row beneath it rather than the narrower content
 * column.
 */
add_action( 'storefront_before_content', 'storefront_child_homepage_slider', 5 );
function storefront_child_homepage_slider() {
	if ( ! storefront_child_show_homepage_slider() ) {
		return;
	}

	get_template_part(
		'template-parts/homepage-slider',
		null,
		array( 'slides' => storefront_child_get_homepage_slides() )
	);
}


/*
 * Hide parcel-machine shipping for big parcels.
 */
add_filter( 'woocommerce_package_rates', 'gama_ukryj_paczkomaty_dla_duzych_paczek', 100, 2 );
function gama_ukryj_paczkomaty_dla_duzych_paczek( $rates, $package ) {
	$klasa = 'duze-wymiary';
	$ukryj = array( 'easypack_parcel_machines', 'inpost_paczkomaty' ); // uzupełnij wg kroku 3

	$duze = false;
	foreach ( $package['contents'] as $item ) {
		if ( $item['data']->get_shipping_class() === $klasa ) {
			$duze = true;
			break;
		}
	}

	if ( ! $duze ) {
		return $rates;
	}

	foreach ( $rates as $id => $rate ) {
		if ( in_array( $rate->get_method_id(), $ukryj, true ) ) {
			unset( $rates[ $id ] );
		}
	}

	return $rates;
}

/**
 * Remove the footer credit block (`.site-footer .site-info`).
 *
 * The parent theme prints the copyright line, the "Built with WooCommerce"
 * credit and the privacy policy link inside a single `.site-info` div via
 * storefront_credit(). Dropping the action removes the markup outright rather
 * than hiding it with CSS.
 *
 * We hook `init` because the parent's functions.php — which registers the
 * action — is loaded after the child's, so a top-level remove_action() would
 * run too early to match.
 */
add_action( 'init', 'storefront_child_remove_footer_credit' );
function storefront_child_remove_footer_credit() {
	remove_action( 'storefront_footer', 'storefront_credit', 20 );
}

/**
 * ==========================================================================
 * Discussion off, site-wide: WordPress comments and WooCommerce reviews.
 *
 * WordPress has no single switch for this — discussion is per-post state plus
 * a scatter of settings — and WooCommerce reviews are comments underneath, so
 * both are closed here in one place.
 *
 * `comments_open` is the load-bearing filter. Core gates every write path on
 * it: the front-end form, direct POSTs to wp-comments-post.php through
 * wp_handle_comment_submission(), the REST controller's create_item, and
 * XML-RPC's wp.newComment. `pings_open` does the same for pingback.ping.
 * Between them nothing can be submitted from anywhere, which is why there is
 * no separate REST or XML-RPC unhooking below. The rest of this section covers
 * what those two filters do not reach: rows already stored, the defaults new
 * content inherits, and the admin UI.
 *
 * Priority 20 throughout, to land after anything hooking at the default 10.
 * ==========================================================================
 */

add_filter( 'comments_open', '__return_false', 20 );
add_filter( 'pings_open', '__return_false', 20 );

/**
 * Hide comments that are already in the database.
 *
 * `comments_open` governs new submissions only — stored rows still render. The
 * one-off cleanup empties the table, and this keeps the front end correct if a
 * row is ever restored from a backup or inserted in code.
 *
 * This filter only applies to comments_template() on the front end, so
 * WooCommerce order notes — comments with comment_type 'order_note', read in
 * wp-admin via wc_get_order_notes() — are untouched.
 */
add_filter( 'comments_array', '__return_empty_array', 20 );

/**
 * New content is created closed.
 *
 * Filtering the options rather than writing them keeps the state declared in
 * code, so it cannot drift back via Settings → Discussion.
 */
add_filter( 'pre_option_default_comment_status', 'storefront_child_discussion_closed' );
add_filter( 'pre_option_default_ping_status', 'storefront_child_discussion_closed' );
function storefront_child_discussion_closed() {
	return 'closed';
}

/**
 * Product reviews off at the source.
 *
 * This is WooCommerce's own switch and the supported way to remove reviews: it
 * drops the Reviews tab, the rating stars and the review form, and it is the
 * condition under which WooCommerce adds `comments` support to the `product`
 * post type in the first place (class-wc-post-types.php). Forcing it here
 * rather than stripping that support by hand keeps WooCommerce's own code
 * paths internally consistent.
 *
 * Note this makes WooCommerce → Settings → Products → "Enable product reviews"
 * inert: it will read as off, and toggling it changes nothing while this
 * filter is in place.
 */
add_filter( 'pre_option_woocommerce_enable_reviews', 'storefront_child_reviews_disabled' );
function storefront_child_reviews_disabled() {
	return 'no';
}

/**
 * Drop comment support so the editor stops offering a Discussion panel.
 *
 * `shop_order` is deliberately excluded: order notes are stored as comments,
 * and that post type's comment support is part of how they work. `product`
 * needs no entry here — with reviews disabled above, WooCommerce never adds
 * comment support to it at all.
 *
 * Priority 100 on `init` so every post type — WooCommerce's, and this theme's
 * own sc_slide — is registered before we walk the list.
 */
add_action( 'init', 'storefront_child_remove_comment_support', 100 );
function storefront_child_remove_comment_support() {
	$keep = array( 'shop_order' );

	foreach ( get_post_types() as $post_type ) {
		if ( in_array( $post_type, $keep, true ) ) {
			continue;
		}

		remove_post_type_support( $post_type, 'comments' );
		remove_post_type_support( $post_type, 'trackbacks' );
	}
}

/**
 * Take the Comments UI out of wp-admin.
 */
add_action( 'admin_menu', 'storefront_child_remove_comments_menu' );
function storefront_child_remove_comments_menu() {
	remove_menu_page( 'edit-comments.php' );
}

add_action( 'admin_bar_menu', 'storefront_child_remove_comments_admin_bar', 999 );
function storefront_child_remove_comments_admin_bar( $wp_admin_bar ) {
	$wp_admin_bar->remove_node( 'comments' );
}

/**
 * Stop advertising the pingback endpoint.
 *
 * `pings_open` already refuses the calls; this removes the X-Pingback header
 * that invites them in the first place.
 */
add_filter( 'wp_headers', 'storefront_child_remove_pingback_header' );
function storefront_child_remove_pingback_header( $headers ) {
	unset( $headers['X-Pingback'] );

	return $headers;
}

/**
 * Stop advertising xmlrpc.php through the RSD discovery tag.
 *
 * Core prints `<link rel="EditURI" href=".../xmlrpc.php?rsd">` from a wp_head
 * action, so unlike the pingback tag — which is hardcoded in Storefront's
 * template and needed the header.php override — this one comes off with a
 * hook. Default priority, so no third argument.
 *
 * This de-advertises XML-RPC; it does not disable it. Turning the endpoint off
 * outright is a separate decision: the jetpack/v4 namespace registered by
 * WooCommerce's connection package uses XML-RPC for site connection.
 */
remove_action( 'wp_head', 'rsd_link' );

/**
 * Remove the comments REST routes.
 *
 * `comments_open` gates writes only — the controller checks it in create_item.
 * Reading approved comments over /wp/v2/comments is public and ungated, so any
 * row still in the table stays fetchable even with discussion closed
 * everywhere else. Dropping the routes closes that last path without touching
 * the database.
 *
 * WooCommerce reviews ride on its own Store API namespace, not this one, and
 * return nothing while reviews are disabled above.
 */
add_filter( 'rest_endpoints', 'storefront_child_remove_comment_rest_routes' );
function storefront_child_remove_comment_rest_routes( $endpoints ) {
	unset( $endpoints['/wp/v2/comments'] );
	unset( $endpoints['/wp/v2/comments/(?P<id>[\d]+)'] );

	return $endpoints;
}

/**
 * Turn off the comment feeds.
 *
 * Feeds build their own query and so are reached by neither `comments_open`
 * nor the `comments_array` filter above: /comments/feed/ and each post's own
 * /feed/ will happily syndicate any row still in the table. 410 rather than
 * 404, since these feeds existed and have been withdrawn deliberately.
 *
 * Priority 9 to run before the feed template loads.
 */
add_action( 'template_redirect', 'storefront_child_block_comment_feeds', 9 );
function storefront_child_block_comment_feeds() {
	if ( is_comment_feed() ) {
		wp_die(
			esc_html__( 'Comments are closed.', 'storefront-child' ),
			'',
			array( 'response' => 410 )
		);
	}
}

/**
 * Stop advertising the comment feed in <head>.
 */
add_filter( 'feed_links_show_comments_feed', '__return_false' );

/**
 * ==========================================================================
 * Author disclosure: closed.
 *
 * WordPress hands out usernames from several places, only some of which are
 * the REST API — which is why turning the API off would not have covered this.
 * Before these hooks, production leaked two accounts: `gama` via
 * /wp-json/wp/v2/users, and `wweb` via the oembed endpoint, with /?author=2
 * redirecting to /author/gama/ to confirm the slug.
 *
 * The API itself stays on. It has to: Contact Form 7 posts submissions to
 * contact-form-7/v1 with a public permission callback, the block add-to-cart
 * on the homepage talks to wc/store/v1, and the editor and WooCommerce admin
 * screens run on wp/v2 and wc-admin. Only the routes that disclose users are
 * closed, and only to visitors who are not logged in.
 * ==========================================================================
 */

/**
 * Hide the users endpoint from logged-out requests.
 *
 * Conditional rather than absolute: the block editor reads /wp/v2/users to
 * populate its author control, so removing the route outright would break
 * editing. Logged out gets a 404; logged in is untouched.
 */
add_filter( 'rest_endpoints', 'storefront_child_hide_users_endpoint' );
function storefront_child_hide_users_endpoint( $endpoints ) {
	if ( is_user_logged_in() ) {
		return $endpoints;
	}

	unset( $endpoints['/wp/v2/users'] );
	unset( $endpoints['/wp/v2/users/(?P<id>[\d]+)'] );

	return $endpoints;
}

/**
 * Strip the author out of oembed responses.
 *
 * /wp-json/oembed/1.0/embed is public and returns author_name and author_url
 * for any URL on the site. Embeds work the same without them.
 */
add_filter( 'oembed_response_data', 'storefront_child_remove_oembed_author' );
function storefront_child_remove_oembed_author( $data ) {
	unset( $data['author_name'], $data['author_url'] );

	return $data;
}

/**
 * Turn author archives into 404s.
 *
 * One check covers both disclosure routes: /author/<slug>/ and the /?author=N
 * probe, which core's redirect_canonical() would otherwise answer with a 301
 * to the archive — handing over the slug without ever loading a page.
 *
 * Priority 5 is load-bearing: redirect_canonical() runs on this same hook at
 * 10, so the 404 has to be set before it gets a chance to redirect.
 */
add_action( 'template_redirect', 'storefront_child_disable_author_archives', 5 );
function storefront_child_disable_author_archives() {
	if ( ! is_author() ) {
		return;
	}

	global $wp_query;

	$wp_query->set_404();
	status_header( 404 );
	nocache_headers();
}

/**
 * Point author links at the home page.
 *
 * Storefront prints an author link in the post meta of every blog post
 * (storefront_post_meta()), assembled inline with no filter of its own, so the
 * link cannot be removed without overriding the whole post header. With the
 * archives 404ing above, those links would otherwise be dead ends.
 */
add_filter( 'author_link', 'storefront_child_author_link_home' );
function storefront_child_author_link_home() {
	return home_url( '/' );
}

/**
 * Stop advertising the REST API in <head> and in the response headers.
 *
 * Obscurity rather than security — the endpoint sits at a well-known path and
 * any scanner will try it regardless. Included because it is two lines, not
 * because it holds anything back.
 */
remove_action( 'wp_head', 'rest_output_link_wp_head', 10 );
remove_action( 'template_redirect', 'rest_output_link_header', 11 );



/**
 * RECAPTCHA v3 for WooCommerce My Account Registration Form.
 * It is based on the reCaptcha keys for GAMA24 passed on by the contact form 7 plugin as variables.
 * 
 */

/* ==========================================================================
   reCAPTCHA v3 on the My Account registration form.

   Reuses the keys from Contact Form 7 → Integrations and the google-recaptcha
   script CF7 already enqueues, so there is one place to manage keys. If the
   CF7 service is inactive, the check is skipped rather than blocking signups.
   ========================================================================== */

function storefront_child_recaptcha() {
	if ( ! class_exists( 'WPCF7_RECAPTCHA' ) ) {
		return null;
	}
	$service = WPCF7_RECAPTCHA::get_instance();
	return $service->is_active() ? $service : null;
}

add_action( 'woocommerce_register_form', 'storefront_child_recaptcha_field' );
function storefront_child_recaptcha_field() {
	if ( storefront_child_recaptcha() ) {
		echo '<input type="hidden" name="storefront_child_rc_token" value="">';
	}
}

// Priority 30: after CF7 registers google-recaptcha at 20.
add_action( 'wp_enqueue_scripts', 'storefront_child_recaptcha_script', 30 );
function storefront_child_recaptcha_script() {
	$service = storefront_child_recaptcha();
	if ( ! $service || ! is_account_page() || is_user_logged_in() ) {
		return;
	}
	wp_enqueue_script( 'google-recaptcha' );
	wp_add_inline_script( 'google-recaptcha', sprintf( <<<'JS'
document.addEventListener('DOMContentLoaded', function () {
  var form = document.querySelector('form.woocommerce-form-register');
  if (!form) return;
  var sitekey = %s;
  form.addEventListener('submit', function (e) {
    if (form.dataset.rcDone) return;
    e.preventDefault();
    var go = function (token) {
      form.querySelector('[name=storefront_child_rc_token]').value = token || '';
      form.dataset.rcDone = '1';
      form.requestSubmit(form.querySelector('[name=register]'));
    };
    // Script blocked: submit anyway, the server returns a readable error.
    if (typeof grecaptcha === 'undefined') return go('');
    grecaptcha.ready(function () {
      grecaptcha.execute(sitekey, { action: 'register' }).then(go, function () { go(''); });
    });
  });
});
JS
	, wp_json_encode( $service->get_sitekey() ) ) );
}

add_filter( 'woocommerce_process_registration_errors', 'storefront_child_recaptcha_verify' );
function storefront_child_recaptcha_verify( $errors ) {
	$service = storefront_child_recaptcha();
	if ( ! $service ) {
		return $errors;
	}

	$token = isset( $_POST['storefront_child_rc_token'] ) ? sanitize_text_field( wp_unslash( $_POST['storefront_child_rc_token'] ) ) : '';
	$data  = array();

	if ( $token ) {
		$resp = wp_remote_post( 'https://www.google.com/recaptcha/api/siteverify', array(
			'body' => array(
				'secret'   => $service->get_secret( $service->get_sitekey() ),
				'response' => $token,
				'remoteip' => $_SERVER['REMOTE_ADDR'] ?? '',
			),
		) );
		$data = is_wp_error( $resp ) ? array() : (array) json_decode( wp_remote_retrieve_body( $resp ), true );
	}

	if ( empty( $data['success'] ) || ( $data['action'] ?? '' ) !== 'register' || ( $data['score'] ?? 0 ) < $service->get_threshold() ) {
		$errors->add( 'recaptcha', 'Weryfikacja antyspamowa nie powiodła się. Spróbuj ponownie.' );
	}
	return $errors;
}


// ==========================================================================
// SAVE & GO plugin support:
// WooCommerce clips the publish box actions with overflow: hidden on the product edit screen.
add_action( 'admin_enqueue_scripts', 'storefront_child_product_publish_actions_overflow', 20 );
function storefront_child_product_publish_actions_overflow() {
	$screen = get_current_screen();
	if ( ! $screen || 'product' !== $screen->post_type ) {
		return;
	}

	wp_add_inline_style(
		'woocommerce_admin_styles',
		'body.wc-wp-version-gte-70 #major-publishing-actions { overflow: visible; display: flow-root; }'
	);
}


// ==========================================================================
// Hide Cash on Delivery for non-Polish customers.
add_filter( 'woocommerce_available_payment_gateways', function ( $gateways ) {
    if ( is_admin() || ! WC()->customer ) {
        return $gateways;
    }
    $country = WC()->customer->get_shipping_country() ?: WC()->customer->get_billing_country();
    if ( $country && 'PL' !== $country ) {
        unset( $gateways['cod'] );
    }
    return $gateways;
} );

// ==========================================================================
// Gross ("brutto") prices on the admin order screen.
// WooCommerce lists order items net + VAT; the shop's fiscal printer works in
// gross amounts, so add a gross column to the items table and the order preview.
// Display only: no tax settings or stored order data are changed.

/**
 * Gross figures for an order item: unit price, line total and VAT rate(s).
 *
 * @param WC_Order_Item $item Line item, shipping or fee.
 * @return array|null
 */
function storefront_child_order_item_gross( $item ) {
	if ( ! $item instanceof WC_Order_Item_Product && ! $item instanceof WC_Order_Item_Shipping && ! $item instanceof WC_Order_Item_Fee ) {
		return null;
	}

	$qty   = max( 1, (float) $item->get_quantity() );
	$tax   = (float) $item->get_total_tax();
	$gross = (float) $item->get_total() + $tax;

	$rates = array();
	$taxes = $item->get_taxes();
	foreach ( (array) ( $taxes['total'] ?? array() ) as $rate_id => $amount ) {
		if ( '' === $amount ) {
			continue;
		}
		$rates[] = rtrim( rtrim( number_format( (float) WC_Tax::get_rate_percent_value( $rate_id ), 2, ',', '' ), '0' ), ',' ) . '%';
	}
	$rates = array_unique( $rates );

	$before_discount = null;
	if ( $item instanceof WC_Order_Item_Product ) {
		$subtotal_gross = (float) $item->get_subtotal() + (float) $item->get_subtotal_tax();
		if ( wc_format_decimal( $subtotal_gross, 2 ) !== wc_format_decimal( $gross, 2 ) ) {
			$before_discount = $subtotal_gross / $qty;
		}
	}

	return array(
		'qty'             => $qty,
		'unit'            => $gross / $qty,
		'unit_tax'        => $tax / $qty,
		'line'            => $gross,
		'line_tax'        => $tax,
		'rates'           => $rates ? implode( ' + ', $rates ) : '0%',
		'before_discount' => $before_discount,
	);
}

/**
 * HTML for the gross cell: "123,00 zł / w tym VAT 23% (23,00 zł)".
 *
 * @param WC_Order_Item $item  Order item.
 * @param array         $args  wc_price() arguments (currency).
 * @param bool          $lines Also show the line total when qty > 1.
 * @return string
 */
function storefront_child_order_item_gross_html( $item, $args, $lines = true ) {
	$g = storefront_child_order_item_gross( $item );
	if ( ! $g ) {
		return '';
	}

	$html  = '<strong>' . wc_price( $g['unit'], $args ) . '</strong>';
	$html .= '<br><small>' . sprintf(
		/* translators: 1: VAT rate, 2: VAT amount */
		esc_html__( 'w tym VAT %1$s (%2$s)', 'storefront-child' ),
		esc_html( $g['rates'] ),
		wc_price( $g['unit_tax'], $args )
	) . '</small>';

	if ( null !== $g['before_discount'] ) {
		$html .= '<br><small>' . esc_html__( 'przed rabatem:', 'storefront-child' ) . ' <del>' . wc_price( $g['before_discount'], $args ) . '</del></small>';
	}

	if ( $lines && $g['qty'] > 1 ) {
		$html .= '<br><small>' . sprintf(
			/* translators: 1: quantity, 2: gross line total, 3: VAT amount */
			esc_html__( 'razem (%1$s szt.): %2$s, w tym VAT %3$s', 'storefront-child' ),
			esc_html( wc_stock_amount( $g['qty'] ) ),
			wc_price( $g['line'], $args ),
			wc_price( $g['line_tax'], $args )
		) . '</small>';
	}

	return $html;
}

add_action( 'woocommerce_admin_order_item_headers', 'storefront_child_admin_order_gross_header' );
function storefront_child_admin_order_gross_header() {
	echo '<th class="storefront-child-gross">' . esc_html__( 'Cena brutto', 'storefront-child' ) . '</th>';
}

// Runs for every row (products, shipping, fees, refunds), so always print a cell.
add_action( 'woocommerce_admin_order_item_values', 'storefront_child_admin_order_gross_value', 10, 3 );
function storefront_child_admin_order_gross_value( $product, $item, $item_id ) {
	$html = '';
	if ( $item instanceof WC_Order_Item ) {
		$order = $item->get_order();
		$html  = storefront_child_order_item_gross_html( $item, array( 'currency' => $order ? $order->get_currency() : '' ) );
	}
	echo '<td class="storefront-child-gross" width="1%">' . $html . '</td>';
}

add_filter( 'woocommerce_admin_order_preview_line_item_columns', 'storefront_child_admin_order_preview_gross_column' );
function storefront_child_admin_order_preview_gross_column( $columns ) {
	$new = array();
	foreach ( $columns as $key => $label ) {
		if ( 'tax' === $key || ( 'total' === $key && ! isset( $new['gross'] ) ) ) {
			$new['gross'] = __( 'Cena brutto', 'storefront-child' );
		}
		$new[ $key ] = $label;
	}
	return $new;
}

add_filter( 'woocommerce_admin_order_preview_line_item_column_gross', 'storefront_child_admin_order_preview_gross_value', 10, 4 );
function storefront_child_admin_order_preview_gross_value( $value, $item, $item_id, $order ) {
	return storefront_child_order_item_gross_html( $item, array( 'currency' => $order->get_currency() ) );
}

add_action( 'admin_enqueue_scripts', 'storefront_child_admin_order_gross_styles', 20 );
function storefront_child_admin_order_gross_styles() {
	wp_add_inline_style(
		'woocommerce_admin_styles',
		'.woocommerce_order_items .storefront-child-gross, .wc-order-preview-table__column--gross { white-space: nowrap; }'
	);
}
