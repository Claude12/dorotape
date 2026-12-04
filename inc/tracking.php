<?php
/**
 * Tracking codes, edited in the CMS (Theme Settings > Tracking)
 *
 * Google Tag Manager, Google Analytics 4 and the Meta pixel are entered as IDs,
 * not pasted code, so a typo cannot break the page and nothing else can be
 * slipped into the head. Each ID is checked when the page is saved.
 *
 * Consent: nothing that sets a cookie or contacts Google or Meta loads until the
 * visitor accepts the matching category on the CookieYes banner (Analytics for
 * GTM and GA4, Advertisement for the pixel). The small queue functions printed
 * up front (dataLayer, gtag, fbq) only hold calls in memory; the libraries pick
 * them up when they load, so the page view is still recorded when someone
 * accepts part-way through a visit. Returning visitors who already accepted get
 * the scripts straight away. The page HTML is the same for everyone, so it is
 * safe behind the page cache.
 *
 * Where it runs: only when "Turn tracking on" is set and the site is opened at
 * the "Live site address". The values travel with the database, so dev and any
 * test copy hold the same settings but never send visits into the real reports.
 * Logged-in staff (anyone who can edit posts) are left out too.
 *
 * The noscript fallbacks (GTM iframe, pixel image) are left out on purpose: a
 * visitor without JavaScript cannot accept the banner, so they must not be
 * tracked.
 *
 * @package dorotape
 */

defined( 'ABSPATH' ) || exit;

/** Valid ID patterns, by field name. */
const DOROTAPE_TRACKING_PATTERNS = array(
	'tracking_gtm_id'        => '/^GTM-[A-Z0-9]{4,12}$/',
	'tracking_ga4_id'        => '/^G-[A-Z0-9]{4,14}$/',
	'tracking_meta_pixel_id' => '/^[0-9]{8,20}$/',
);

/**
 * An address as a bare lower-case host: no scheme, path or port.
 */
function dorotape_tracking_clean_host( string $value ): string {
	$value = strtolower( trim( $value ) );
	$value = (string) preg_replace( '#^[a-z]+://#', '', $value );
	$value = (string) preg_replace( '#[/:?].*$#', '', $value );
	return $value;
}

/**
 * Why tracking is off on this request, or '' when it runs here.
 *
 * Staff are not checked here, so the settings page can report on the site
 * itself.
 */
function dorotape_tracking_off_reason(): string {
	if ( ! dorotape_setting( 'tracking_enabled' ) ) {
		return __( 'Tracking is switched off.', 'dorotape' );
	}
	$want = dorotape_tracking_clean_host( (string) dorotape_setting( 'tracking_host' ) );
	$site = dorotape_tracking_clean_host( (string) home_url() );
	if ( '' === $want ) {
		return __( 'No live site address is set.', 'dorotape' );
	}
	if ( $want !== $site ) {
		/* translators: 1: this site's address, 2: the live site address. */
		return sprintf( __( 'This site is %1$s, not the live site address %2$s.', 'dorotape' ), $site, $want );
	}
	return '';
}

/**
 * The IDs to load on this request, empty when tracking should not run.
 *
 * @return array<string, string> field name => ID.
 */
function dorotape_tracking_ids(): array {
	if ( is_admin() || is_feed() || is_customize_preview() || '' !== dorotape_tracking_off_reason() ) {
		return array();
	}
	// The request itself must be at the live address too, so a temporary URL
	// onto the live copy (used for checks before the domain moves) stays quiet.
	$want = dorotape_tracking_clean_host( (string) dorotape_setting( 'tracking_host' ) );
	$host = dorotape_tracking_clean_host( (string) ( $_SERVER['HTTP_HOST'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	if ( $host !== $want || current_user_can( 'edit_posts' ) ) {
		return array();
	}
	$ids = array();
	foreach ( DOROTAPE_TRACKING_PATTERNS as $name => $pattern ) {
		$id = strtoupper( trim( (string) dorotape_setting( $name ) ) );
		if ( '' !== $id && preg_match( $pattern, $id ) ) {
			$ids[ $name ] = $id;
		}
	}
	return $ids;
}

/**
 * Print the queues and the consent-gated loader in the head.
 *
 * Priority 20: after CookieYes (priority 1), whose consent functions the
 * loader reads.
 */
add_action(
	'wp_head',
	function (): void {
		$ids = dorotape_tracking_ids();
		if ( ! $ids ) {
			return;
		}

		// Scripts to load per CookieYes category, once consent is given.
		$load  = array(
			'analytics'     => array(),
			'advertisement' => array(),
		);
		$queue = 'window.dataLayer=window.dataLayer||[];';

		if ( isset( $ids['tracking_gtm_id'] ) ) {
			$queue                .= "dataLayer.push({'gtm.start':new Date().getTime(),event:'gtm.js'});";
			$load['analytics'][]   = 'https://www.googletagmanager.com/gtm.js?id=' . $ids['tracking_gtm_id'];
		}
		if ( isset( $ids['tracking_ga4_id'] ) ) {
			$queue                .= "function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config'," . wp_json_encode( $ids['tracking_ga4_id'] ) . ');';
			$load['analytics'][]   = 'https://www.googletagmanager.com/gtag/js?id=' . $ids['tracking_ga4_id'];
		}
		if ( isset( $ids['tracking_meta_pixel_id'] ) ) {
			// Meta's own stub, without the part that fetches the library.
			$queue                    .= "!function(f){if(f.fbq)return;var n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[]}(window);"
				. 'fbq(\'init\',' . wp_json_encode( $ids['tracking_meta_pixel_id'] ) . ");fbq('track','PageView');";
			$load['advertisement'][]   = 'https://connect.facebook.net/en_US/fbevents.js';
		}

		$load = array_filter( $load );
		?>
<script id="dorotape-tracking">
<?php echo $queue; // phpcs:ignore WordPress.Security.EscapeOutput -- built from validated IDs. ?>
(function(d){
var L=<?php echo wp_json_encode( $load, JSON_UNESCAPED_SLASHES ); ?>,done={};
function load(c){if(done[c]||!L[c])return;done[c]=1;L[c].forEach(function(u){var s=d.createElement('script');s.async=true;s.setAttribute('data-cookieyes','cookieyes-'+c);s.src=u;d.head.appendChild(s);});}
function now(){var k=window.getCkyConsent&&window.getCkyConsent();if(!k||!k.categories)return;for(var c in L){if(k.categories[c])load(c);}}
d.addEventListener('cookieyes_consent_update',function(e){((e.detail&&e.detail.accepted)||[]).forEach(load);});
now();d.addEventListener('DOMContentLoaded',now);
})(document);
</script>
		<?php
	},
	20
);

/**
 * Check each ID when Theme Settings is saved.
 */
foreach ( array_keys( DOROTAPE_TRACKING_PATTERNS ) as $dorotape_tracking_field ) {
	add_filter(
		'acf/validate_value/name=' . $dorotape_tracking_field,
		function ( $valid, $value ) use ( $dorotape_tracking_field ) {
			$value = strtoupper( trim( (string) $value ) );
			if ( true !== $valid || '' === $value || preg_match( DOROTAPE_TRACKING_PATTERNS[ $dorotape_tracking_field ], $value ) ) {
				return $valid;
			}
			$examples = array(
				'tracking_gtm_id'        => 'GTM-KJC4L4WW',
				'tracking_ga4_id'        => 'G-4B04YWNNRK',
				'tracking_meta_pixel_id' => '1139951797363448',
			);
			/* translators: %s: an example ID. */
			return sprintf( __( 'This does not look like a valid ID. It should look like %s.', 'dorotape' ), $examples[ $dorotape_tracking_field ] );
		},
		10,
		2
	);
}

/**
 * Show on the settings page whether tracking is running on this site.
 */
add_filter(
	'acf/load_field/key=field_dorotape_tracking_status',
	function ( array $field ): array {
		if ( ! is_admin() ) {
			return $field;
		}
		$reason           = dorotape_tracking_off_reason();
		$field['message'] = '' === $reason
			? '<strong>' . esc_html__( 'Tracking is running on this site', 'dorotape' ) . '</strong> ' . esc_html__( 'for visitors who accept cookies. Logged-in staff are not tracked, so check it in a private window.', 'dorotape' )
			: '<strong>' . esc_html__( 'Tracking is not running on this site.', 'dorotape' ) . '</strong> ' . esc_html( $reason );
		return $field;
	}
);
