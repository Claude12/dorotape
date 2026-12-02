<?php
/**
 * MxChat (the AI chat widget) loaded on the visitor's first interaction.
 *
 * The plugin puts a 59KB stylesheet in the head and a 250KB script on every
 * page, for a chat most visitors never open. The stylesheet held up the
 * first paint and the script competed with the hero image (Lighthouse mobile,
 * 2 Dec 2026: homepage 91 without the plugin, 84 with it). The same as the
 * Rewards panel (inc/rewards.php), both now load on the first scroll, tap,
 * key press or mouse move, so the launcher is ready before anyone reaches
 * for it.
 *
 * The launcher itself is on the page from the start: its look and place are
 * in the theme's own sheet (components/_mxchat.scss). If it is tapped before
 * the script has arrived, the tap is replayed once it has, so the chat still
 * opens on the first tap.
 *
 * Nothing of the plugin is copied: its tags are printed as normal, minus the
 * address of the file, which the loader below puts back. If the plugin renames
 * its handles, nothing matches and it loads the normal way.
 *
 * @package dorotape
 */

defined( 'ABSPATH' ) || exit;

const DOROTAPE_MXCHAT_STYLE  = 'mxchat-chat-css';
const DOROTAPE_MXCHAT_SCRIPT = 'mxchat-chat-js';

/**
 * Print MxChat's stylesheet link without its href.
 *
 * @param string $tag    The <link> markup.
 * @param string $handle Style handle.
 * @return string
 */
function dorotape_mxchat_hold_style( $tag, $handle ) {
	if ( is_admin() || DOROTAPE_MXCHAT_STYLE !== $handle ) {
		return $tag;
	}

	$tags = new WP_HTML_Tag_Processor( $tag );
	if ( $tags->next_tag( 'link' ) && is_string( $tags->get_attribute( 'href' ) ) ) {
		$tags->set_attribute( 'data-dt-href', $tags->get_attribute( 'href' ) );
		$tags->remove_attribute( 'href' );
		return $tags->get_updated_html();
	}

	return $tag;
}
add_filter( 'style_loader_tag', 'dorotape_mxchat_hold_style', 10, 2 );

/**
 * Print MxChat's script tag without its src. Its settings block before it
 * still runs as printed.
 *
 * @param string $tag    The script markup, with any inline scripts around it.
 * @param string $handle Script handle.
 * @return string
 */
function dorotape_mxchat_hold_script( $tag, $handle ) {
	if ( is_admin() || DOROTAPE_MXCHAT_SCRIPT !== $handle ) {
		return $tag;
	}

	$tags = new WP_HTML_Tag_Processor( $tag );
	while ( $tags->next_tag( 'script' ) ) {
		$src = $tags->get_attribute( 'src' );
		if ( DOROTAPE_MXCHAT_SCRIPT . '-js' === $tags->get_attribute( 'id' ) && is_string( $src ) && '' !== $src ) {
			$tags->remove_attribute( 'src' );
			$tags->remove_attribute( 'defer' );
			$tags->set_attribute( 'type', 'text/plain' );
			$tags->set_attribute( 'data-dt-src', $src );
			return $tags->get_updated_html();
		}
	}

	return $tag;
}
add_filter( 'script_loader_tag', 'dorotape_mxchat_hold_script', 10, 2 );

/**
 * The loader: puts both files back on the first interaction.
 */
function dorotape_mxchat_loader(): void {
	if ( ! wp_script_is( DOROTAPE_MXCHAT_SCRIPT, 'done' ) ) {
		return;
	}
	?>
	<script id="dorotape-mxchat-loader">
	(function () {
		var css = document.querySelector('link[data-dt-href]#<?php echo esc_js( DOROTAPE_MXCHAT_STYLE ); ?>-css');
		var js = document.querySelector('script[data-dt-src]#<?php echo esc_js( DOROTAPE_MXCHAT_SCRIPT ); ?>-js');
		if (!js) return;
		var started = false, ready = false, waiting = null;
		var cssDone = !css, jsDone = false;
		function done() {
			if (!cssDone || !jsDone) return;
			// jQuery runs the plugin's ready handler on the next tick when the
			// page is already loaded, so the replay waits a moment for it.
			setTimeout(function () {
				ready = true;
				if (waiting && window.jQuery) window.jQuery(waiting).trigger('click');
				waiting = null;
			}, 60);
		}
		function start() {
			if (started) return;
			started = true;
			triggers.forEach(function (type) {
				window.removeEventListener(type, onFirst, { capture: true, passive: true });
			});
			if (css) {
				css.onload = css.onerror = function () { cssDone = true; done(); };
				css.href = css.getAttribute('data-dt-href');
			}
			var s = document.createElement('script');
			s.src = js.getAttribute('data-dt-src');
			s.onload = s.onerror = function () { jsDone = true; done(); };
			document.body.appendChild(s);
		}
		var triggers = ['scroll', 'wheel', 'pointerdown', 'pointermove', 'touchstart', 'keydown'];
		function onFirst(e) {
			if (e && false === e.isTrusted) return;
			start();
		}
		triggers.forEach(function (type) {
			window.addEventListener(type, onFirst, { capture: true, passive: true });
		});
		// A tap or Enter on the launcher before the chat is ready opens it
		// once it is.
		function early(e) {
			if (ready) return;
			if ('keydown' === e.type && 'Enter' !== e.key && ' ' !== e.key) return;
			var btn = e.target.closest && e.target.closest('.floating-chatbot-button');
			if (!btn) return;
			e.preventDefault();
			waiting = btn;
			start();
		}
		document.addEventListener('click', early, true);
		document.addEventListener('keydown', early, true);
	})();
	</script>
	<?php
}
add_action( 'wp_footer', 'dorotape_mxchat_loader', 100 );
