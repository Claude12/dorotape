<?php
/**
 * Reward points
 *
 * RewardsWP pays a reward out as an ordinary WooCommerce coupon and marks it
 * individual use, and every marketing code Dorotape runs is individual use too.
 * Either flag on its own is enough for WooCommerce to refuse the second code,
 * so on the old site's behaviour of points plus a code the cart would drop one
 * of them. Michael asked for both together (17 Sept), so this pairs them up.
 *
 * WooCommerce only enforces individual use in WC_Cart::apply_coupon(), through
 * two filters meant for exactly this, so nothing here has to fight validation
 * later: the Store API applies coupons through the same method.
 *
 * The rule is one reward plus one marketing code. Two marketing codes together
 * are still refused, and so are two rewards, because neither was asked for.
 *
 * @package dorotape
 */

/**
 * Is this code a RewardsWP reward payout rather than a marketing code?
 *
 * Asks RewardsWP's own reward records, so a marketing code that happens to be
 * named like a reward is not mistaken for one. Returns false when the plugin
 * is not installed, which leaves WooCommerce's normal behaviour untouched.
 *
 * @param string $code Coupon code.
 */
function dorotape_is_reward_coupon( string $code ): bool {
	global $wpdb;

	static $cache = [];

	$code = wc_format_coupon_code( $code );

	if ( '' === $code ) {
		return false;
	}

	if ( isset( $cache[ $code ] ) ) {
		return $cache[ $code ];
	}

	$table = $wpdb->prefix . 'rewardswp_rewardmeta';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
		$cache[ $code ] = false;

		return false;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$cache[ $code ] = (bool) $wpdb->get_var(
		$wpdb->prepare( "SELECT meta_id FROM {$table} WHERE meta_key = 'coupon_code' AND meta_value = %s LIMIT 1", $code )
	);

	return $cache[ $code ];
}

/**
 * Keep the other half of the pair when an individual use coupon is applied.
 *
 * WooCommerce clears every coupon that is not returned here, so a code applied
 * after a reward would otherwise knock the reward out, and a reward applied
 * after a code would knock the code out. Keeping whatever is of the other kind
 * covers both orders, and still lets a second code of the same kind replace
 * the first the way WooCommerce normally does.
 *
 * @param array     $keep       Codes to keep.
 * @param WC_Coupon $new_coupon The coupon being applied.
 * @param array     $applied    Codes already in the cart.
 */
add_filter(
	'woocommerce_apply_individual_use_coupon',
	function ( $keep, $new_coupon, $applied ) {
		$new_is_reward = dorotape_is_reward_coupon( $new_coupon->get_code() );

		foreach ( (array) $applied as $code ) {
			if ( dorotape_is_reward_coupon( $code ) !== $new_is_reward ) {
				$keep[] = $code;
			}
		}

		return $keep;
	},
	10,
	3
);

/**
 * Allow a second code alongside an individual use one when one of them is a reward.
 *
 * @param bool      $allow          Whether to allow the pair.
 * @param WC_Coupon $new_coupon     The coupon being applied.
 * @param WC_Coupon $applied_coupon The individual use coupon already applied.
 */
add_filter(
	'woocommerce_apply_with_individual_use_coupon',
	function ( $allow, $new_coupon, $applied_coupon ) {
		$new_is_reward     = dorotape_is_reward_coupon( $new_coupon->get_code() );
		$applied_is_reward = dorotape_is_reward_coupon( $applied_coupon->get_code() );

		// One of each: a reward and a marketing code.
		return $new_is_reward !== $applied_is_reward ? true : $allow;
	},
	10,
	3
);

/*
 * ─── Which products earn points ──────────────────────────────────────────────
 *
 * The old site did not give points on everything: 65 of its 1,494 priced lines
 * carried a points value, all of them application tapes, print media and
 * laminates. Michael asked on 17 Sept to keep it that way ("I would prefer to
 * only have points for certain products").
 *
 * RewardsWP has one site-wide earning rate and no per-product control in the
 * free version, so the choice is made here: a switch on the product, and an
 * order total for points that counts only the lines that qualify. Nothing is
 * hardcoded, so Michael can turn a product on or off himself.
 */

/**
 * Does this product earn reward points?
 *
 * The switch lives on the parent, like the other Dorotape product settings, so
 * a variation follows whatever its parent is set to.
 *
 * @param WC_Product|int|null $product Product, product id, or null.
 */
function dorotape_product_earns_points( $product ): bool {
	if ( is_numeric( $product ) ) {
		$product = wc_get_product( (int) $product );
	}

	if ( ! $product instanceof WC_Product ) {
		return false;
	}

	$parent = $product->get_parent_id();

	if ( $parent ) {
		$product = wc_get_product( $parent );
	}

	return $product instanceof WC_Product && 'yes' === $product->get_meta( '_dt_reward_points' );
}

/**
 * How many times over a product earns points.
 *
 * Fifteen products paid double on the old site (loyaltypoints 2 in
 * ecom_pricemap_dataexport.csv, against 1 for the other fifty), and the client
 * asked for that to carry over: "Yes, let's keep it that way please" (25 Sept).
 * RewardsWP has one earning rate for the whole shop and no per-product rate
 * below its paid tier, so the weighting is applied to the qualifying total
 * instead: a line that earns double is counted twice towards the order's
 * points, which comes to the same number of points.
 *
 * Stored as _dt_reward_multiplier on the parent product, so variations inherit
 * it the way the earning flag does.
 *
 * @param mixed $product
 * @return float 1.0 unless the product is weighted.
 */
function dorotape_reward_multiplier( $product ): float {
	if ( ! $product instanceof WC_Product ) {
		return 1.0;
	}

	$id         = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
	$multiplier = (float) get_post_meta( $id, '_dt_reward_multiplier', true );

	return $multiplier > 1 ? $multiplier : 1.0;
}
// ─── Admin field (Product data → Advanced) ───────────────────────────────────

add_action( 'woocommerce_product_options_advanced', function (): void {
	global $post;

	/*
	 * An unticked box posts nothing at all, which is indistinguishable from a
	 * save that never showed the box. This marker is how the save handler tells
	 * "turned off" from "not on this screen".
	 */
	echo '<input type="hidden" name="_dt_reward_points_shown" value="1" />';

	woocommerce_wp_checkbox(
		array(
			'id'          => '_dt_reward_points',
			'label'       => __( 'Reward points', 'dorotape' ),
			'description' => __( 'Customers earn points on this product.', 'dorotape' ),
			'value'       => 'yes' === get_post_meta( $post->ID, '_dt_reward_points', true ) ? 'yes' : 'no',
			'desc_tip'    => false,
		)
	);

	woocommerce_wp_text_input(
		array(
			'id'                => '_dt_reward_multiplier',
			'label'             => __( 'Points multiplier', 'dorotape' ),
			'description'       => __( 'Leave at 1 for the normal rate. 2 means this product earns double points.', 'dorotape' ),
			'desc_tip'          => false,
			'type'              => 'number',
			'value'             => get_post_meta( $post->ID, '_dt_reward_multiplier', true ) ?: '1',
			'custom_attributes' => array(
				'min'  => '1',
				'step' => '1',
			),
		)
	);
} );

add_action( 'woocommerce_admin_process_product_object', function ( WC_Product $product ): void {
	if ( ! isset( $_POST['_dt_reward_points_shown'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WC verified.
		return;
	}

	if ( isset( $_POST['_dt_reward_points'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$product->update_meta_data( '_dt_reward_points', 'yes' );
	} else {
		$product->delete_meta_data( '_dt_reward_points' ); // Not earning is the default.
	}

	$multiplier = isset( $_POST['_dt_reward_multiplier'] ) ? (float) wp_unslash( $_POST['_dt_reward_multiplier'] ) : 1.0; // phpcs:ignore WordPress.Security.NonceVerification.Missing

	if ( $multiplier > 1 ) {
		$product->update_meta_data( '_dt_reward_multiplier', $multiplier );
	} else {
		$product->delete_meta_data( '_dt_reward_multiplier' ); // The normal rate is the default.
	}
} );

// ─── Earning ─────────────────────────────────────────────────────────────────

/**
 * Count only the qualifying lines towards the points for an order.
 *
 * RewardsWP works from the order subtotal less discounts plus fees. Each line
 * total is already that line's share after coupons and before VAT, so adding up
 * the qualifying ones keeps the plugin's own basis and simply leaves the rest
 * out. Fees are dropped with them: points were always for goods.
 *
 * @param float $total The plugin's order total for points.
 * @param mixed $order The order.
 */
add_filter(
	'rewardswp_order_total_for_points',
	function ( $total, $order ) {
		if ( ! $order instanceof WC_Order ) {
			return $total;
		}

		$qualifying = 0.0;

		foreach ( $order->get_items() as $item ) {
			$item_product = $item->get_product();

			if ( dorotape_product_earns_points( $item_product ) ) {
				$qualifying += (float) $item->get_total() * dorotape_reward_multiplier( $item_product );
			}
		}

		return $qualifying;
	},
	10,
	2
);

// ─── "Earn X points" on the product page ─────────────────────────────────────

/**
 * Hide the plugin's product page points notice on products that do not earn.
 *
 * The notice is printed by a method on the plugin's WooCommerce integration and
 * takes no filter, so its callback is taken off the hook and put back wrapped
 * in the same test the order uses. Calling the plugin's own callback keeps its
 * markup, wording and member/guest handling; if a future version drops the
 * method, nothing here runs and the notice behaves as the plugin intends.
 */
add_action( 'wp', function (): void {
	$hook = 'woocommerce_single_product_summary';

	if ( empty( $GLOBALS['wp_filter'][ $hook ] ) ) {
		return;
	}

	foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks as $priority => $callbacks ) {
		foreach ( $callbacks as $registered ) {
			$callback = $registered['function'];

			if ( ! is_array( $callback ) || ! is_object( $callback[0] ) || 'render_product_points_notice' !== $callback[1] ) {
				continue;
			}

			remove_action( $hook, $callback, $priority );

			add_action(
				$hook,
				function () use ( $callback ): void {
					global $product;

					if ( ! dorotape_product_earns_points( $product ) ) {
						return;
					}

					/*
					 * The plugin counts the notice's points from the price on
					 * screen and offers no filter on the number, so a weighted
					 * product is shown the price it earns as, for the length of
					 * that one call. Without this the page would promise half
					 * the points the order goes on to award.
					 */
					$multiplier = dorotape_reward_multiplier( $product );

					if ( $multiplier <= 1 ) {
						call_user_func( $callback );
						return;
					}

					$weight = static function ( $price ) use ( $multiplier ) {
						return '' === $price ? $price : (float) $price * $multiplier;
					};

					add_filter( 'woocommerce_product_get_price', $weight, 99 );
					add_filter( 'woocommerce_product_variation_get_price', $weight, 99 );
					call_user_func( $callback );
					remove_filter( 'woocommerce_product_get_price', $weight, 99 );
					remove_filter( 'woocommerce_product_variation_get_price', $weight, 99 );
				},
				$priority
			);
		}
	}
}, 20 );


// ─── Points the basket earns ─────────────────────────────────────────────────

/*
 * "Can we show how many points a purchase banks?" (Michael, 27 Oct). A line
 * above the basket and the checkout, under the free delivery one and built
 * the same way (inc/free-delivery.php): printed with the page, and put on the
 * Store API's cart so assets/js/lib/reward-points.js can keep it current as
 * quantities and coupons change.
 *
 * Not on the product page as a number: at one point per £150 nearly every
 * product on its own earns none, so the basket is where the figure means
 * something.
 *
 * The count is the one the order will be awarded: the plugin's own rate and
 * rounding (calculate_purchase_points), on the same qualifying lines, after
 * discounts and before VAT, that rewardswp_order_total_for_points counts above.
 */

/**
 * The basket's points and what is left to spend for the next one.
 *
 * @return array{message:string, points:int, progress:int}|null Null when the
 *         basket holds no reward products or the points programme is off.
 */
function dorotape_reward_points_status(): ?array {
	$cart = function_exists( 'WC' ) ? WC()->cart : null;

	if ( ! $cart || $cart->is_empty()
		|| ! function_exists( '\Awesomemotive\Rewardswp\Helpers\get_option_value' )
		|| ! function_exists( '\Awesomemotive\Rewardswp\Helpers\calculate_purchase_points' ) ) {
		return null;
	}

	$earn     = \Awesomemotive\Rewardswp\Helpers\get_option_value( \Awesomemotive\Rewardswp\Settings\Options\Points\EarnActionsOption::class );
	$purchase = is_array( $earn ) ? ( $earn['purchase'] ?? array() ) : array();
	$rate     = (float) ( $purchase['points_per_dollar'] ?? 0 );
	$base     = (float) ( $purchase['base_amount'] ?? 1 );

	if ( empty( $purchase['enabled'] ) || $rate <= 0 || $base <= 0 ) {
		return null;
	}

	$qualifying = 0.0;
	$any        = false;

	foreach ( $cart->get_cart() as $item ) {
		$product = $item['data'] ?? null;

		if ( dorotape_product_earns_points( $product ) ) {
			$any         = true;
			$qualifying += (float) ( $item['line_total'] ?? 0 ) * dorotape_reward_multiplier( $product );
		}
	}

	if ( ! $any ) {
		return null;
	}

	$points    = \Awesomemotive\Rewardswp\Helpers\calculate_purchase_points( $qualifying, $base, $rate );
	$step      = $base / $rate;
	$remaining = max( 0.0, ( $points + 1 ) * $step - $qualifying );
	$amount    = html_entity_decode( wp_strip_all_tags( wc_price( $remaining ) ), ENT_QUOTES, 'UTF-8' );

	$message = $points > 0
		? dorotape_woo_pages_field( 'woo_reward_points_earned', __( 'This order earns {points}. Spend {amount} more (ex VAT) on reward products for the next one.', 'dorotape' ) )
		: dorotape_woo_pages_field( 'woo_reward_points_none', __( 'Spend {amount} more (ex VAT) on reward products to earn a reward point.', 'dorotape' ) );

	return array(
		'message'  => strtr(
			$message,
			array(
				/* translators: %s: number of points. */
				'{points}' => sprintf( _n( '%s reward point', '%s reward points', $points, 'dorotape' ), number_format_i18n( $points ) ),
				'{amount}' => $amount,
			)
		),
		'points'   => $points,
		// Towards the next point, not the whole order.
		'progress' => (int) min( 100, max( 0, round( ( $qualifying - $points * $step ) / $step * 100 ) ) ),
	);
}

/**
 * The line above the basket and the checkout.
 *
 * Rendered empty and hidden when there is nothing to say, so the script has
 * somewhere to write once a reward product goes in.
 */
function dorotape_reward_points_notice(): string {
	$status = dorotape_reward_points_status();

	ob_start();
	?>
	<div class="reward-points-notice" data-reward-points role="status" aria-live="polite"<?php echo $status ? '' : ' hidden'; ?>>
		<?php echo dorotape_icon( 'hand-coins', 'reward-points-notice__icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?>
		<div class="reward-points-notice__body">
			<p class="reward-points-notice__text"><?php echo esc_html( $status['message'] ?? '' ); ?></p>
			<span class="reward-points-notice__bar" aria-hidden="true"><span class="reward-points-notice__fill" style="width: <?php echo (int) ( $status['progress'] ?? 0 ); ?>%"></span></span>
		</div>
	</div>
	<?php
	return (string) ob_get_clean();
}

// Priority 19, so the free delivery line (20) is put in above it.
add_filter(
	'render_block',
	function ( $content, $block ) {
		if ( ! in_array( $block['blockName'] ?? '', array( 'woocommerce/cart', 'woocommerce/checkout' ), true ) ) {
			return $content;
		}

		return dorotape_reward_points_notice() . $content;
	},
	19,
	2
);

// The same answer on the Store API's cart, under extensions.dorotape_rewards.
add_action(
	'init',
	function (): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
				'namespace'       => 'dorotape_rewards',
				'data_callback'   => static fn (): array => array( 'points' => dorotape_reward_points_status() ),
				'schema_callback' => static fn (): array => array(
					'points' => array(
						'description' => __( 'The reward points the basket earns, or null.', 'dorotape' ),
						'type'        => array( 'object', 'null' ),
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
					),
				),
				'schema_type'     => ARRAY_A,
			)
		);
	}
);


/*
 * ─── Refunds ─────────────────────────────────────────────────────────────────
 *
 * RewardsWP 1.4.6 gets three things wrong when an order is refunded, all found
 * in testing on 17 Sept:
 *
 *   1. A full refund deducts the whole of the original earning a second time,
 *      even where a partial refund has already taken part of it back. Refund
 *      half an order and then the rest and the customer pays three points for
 *      two.
 *   2. Where that leaves more to deduct than the customer holds, the plugin
 *      throws and the refund itself dies with a fatal error, so the shop is
 *      left with a half refunded order. A single full refund through the
 *      Refund button is enough to hit this, because the refund is counted
 *      once on the way in and again when the status turns to refunded.
 *   3. The reward coupon goes back to issued and its use count is lowered, but
 *      the customer stays on the coupon's list of people who have used it, so
 *      spending it again is refused with "usage limit reached" and the points
 *      are gone for good. The plugin says as much in a comment of its own.
 *
 * Correcting the plugin afterwards cannot work, since point 2 stops anything
 * later from running at all. The refund is therefore handled here first, on
 * woocommerce_order_status_refunded, which fires before the
 * woocommerce_order_status_<from>_to_refunded hooks the plugin listens on, and
 * the plugin's own handler is marked as already done. Should a later version
 * of RewardsWP put these right, delete this section: the plugin takes the work
 * back and there is nothing here to undo.
 */

/**
 * The RewardsWP reward a coupon pays out, if any.
 *
 * @param string $code Coupon code.
 *
 * @return object|null Row from the rewards table.
 */
function dorotape_reward_for_coupon( string $code ) {
	global $wpdb;

	$code = wc_format_coupon_code( $code );

	if ( '' === $code || ! dorotape_is_reward_coupon( $code ) ) {
		return null;
	}

	$meta    = $wpdb->prefix . 'rewardswp_rewardmeta';
	$rewards = $wpdb->prefix . 'rewardswp_rewards';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return $wpdb->get_row(
		$wpdb->prepare(
			"SELECT r.* FROM {$rewards} r INNER JOIN {$meta} m ON m.reward_id = r.id WHERE m.meta_key = 'coupon_code' AND m.meta_value = %s LIMIT 1",
			$code
		)
	);
}

/**
 * Take back the points an order earned, less anything already taken back.
 *
 * Every deduction RewardsWP writes carries the id of the entry it is deducting
 * from, so what is left to take back is the earning less the deductions
 * already made against it. Nothing is taken beyond what the customer holds,
 * which keeps the balance off negative numbers and keeps the ledger and the
 * balance saying the same thing; any shortfall is left as an order note.
 *
 * @param WC_Order $order Order being refunded.
 */
function dorotape_rewards_deduct_for_refund( WC_Order $order ): void {
	$order_id = $order->get_id();

	$earned = Awesomemotive\Rewardswp\Helpers\get_points_entries(
		array(
			'source_id' => $order_id,
			'type'      => 'earned',
			'status'    => 'approved',
		),
		9999,
		1
	);

	if ( empty( $earned ) ) {
		return;
	}

	$spent = Awesomemotive\Rewardswp\Helpers\get_points_entries(
		array(
			'source_id' => $order_id,
			'type'      => 'spent',
			'status'    => 'approved',
		),
		9999,
		1
	);

	$taken    = array();
	$unplaced = 0;

	foreach ( $spent as $entry ) {
		if ( ! in_array( $entry->source_type, array( 'refund', 'partial_refund' ), true ) ) {
			continue;
		}

		$against = (int) $entry->get_meta( 'refunded_point_id' );

		if ( $against ) {
			$taken[ $against ] = ( isset( $taken[ $against ] ) ? $taken[ $against ] : 0 ) + (int) $entry->points;
		} else {
			$unplaced += (int) $entry->points;
		}
	}

	foreach ( $earned as $point ) {
		$point_id = (int) $point->id;
		$already  = isset( $taken[ $point_id ] ) ? $taken[ $point_id ] : 0;

		// A deduction that names no entry still came off this order, so count it
		// against the earnings in turn.
		if ( $unplaced > 0 ) {
			$share     = max( 0, min( $unplaced, (int) $point->points - $already ) );
			$already  += $share;
			$unplaced -= $share;
		}

		$outstanding = (int) $point->points - $already;

		if ( $outstanding < 1 ) {
			continue;
		}

		$member  = Awesomemotive\Rewardswp\Helpers\get_member( (int) $point->member_id );
		$balance = $member ? (int) $member->points_balance : 0;
		$off     = min( $outstanding, $balance );

		if ( $off > 0 ) {
			$deduction = Awesomemotive\Rewardswp\Helpers\create_point_entry(
				array(
					'member_id'   => (int) $point->member_id,
					'points'      => $off,
					'type'        => 'spent',
					'source_type' => 'refund',
					'source_id'   => $order_id,
					'status'      => 'approved',
					'note_public' => sprintf(
						/* translators: %d: order number */
						__( 'Points deducted due to refund of order #%d', 'dorotape' ),
						$order_id
					),
				),
				false,
				false
			);

			if ( is_wp_error( $deduction ) || ! is_object( $deduction ) ) {
				continue;
			}

			$deduction->update_meta( 'integration', 'woocommerce' );
			$deduction->update_meta( 'refunded_point_id', $point_id );

			$member->deduct_points_balance( $off, true, false );

			$order->add_order_note(
				sprintf(
					/* translators: 1: number of points taken back, 2: the customer's balance afterwards */
					__( '%1$d reward point(s) taken back for the refund. Balance now %2$d.', 'dorotape' ),
					$off,
					$balance - $off
				)
			);
		}

		if ( $outstanding > $off ) {
			$order->add_order_note(
				sprintf(
					/* translators: %d: number of points */
					__( '%d reward point(s) could not be taken back: the customer had already spent them.', 'dorotape' ),
					$outstanding - $off
				)
			);
		}
	}
}

/**
 * Put a reward back to issued so the customer can spend it again.
 *
 * @param int $reward_id Row id in the rewards table.
 *
 * @return bool Whether the reward was changed.
 */
function dorotape_rewards_reissue_reward( int $reward_id ): bool {
	if ( ! function_exists( 'Awesomemotive\Rewardswp\Helpers\get_reward' ) ) {
		return false;
	}

	$reward = Awesomemotive\Rewardswp\Helpers\get_reward( $reward_id );

	if ( ! $reward || 'redeemed' !== $reward->status ) {
		return false;
	}

	$reward->status     = 'issued';
	$reward->applied_at = null;

	return (bool) $reward->update();
}

/**
 * Hand back any reward the customer spent on a refunded order.
 *
 * The reward goes back to issued and the coupon's use count comes down, as the
 * plugin does, and the customer's own entry on the coupon is removed as well,
 * which is the part the plugin leaves behind. Only the one entry for this
 * order's customer goes.
 *
 * @param int $order_id Order being refunded.
 */
function dorotape_rewards_release_reward_coupons( int $order_id ): void {
	global $wpdb;

	$order = wc_get_order( $order_id );

	if ( ! $order ) {
		return;
	}

	foreach ( $order->get_coupon_codes() as $code ) {
		$reward = dorotape_reward_for_coupon( $code );

		if ( ! $reward || 'redeemed' !== $reward->status ) {
			continue;
		}

		dorotape_rewards_reissue_reward( (int) $reward->id );

		$coupon_id = wc_get_coupon_id_by_code( $code );

		if ( ! $coupon_id ) {
			continue;
		}

		$coupon      = new WC_Coupon( $coupon_id );
		$usage_count = $coupon->get_usage_count();

		if ( $usage_count > 0 ) {
			$coupon->set_usage_count( $usage_count - 1 );
			$coupon->save();
		}

		// WooCommerce records the customer as a user id, or an email for a guest.
		$candidates = array_filter( array( (string) $order->get_user_id(), $order->get_billing_email() ) );

		foreach ( $candidates as $used_by ) {
			if ( '0' === $used_by || '' === $used_by ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$meta_id = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_used_by' AND meta_value = %s LIMIT 1",
					$coupon_id,
					$used_by
				)
			);

			if ( ! $meta_id ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $wpdb->postmeta, array( 'meta_id' => $meta_id ), array( '%d' ) );
			wp_cache_delete( $coupon_id, 'post_meta' );

			break;
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: coupon code */
				__( 'Reward %s released, so the customer can spend it again.', 'dorotape' ),
				wc_format_coupon_code( $code )
			)
		);
	}
}

/**
 * Handle the points side of a refund in place of RewardsWP.
 *
 * @param int $order_id Order that has just been refunded.
 */
function dorotape_rewards_handle_refund( $order_id ): void {
	if ( ! function_exists( 'Awesomemotive\Rewardswp\Helpers\get_points_entries' ) ) {
		return;
	}

	$order = wc_get_order( (int) $order_id );

	if ( ! $order || 'refunded' !== $order->get_status() ) {
		return;
	}

	// The plugin's own guard. Set below so its handler stands down, and read
	// here so that a version of RewardsWP that has got there first is left
	// alone.
	if ( $order->get_meta( '_rewardswp_refund_processed' ) ) {
		return;
	}

	dorotape_rewards_deduct_for_refund( $order );
	dorotape_rewards_release_reward_coupons( $order->get_id() );

	$order->update_meta_data( '_rewardswp_refund_processed', true );
	$order->update_meta_data( '_dorotape_refund_points_handled', 'yes' );
	$order->save();
}

/*
 * woocommerce_order_status_refunded fires before the
 * woocommerce_order_status_<from>_to_refunded hooks RewardsWP listens on, so
 * this runs first whichever status the order came from.
 */
add_action( 'woocommerce_order_status_refunded', 'dorotape_rewards_handle_refund', 5 );

/*
 * ─── Partial refunds ─────────────────────────────────────────────────────────
 *
 * RewardsWP (1.8.0) takes back a share of the order's points for each partial
 * refund: what was refunded over what the points were earned on. It counts
 * every refunded line, though the points were earned only on the reward
 * products and at double on the products with a multiplier. Tested on 1 Dec
 * 2026: refunding only goods that earn nothing took back all of an order's
 * points, and refunding half a double-points line took back two points of the
 * three it had earned.
 *
 * So partial refunds are handled here instead, by working out again what the
 * order earns from what is left of it, in the same way as the basket line:
 * each reward line less what has been refunded of it, times its multiplier,
 * one point per full step. What the customer still holds for the order above
 * that comes back off. Points still pending are set to the new figure, and
 * confirmed at it on Completed.
 */

/**
 * What an order earns once its refunds are taken off.
 *
 * @param WC_Order $order Order.
 * @return int|null Points, or null when the points programme is off.
 */
function dorotape_rewards_points_after_refunds( WC_Order $order ): ?int {
	if ( ! function_exists( 'Awesomemotive\Rewardswp\Helpers\get_option_value' )
		|| ! function_exists( 'Awesomemotive\Rewardswp\Helpers\calculate_purchase_points' ) ) {
		return null;
	}

	$earn     = Awesomemotive\Rewardswp\Helpers\get_option_value( Awesomemotive\Rewardswp\Settings\Options\Points\EarnActionsOption::class );
	$purchase = is_array( $earn ) ? ( $earn['purchase'] ?? array() ) : array();
	$rate     = (float) ( $purchase['points_per_dollar'] ?? 0 );
	$base     = (float) ( $purchase['base_amount'] ?? 1 );

	if ( empty( $purchase['enabled'] ) || $rate <= 0 || $base <= 0 ) {
		return null;
	}

	$kept = 0.0;

	foreach ( $order->get_items() as $item_id => $item ) {
		$product = $item->get_product();

		if ( ! dorotape_product_earns_points( $product ) ) {
			continue;
		}

		$left  = (float) $item->get_total() - (float) $order->get_total_refunded_for_item( $item_id );
		$kept += max( 0.0, $left ) * dorotape_reward_multiplier( $product );
	}

	return Awesomemotive\Rewardswp\Helpers\calculate_purchase_points( $kept, $base, $rate );
}

/**
 * The plugin's service for points entries.
 *
 * @return object|null Awesomemotive\Rewardswp\Services\PointsService.
 */
function dorotape_rewards_points_service() {
	try {
		return am_rewardswp()->get_container()->get( Awesomemotive\Rewardswp\Services\PointsService::class );
	} catch ( Throwable $e ) {
		return null;
	}
}

/**
 * Bring a pending entry down to what the order now earns.
 *
 * None at all, and the entry goes and the order is marked as earning nothing,
 * which is the plugin's own mark, so it does not make a new one on Completed.
 *
 * @param WC_Order $order  Order.
 * @param object   $point  The pending entry.
 * @param int      $points What the order now earns.
 */
function dorotape_rewards_set_pending( WC_Order $order, $point, int $points ): void {
	if ( $points >= (int) $point->points ) {
		return;
	}

	if ( $points < 1 ) {
		$point->delete();
		$order->update_meta_data( '_rewardswp_purchase_points_skipped', 1 );
		$order->save_meta_data();
		return;
	}

	$service = dorotape_rewards_points_service();
	if ( $service ) {
		$service->update_points_entry(
			array(
				'member_id'   => (int) $point->member_id,
				'source_type' => 'purchase',
				'source_id'   => $order->get_id(),
				'points'      => $points,
			),
			false,
			false
		);
	}
}

/**
 * The points side of a partial refund, in place of the plugin's.
 *
 * @param int $order_id  Order that was partly refunded.
 * @param int $refund_id The refund just made.
 */
function dorotape_rewards_handle_partial_refund( $order_id, $refund_id ): void {
	if ( ! function_exists( 'Awesomemotive\Rewardswp\Helpers\get_points_entries' ) ) {
		return;
	}

	$order  = wc_get_order( (int) $order_id );
	$refund = wc_get_order( (int) $refund_id );

	// A full refund is dorotape_rewards_handle_refund()'s.
	if ( ! $order instanceof WC_Order || ! $refund || 'refunded' === $order->get_status() ) {
		return;
	}

	if ( $refund->get_meta( '_rewardswp_partial_refund_processed' ) ) {
		return;
	}

	$should = dorotape_rewards_points_after_refunds( $order );

	if ( null !== $should ) {
		$entries = Awesomemotive\Rewardswp\Helpers\get_points_entries(
			array(
				'source_id'   => $order->get_id(),
				'source_type' => 'purchase',
				'type'        => 'earned',
			),
			99,
			1
		);

		foreach ( $entries as $point ) {
			if ( 'pending' === $point->status ) {
				dorotape_rewards_set_pending( $order, $point, $should );
			}
		}

		dorotape_rewards_take_back_to( $order, $should, (int) $refund_id );
	}

	// The plugin's own mark, so nothing of its handles this refund again.
	$refund->update_meta_data( '_rewardswp_partial_refund_processed', true );
	$refund->save();
}
add_action( 'woocommerce_order_refunded', 'dorotape_rewards_handle_partial_refund', 10, 2 );

/**
 * Take confirmed points back until the order holds no more than it earns.
 *
 * What the order holds is its confirmed earnings less what refunds have
 * already taken. Nothing is taken beyond the customer's balance, as with a
 * full refund; a shortfall is noted on the order. Each deduction names the
 * entry it comes off, which is what a full refund later counts.
 *
 * @param WC_Order $order     Order.
 * @param int      $should    What the order now earns.
 * @param int      $refund_id The refund behind it.
 */
function dorotape_rewards_take_back_to( WC_Order $order, int $should, int $refund_id ): void {
	$order_id = $order->get_id();
	$earned   = Awesomemotive\Rewardswp\Helpers\get_points_entries(
		array(
			'source_id'   => $order_id,
			'source_type' => 'purchase',
			'type'        => 'earned',
			'status'      => 'approved',
		),
		99,
		1
	);

	if ( empty( $earned ) ) {
		return;
	}

	$spent = Awesomemotive\Rewardswp\Helpers\get_points_entries(
		array(
			'source_id' => $order_id,
			'type'      => 'spent',
			'status'    => 'approved',
		),
		9999,
		1
	);

	$taken = array();
	foreach ( $spent as $entry ) {
		if ( in_array( $entry->source_type, array( 'refund', 'partial_refund' ), true ) ) {
			$against           = (int) $entry->get_meta( 'refunded_point_id' );
			$taken[ $against ] = ( $taken[ $against ] ?? 0 ) + (int) $entry->points;
		}
	}

	$held = 0;
	foreach ( $earned as $point ) {
		$held += (int) $point->points - ( $taken[ (int) $point->id ] ?? 0 );
	}
	// Deductions that name no entry still came off this order.
	$held -= $taken[0] ?? 0;

	$due = $held - $should;
	if ( $due < 1 ) {
		return;
	}

	$member = Awesomemotive\Rewardswp\Helpers\get_member( (int) $earned[0]->member_id );
	if ( ! $member ) {
		return;
	}

	$balance = (int) $member->points_balance;

	foreach ( $earned as $point ) {
		$left = min( $due, (int) $point->points - ( $taken[ (int) $point->id ] ?? 0 ) );
		$off  = max( 0, min( $left, $balance ) );

		if ( $off > 0 ) {
			$deduction = Awesomemotive\Rewardswp\Helpers\create_point_entry(
				array(
					'member_id'   => (int) $point->member_id,
					'points'      => $off,
					'type'        => 'spent',
					'source_type' => 'partial_refund',
					'source_id'   => $order_id,
					'status'      => 'approved',
					'note_public' => sprintf(
						/* translators: %d: order number */
						__( 'Points deducted due to partial refund of order #%d', 'dorotape' ),
						$order_id
					),
				),
				false,
				false
			);

			if ( is_object( $deduction ) && ! is_wp_error( $deduction ) ) {
				$deduction->update_meta( 'integration', 'woocommerce' );
				$deduction->update_meta( 'refunded_point_id', (int) $point->id );
				$deduction->update_meta( 'refund_id', $refund_id );
				$point->update_meta( 'refunded_points', ( $taken[ (int) $point->id ] ?? 0 ) + $off );
				$member->deduct_points_balance( $off, true, false );
				$balance -= $off;

				$order->add_order_note(
					sprintf(
						/* translators: 1: number of points taken back, 2: the customer's balance afterwards */
						__( '%1$d reward point(s) taken back for the partial refund. Balance now %2$d.', 'dorotape' ),
						$off,
						$balance
					)
				);
			} else {
				$off = 0;
			}
		}

		if ( $left > $off ) {
			$order->add_order_note(
				sprintf(
					/* translators: %d: number of points */
					__( '%d reward point(s) could not be taken back: the customer had already spent them.', 'dorotape' ),
					$left - $off
				)
			);
		}

		$due -= $left;
		if ( $due < 1 ) {
			break;
		}
	}
}

/**
 * Confirm a partly refunded order's points at what it now earns.
 *
 * On Completed the plugin works its own refund share out again, wrongly, so
 * a pending entry on an order with refunds is confirmed here first, just
 * before it (priority 10). It then finds nothing pending and an entry already
 * there, and leaves it.
 *
 * @param int $order_id Order.
 */
function dorotape_rewards_confirm_after_refunds( $order_id ): void {
	if ( ! function_exists( 'Awesomemotive\Rewardswp\Helpers\get_points_entries' ) ) {
		return;
	}

	$order = wc_get_order( (int) $order_id );
	if ( ! $order instanceof WC_Order || ! $order->get_refunds() ) {
		return;
	}

	$pending = Awesomemotive\Rewardswp\Helpers\get_points_entries(
		array(
			'source_id'   => $order->get_id(),
			'source_type' => 'purchase',
			'type'        => 'earned',
			'status'      => 'pending',
		),
		1,
		1
	);
	$should  = dorotape_rewards_points_after_refunds( $order );
	$service = dorotape_rewards_points_service();

	if ( empty( $pending ) || null === $should || ! $service ) {
		return;
	}

	$point = $pending[0];

	if ( $should < 1 ) {
		dorotape_rewards_set_pending( $order, $point, 0 );
		return;
	}

	$service->update_points_entry(
		array(
			'member_id'   => (int) $point->member_id,
			'source_type' => 'purchase',
			'source_id'   => $order->get_id(),
			'points'      => $should,
			'status'      => 'approved',
			'note_public' => sprintf(
				/* translators: %d: order ID */
				__( 'Points earned for order #%d', 'dorotape' ),
				$order->get_id()
			),
		)
	);
}
add_action( 'woocommerce_order_status_completed', 'dorotape_rewards_confirm_after_refunds', 9 );

/*
 * Take the plugin's partial refund handler off, after it has hooked in.
 */
add_action( 'wp_loaded', function (): void {
	foreach ( $GLOBALS['wp_filter']['woocommerce_order_refunded']->callbacks ?? array() as $priority => $callbacks ) {
		foreach ( $callbacks as $registered ) {
			$callback = $registered['function'];

			if ( is_array( $callback ) && is_object( $callback[0] ) && 'action_handle_partial_refund' === $callback[1] ) {
				remove_action( 'woocommerce_order_refunded', $callback, $priority );
			}
		}
	}
} );

/*
 * ---------------------------------------------------------------------------
 * The rewards panel, loaded after the page instead of inside it.
 *
 * RewardsWP prints its whole panel into wp_footer on every page, twice over
 * (a mobile and a desktop copy inside Alpine x-if templates), which is about
 * 500KB of HTML and 300 <template> elements the browser has to parse before
 * the page finishes, for a launcher most visitors never open. It also carries
 * the member's details, so a page cache cannot keep the page.
 *
 * Here the plugin's footer output is swapped for an empty slot, and once the
 * page has loaded the same output is fetched from ?dt-rewards-panel=1 and put
 * in the slot. The panel's custom element clones its template when it is
 * connected and starts Alpine on its own shadow root, so arriving late is
 * something it already handles. Nothing of the plugin is copied: the endpoint
 * calls the plugin's own render method, so plugin updates carry through. If
 * the plugin renames that method the lookup finds nothing and the plugin's
 * footer output is left exactly as it was.
 * ---------------------------------------------------------------------------
 */

/**
 * The RewardsWP callback that prints the panel on wp_footer, if it is hooked.
 *
 * The plugin only hooks it on template_redirect, and only when its own
 * visibility filter says the widget shows on this page, so finding it is also
 * the answer to "does this page have the panel".
 *
 * @return array{0:object,1:string}|null
 */
function dorotape_rewards_panel_callback(): ?array {
	global $wp_filter;

	if ( empty( $wp_filter['wp_footer'] ) ) {
		return null;
	}

	foreach ( $wp_filter['wp_footer']->callbacks as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$fn = $callback['function'];
			if ( is_array( $fn ) && is_object( $fn[0] ) && 'render_template' === $fn[1]
				&& str_ends_with( get_class( $fn[0] ), '\\AdvocateController' ) ) {
				return $fn;
			}
		}
	}

	return null;
}

/**
 * Serve the panel on its own, or swap it out of the page for the loader.
 *
 * Priority 20 runs after RewardsWP's own template_redirect hook (10) has
 * decided whether to add the panel.
 */
function dorotape_rewards_defer_panel(): void {
	$callback = dorotape_rewards_panel_callback();

	if ( ! $callback ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only fragment.
	if ( isset( $_GET['dt-rewards-panel'] ) ) {
		// Per-member content: never let a page cache keep it.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
		header( 'X-Robots-Tag: noindex, nofollow' );

		/*
		 * RewardsWP flags a member it has just created (at registration or a
		 * first order) to see a welcome screen, and while that flag is set the
		 * panel opens over the page on every load until it is closed. In QA it
		 * covered pages and swallowed an Add to cart click. The flag is cleared
		 * before the panel renders, so the panel stays shut until the visitor
		 * opens it. The loader also removes the plugin's matching localStorage
		 * key, which would open it once more on the next page.
		 */
		if ( function_exists( 'Awesomemotive\Rewardswp\Helpers\get_current_member' ) ) {
			$member = Awesomemotive\Rewardswp\Helpers\get_current_member();
			if ( $member && $member->get_meta( 'show_welcome_flow' ) ) {
				$member->delete_meta( 'show_welcome_flow' );
			}
		}

		call_user_func( $callback );
		exit;
	}

	$priority = has_action( 'wp_footer', $callback );
	remove_action( 'wp_footer', $callback, $priority );
	add_action( 'wp_footer', 'dorotape_rewards_panel_loader', $priority );
	add_filter( 'script_loader_tag', 'dorotape_rewards_hold_main_script', 10, 2 );
}
add_action( 'template_redirect', 'dorotape_rewards_defer_panel', 20 );

/**
 * Hold RewardsWP's main script back until the panel is fetched.
 *
 * The script only drives the panel (the product page's points line is the
 * theme's own markup), but it started its whole framework on every page
 * load, and that was the longest task on the homepage on a slow phone
 * (Lighthouse, 30 Nov 2026: about 400ms of blocking). The tag is printed
 * without its src, and the loader below starts it together with the panel.
 * The plugin's inline scripts before it (settings, referral and member
 * tokens) still run as printed.
 *
 * @param string $tag    The script markup, with any inline scripts around it.
 * @param string $handle Script handle.
 * @return string
 */
function dorotape_rewards_hold_main_script( $tag, $handle ) {
	if ( 'rewardswp-main' !== $handle ) {
		return $tag;
	}

	$tags = new WP_HTML_Tag_Processor( $tag );
	while ( $tags->next_tag( 'script' ) ) {
		$src = $tags->get_attribute( 'src' );
		if ( 'rewardswp-main-js' === $tags->get_attribute( 'id' ) && is_string( $src ) && '' !== $src ) {
			$tags->remove_attribute( 'src' );
			$tags->set_attribute( 'data-dt-src', $src );
			$tags->set_attribute( 'type', 'text/plain' );
			return $tags->get_updated_html();
		}
	}

	return $tag;
}

/**
 * The empty slot and the script that fills it once the visitor interacts.
 */
function dorotape_rewards_panel_loader(): void {
	$url = add_query_arg( 'dt-rewards-panel', '1', home_url( '/' ) );
	?>
	<div id="dt-rewards-slot" hidden></div>
	<script>
	(function () {
		var url = <?php echo wp_json_encode( esc_url_raw( $url ) ); ?>;
		/*
		 * Has the visitor clicked, tapped or typed yet, and did they arrive
		 * on a link meant to open the panel (?rewardswp=... or #rewardswp-...)?
		 * Read before anything can change the address. See guard() below.
		 */
		var acted = false;
		var deepLink = false;
		try {
			var arrival = performance.getEntriesByType('navigation')[0];
			deepLink = (!arrival || 'navigate' === arrival.type)
				&& (/[?&]rewardswp=/.test(location.search) || 0 === location.hash.indexOf('#rewardswp-'));
		} catch (e) {}
		['pointerdown', 'touchstart', 'keydown'].forEach(function (type) {
			window.addEventListener(type, function (e) { if (e.isTrusted) acted = true; }, { capture: true, passive: true });
		});
		// A button meant to open the panel (My Account's "Spend points" and
		// "Ways to earn") is asking for it, even when that tap is the one
		// that starts loading the panel (fill() below).
		document.addEventListener('click', function (e) {
			var link = e.isTrusted && e.target.closest ? e.target.closest('a[href*="#rewardswp-"]') : null;
			if (link) acted = true;
		}, true);
		var started = false;
		function fill() {
			if (started) return;
			started = true;
			// A tap or key press that started the loading was not aimed at
			// the panel, which did not exist yet, so it does not count as
			// the visitor asking for it (guard() below).
			acted = false;
			// The plugin's own script, held back by
			// dorotape_rewards_hold_main_script(). Fetched alongside the
			// panel; its custom element picks the panel up whichever arrives
			// first.
			var held = document.getElementById('rewardswp-main-js');
			if (held && held.getAttribute('data-dt-src')) {
				var run = document.createElement('script');
				run.src = held.getAttribute('data-dt-src');
				run.async = true;
				document.body.appendChild(run);
			}
			fetch(url, { credentials: 'same-origin' })
				.then(function (r) { return r.ok ? r.text() : ''; })
				.then(function (html) {
					var slot = document.getElementById('dt-rewards-slot');
					if (!html || !slot) return;
					try {
						Object.keys(localStorage).forEach(function (k) {
							if (0 === k.indexOf('rewardswp_just_joined_')) localStorage.removeItem(k);
						});
					} catch (e) {}
					/*
					 * The panel opens itself whenever the address ends in a
					 * #rewardswp-... hash, and buttons like "Ways to earn"
					 * leave that hash in the browser history. In QA, logging
					 * out and pressing Back reopened the panel over the
					 * signed-out My Account page. A hash now only opens the
					 * panel on a fresh visit to a link, never on Back, Forward
					 * or a reload.
					 */
					try {
						var nav = performance.getEntriesByType('navigation')[0];
						if (nav && 'navigate' !== nav.type && 0 === location.hash.indexOf('#rewardswp-')) {
							history.replaceState(history.state, '', location.pathname + location.search);
						}
					} catch (e) {}
					var t = document.createElement('template');
					t.innerHTML = html;
					guard();
					slot.replaceWith(t.content);
					// Only when the plugin is set to its default of icon and
					// text. An editor who picked icon only or text only keeps it.
					if (/launcherDisplayMode:\s*'icon_with_text'/.test(html)) collapse();
				})
				.catch(function () {});
		}
		/*
		 * The panel only opens when the visitor asks for it. In QA on dev
		 * (13 Nov) it opened by itself over the signed-out My Account page
		 * after every log out, covering the Register button, in a way we
		 * could not reproduce here. RewardsWP has several ways of opening
		 * itself on page load (welcome screens, hashes, query strings), so
		 * rather than chase each one: if the panel opens before the visitor
		 * has clicked, tapped or typed anything on this page, it is closed
		 * again straight away. A link meant to open it, such as
		 * /shop/#rewardswp-home in an email, still does.
		 */
		function guard() {
			if (deepLink || acted || !window.MutationObserver) return;
			var watch = new MutationObserver(function () {
				if (acted) {
					watch.disconnect();
					return;
				}
				if (!document.body.classList.contains('rwp-panel-open')) return;
				var host = document.querySelector('rewards-panel');
				var root = host && (host.shadowRoot || host);
				var close = root && root.querySelector('button[x-on\\:click="open = false"]');
				if (close) close.click();
			});
			watch.observe(document.body, { attributes: true, attributeFilter: ['class'] });
		}
		/*
		 * The launcher is fixed over the bottom right corner at every width,
		 * and with its label it is 130px wide, which covered the end of
		 * whatever the page had there: order buttons, address cards, form
		 * fields. Once the visitor scrolls it drops to the round icon, 48px,
		 * and the label comes back at the top of the page. The plugin's own
		 * update-launcher-display event does the switch, and the button's
		 * aria-label already reads "Open rewards" with the balance, so the
		 * icon on its own still says what it is. That event also closes the
		 * panel, so nothing is sent while the panel is open.
		 */
		function collapse() {
			var mode = 'both';
			var queued = false;
			function button() {
				var host = document.querySelector('rewards-panel');
				var root = host && (host.shadowRoot || host);
				return root ? root.querySelector('.rwp-launcher') : null;
			}
			function sync() {
				queued = false;
				var want = window.scrollY > 120 ? 'icon' : 'both';
				var b = button();
				if (want === mode || !b || 'true' === b.getAttribute('aria-expanded')) return;
				mode = want;
				window.dispatchEvent(new CustomEvent('update-launcher-display', { detail: want }));
			}
			window.addEventListener('scroll', function () {
				if (!queued) {
					queued = true;
					requestAnimationFrame(sync);
				}
			}, { passive: true });
			// A page opened part way down, from the back button or an anchor,
			// starts compact once the panel has had a moment to start.
			setTimeout(sync, 600);
		}
		/*
		 * The panel and its script load on the visitor's first scroll, tap,
		 * key press or mouse move, not on page load. Everyone who reaches
		 * for the launcher has done one of those first, and a visitor who
		 * has not touched the page yet is not held up by a framework they
		 * cannot see working (Lighthouse, 30 Nov 2026). A link meant to
		 * open the panel loads it straight away.
		 */
		var triggers = ['scroll', 'wheel', 'pointerdown', 'pointermove', 'touchstart', 'keydown'];
		function onFirst(e) {
			if (e && false === e.isTrusted) return;
			triggers.forEach(function (type) {
				window.removeEventListener(type, onFirst, { capture: true, passive: true });
			});
			fill();
		}
		if (deepLink) {
			if (document.readyState === 'complete') fill();
			else window.addEventListener('load', fill);
		} else {
			triggers.forEach(function (type) {
				window.addEventListener(type, onFirst, { capture: true, passive: true });
			});
		}
	})();
	</script>
	<?php
}

/**
 * Points count when the order is dispatched, not when it is paid.
 *
 * The plugin confirms an order's points at the first paid status, so a card
 * order had its point, and could spend it, before anything had left the
 * building. An order that was then cancelled or changed had to have the point
 * taken back. Its callback is taken off the two "paid" hooks and left on
 * Completed, which is the status an order gets when it is dispatched. Until
 * then the entry the plugin made when the order was placed stays pending, and
 * the plugin's own order confirmation already words that case as points to
 * come.
 *
 * If a future version renames the method, nothing here matches and the plugin
 * goes back to confirming on payment.
 */
add_action( 'wp_loaded', function (): void {
	foreach ( array( 'woocommerce_order_status_processing', 'woocommerce_payment_complete' ) as $hook ) {
		if ( empty( $GLOBALS['wp_filter'][ $hook ] ) ) {
			continue;
		}

		foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $registered ) {
				$callback = $registered['function'];

				if ( is_array( $callback ) && is_object( $callback[0] ) && 'action_maybe_award_purchase_points' === $callback[1] ) {
					remove_action( $hook, $callback, $priority );
				}
			}
		}
	}
} );

/**
 * A first order waits for dispatch too.
 *
 * Someone who is not a member yet gets no pending entry when they order. The
 * plugin makes them a member when the order is paid (Processing), and in the
 * same step gives them the order's points, approved there and then, with the
 * "you earned points" email. That went round the rule above for every new
 * customer and every first-time guest.
 *
 * So, just before the plugin does it, this makes them a member the way the
 * plugin would and has the plugin log the order's points as pending, as it
 * does for an existing member. The plugin then finds a member already there
 * and awards nothing, and the points are approved on Completed like any other
 * order's.
 *
 * Cash on delivery is left alone: the plugin already waits on those.
 *
 * @param int $order_id Order ID.
 */
function dorotape_rewards_enrol_first_order_pending( $order_id ): void {
	if ( ! function_exists( 'Awesomemotive\Rewardswp\Helpers\get_member_by' )
		|| ! function_exists( 'Awesomemotive\Rewardswp\Helpers\create_member' )
		|| ! function_exists( 'am_rewardswp' ) ) {
		return;
	}

	$order = wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order || 'cod' === strtolower( (string) $order->get_payment_method() ) ) {
		return;
	}

	$email = (string) $order->get_billing_email();
	if ( '' === $email || Awesomemotive\Rewardswp\Helpers\get_member_by( 'email', $email ) ) {
		return; // Already a member: their pending entry was made when they ordered.
	}

	// The plugin's own switch for making buyers members.
	if ( ! apply_filters( 'rewardswp_auto_convert_to_member_on_purchase', true, $order_id ) ) {
		return;
	}

	$user_id = (int) $order->get_user_id();
	if ( ! $user_id && ! Awesomemotive\Rewardswp\Helpers\is_guest_participation_enabled() ) {
		return;
	}

	// The plugin's object that logs an order's pending points.
	$integration = null;
	foreach ( $GLOBALS['wp_filter']['woocommerce_new_order']->callbacks ?? array() as $callbacks ) {
		foreach ( $callbacks as $registered ) {
			$callback = $registered['function'];
			if ( is_array( $callback ) && is_object( $callback[0] ) && 'action_create_pending_purchase_points' === $callback[1] ) {
				$integration = $callback[0];
				break 2;
			}
		}
	}
	if ( ! $integration ) {
		return; // Unknown plugin version: leave it to the plugin.
	}

	$member = Awesomemotive\Rewardswp\Helpers\create_member(
		array(
			'email'      => $email,
			'first_name' => (string) $order->get_billing_first_name(),
			'last_name'  => (string) $order->get_billing_last_name(),
			'user_id'    => $user_id,
		)
	);
	if ( ! $member instanceof Awesomemotive\Rewardswp\Models\Member ) {
		return;
	}

	// As the plugin does for a new member: its welcome on first panel load,
	// and a guest's token so the panel knows them on this browser.
	$member->update_meta( 'show_welcome_flow', '1' );
	if ( ! empty( $member->token ) ) {
		try {
			am_rewardswp()->get_container()->get( Awesomemotive\Rewardswp\Services\GuestMemberService::class )->set_cookie( (string) $member->token );
		} catch ( Throwable $e ) {
			// No cookie: they can still find their points by signing in.
		}
	}

	$integration->action_create_pending_purchase_points( $order );
}
add_action( 'woocommerce_order_status_processing', 'dorotape_rewards_enrol_first_order_pending', 11 );

/**
 * The Rewards tab's "Make a purchase" line.
 *
 * RewardsWP writes "1 point for every £100 spent", which reads as if every
 * purchase earns, but only reward products do (see dorotape_reward_multiplier).
 * Swap the plugin's template for the ACF line on the shop text page, turning
 * {points} and {amount} back into the plugin's own placeholders so the
 * numbers still come from the RewardsWP settings. Front end only: the admin
 * screen describing the rule keeps the plugin's wording.
 */
add_filter(
	'gettext_rewardswp',
	function ( $translation, $text ) {
		if ( '%1$s %2$s for every %3$s spent' !== $text || is_admin() && ! wp_doing_ajax() ) {
			return $translation;
		}

		$line = dorotape_woo_pages_field( 'woo_reward_points_widget', __( '{points} for every {amount} spent on reward products', 'dorotape' ) );

		return str_replace( array( '{points}', '{amount}' ), array( '%1$s %2$s', '%3$s' ), str_replace( '%', '%%', $line ) );
	},
	10,
	2
);
