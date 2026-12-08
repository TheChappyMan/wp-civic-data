<?php
/**
 * Tools > WK Civic Data: status and a "Refresh now" button.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WKCD_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_wkcd_refresh', array( __CLASS__, 'handle_refresh' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WKCD_FILE ), array( __CLASS__, 'links' ) );
	}

	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=wkcd' ) ) . '">Status</a>' );
		return $links;
	}

	public static function menu() {
		add_management_page( 'WK Civic Data', 'WK Civic Data', 'manage_options', 'wkcd', array( __CLASS__, 'page' ) );
	}

	public static function handle_refresh() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'wkcd_refresh' );
		$r = WKCD_Plugin::refresh();
		$q = is_wp_error( $r ) ? 'error' : 'ok';
		wp_safe_redirect( admin_url( 'tools.php?page=wkcd&wkcd=' . $q ) );
		exit;
	}

	private static function when( $ts ) {
		if ( empty( $ts ) ) {
			return 'Never';
		}
		return esc_html( wp_date( 'M j, Y g:i a', $ts ) ) . ' (' . esc_html( human_time_diff( $ts ) ) . ' ago)';
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s    = get_option( WKCD_Plugin::OPT_STATUS, array() );
		$next = wp_next_scheduled( WKCD_Plugin::CRON_HOOK );
		$data = get_option( WKCD_Plugin::OPT_DATA );
		?>
		<div class="wrap">
			<h1>West Kelowna Civic Data</h1>
			<?php if ( isset( $_GET['wkcd'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<?php if ( 'ok' === $_GET['wkcd'] ) : // phpcs:ignore ?>
					<div class="notice notice-success"><p>Data refreshed from the City.</p></div>
				<?php else : ?>
					<div class="notice notice-error"><p>Refresh failed. The last good copy is still being shown on your site. Details below.</p></div>
				<?php endif; ?>
			<?php endif; ?>

			<h2>How to use it</h2>
			<p>Add this shortcode to any page or post (a Shortcode block works):</p>
			<p><code>[wk_neighbourhood_map]</code></p>
			<p>Optional settings: <code>[wk_neighbourhood_map title="Our Neighbourhoods" height="600"]</code></p>

			<h2>Status</h2>
			<table class="widefat striped" style="max-width:720px">
				<tbody>
					<tr><th>Last successful refresh</th><td><?php echo self::when( $s['last_success'] ?? 0 ); // phpcs:ignore ?></td></tr>
					<tr><th>Last attempt</th><td><?php echo self::when( $s['last_attempt'] ?? 0 ); // phpcs:ignore ?></td></tr>
					<tr><th>Last error</th><td><?php echo esc_html( ! empty( $s['last_error'] ) ? $s['last_error'] : 'None' ); ?></td></tr>
					<tr><th>Neighbourhoods loaded</th><td><?php echo esc_html( $data ? count( $data['neighbourhoods']['features'] ) : 0 ); ?></td></tr>
					<tr><th>Next automatic refresh</th><td><?php echo $next ? self::when_future( $next ) : 'Not scheduled. Deactivate and reactivate the plugin to fix.'; // phpcs:ignore ?></td></tr>
				</tbody>
			</table>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px">
				<input type="hidden" name="action" value="wkcd_refresh">
				<?php wp_nonce_field( 'wkcd_refresh' ); ?>
				<?php submit_button( 'Refresh now', 'primary', 'submit', false ); ?>
				<span class="description" style="margin-left:8px">Takes up to a minute.</span>
			</form>

			<h2>Data sources</h2>
			<p>City of West Kelowna public GIS service (neighbourhood boundaries, parks, community facilities, bus stops) and Statistics Canada 2021 Census dissemination areas, as published in the same City service.</p>
		</div>
		<?php
	}

	private static function when_future( $ts ) {
		return esc_html( wp_date( 'M j, Y g:i a', $ts ) ) . ' (in ' . esc_html( human_time_diff( $ts ) ) . ')';
	}
}
