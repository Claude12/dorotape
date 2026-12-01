<?php
/**
 * Admin email copies.
 *
 * WordPress sends its own admin notices (new user, password changed, data
 * requests, update results) to the single Settings > General admin address.
 * This copies those emails to everyone on the WooCommerce "New order"
 * recipient list, so one setting (WooCommerce > Settings > Emails > New order)
 * decides who receives all admin email.
 *
 * @package Dorotape
 */

defined( 'ABSPATH' ) || exit;

/**
 * Recipients from the WooCommerce New order email setting.
 *
 * @return string[]
 */
function dorotape_admin_email_recipients() {
	$settings = get_option( 'woocommerce_new_order_settings', array() );
	$list     = isset( $settings['recipient'] ) && $settings['recipient'] ? $settings['recipient'] : '';
	return array_filter( array_map( 'trim', explode( ',', $list ) ), 'is_email' );
}

/**
 * Whether a WPForms email is being sent right now.
 *
 * A form's notification names its own recipients and sends to each one in
 * turn, so copying the first one's email to the New order list as well sent
 * the people on both lists the same email twice.
 *
 * @param bool|null $sending True or false to set, null to read.
 * @return bool
 */
function dorotape_admin_email_form_sending( $sending = null ) {
	static $state = false;
	if ( null !== $sending ) {
		$state = (bool) $sending;
	}
	return $state;
}
add_action( 'wpforms_emails_mailer_send_before', fn() => dorotape_admin_email_form_sending( true ) );
add_action( 'wpforms_emails_mailer_send_after', fn() => dorotape_admin_email_form_sending( false ) );
// On a real submission WPForms queues each email and sends it later from a
// background task, straight through wp_mail(), so that task counts too.
add_action( 'wpforms_process_entry_emails', fn() => dorotape_admin_email_form_sending( true ), 1 );
add_action( 'wpforms_process_entry_emails', fn() => dorotape_admin_email_form_sending( false ), PHP_INT_MAX );

add_filter(
	'wp_mail',
	function ( $args ) {
		$admin = strtolower( (string) get_option( 'admin_email' ) );
		$extra = dorotape_admin_email_recipients();
		if ( ! $admin || ! $extra || dorotape_admin_email_form_sending() ) {
			return $args;
		}
		$to    = is_array( $args['to'] ) ? $args['to'] : explode( ',', (string) $args['to'] );
		$to    = array_filter( array_map( 'trim', $to ) );
		$lower = array_map( 'strtolower', $to );
		if ( ! in_array( $admin, $lower, true ) ) {
			return $args;
		}
		foreach ( $extra as $address ) {
			if ( ! in_array( strtolower( $address ), $lower, true ) ) {
				$to[]    = $address;
				$lower[] = strtolower( $address );
			}
		}
		$args['to'] = $to;
		return $args;
	}
);
