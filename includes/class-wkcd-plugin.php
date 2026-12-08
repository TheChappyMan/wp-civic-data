<?php
/**
 * Caching, daily refresh, REST endpoint and shortcode.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WKCD_Plugin {

	const OPT_DATA   = 'wkcd_neighbourhoods_data';
	const OPT_STATUS = 'wkcd_status';
	const CRON_HOOK  = 'wkcd_daily_refresh';
	const LOCK       = 'wkcd_refresh_lock';

	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'refresh' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_shortcode( 'wk_neighbourhood_map', array( __CLASS__, 'shortcode' ) );
	}

	public static function activate() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			// 3 a.m. Pacific is roughly 11:00 UTC.
			$first = strtotime( 'tomorrow 11:00 UTC' );
			wp_schedule_event( $first, 'daily', self::CRON_HOOK );
		}
		// Build the first copy in the background a few seconds from now.
		wp_schedule_single_event( time() + 5, self::CRON_HOOK );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/** Pull fresh data from the City. Keeps the last good copy if anything fails. */
	public static function refresh() {
		// add_option is atomic: it fails if another request already holds the lock.
		$lock = get_option( self::LOCK );
		if ( $lock && (int) $lock > time() - 5 * MINUTE_IN_SECONDS ) {
			return new WP_Error( 'wkcd_locked', 'A refresh is already running. Try again in a minute.' );
		}
		delete_option( self::LOCK ); // Clear a stale lock left by a crashed run.
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			return new WP_Error( 'wkcd_locked', 'A refresh is already running. Try again in a minute.' );
		}

		$status                 = get_option( self::OPT_STATUS, array() );
		$status['last_attempt'] = time();

		$data = WKCD_Neighbourhoods::build();

		if ( is_wp_error( $data ) ) {
			$status['last_error'] = $data->get_error_message();
		} else {
			update_option( self::OPT_DATA, $data, false );
			$status['last_success'] = time();
			$status['last_error']   = '';
			$status['count']        = count( $data['neighbourhoods']['features'] );
		}
		update_option( self::OPT_STATUS, $status, false );
		delete_option( self::LOCK );
		return $data;
	}

	/**
	 * Returns cached data only. Public visitors never trigger a City fetch directly;
	 * if nothing is cached yet, a background refresh is queued instead.
	 */
	public static function get_data() {
		$data = get_option( self::OPT_DATA );
		if ( empty( $data ) ) {
			if ( ! self::single_queued() ) {
				wp_schedule_single_event( time() + 10, self::CRON_HOOK );
			}
			return new WP_Error( 'wkcd_empty', 'Data is being prepared.' );
		}
		return $data;
	}

	/** True if a one-off refresh is already queued in the next 10 minutes. */
	private static function single_queued() {
		$next = wp_next_scheduled( self::CRON_HOOK );
		return $next && $next - time() < 10 * MINUTE_IN_SECONDS;
	}

	public static function routes() {
		register_rest_route(
			'wkcd/v1',
			'/neighbourhoods',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => function () {
					$data = self::get_data();
					if ( is_wp_error( $data ) ) {
						$err = new WP_REST_Response( array( 'error' => 'Data is not available right now.' ), 503 );
						$err->header( 'Retry-After', '120' );
						$err->header( 'Cache-Control', 'no-store' );
						return $err;
					}
					$res = new WP_REST_Response( $data, 200 );
					$res->header( 'Cache-Control', 'public, max-age=3600' );
					return $res;
				},
			)
		);
	}

	public static function register_assets() {
		wp_register_style( 'wkcd-leaflet', WKCD_URL . 'assets/leaflet/leaflet.css', array(), '1.9.4' );
		wp_register_script( 'wkcd-leaflet', WKCD_URL . 'assets/leaflet/leaflet.js', array(), '1.9.4', true );
		wp_register_style( 'wkcd-map', WKCD_URL . 'assets/wkcd-map.css', array( 'wkcd-leaflet' ), WKCD_VERSION );
		wp_register_script( 'wkcd-map', WKCD_URL . 'assets/wkcd-map.js', array( 'wkcd-leaflet' ), WKCD_VERSION, true );
	}

	public static function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'title'  => 'West Kelowna Neighbourhoods',
				'height' => '520',
			),
			$atts,
			'wk_neighbourhood_map'
		);

		if ( ! wp_style_is( 'wkcd-map', 'registered' ) ) {
			self::register_assets();
		}
		wp_enqueue_style( 'wkcd-map' );
		wp_enqueue_script( 'wkcd-map' );

		$id = 'wkcd-' . wp_rand( 1000, 999999 );

		ob_start();
		?>
		<section class="wkcd" id="<?php echo esc_attr( $id ); ?>"
			data-endpoint="<?php echo esc_url( rest_url( 'wkcd/v1/neighbourhoods' ) ); ?>"
			data-height="<?php echo esc_attr( absint( $atts['height'] ) ); ?>"
			aria-label="<?php echo esc_attr( $atts['title'] ); ?>">
			<header class="wkcd-head">
				<h2 class="wkcd-title"><?php echo esc_html( $atts['title'] ); ?></h2>
				<p class="wkcd-sub">Population, homes, parks and transit by neighbourhood, built from the City of West Kelowna's public map data.</p>
			</header>
			<div class="wkcd-kpis" data-role="kpis" aria-live="polite"></div>
			<div class="wkcd-controls" role="group" aria-label="Choose what the map shows" data-role="metrics"></div>
			<div class="wkcd-grid">
				<div class="wkcd-mapwrap">
					<div class="wkcd-map" data-role="map" style="height:<?php echo esc_attr( absint( $atts['height'] ) ); ?>px"></div>
					<div class="wkcd-layers" role="group" aria-label="Map layers" data-role="layers"></div>
					<div class="wkcd-legend" data-role="legend"></div>
				</div>
				<aside class="wkcd-detail" data-role="detail" aria-live="polite"></aside>
			</div>
			<div class="wkcd-rank">
				<div class="wkcd-rank-head">
					<h3 class="wkcd-h3" data-role="rank-title">Neighbourhoods ranked</h3>
					<button type="button" class="wkcd-link" data-role="toggle-table" aria-expanded="false">View as table</button>
				</div>
				<div class="wkcd-bars" data-role="bars"></div>
				<div class="wkcd-tablewrap" data-role="table" hidden></div>
			</div>
			<footer class="wkcd-foot" data-role="foot"></footer>
			<div class="wkcd-tip" data-role="tip" role="tooltip" hidden></div>
			<noscript><p>This dashboard needs JavaScript turned on.</p></noscript>
		</section>
		<?php
		return ob_get_clean();
	}
}
