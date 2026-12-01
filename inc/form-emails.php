<?php
/**
 * Form emails in the same design as the shop's emails.
 *
 * WPForms sends its notifications (the newsletter welcome, the sign-up notice,
 * contact, bespoke and POA enquiries) in its own plain white template. The
 * Dorotape team asked for them to look like the WooCommerce emails, which
 * they like (meeting, 1 Dec 2026): the navy band with the logo, the heading,
 * the shop's colours and the footer with the address.
 *
 * Rather than copy that design, each form email is put through WooCommerce's
 * own header and footer, so it follows whatever is set under WooCommerce >
 * Settings > Emails. The wording stays in each form's Notifications in
 * WPForms, and the email's subject is its heading.
 *
 * A notification set to plain text in WPForms is left as it is. Filter
 * `dorotape_wrap_form_emails` to false to switch this off.
 *
 * @package dorotape
 */

defined( 'ABSPATH' ) || exit;

/**
 * The processed body of each notification, before WPForms' template.
 *
 * @param object|null $email   Notification to store for, or read.
 * @param string|null $message Body to store, or null to read.
 * @return string|null
 */
function dorotape_form_email_body( $email, $message = null ) {
	static $bodies = null;
	if ( null === $bodies ) {
		$bodies = new WeakMap();
	}
	if ( ! is_object( $email ) ) {
		return null;
	}
	if ( null !== $message ) {
		$bodies[ $email ] = $message;
	}
	return $bodies[ $email ] ?? null;
}

/**
 * Keep the body WPForms built from the notification's message.
 *
 * @param string $processed The message with smart tags and fields filled in.
 * @param string $message   The message before line breaks and links.
 * @param object $email     WPForms\Emails\Notifications.
 * @return string
 */
function dorotape_form_email_keep_body( $processed, $message, $email ) {
	if ( apply_filters( 'dorotape_wrap_form_emails', true ) && function_exists( 'WC' ) ) {
		dorotape_form_email_body( $email, (string) $processed );
	}
	return $processed;
}
add_filter( 'wpforms_emails_notifications_processed_message', 'dorotape_form_email_keep_body', 20, 3 );

/**
 * Send that body in WooCommerce's email design instead of WPForms' template.
 *
 * @param string $message The email as WPForms' template built it.
 * @param object $email   WPForms\Emails\Notifications (or another WPForms mailer).
 * @return string
 */
function dorotape_form_email_wrap( $message, $email ) {
	$body = dorotape_form_email_body( $email );
	if ( null === $body || ! function_exists( 'WC' ) ) {
		return $message;
	}

	// The mailer loads WooCommerce's email classes, so it comes first.
	$mailer = WC()->mailer();
	if ( ! class_exists( 'WC_Email' ) ) {
		return $message;
	}

	$heading = '';
	if ( method_exists( $email, '__get' ) ) {
		$heading = wp_strip_all_tags( (string) $email->__get( 'subject' ) );
	}

	$wrapped = $mailer->wrap_message( $heading, dorotape_form_email_fields_table( $body ) );
	$wc      = new WC_Email();

	add_filter( 'woocommerce_email_styles', 'dorotape_form_email_styles', 20 );
	$styled = $wc->style_inline( $wrapped );
	remove_filter( 'woocommerce_email_styles', 'dorotape_form_email_styles', 20 );

	return $styled;
}

/**
 * Lay the submitted fields out as a list: each name just over its value, a
 * thin rule between fields, lined up with the heading rather than indented.
 *
 * Only added while a form email is styled, so the shop's emails are untouched.
 *
 * @param string $css WooCommerce's email CSS.
 * @return string
 */
function dorotape_form_email_styles( $css ) {
	return $css . '
		#body_content .dorotape-form-fields td { padding: 0; text-align: left; }
		#body_content .dorotape-form-fields td.field-name { padding: 16px 0 4px; color: #1e1e1e; }
		#body_content .dorotape-form-fields td.field-value { padding: 0 0 16px; border-bottom: 1px solid #e5e5e5; }
		#body_content .dorotape-form-fields tr:first-child td.field-name { padding-top: 0; }
	';
}
add_filter( 'wpforms_emails_mailer_get_message', 'dorotape_form_email_wrap', 20, 2 );

/**
 * Lay the body out for WooCommerce's design.
 *
 * WPForms hands the body over as the rows of its own template's table: one
 * row for each submitted field (from {all_fields}) and one for each run of
 * the notification's own wording. The field rows go in a table of their own,
 * each field's name in bold over its value, and the wording comes out of its
 * row as ordinary paragraphs, as it would read in a shop email.
 *
 * @param string $body Notification body.
 * @return string
 */
function dorotape_form_email_fields_table( string $body ): string {
	if ( false === stripos( $body, '<tr' ) || false !== stripos( $body, '<table' ) ) {
		return $body;
	}

	if ( ! preg_match_all( '#<tr\b([^>]*)>(.*?)</tr>#is', $body, $rows, PREG_SET_ORDER ) ) {
		return $body;
	}

	$out    = '';
	$fields = '';
	$flush  = function () use ( &$out, &$fields ) {
		if ( '' !== $fields ) {
			$out   .= '<table class="dorotape-form-fields" cellspacing="0" cellpadding="0" border="0" width="100%" style="width:100%;border-collapse:collapse;margin:0 0 24px;">' . $fields . '</table>';
			$fields = '';
		}
	};

	foreach ( $rows as $row ) {
		if ( false !== stripos( $row[1], 'smart-tag' ) ) {
			$flush();
			$text = preg_replace( '#^\s*<td\b[^>]*>(.*)</td>\s*$#is', '$1', $row[2] );
			$out .= wpautop( trim( $text ) );
			continue;
		}
		$fields .= $row[0];
	}
	$flush();

	return $out;
}
