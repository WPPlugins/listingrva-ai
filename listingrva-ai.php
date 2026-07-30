<?php
/**
 * Plugin Name:       ListingRVA AI - AI Product Photography & Listings
 * Plugin URI:        https://listingrvaai.com/
 * Description:       Turn your WooCommerce and WordPress products into studio-quality AI images, A+ infographics, and SEO listing copy. Connects your existing ListingRVA AI account and generates in one click.
 * Version:           0.1.0
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            Codrva Digital
 * Author URI:        https://listingrvaai.com/about
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       listingrva-ai
 *
 * This plugin is a companion connector for the ListingRVA AI service (external SaaS).
 * It holds NO secret: connecting uses WooCommerce's own Auth Endpoint, and generation
 * deep-links to the ListingRVA Studio (billing/credits stay on ListingRVA).
 */

defined( 'ABSPATH' ) || exit; // No direct file access.

define( 'LISTINGRVA_APP_URL', 'https://app.listingrvaai.com' ); // dashboard / Studio base
define( 'LISTINGRVA_SITE',    'https://listingrvaai.com' );     // marketing site

/** Is this site linked to a ListingRVA account? (local flag set on return from connect). */
function listingrva_is_connected() {
	return (bool) get_option( 'listingrva_connected', false );
}

/**
 * Build the dashboard connect URL. The merchant opens this in a logged-in tab; the
 * dashboard calls the ListingRVA API which starts the WooCommerce Auth Endpoint
 * handshake. No secret is sent from here, WooCommerce vouches for the site.
 */
function listingrva_connect_url() {
	$return = add_query_arg(
		array(
			'listingrva_connected' => '1',
			'_wpnonce'             => wp_create_nonce( 'listingrva_connected' ),
		),
		admin_url( 'admin.php?page=listingrva-ai' )
	);
	// WooCommerce stores connect via the Woo Auth Endpoint (products); plain WordPress
	// sites connect via Application Passwords (media only).
	$path = class_exists( 'WooCommerce' ) ? '/integrations/woocommerce/connect' : '/integrations/wordpress/connect';
	return add_query_arg(
		array(
			'site'   => rawurlencode( home_url() ),
			'return' => rawurlencode( $return ),
		),
		LISTINGRVA_APP_URL . $path
	);
}

/**
 * Deep-link to open a specific product in ListingRVA Studio, pre-loaded with its
 * title + image so Studio can find-or-create it (mirrors the Shopify app's studioUrl).
 */
function listingrva_studio_url( $product_id, $source = 'woocommerce' ) {
	$product = ( 'woocommerce' === $source && function_exists( 'wc_get_product' ) ) ? wc_get_product( $product_id ) : null;
	$args    = array( 'source' => $source, 'site' => home_url(), 'external_id' => (string) $product_id );
	if ( $product ) {
		$args['title'] = $product->get_name();
		$img           = wp_get_attachment_image_url( $product->get_image_id(), 'full' );
		if ( $img ) {
			$args['image'] = $img;
		}
	} else {
		$args['title'] = get_the_title( $product_id );
		$img           = get_the_post_thumbnail_url( $product_id, 'full' );
		if ( $img ) {
			$args['image'] = $img;
		}
	}
	return add_query_arg( array_map( 'rawurlencode', $args ), LISTINGRVA_APP_URL . '/studio' );
}

// ── Admin menu + settings page ───────────────────────────────────────────────
add_action( 'admin_menu', 'listingrva_admin_menu' );
function listingrva_admin_menu() {
	add_menu_page(
		__( 'ListingRVA AI', 'listingrva-ai' ),
		__( 'ListingRVA AI', 'listingrva-ai' ),
		'manage_options',
		'listingrva-ai',
		'listingrva_render_settings_page',
		'dashicons-format-image',
		58
	);
}

function listingrva_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'listingrva-ai' ) );
	}

	// Returning from a successful connect. Nonce-verified so the flag can't be set via CSRF.
	if ( isset( $_GET['listingrva_connected'], $_GET['_wpnonce'] )
		&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'listingrva_connected' ) ) {
		update_option( 'listingrva_connected', true );
	}
	// Local disconnect (nonce-protected). Only clears the local flag; unlink fully in the dashboard.
	if ( isset( $_POST['listingrva_disconnect'] ) && check_admin_referer( 'listingrva_disconnect' ) ) {
		delete_option( 'listingrva_connected' );
	}

	$connected = listingrva_is_connected();
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'ListingRVA AI', 'listingrva-ai' ); ?></h1>
		<p><?php esc_html_e( 'Studio-quality AI product images, A+ infographics, and SEO listing copy for your store.', 'listingrva-ai' ); ?></p>

		<?php if ( $connected ) : ?>
			<div class="notice notice-success inline"><p><?php esc_html_e( 'Connected to ListingRVA AI.', 'listingrva-ai' ); ?></p></div>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( LISTINGRVA_APP_URL . '/studio' ); ?>" target="_blank" rel="noopener">
					<?php esc_html_e( 'Open ListingRVA Studio', 'listingrva-ai' ); ?>
				</a>
				<a class="button" href="<?php echo esc_url( admin_url( 'edit.php?post_type=product' ) ); ?>">
					<?php esc_html_e( 'Go to Products', 'listingrva-ai' ); ?>
				</a>
			</p>
			<form method="post" style="margin-top:16px">
				<?php wp_nonce_field( 'listingrva_disconnect' ); ?>
				<button type="submit" name="listingrva_disconnect" value="1" class="button-link-delete">
					<?php esc_html_e( 'Disconnect this site', 'listingrva-ai' ); ?>
				</button>
			</form>
		<?php else : ?>
			<div class="notice notice-info inline">
				<p><?php esc_html_e( 'Connect your existing ListingRVA AI account to generate images and listings for your products.', 'listingrva-ai' ); ?></p>
			</div>
			<p>
				<a class="button button-primary button-hero" href="<?php echo esc_url( listingrva_connect_url() ); ?>" target="_blank" rel="noopener">
					<?php esc_html_e( 'Connect to ListingRVA AI', 'listingrva-ai' ); ?>
				</a>
			</p>
			<p class="description">
				<?php
				printf(
					/* translators: %s: link to listingrvaai.com */
					esc_html__( 'New to ListingRVA? Create a free account at %s.', 'listingrva-ai' ),
					'<a href="' . esc_url( LISTINGRVA_SITE ) . '" target="_blank" rel="noopener">listingrvaai.com</a>'
				);
				?>
			</p>
			<p class="description">
				<?php esc_html_e( 'This plugin connects to ListingRVA AI (an external service). Product titles and image URLs are sent to ListingRVA to generate content. See the Privacy Policy and Terms at listingrvaai.com.', 'listingrva-ai' ); ?>
			</p>
		<?php endif; ?>
	</div>
	<?php
}

// ── Row action: "Generate in ListingRVA" on products (Woo) and posts/pages (WP) ──
add_filter( 'post_row_actions', 'listingrva_row_action', 10, 2 );
add_filter( 'page_row_actions', 'listingrva_row_action', 10, 2 );
function listingrva_row_action( $actions, $post ) {
	if ( ! current_user_can( 'edit_post', $post->ID ) ) {
		return $actions;
	}
	if ( 'product' === $post->post_type ) {
		$source = 'woocommerce';
	} elseif ( in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
		$source = 'wordpress';
	} else {
		return $actions;
	}
	$actions['listingrva'] = sprintf(
		'<a href="%s" target="_blank" rel="noopener">%s</a>',
		esc_url( listingrva_studio_url( $post->ID, $source ) ),
		esc_html__( 'Generate in ListingRVA', 'listingrva-ai' )
	);
	return $actions;
}

// ── Product edit screen: "Generate in ListingRVA" side metabox ───────────────
add_action( 'add_meta_boxes_product', 'listingrva_add_product_metabox' );
function listingrva_add_product_metabox() {
	add_meta_box(
		'listingrva_generate',
		__( 'ListingRVA AI', 'listingrva-ai' ),
		'listingrva_render_product_metabox',
		'product',
		'side',
		'high'
	);
}
function listingrva_render_product_metabox( $post ) {
	echo '<p>' . esc_html__( 'Generate studio images, A+ infographics and listing copy for this product.', 'listingrva-ai' ) . '</p>';
	printf(
		'<a class="button button-primary" style="width:100%%;text-align:center" href="%s" target="_blank" rel="noopener">%s</a>',
		esc_url( listingrva_studio_url( $post->ID ) ),
		esc_html__( 'Generate in ListingRVA', 'listingrva-ai' )
	);
}
