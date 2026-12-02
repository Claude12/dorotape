<?php
/**
 * Delivery options, edited in the CMS (Theme Settings > Delivery)
 *
 * Delivery prices, names and free delivery amounts change whenever the courier
 * or the business changes them, so they are edited here, not in code. The rules
 * that WooCommerce cannot express stay in inc/shipping.php: the two tariffs, the
 * subtotal bands, free samples, and the quote-only areas. This file turns the
 * page into the same tariff array those rules have always read, so the shipping
 * method, the free delivery bar and the quote checks need no changes.
 *
 * How the values travel:
 *  - The fields are acf-json/group_dorotape_delivery.json and the page is
 *    registered below, so both go out with every theme deploy.
 *  - The values are ACF options in the database. They move with the database
 *    (tools/push-to-dev.sh copies them to dev), and a theme deploy never
 *    overwrites them, so a price changed on the live site stays changed.
 *  - Until the page has been saved, checkout uses the defaults in
 *    dorotape_shipping_tariff_defaults(), and the first admin visit copies
 *    those defaults into the page. A fresh database can never leave checkout
 *    with no delivery options.
 *
 * Every save is checked (each area keeps at least one option) and logged with
 * who changed what, shown on the page, because these changes are not in git.
 *
 * @package dorotape
 */

defined( 'ABSPATH' ) || exit;

/** Options page slug; the field group's location rule matches it. */
const DOROTAPE_DELIVERY_SLUG = 'dorotape-delivery';

/** ACF post id the values are stored under. */
const DOROTAPE_DELIVERY_ID = 'dorotape_delivery';

/** Set once the defaults have been copied into the page. */
const DOROTAPE_DELIVERY_SEEDED = 'dorotape_delivery_seeded';

/** Last changes made on the page, newest first. */
const DOROTAPE_DELIVERY_LOG = 'dorotape_delivery_log';

/**
 * The areas on the page: field name => tariff, tariff zone, has a free sample amount.
 *
 * The postage tariff's offshore zones are not here on purpose: the old site
 * grouped them with Europe, so they show the Europe message.
 *
 * @return array<string, array{0: string, 1: string, 2: bool}>
 */
function dorotape_delivery_areas(): array {
	return array(
		'delivery_main_mainland'    => array( 'main', 'mainland', true ),
		'delivery_main_highlands'   => array( 'main', 'highlands', true ),
		'delivery_main_ni'          => array( 'main', 'ni', false ),
		'delivery_main_iom'         => array( 'main', 'iom', false ),
		'delivery_main_channel'     => array( 'main', 'channel', false ),
		'delivery_postage_mainland' => array( 'postage', 'mainland', false ),
	);
}

// ─── The page ─────────────────────────────────────────────────────────────────

add_action(
	'acf/init',
	function (): void {
		if ( ! function_exists( 'acf_add_options_sub_page' ) ) {
			return;
		}

		acf_add_options_sub_page(
			array(
				'page_title'      => __( 'Delivery options', 'dorotape' ),
				'menu_title'      => __( 'Delivery', 'dorotape' ),
				'menu_slug'       => DOROTAPE_DELIVERY_SLUG,
				'parent_slug'     => 'theme-settings',
				'post_id'         => DOROTAPE_DELIVERY_ID,
				// Prices: shop managers and admins, not every editor.
				'capability'      => 'manage_woocommerce',
				'autoload'        => true,
				'update_button'   => __( 'Save delivery options', 'dorotape' ),
				'updated_message' => __( 'Delivery options saved. The basket and checkout use them straight away.', 'dorotape' ),
			)
		);
	}
);

/**
 * The option code is how a customer's chosen option is remembered between page
 * loads. It is kept on each row so renaming or reordering an option does not
 * swap a customer's choice, and hidden because nobody needs to edit it.
 */
add_filter(
	'acf/prepare_field/name=code',
	function ( $field ) {
		if ( is_array( $field ) && 0 === strpos( (string) $field['key'], 'field_dtdel_' ) ) {
			$field['wrapper']['class'] = trim( ( $field['wrapper']['class'] ?? '' ) . ' acf-hidden' );
		}
		return $field;
	}
);

add_filter(
	'acf/update_value/name=code',
	function ( $value, $post_id, $field ) {
		if ( 0 !== strpos( (string) $field['key'], 'field_dtdel_' ) ) {
			return $value;
		}
		$value = sanitize_key( (string) $value );
		return '' !== $value ? $value : 'opt' . substr( md5( uniqid( '', true ) ), 0, 6 );
	},
	10,
	3
);

// ─── Reading the page into the tariff ─────────────────────────────────────────

/**
 * Every rate the site offers, by tariff, by zone, by subtotal band.
 *
 * The defaults from inc/shipping.php, with each area replaced by what was saved
 * on the Delivery page. An area that has never been saved keeps its default.
 *
 * @return array<string, array<string, array<int, array{max: float|null, rates: array<string, array{label: string, cost: float}>}>>>
 */
function dorotape_shipping_tariff(): array {
	static $tariff = null;

	if ( null === $tariff ) {
		$tariff = dorotape_delivery_build_tariff();
	}

	return $tariff;
}

/**
 * Build the tariff from the defaults and the Delivery page, without caching.
 */
function dorotape_delivery_build_tariff(): array {
	$tariff = dorotape_shipping_tariff_defaults();

	if ( ! function_exists( 'get_field' ) ) {
		return $tariff;
	}

	// Wording for the free sample and quote-only options.
	$labels = array(
		'sample' => trim( (string) get_field( 'delivery_sample_label', DOROTAPE_DELIVERY_ID ) ),
		'eu'     => trim( (string) get_field( 'delivery_quote_eu', DOROTAPE_DELIVERY_ID ) ),
		'world'  => trim( (string) get_field( 'delivery_quote_world', DOROTAPE_DELIVERY_ID ) ),
	);

	foreach ( $tariff as $which => $zones ) {
		foreach ( $zones as $zone => $bands ) {
			foreach ( $bands as $b => $band ) {
				if ( '' !== $labels['sample'] && isset( $band['rates']['sample'] ) ) {
					$tariff[ $which ][ $zone ][ $b ]['rates']['sample']['label'] = $labels['sample'];
				}
				$quote = 'world' === $zone ? $labels['world'] : $labels['eu'];
				if ( '' !== $quote && isset( $band['rates']['quote'] ) ) {
					$tariff[ $which ][ $zone ][ $b ]['rates']['quote']['label'] = $quote;
				}
			}
		}
	}

	$sample_rates = array(
		'sample' => array(
			'label' => '' !== $labels['sample'] ? $labels['sample'] : __( 'Free sample delivery', 'dorotape' ),
			'cost'  => 0.0,
		),
	);

	foreach ( dorotape_delivery_areas() as $name => list( $which, $zone, $has_sample ) ) {
		$bands = dorotape_delivery_bands( get_field( $name, DOROTAPE_DELIVERY_ID ), $has_sample, $sample_rates );

		if ( $bands ) {
			$tariff[ $which ][ $zone ] = $bands;
		}
	}

	return $tariff;
}

/**
 * One area of the page as tariff bands.
 *
 * @param mixed $area         The group field's value.
 * @param bool  $has_sample   Whether this area has a free sample amount.
 * @param array $sample_rates The free sample rate.
 * @return array Empty when the area has nothing usable, so the default stays.
 */
function dorotape_delivery_bands( $area, bool $has_sample, array $sample_rates ): array {
	if ( ! is_array( $area ) || empty( $area['options'] ) || ! is_array( $area['options'] ) ) {
		return array();
	}

	$free_from = dorotape_delivery_amount( $area['free_from'] ?? '' );
	$below     = array();
	$above     = array();

	foreach ( array_values( $area['options'] ) as $i => $row ) {
		$label = trim( (string) ( $row['label'] ?? '' ) );

		if ( empty( $row['enabled'] ) || '' === $label ) {
			continue;
		}

		$key = sanitize_key( (string) ( $row['code'] ?? '' ) );
		if ( '' === $key || in_array( $key, array( 'sample', 'quote' ), true ) ) {
			// sample and quote mean something to the free delivery bar and
			// to payment; an ordinary option must never be read as one.
			$key = 'opt' . ( $i + 1 ) . $key;
		}

		$below[ $key ] = array(
			'label' => $label,
			'cost'  => (float) dorotape_delivery_amount( $row['price'] ?? '' ),
		);

		$label_free = trim( (string) ( $row['label_free'] ?? '' ) );
		if ( null !== $free_from && '' !== $label_free ) {
			$above[ $key ] = array(
				'label' => $label_free,
				'cost'  => (float) dorotape_delivery_amount( $row['price_free'] ?? '' ),
			);
		}
	}

	if ( ! $below ) {
		return array();
	}

	$bands  = array();
	$sample = $has_sample ? dorotape_delivery_amount( $area['sample_under'] ?? '' ) : null;

	if ( null !== $sample && $sample > 0 ) {
		$bands[] = array( 'max' => $sample, 'rates' => $sample_rates );
	}

	if ( null !== $free_from && $above ) {
		$bands[] = array( 'max' => $free_from, 'rates' => $below );
		$bands[] = array( 'max' => null, 'rates' => $above );
	} else {
		$bands[] = array( 'max' => null, 'rates' => $below );
	}

	return $bands;
}

/**
 * A money field as a non-negative float, or null when it is empty.
 *
 * @param mixed $value
 */
function dorotape_delivery_amount( $value ): ?float {
	if ( null === $value || '' === trim( (string) $value ) || ! is_numeric( $value ) ) {
		return null;
	}
	return max( 0.0, round( (float) $value, 2 ) );
}

// ─── First run: copy the defaults into the page ───────────────────────────────

/**
 * Fill the page from the defaults, once, so it opens showing today's prices.
 *
 * Only areas that are empty are filled, so this can never overwrite a change.
 * The flag travels with the database, so it runs once per site.
 */
function dorotape_delivery_seed(): void {
	if ( get_option( DOROTAPE_DELIVERY_SEEDED ) || ! function_exists( 'update_field' ) ) {
		return;
	}

	$defaults = dorotape_shipping_tariff_defaults();

	foreach ( dorotape_delivery_areas() as $name => list( $which, $zone, $has_sample ) ) {
		$saved = get_field( $name, DOROTAPE_DELIVERY_ID );
		if ( is_array( $saved ) && ! empty( $saved['options'] ) ) {
			continue;
		}

		$bands  = $defaults[ $which ][ $zone ];
		$sample = '';

		if ( isset( $bands[0]['rates']['sample'] ) ) {
			$sample = $bands[0]['max'];
			array_shift( $bands );
		}

		$below     = $bands[0]['rates'];
		$above     = isset( $bands[1] ) ? $bands[1]['rates'] : array();
		$free_from = isset( $bands[1] ) ? $bands[0]['max'] : '';
		$rows      = array();

		foreach ( $below as $key => $rate ) {
			$rows[] = array(
				'code'       => $key,
				'enabled'    => 1,
				'label'      => $rate['label'],
				'price'      => number_format( (float) $rate['cost'], 2, '.', '' ),
				'label_free' => $above[ $key ]['label'] ?? '',
				'price_free' => isset( $above[ $key ] ) ? number_format( (float) $above[ $key ]['cost'], 2, '.', '' ) : '',
			);
		}

		$value = array(
			'free_from' => $free_from,
			'options'   => $rows,
		);
		if ( $has_sample ) {
			$value['sample_under'] = $sample;
		}

		update_field( 'field_dtdel_' . substr( $name, strlen( 'delivery_' ) ), $value, DOROTAPE_DELIVERY_ID );
	}

	$texts = array(
		'field_dtdel_quote_eu'     => $defaults['main']['eu'][0]['rates']['quote']['label'],
		'field_dtdel_quote_world'  => $defaults['main']['world'][0]['rates']['quote']['label'],
		'field_dtdel_sample_label' => $defaults['main']['mainland'][0]['rates']['sample']['label'],
	);
	foreach ( $texts as $key => $text ) {
		if ( '' === trim( (string) get_field( $key, DOROTAPE_DELIVERY_ID ) ) ) {
			update_field( $key, $text, DOROTAPE_DELIVERY_ID );
		}
	}

	update_option( DOROTAPE_DELIVERY_SEEDED, gmdate( 'c' ), false );
}
add_action( 'admin_init', 'dorotape_delivery_seed' );

// ─── Checks on save ───────────────────────────────────────────────────────────

/**
 * Refuse a save that would leave an area with no way to check out.
 */
add_action(
	'acf/validate_save_post',
	function (): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- ACF has checked the nonce.
		$posted = isset( $_POST['acf'] ) && is_array( $_POST['acf'] ) ? wp_unslash( $_POST['acf'] ) : array();

		if ( ! isset( $posted['field_dtdel_quote_eu'] ) ) {
			return; // Not the Delivery page.
		}

		$names = array(
			'main_mainland'    => __( 'UK mainland', 'dorotape' ),
			'main_highlands'   => __( 'Highlands and Islands', 'dorotape' ),
			'main_ni'          => __( 'Northern Ireland', 'dorotape' ),
			'main_iom'         => __( 'Isle of Man', 'dorotape' ),
			'main_channel'     => __( 'Channel Islands', 'dorotape' ),
			'postage_mainland' => __( 'Small items', 'dorotape' ),
		);

		foreach ( $names as $area => $title ) {
			$p     = 'field_dtdel_' . $area;
			$group = $posted[ $p ] ?? array();
			$rows  = is_array( $group[ $p . '_options' ] ?? null ) ? $group[ $p . '_options' ] : array();

			$free_from = dorotape_delivery_amount( $group[ $p . '_free' ] ?? '' );
			$sample    = dorotape_delivery_amount( $group[ $p . '_sample' ] ?? '' );
			$on        = 0;
			$on_free   = 0;

			foreach ( $rows as $id => $row ) {
				if ( 'acfcloneindex' === $id || ! is_array( $row ) ) {
					continue;
				}
				if ( empty( $row[ $p . '_on' ] ) || '' === trim( (string) ( $row[ $p . '_label' ] ?? '' ) ) ) {
					continue;
				}
				++$on;
				if ( '' !== trim( (string) ( $row[ $p . '_label_free' ] ?? '' ) ) ) {
					++$on_free;
				}
			}

			if ( 0 === $on ) {
				/* translators: %s: delivery area */
				acf_add_validation_error( '', sprintf( __( '%s: keep at least one delivery option switched on and named, or customers there cannot check out.', 'dorotape' ), $title ) );
			} elseif ( null !== $free_from && 0 === $on_free ) {
				/* translators: %s: delivery area */
				acf_add_validation_error( '', sprintf( __( '%s: give at least one switched-on option a name once free delivery applies, or empty the Free delivery from amount.', 'dorotape' ), $title ) );
			}

			if ( null !== $sample && null !== $free_from && $sample >= $free_from ) {
				/* translators: %s: delivery area */
				acf_add_validation_error( '', sprintf( __( '%s: the free sample amount must be lower than the free delivery amount.', 'dorotape' ), $title ) );
			}
		}
	}
);

// ─── Change log ───────────────────────────────────────────────────────────────

/**
 * The tariff as readable lines, for comparing before and after a save.
 *
 * @return string[]
 */
function dorotape_delivery_lines( array $tariff ): array {
	$areas = array(
		'main'    => array(
			'mainland'  => __( 'UK mainland', 'dorotape' ),
			'highlands' => __( 'Highlands and Islands', 'dorotape' ),
			'ni'        => __( 'Northern Ireland', 'dorotape' ),
			'iom'       => __( 'Isle of Man', 'dorotape' ),
			'channel'   => __( 'Channel Islands', 'dorotape' ),
			'eu'        => __( 'Europe', 'dorotape' ),
			'world'     => __( 'Rest of the world', 'dorotape' ),
		),
		'postage' => array( 'mainland' => __( 'Small items', 'dorotape' ) ),
	);
	$lines = array();

	foreach ( $areas as $which => $zones ) {
		foreach ( $zones as $zone => $title ) {
			$from = 0.0;
			foreach ( $tariff[ $which ][ $zone ] ?? array() as $band ) {
				$range = null === $band['max']
					? sprintf( 'from £%s', number_format( $from, 2 ) )
					: sprintf( 'under £%s', number_format( (float) $band['max'], 2 ) );
				foreach ( $band['rates'] as $rate ) {
					$lines[] = sprintf( '%s, %s: %s £%s', $title, $range, $rate['label'], number_format( (float) $rate['cost'], 2 ) );
				}
				$from = (float) $band['max'];
			}
		}
	}

	return $lines;
}

/** The tariff before this save, captured before ACF writes the new values. */
add_action(
	'acf/save_post',
	function ( $post_id ): void {
		if ( DOROTAPE_DELIVERY_ID === $post_id ) {
			$GLOBALS['dorotape_delivery_before'] = dorotape_delivery_lines( dorotape_delivery_build_tariff() );
		}
	},
	5
);

/** Compare after the save and record what changed. */
add_action(
	'acf/save_post',
	function ( $post_id ): void {
		if ( DOROTAPE_DELIVERY_ID !== $post_id || ! isset( $GLOBALS['dorotape_delivery_before'] ) ) {
			return;
		}

		// A fresh read: the static copy still holds the old values.
		$after   = dorotape_delivery_lines( dorotape_delivery_build_tariff() );
		$before  = $GLOBALS['dorotape_delivery_before'];
		$removed = array_values( array_diff( $before, $after ) );
		$added   = array_values( array_diff( $after, $before ) );

		if ( ! $removed && ! $added ) {
			return;
		}

		$user = wp_get_current_user();
		$log  = get_option( DOROTAPE_DELIVERY_LOG, array() );
		$log  = is_array( $log ) ? $log : array();

		array_unshift(
			$log,
			array(
				'time'    => time(),
				'user'    => $user->exists() ? $user->display_name : 'system',
				'removed' => $removed,
				'added'   => $added,
			)
		);

		update_option( DOROTAPE_DELIVERY_LOG, array_slice( $log, 0, 30 ), false );
	},
	20
);

/** Show the log on the page. */
add_filter(
	'acf/prepare_field/key=field_dtdel_log',
	function ( $field ) {
		$log = get_option( DOROTAPE_DELIVERY_LOG, array() );

		if ( ! is_array( $log ) || ! $log ) {
			$field['message'] = '<p>' . esc_html__( 'No changes saved yet.', 'dorotape' ) . '</p>';
			return $field;
		}

		$html = '';
		foreach ( array_slice( $log, 0, 10 ) as $entry ) {
			$html .= '<p style="margin:12px 0 4px"><strong>' . esc_html( wp_date( 'j M Y, H:i', (int) $entry['time'] ) . ', ' . $entry['user'] ) . '</strong></p><ul style="margin:0;padding-left:20px;list-style:none">';
			foreach ( (array) $entry['removed'] as $line ) {
				$html .= '<li style="color:#b32d2e">' . esc_html__( 'Was:', 'dorotape' ) . ' ' . esc_html( $line ) . '</li>';
			}
			foreach ( (array) $entry['added'] as $line ) {
				$html .= '<li style="color:#007017">' . esc_html__( 'Now:', 'dorotape' ) . ' ' . esc_html( $line ) . '</li>';
			}
			$html .= '</ul>';
		}

		$field['message'] = $html;
		return $field;
	}
);
