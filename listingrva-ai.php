<?php
/**
 * Plugin Name:       ListingRVA AI - AI Product Photography & Listings
 * Plugin URI:        https://listingrvaai.com/
 * Description:       Optimize a product's image and listing copy with AI right inside WooCommerce. Connects your existing ListingRVA AI account; generation uses your account plan and credits.
 * Version:           0.2.0
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            Codrva Digital
 * Author URI:        https://listingrvaai.com/about
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       listingrva-ai
 *
 * Companion connector for ListingRVA AI (external SaaS). Holds NO shared secret: it connects
 * via WooCommerce's own Auth Endpoint, then claims a PER-SITE API token (one-time nonce).
 * Signup + payment happen only on listingrvaai.com; every generation runs against the
 * account's plan + credits. Advanced work (A+ infographics, video) deep-links to Studio.
 */

defined( 'ABSPATH' ) || exit; // No direct file access.

define( 'LISTINGRVA_APP_URL', 'https://app.listingrvaai.com' ); // dashboard connect + Studio (browser)
define( 'LISTINGRVA_API_URL', 'https://api.listingrvaai.com' ); // API + signed asset host (server-to-server)
define( 'LISTINGRVA_SITE',    'https://listingrvaai.com' );     // marketing site

/** Stored per-site API token (set after the one-time claim exchange). Empty = not connected. */
function listingrva_get_token() { return (string) get_option( 'listingrva_token', '' ); }
function listingrva_is_connected() { return listingrva_get_token() !== ''; }

/** Authenticated call to the ListingRVA plugin API. Returns array(ok,code,data). */
function listingrva_api( $method, $path, $body = null ) {
	$args = array(
		'method'  => $method,
		'timeout' => 45,
		'headers' => array(
			'Authorization' => 'Bearer ' . listingrva_get_token(),
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
		),
	);
	if ( null !== $body ) {
		$args['body'] = wp_json_encode( $body );
	}
	$res = wp_remote_request( LISTINGRVA_API_URL . '/api/plugin' . $path, $args );
	if ( is_wp_error( $res ) ) {
		return array( 'ok' => false, 'code' => 0, 'data' => array( 'error' => $res->get_error_message() ) );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	return array( 'ok' => $code < 400, 'code' => $code, 'data' => is_array( $data ) ? $data : array() );
}

/**
 * Dashboard connect URL. The merchant approves in their own WooCommerce/WordPress admin;
 * a plugin-generated one-time `claim` nonce rides the handshake so we can trade it for the
 * per-site API token on return. No secret leaves this plugin.
 */
function listingrva_connect_url() {
	$claim = wp_generate_password( 40, false ); // random alphanumeric, stored to exchange on return
	update_option( 'listingrva_claim', $claim, false );
	$return = add_query_arg(
		array(
			'listingrva_connected' => '1',
			'_wpnonce'             => wp_create_nonce( 'listingrva_connected' ),
		),
		admin_url( 'admin.php?page=listingrva-ai' )
	);
	$path = class_exists( 'WooCommerce' ) ? '/integrations/woocommerce/connect' : '/integrations/wordpress/connect';
	return add_query_arg(
		array(
			'site'   => rawurlencode( home_url() ),
			'return' => rawurlencode( $return ),
			'claim'  => rawurlencode( $claim ),
		),
		LISTINGRVA_APP_URL . $path
	);
}

/** Deep-link to full Studio for advanced work (A+ infographics, video, multi-variant). */
function listingrva_studio_url( $post_id, $source = 'woocommerce' ) {
	$product = ( 'woocommerce' === $source && function_exists( 'wc_get_product' ) ) ? wc_get_product( $post_id ) : null;
	$args    = array( 'source' => $source, 'site' => home_url(), 'external_id' => (string) $post_id );
	$args['title'] = $product ? $product->get_name() : get_the_title( $post_id );
	$img = $product ? wp_get_attachment_image_url( $product->get_image_id(), 'full' ) : get_the_post_thumbnail_url( $post_id, 'full' );
	if ( $img ) {
		$args['image'] = $img;
	}
	return add_query_arg( array_map( 'rawurlencode', $args ), LISTINGRVA_APP_URL . '/studio' );
}

// ── Exchange the claim nonce for the per-site token on return from connect ────────────
function listingrva_maybe_exchange_token() {
	$claim = (string) get_option( 'listingrva_claim', '' );
	if ( '' === $claim || listingrva_is_connected() ) {
		return;
	}
	$res = wp_remote_post(
		LISTINGRVA_API_URL . '/api/plugin/exchange',
		array(
			'timeout' => 20,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'claim' => $claim ) ),
		)
	);
	if ( is_wp_error( $res ) ) {
		return;
	}
	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( is_array( $data ) && ! empty( $data['token'] ) ) {
		update_option( 'listingrva_token', sanitize_text_field( $data['token'] ), false );
		delete_option( 'listingrva_claim' );
	}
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

	// Returning from a successful connect (nonce-verified) → trade the claim for the token.
	if ( isset( $_GET['listingrva_connected'], $_GET['_wpnonce'] )
		&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'listingrva_connected' ) ) {
		listingrva_maybe_exchange_token();
	}
	// Local disconnect (nonce-protected). Clears the token; full unlink happens in the dashboard.
	if ( isset( $_POST['listingrva_disconnect'] ) && check_admin_referer( 'listingrva_disconnect' ) ) {
		delete_option( 'listingrva_token' );
		delete_option( 'listingrva_claim' );
	}

	$connected = listingrva_is_connected();
	$me        = $connected ? listingrva_api( 'GET', '/me' ) : null;
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'ListingRVA AI', 'listingrva-ai' ); ?></h1>
		<p><?php esc_html_e( 'Studio-quality AI product images, A+ infographics, and SEO listing copy for your store.', 'listingrva-ai' ); ?></p>

		<?php if ( $connected && $me && $me['ok'] ) : ?>
			<div class="notice notice-success inline">
				<p>
					<?php
					printf(
						/* translators: 1: plan name, 2: remaining credits */
						esc_html__( 'Connected to ListingRVA AI. Plan: %1$s. Credits remaining: %2$s.', 'listingrva-ai' ),
						esc_html( ucfirst( (string) ( $me['data']['plan'] ?? 'free' ) ) ),
						esc_html( (string) ( $me['data']['credits_remaining'] ?? 0 ) )
					);
					?>
				</p>
			</div>
			<p>
				<a class="button" href="<?php echo esc_url( admin_url( 'edit.php?post_type=product' ) ); ?>"><?php esc_html_e( 'Go to Products', 'listingrva-ai' ); ?></a>
				<a class="button" href="<?php echo esc_url( LISTINGRVA_APP_URL . '/studio' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open Studio (advanced)', 'listingrva-ai' ); ?></a>
				<a class="button" href="<?php echo esc_url( LISTINGRVA_SITE . '/pricing' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Manage plan &amp; credits', 'listingrva-ai' ); ?></a>
			</p>
			<p class="description"><?php esc_html_e( 'Open any product and use the "ListingRVA AI" box to optimize its image or listing in one click. Credits come from your account plan.', 'listingrva-ai' ); ?></p>
			<form method="post" style="margin-top:16px">
				<?php wp_nonce_field( 'listingrva_disconnect' ); ?>
				<button type="submit" name="listingrva_disconnect" value="1" class="button-link-delete"><?php esc_html_e( 'Disconnect this site', 'listingrva-ai' ); ?></button>
			</form>
		<?php else : ?>
			<div class="notice notice-info inline">
				<p><?php esc_html_e( 'Connect your existing ListingRVA AI account to optimize images and listings for your products.', 'listingrva-ai' ); ?></p>
			</div>
			<p>
				<a class="button button-primary button-hero" href="<?php echo esc_url( listingrva_connect_url() ); ?>"><?php esc_html_e( 'Connect to ListingRVA AI', 'listingrva-ai' ); ?></a>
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
			<p class="description"><?php esc_html_e( 'This plugin connects to ListingRVA AI (an external service). Product titles and image URLs are sent to ListingRVA to generate content. Signup and payment happen only on listingrvaai.com. See the Privacy Policy and Terms at listingrvaai.com.', 'listingrva-ai' ); ?></p>
		<?php endif; ?>
	</div>
	<?php
}

// ── Product edit screen: embedded "Optimize" metabox ─────────────────────────
add_action( 'add_meta_boxes_product', 'listingrva_add_product_metabox' );
function listingrva_add_product_metabox() {
	add_meta_box( 'listingrva_generate', __( 'ListingRVA AI', 'listingrva-ai' ), 'listingrva_render_product_metabox', 'product', 'side', 'high' );
}

function listingrva_render_product_metabox( $post ) {
	if ( ! listingrva_is_connected() ) {
		echo '<p>' . esc_html__( 'Connect your ListingRVA AI account to optimize this product.', 'listingrva-ai' ) . '</p>';
		printf( '<a class="button button-primary" href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=listingrva-ai' ) ), esc_html__( 'Connect', 'listingrva-ai' ) );
		return;
	}
	$nonce     = wp_create_nonce( 'listingrva_ajax' );
	$studio    = listingrva_studio_url( $post->ID );
	?>
	<div id="listingrva-box" data-post="<?php echo esc_attr( $post->ID ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>">
		<p style="margin-top:0"><?php esc_html_e( 'Generate a studio image or SEO listing for this product. Uses your account credits.', 'listingrva-ai' ); ?></p>
		<p>
			<label for="listingrva-style" style="display:block;font-weight:600;margin-bottom:4px"><?php esc_html_e( 'Image style', 'listingrva-ai' ); ?></label>
			<select id="listingrva-style" style="width:100%">
				<option value="CLEAN_WHITE_BG"><?php esc_html_e( 'Clean white background', 'listingrva-ai' ); ?></option>
				<option value="MODEL_LIFESTYLE"><?php esc_html_e( 'Lifestyle', 'listingrva-ai' ); ?></option>
				<option value="LIFESTYLE_CONTEXTUAL"><?php esc_html_e( 'In context', 'listingrva-ai' ); ?></option>
				<option value="PREMIUM_BRAND_STYLE"><?php esc_html_e( 'Premium', 'listingrva-ai' ); ?></option>
			</select>
		</p>
		<p>
			<button type="button" class="button button-primary" id="listingrva-opt-image" style="width:100%;text-align:center"><?php esc_html_e( 'Optimize image', 'listingrva-ai' ); ?></button>
		</p>
		<p>
			<button type="button" class="button" id="listingrva-opt-listing" style="width:100%;text-align:center"><?php esc_html_e( 'Optimize listing copy', 'listingrva-ai' ); ?></button>
		</p>
		<div id="listingrva-status" style="margin:8px 0;color:#646970;font-size:12px"></div>
		<div id="listingrva-result"></div>
		<p style="margin-bottom:0"><a href="<?php echo esc_url( $studio ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Advanced: open in Studio (A+ infographics, video)', 'listingrva-ai' ); ?></a></p>
	</div>
	<script>
	( function () {
		var box = document.getElementById( 'listingrva-box' );
		if ( ! box ) { return; }
		var ajaxurl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
		var postId = box.getAttribute( 'data-post' );
		var nonce = box.getAttribute( 'data-nonce' );
		var statusEl = document.getElementById( 'listingrva-status' );
		var resultEl = document.getElementById( 'listingrva-result' );
		function post( action, extra ) {
			var body = new URLSearchParams();
			body.set( 'action', action );
			body.set( '_ajax_nonce', nonce );
			body.set( 'post_id', postId );
			for ( var k in ( extra || {} ) ) { body.set( k, extra[ k ] ); }
			return fetch( ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) { return r.json(); } );
		}
		function setBusy( on, msg ) {
			statusEl.textContent = msg || '';
			box.querySelectorAll( 'button' ).forEach( function ( b ) { b.disabled = !! on; } );
		}
		function pollJob( jobId, onDone ) {
			post( 'listingrva_job', { job_id: jobId } ).then( function ( res ) {
				if ( ! res || ! res.success ) { setBusy( false, ( res && res.data ) || 'Error checking status.' ); return; }
				var st = res.data.status;
				if ( st === 'completed' ) { onDone( res.data.result || {} ); return; }
				if ( st === 'failed' ) { setBusy( false, 'Generation failed. Please try again.' ); return; }
				setTimeout( function () { pollJob( jobId, onDone ); }, 3000 );
			} );
		}
		document.getElementById( 'listingrva-opt-image' ).addEventListener( 'click', function () {
			resultEl.innerHTML = '';
			setBusy( true, 'Generating image…' );
			var style = document.getElementById( 'listingrva-style' ).value;
			post( 'listingrva_optimize', { style: style } ).then( function ( res ) {
				if ( ! res || ! res.success ) { setBusy( false, ( res && res.data ) || 'Could not start.' ); return; }
				pollJob( res.data.jobId, function ( result ) {
					setBusy( false, 'Done.' );
					var url = result.primaryUrl || ( result.imageUrls && result.imageUrls[0] );
					if ( ! url ) { statusEl.textContent = 'No image returned.'; return; }
					var img = document.createElement( 'img' );
					img.src = url; img.style.width = '100%'; img.style.borderRadius = '6px'; img.style.margin = '6px 0';
					resultEl.appendChild( img );
					var apply = document.createElement( 'button' );
					apply.className = 'button button-primary'; apply.style.width = '100%'; apply.textContent = 'Set as product image';
					apply.addEventListener( 'click', function () {
						setBusy( true, 'Applying…' );
						post( 'listingrva_apply', { url: url } ).then( function ( r ) {
							setBusy( false, ( r && r.success ) ? 'Applied. Reload to see it on the product.' : ( ( r && r.data ) || 'Could not apply.' ) );
						} );
					} );
					resultEl.appendChild( apply );
				} );
			} );
		} );
		document.getElementById( 'listingrva-opt-listing' ).addEventListener( 'click', function () {
			resultEl.innerHTML = '';
			setBusy( true, 'Writing listing copy…' );
			post( 'listingrva_optimize_listing', {} ).then( function ( res ) {
				if ( ! res || ! res.success ) { setBusy( false, ( res && res.data ) || 'Could not start.' ); return; }
				pollJob( res.data.jobId, function ( result ) {
					setBusy( false, 'Done.' );
					var pre = document.createElement( 'textarea' );
					pre.readOnly = true; pre.style.width = '100%'; pre.style.height = '160px'; pre.style.fontSize = '12px';
					pre.value = ( typeof result === 'object' ) ? JSON.stringify( result, null, 2 ) : String( result );
					resultEl.appendChild( pre );
					var note = document.createElement( 'p' );
					note.style.fontSize = '11px'; note.style.color = '#646970';
					note.textContent = 'Copy the fields you want, or open Studio to publish the full listing.';
					resultEl.appendChild( note );
				} );
			} );
		} );
	} )();
	</script>
	<?php
}

// ── AJAX handlers (nonce + capability checked; relay to the plugin API) ───────
add_action( 'wp_ajax_listingrva_optimize', 'listingrva_ajax_optimize' );
add_action( 'wp_ajax_listingrva_optimize_listing', 'listingrva_ajax_optimize_listing' );
add_action( 'wp_ajax_listingrva_job', 'listingrva_ajax_job' );
add_action( 'wp_ajax_listingrva_apply', 'listingrva_ajax_apply' );

/** Shared: verify nonce + edit capability + connection; return the post id or die. */
function listingrva_ajax_guard() {
	check_ajax_referer( 'listingrva_ajax' );
	$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
	if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
		wp_send_json_error( 'You cannot edit this product.', 403 );
	}
	if ( ! listingrva_is_connected() ) {
		wp_send_json_error( 'Not connected to ListingRVA AI.', 400 );
	}
	return $post_id;
}

/** Product title + primary image for a post id (WooCommerce or plain WP). */
function listingrva_product_meta( $post_id ) {
	$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
	$title   = $product ? $product->get_name() : get_the_title( $post_id );
	$img     = $product ? wp_get_attachment_image_url( $product->get_image_id(), 'full' ) : get_the_post_thumbnail_url( $post_id, 'full' );
	return array( $title, $img ? $img : '' );
}

function listingrva_ajax_optimize() {
	$post_id = listingrva_ajax_guard();
	list( $title, $img ) = listingrva_product_meta( $post_id );
	$style = isset( $_POST['style'] ) ? sanitize_text_field( wp_unslash( $_POST['style'] ) ) : 'CLEAN_WHITE_BG';
	$res = listingrva_api( 'POST', '/optimize', array(
		'external_id' => (string) $post_id,
		'title'       => $title,
		'image'       => $img,
		'source'      => 'woocommerce',
		'style'       => $style,
	) );
	if ( ! $res['ok'] ) {
		wp_send_json_error( isset( $res['data']['message'] ) ? $res['data']['message'] : 'Could not start generation.', $res['code'] ?: 502 );
	}
	wp_send_json_success( array( 'jobId' => $res['data']['jobId'] ?? null ) );
}

function listingrva_ajax_optimize_listing() {
	$post_id = listingrva_ajax_guard();
	list( $title, $img ) = listingrva_product_meta( $post_id );
	$res = listingrva_api( 'POST', '/optimize-listing', array(
		'external_id' => (string) $post_id,
		'title'       => $title,
		'image'       => $img,
		'source'      => 'woocommerce',
	) );
	if ( ! $res['ok'] ) {
		wp_send_json_error( isset( $res['data']['message'] ) ? $res['data']['message'] : 'Could not start generation.', $res['code'] ?: 502 );
	}
	wp_send_json_success( array( 'jobId' => $res['data']['jobId'] ?? null ) );
}

function listingrva_ajax_job() {
	listingrva_ajax_guard();
	$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
	if ( '' === $job_id ) {
		wp_send_json_error( 'Missing job id.', 400 );
	}
	$res = listingrva_api( 'GET', '/job/' . rawurlencode( $job_id ) );
	if ( ! $res['ok'] ) {
		wp_send_json_error( 'Could not check status.', $res['code'] ?: 502 );
	}
	wp_send_json_success( array( 'status' => $res['data']['status'] ?? 'queued', 'result' => $res['data']['result'] ?? null ) );
}

/** Sideload a generated image (signed URL on our app host) and set it as the product image. */
function listingrva_ajax_apply() {
	$post_id = listingrva_ajax_guard();
	$url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
	// Only accept images from our own API host (signed asset URLs) — never an arbitrary URL.
	$host    = wp_parse_url( $url, PHP_URL_HOST );
	$api_host = wp_parse_url( LISTINGRVA_API_URL, PHP_URL_HOST );
	if ( '' === $url || strtolower( (string) $host ) !== strtolower( (string) $api_host ) ) {
		wp_send_json_error( 'Invalid image URL.', 400 );
	}
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$attachment_id = media_sideload_image( $url, $post_id, null, 'id' );
	if ( is_wp_error( $attachment_id ) ) {
		wp_send_json_error( $attachment_id->get_error_message(), 502 );
	}
	set_post_thumbnail( $post_id, $attachment_id );
	wp_send_json_success( array( 'attachment_id' => $attachment_id ) );
}

// ── Row action: quick deep-link to Studio on the product/post list ───────────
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
		esc_html__( 'Open in ListingRVA', 'listingrva-ai' )
	);
	return $actions;
}
