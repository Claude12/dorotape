<?php
declare( strict_types=1 );
/**
 * The product card, and the grid that holds a list of them.
 *
 * One card, used by the Product Row block on the homepage and by Related
 * products on a single product page. It was written for the row first; this
 * file is that markup lifted out unchanged so the two places cannot drift.
 *
 * dorotape_product_list_open() at the foot is the same idea one level up: the
 * shop, the search page, a category and Related products all put these cards
 * in the same columns, so the elements around them are written once here.
 *
 * Two link modes, because the two places need different insides:
 *
 * - 'card'  wraps the whole card in one <a>. That is the homepage row, where
 *           a card holds nothing but the link, so the largest possible
 *           target is also the simplest markup.
 * - 'title' links the image and the name separately and leaves the card an
 *           <article>. Related products needs this: it carries an add to cart
 *           button, and a button inside an anchor is invalid HTML and
 *           unusable with a keyboard.
 *
 * Prices come from get_price_html() in both, so a card matches the shop
 * exactly: unit suffix, POA, trade prices and all.
 *
 * @package dorotape
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loading attribute for the next card image on the page.
 *
 * On a listing (the shop, a category, search results, the 404, the blog, and
 * the empty basket's suggestions) the grid is right under the heading, so its first
 * row is on screen at load and lazy loading only makes those images wait for
 * layout. The first four card
 * images there, a desktop row, load eagerly; every other card, and every card
 * anywhere else (the homepage row, Related products), stays lazy.
 *
 * Counts per request, so call it once per image, in page order.
 */
function dorotape_card_loading(): string {
	static $count = 0;

	$listing = is_search() || is_404() || dorotape_is_blog_listing()
		|| ( function_exists( 'is_shop' ) && ( is_shop() || is_product_taxonomy() || is_cart() ) );

	if ( ! $listing ) {
		return 'lazy';
	}

	return ++$count <= 4 ? 'eager' : 'lazy';
}

/**
 * The short line under a card's product name: its most specific category,
 * e.g. "ASLAN Blockout Films" rather than the top-level range it sits in.
 *
 * @param WC_Product $product Product to describe.
 * @return string Empty when the product has no category.
 */
function dorotape_product_card_meta( WC_Product $product ): string {
	$terms = get_the_terms( $product->get_id(), 'product_cat' );
	$best  = is_array( $terms ) ? dorotape_main_term( $terms ) : null;

	return $best ? $best->name : '';
}

/**
 * The category a product belongs under, when it is in several.
 *
 * A product can sit in a product family (Sign & Display Vinyl > Glitter Vinyl)
 * and in an application (Applications > Retail Display > Silver Films). The
 * family is where it lives, so the trail, the chip above the title and the
 * highlighted menu tab go through the family (Site Edits (1), Product Page
 * rows 28 and 29, November 2026). "Family" is read from the main menu rather
 * than from any category name: the category found under the earliest menu
 * tab wins (Products before Applications), and the deepest one wins between
 * equals.
 *
 * @param WP_Term[] $terms Terms from one hierarchical taxonomy.
 * @return WP_Term|null Null when the list is empty.
 */
function dorotape_main_term( array $terms ): ?WP_Term {
	$order = dorotape_menu_term_order();
	$best  = null;
	$rank  = null;

	foreach ( $terms as $term ) {
		if ( ! $term instanceof WP_Term ) {
			continue;
		}

		$chain    = array_merge( array( $term->term_id ), get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) );
		$position = PHP_INT_MAX;

		foreach ( $chain as $id ) {
			if ( isset( $order[ $id ] ) ) {
				$position = min( $position, $order[ $id ] );
			}
		}

		// Earlier in the menu first, then deeper.
		$this_rank = array( $position, -count( $chain ) );

		if ( null === $rank || $this_rank < $rank ) {
			$best = $term;
			$rank = $this_rank;
		}
	}

	return $best;
}

/**
 * Which top-level tab of the main menu each category first appears under, by
 * term ID: 0 for the first tab (Products), 1 for the next, and so on.
 *
 * By tab rather than by position inside it, so the only thing this decides
 * is a family against an application. Between two families in the same tab
 * (a laminate also filed under a vinyl) the deeper category still wins, as
 * before.
 *
 * @return array<int, int> Term ID => tab index.
 */
function dorotape_menu_term_order(): array {
	static $order = null;

	if ( null !== $order ) {
		return $order;
	}

	$order     = array();
	$locations = get_nav_menu_locations();
	$items     = empty( $locations['primary'] ) ? array() : wp_get_nav_menu_items( $locations['primary'], array( 'update_post_term_cache' => false ) );
	$parents   = array();
	$tabs      = array();

	foreach ( (array) $items as $item ) {
		$parents[ (int) $item->ID ] = (int) $item->menu_item_parent;

		if ( ! (int) $item->menu_item_parent ) {
			$tabs[ (int) $item->ID ] = count( $tabs );
		}
	}

	foreach ( (array) $items as $item ) {
		if ( 'taxonomy' !== $item->type || isset( $order[ (int) $item->object_id ] ) ) {
			continue;
		}

		$top = (int) $item->ID;
		for ( $guard = 0; ! empty( $parents[ $top ] ) && $guard < 10; $guard++ ) {
			$top = $parents[ $top ];
		}

		if ( isset( $tabs[ $top ] ) ) {
			$order[ (int) $item->object_id ] = $tabs[ $top ];
		}
	}

	return $order;
}

/**
 * The most deeply nested of a set of terms, the first one found on a tie.
 *
 * @param WP_Term[] $terms Terms from one hierarchical taxonomy.
 * @return WP_Term|null Null when the list is empty.
 */
function dorotape_deepest_term( array $terms ): ?WP_Term {
	$best       = null;
	$best_depth = -1;

	foreach ( $terms as $term ) {
		$depth = count( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) );

		if ( $depth > $best_depth ) {
			$best       = $term;
			$best_depth = $depth;
		}
	}

	return $best;
}

/**
 * The largest saving on a product that is on sale, as a whole percentage.
 * For a variable product that is the best saving across its variations.
 *
 * @param WC_Product $product Product to measure.
 * @return int 0 when the product is not on sale.
 */
function dorotape_product_card_saving( WC_Product $product ): int {
	if ( ! $product->is_on_sale() ) {
		return 0;
	}

	$pairs = array();

	if ( $product instanceof WC_Product_Variable ) {
		$prices = $product->get_variation_prices();

		foreach ( $prices['regular_price'] as $variation_id => $regular ) {
			$pairs[] = array( (float) $regular, (float) ( $prices['sale_price'][ $variation_id ] ?? $regular ) );
		}
	} else {
		$pairs[] = array( (float) $product->get_regular_price(), (float) $product->get_sale_price() );
	}

	$best = 0;

	foreach ( $pairs as [ $regular, $sale ] ) {
		if ( $regular > 0 && $sale < $regular ) {
			$best = max( $best, (int) round( ( $regular - $sale ) / $regular * 100 ) );
		}
	}

	return $best;
}

/**
 * Render one product card.
 *
 * @param WC_Product $product Product to show.
 * @param array{
 *     link?:string,
 *     badge?:string,
 *     hover_label?:string,
 *     add_to_cart?:bool,
 *     sizes?:string,
 *     modifier?:string,
 *     pills?:array<int, array{label:string, tone?:string}>
 * } $args link: 'card' (default) or 'title'. badge: fallback tag text, used
 *         only when the product is not on sale. hover_label: the pill that
 *         rises over the image on hover, 'card' mode only. add_to_cart:
 *         append WooCommerce's own loop button, 'title' mode only. sizes: the
 *         image sizes attribute, since the card is a different width in each
 *         place. modifier: extra class on the card wrapper. pills: small
 *         labels shown in place of the category line, with tone 'cyan' for
 *         the lit one; a leaf category uses these, where every card sits in
 *         the same category and naming it on each one says nothing.
 */
function dorotape_product_card( WC_Product $product, array $args = array() ): void {
	$dt_link        = 'title' === ( $args['link'] ?? 'card' ) ? 'title' : 'card';
	$dt_saving      = dorotape_product_card_saving( $product );
	$dt_tag         = $dt_saving ? '-' . $dt_saving . '%' : (string) ( $args['badge'] ?? '' );
	$dt_meta        = dorotape_product_card_meta( $product );
	$dt_price       = $product->get_price_html();
	$dt_hover_label = 'card' === $dt_link ? (string) ( $args['hover_label'] ?? '' ) : '';
	$dt_add_to_cart = 'title' === $dt_link && ! empty( $args['add_to_cart'] );
	$dt_sizes       = (string) ( $args['sizes'] ?? '(min-width: 1024px) 330px, (min-width: 576px) 46vw, 74vw' );
	$dt_pills       = is_array( $args['pills'] ?? null ) ? $args['pills'] : array();
	$dt_inks        = is_array( $args['inks'] ?? null ) ? $args['inks'] : array();
	$dt_classes     = 'product-card' . ( ! empty( $args['modifier'] ) ? ' ' . $args['modifier'] : '' );
	$dt_url         = $product->get_permalink();
	// Thirty-nine of the catalogue's products carry no photo. A grid of flat
	// grey panels reads as broken, so they borrow the same Theme Settings
	// picture the link cards use rather than each card type deciding alone.
	$dt_image_id    = dorotape_card_image_id( (int) $product->get_image_id() );
	$dt_name        = $product->get_name();
	// The gold coin icon the product page shows beside "Earn reward points",
	// so a shopper can spot the earning products in a list (meeting, 1 Dec
	// 2026). The label is in Product Page settings.
	$dt_reward      = function_exists( 'dorotape_product_earns_points' ) && dorotape_product_earns_points( $product )
		? dorotape_product_page_field( 'product_reward_card_label', __( 'Earns reward points', 'dorotape' ) )
		: '';
	?>

	<?php if ( 'card' === $dt_link ) : ?>
		<div class="<?php echo esc_attr( $dt_classes ); ?>">
			<a class="product-card__link" href="<?php echo esc_url( $dt_url ); ?>">
	<?php else : ?>
		<article class="<?php echo esc_attr( $dt_classes ); ?>">
			<?php
			/*
			 * The image repeats the link on the name below it, so it is
			 * hidden from assistive technology and taken out of the tab
			 * order: a keyboard user would otherwise tab twice through
			 * every card to reach the add to cart button.
			 */
			?>
			<a class="product-card__media-link" href="<?php echo esc_url( $dt_url ); ?>" tabindex="-1" aria-hidden="true">
	<?php endif; ?>

				<div class="product-card__media">
					<?php if ( $dt_image_id ) : ?>
						<?php
						// Empty alt: the product name is the link text just
						// below, so screen readers would say it twice.
						echo wp_get_attachment_image(
							$dt_image_id,
							'medium_large',
							false,
							array(
								'class'    => 'product-card__image',
								'alt'      => '',
								'loading'  => dorotape_card_loading(),
								'decoding' => 'async',
								'sizes'    => $dt_sizes,
							)
						);
						?>
					<?php else : ?>
						<span class="product-card__image product-card__image--empty"></span>
					<?php endif; ?>

					<?php if ( '' !== $dt_tag ) : ?>
						<span class="product-card__tag"><?php echo esc_html( $dt_tag ); ?></span>
					<?php endif; ?>

					<?php if ( '' !== $dt_reward ) : ?>
						<?php
						// Hidden from screen readers here because in 'title'
						// mode the whole image link is; the label is read
						// from the body below instead, in both modes.
						?>
						<span class="product-card__reward" title="<?php echo esc_attr( $dt_reward ); ?>" aria-hidden="true">
							<?php echo dorotape_icon( 'hand-coins', 'product-card__reward-icon', '2' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?>
						</span>
					<?php endif; ?>

					<?php if ( '' !== $dt_hover_label ) : ?>
						<span class="product-card__cta" aria-hidden="true"><?php echo esc_html( $dt_hover_label ); ?></span>
					<?php endif; ?>
				</div>

	<?php if ( 'title' === $dt_link ) : ?>
			</a>
	<?php endif; ?>

				<div class="product-card__body">
					<h3 class="product-card__name">
						<?php if ( 'title' === $dt_link ) : ?>
							<a class="product-card__name-link" href="<?php echo esc_url( $dt_url ); ?>"><?php echo esc_html( $dt_name ); ?></a>
						<?php else : ?>
							<?php echo esc_html( $dt_name ); ?>
						<?php endif; ?>
					</h3>

					<?php if ( $dt_pills ) : ?>
						<ul class="product-card__pills">
							<?php foreach ( $dt_pills as $dt_pill ) : ?>
								<li class="product-card__pill<?php echo 'cyan' === ( $dt_pill['tone'] ?? '' ) ? ' product-card__pill--cyan' : ''; ?>">
									<?php echo esc_html( $dt_pill['label'] ); ?>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php elseif ( '' !== $dt_meta ) : ?>
						<p class="product-card__meta"><?php echo esc_html( $dt_meta ); ?></p>
					<?php endif; ?>

					<?php
					// The drops a digital print category's banner says each
					// material shows (inc/inks.php).
					dorotape_ink_list( $dt_inks, 'product-card__inks', false );
					?>

					<?php if ( '' !== $dt_price ) : ?>
						<p class="product-card__price"><?php echo wp_kses_post( $dt_price ); ?></p>
					<?php endif; ?>

					<?php if ( '' !== $dt_reward ) : ?>
						<span class="screen-reader-text"><?php echo esc_html( $dt_reward ); ?></span>
					<?php endif; ?>

					<?php if ( $dt_add_to_cart ) : ?>
						<?php
						/*
						 * WooCommerce's own loop button, so the label and the
						 * behaviour stay right for every product type: "Add to
						 * cart" with AJAX on a simple product, "Select options"
						 * on a variable one, "Read more" when it cannot be
						 * bought. Writing our own would mean re-deciding all of
						 * that, and getting it wrong on the cut-size, quick-add
						 * and price-on-application products that make up much
						 * of this catalogue.
						 *
						 * It reads the global, which the loop this runs inside
						 * has already set to this product.
						 *
						 * The class is appended through the filter rather than
						 * passed as an argument. An argument replaces
						 * WooCommerce's whole class string, which is where
						 * add_to_cart_button and ajax_add_to_cart live, and
						 * without those its script never binds: every card in
						 * every grid reloaded the page to add one item, and
						 * the toast that confirms it only appeared after the
						 * reload. Filtering for this one render is the same
						 * shape as dorotape_header_search_field().
						 */
						$dt_card_button = static function ( array $dt_args ): array {
							$dt_args['class'] = trim( ( $dt_args['class'] ?? '' ) . ' product-card__button' );
							return $dt_args;
						};
						add_filter( 'woocommerce_loop_add_to_cart_args', $dt_card_button );
						woocommerce_template_loop_add_to_cart();
						remove_filter( 'woocommerce_loop_add_to_cart_args', $dt_card_button );
						?>
					<?php endif; ?>
				</div>

	<?php if ( 'card' === $dt_link ) : ?>
			</a>
		</div>
	<?php else : ?>
		</article>
	<?php endif; ?>
	<?php
}

/**
 * Build an attribute string from a name => value map.
 *
 * A value of '' writes the name on its own, which is what `hidden` and the
 * `data-` flags the filter script looks for need.
 *
 * @param array<string, string> $attributes Attributes to write.
 * @return string Leading space included when there is anything to write.
 */
function dorotape_product_list_attributes( array $attributes ): string {
	$out = '';

	foreach ( $attributes as $name => $value ) {
		$out .= ' ' . esc_attr( $name );

		if ( '' !== $value ) {
			$out .= '="' . esc_attr( $value ) . '"';
		}
	}

	return $out;
}

/**
 * Open a grid of product cards.
 *
 * The one place this markup is written. The shop, the search page, a category
 * and Related products all showed the same cards in the same columns, and
 * each had its own copy of the two elements around them, which is how the
 * shop ended up stepping to three columns at a different width from the rest.
 *
 * Cards go inside as <li class="product-list__item">, or with the class from
 * dorotape_product_list_item_class() where WooCommerce owns the element.
 *
 * @param array{panel?:bool, attributes?:array<string, string>} $args
 *     panel:      true when the 280px filter panel sits beside the grid, which
 *                 makes it three columns rather than four.
 *     attributes: extra attributes for the <ul>, e.g. the filter script's.
 * @return string
 */
function dorotape_product_list_open( array $args = array() ): string {
	$panel      = (bool) ( $args['panel'] ?? false );
	$attributes = (array) ( $args['attributes'] ?? array() );

	$classes = 'product-list__items' . ( $panel ? ' product-list__items--panel' : '' );

	return '<div class="product-list"><ul class="' . esc_attr( $classes ) . '"' . dorotape_product_list_attributes( $attributes ) . '>';
}

/**
 * Close it.
 *
 * @param string $after Markup to put after the grid and inside the wrapper,
 *                      which is where the empty message belongs when it ships
 *                      hidden alongside a full grid.
 * @return string
 */
function dorotape_product_list_close( string $after = '' ): string {
	return '</ul>' . $after . '</div>';
}

/**
 * The class for one card's <li>.
 *
 * Given its own function because WooCommerce writes that element itself in
 * its loop, so two of the four callers add the class through a filter rather
 * than writing the tag.
 */
function dorotape_product_list_item_class(): string {
	return 'product-list__item';
}

/**
 * The message shown in place of the grid.
 *
 * No results, an empty category, or a filter combination that matches
 * nothing. It is the same box in all of them.
 *
 * @param string                $message    Already-translated text.
 * @param array<string, string> $attributes Extra attributes, e.g. `hidden`.
 * @return string
 */
function dorotape_product_list_message( string $message, array $attributes = array() ): string {
	return '<p class="product-list__empty"' . dorotape_product_list_attributes( $attributes ) . '>' . esc_html( $message ) . '</p>';
}
