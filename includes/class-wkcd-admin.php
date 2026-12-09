<?php
/**
 * Tools > WK Civic Data: status and a "Refresh now" button.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WKCD_Admin {

	/** Plugin Update Checker instance, set in the main plugin file. */
	public static $updater = null;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_wkcd_refresh', array( __CLASS__, 'handle_refresh' ) );
		add_action( 'admin_post_wkcd_check_updates', array( __CLASS__, 'handle_check_updates' ) );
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

	public static function handle_check_updates() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'wkcd_check_updates' );
		delete_option( 'wkcd_update_error' );
		if ( self::$updater ) {
			self::$updater->checkForUpdates();
		}
		wp_safe_redirect( admin_url( 'tools.php?page=wkcd&wkcd_checked=1' ) );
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
		$status = WKCD_Plugin::get_status();
		$next   = wp_next_scheduled( WKCD_Plugin::CRON_HOOK );
		?>
		<div class="wrap">
			<h1>West Kelowna Civic Data</h1>
			<?php if ( isset( $_GET['wkcd'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<?php if ( 'ok' === $_GET['wkcd'] ) : // phpcs:ignore ?>
					<div class="notice notice-success"><p>Data refreshed from the City.</p></div>
				<?php else : ?>
					<div class="notice notice-error"><p>Part of the refresh failed. The last good copy is still shown on your site. Details below.</p></div>
				<?php endif; ?>
			<?php endif; ?>

			<h2>Shortcodes</h2>
			<p>Add one to any page with a Shortcode block:</p>
			<ul style="list-style:disc;margin-left:20px">
				<li><code>[wk_neighbourhood_map]</code> neighbourhood map</li>
				<li><code>[wk_building_permits]</code> building permits dashboard</li>
				<li><code>[wk_ocp]</code> Official Community Plan explorer</li>
			</ul>
			<p>Both accept <code>title="..."</code> and <code>height="..."</code>.</p>

			<h2>Status</h2>
			<table class="widefat striped" style="max-width:900px">
				<thead><tr><th>Data</th><th>Last successful refresh</th><th>Last error</th></tr></thead>
				<tbody>
				<?php foreach ( WKCD_Plugin::LABELS as $key => $label ) : $st = $status[ $key ] ?? array(); ?>
					<tr>
						<th><?php echo esc_html( $label ); ?></th>
						<td><?php echo self::when( $st['last_success'] ?? 0 ); // phpcs:ignore ?></td>
						<td><?php echo esc_html( ! empty( $st['last_error'] ) ? $st['last_error'] : 'None' ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p>Next automatic refresh: <?php echo $next ? self::when_future( $next ) : 'Not scheduled. Deactivate and reactivate the plugin to fix.'; // phpcs:ignore ?></p>

			<?php $issues = $status['permit_stats']['issues'] ?? array(); ?>
			<h2>PDF checks</h2>
			<?php if ( $issues ) : ?>
				<div class="notice notice-warning inline"><p><strong><?php echo esc_html( count( $issues ) ); ?> item(s) need a look.</strong> These months are either hidden or shown without a category breakdown, so no unchecked number reaches your site.</p></div>
				<ul style="list-style:disc;margin-left:20px">
					<?php foreach ( $issues as $i ) : ?>
						<li><?php echo esc_html( $i ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php else : ?>
				<p>Every month read from the City's PDFs passed its checks.</p>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px">
				<input type="hidden" name="action" value="wkcd_refresh">
				<?php wp_nonce_field( 'wkcd_refresh' ); ?>
				<?php submit_button( 'Refresh now', 'primary', 'submit', false ); ?>
				<span class="description" style="margin-left:8px">The first run reads every yearly PDF and can take a couple of minutes.</span>
			</form>

			<h2>Plugin updates</h2>
			<?php
			$u      = self::$updater;
			$state  = $u ? $u->getUpdateState() : null;
			$found  = $u ? $u->getUpdate() : null;
			$uerr   = get_option( 'wkcd_update_error' );
			?>
			<?php if ( isset( $_GET['wkcd_checked'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-info inline"><p>Checked GitHub. Results below.</p></div>
			<?php endif; ?>
			<table class="widefat striped" style="max-width:900px">
				<tbody>
					<tr><th>Installed version</th><td><?php echo esc_html( WKCD_VERSION ); ?></td></tr>
					<tr><th>Update source</th><td><?php echo esc_html( WKCD_UPDATE_JSON ); ?></td></tr>
					<tr><th>Last check</th><td><?php echo $state ? self::when( $state->getLastCheck() ) : 'Updater not loaded'; // phpcs:ignore ?></td></tr>
					<tr><th>Newer version found</th><td><?php echo esc_html( $found ? $found->version : 'None' ); ?></td></tr>
					<tr><th>Last update error</th><td><?php echo esc_html( $uerr ? $uerr['message'] . ' (' . wp_date( 'M j, g:i a', $uerr['time'] ) . ')' : 'None' ); ?></td></tr>
				</tbody>
			</table>
			<?php if ( current_user_can( 'update_plugins' ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px">
				<input type="hidden" name="action" value="wkcd_check_updates">
				<?php wp_nonce_field( 'wkcd_check_updates' ); ?>
				<?php submit_button( 'Check GitHub now', 'secondary', 'submit', false ); ?>
			</form>
			<?php endif; ?>

			<h2>Data sources</h2>
			<p>City of West Kelowna public GIS services (neighbourhoods, parks, facilities, bus stops, building permits), the City's yearly Building Statistics Summary PDFs, and Statistics Canada 2021 Census figures published in the City's map service.</p>
		</div>
		<?php
	}

	private static function when_future( $ts ) {
		return esc_html( wp_date( 'M j, Y g:i a', $ts ) ) . ' (in ' . esc_html( human_time_diff( $ts ) ) . ')';
	}
}
