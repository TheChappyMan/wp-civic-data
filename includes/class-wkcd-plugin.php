<?php
/**
 * Caching, daily refresh, REST endpoints and shortcodes.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WKCD_Plugin {

	const OPT_STATUS = 'wkcd_status';
	const CRON_HOOK  = 'wkcd_daily_refresh';
	const LOCK       = 'wkcd_refresh_lock';

	/** Dataset key => option name where its last good copy is stored. */
	const DATASETS = array(
		'neighbourhoods' => 'wkcd_neighbourhoods_data',
		'permits_live'   => 'wkcd_permits_live_data',
		'permit_stats'   => 'wkcd_permit_stats_data',
		'ocp'            => 'wkcd_ocp_data',
	);

	const LABELS = array(
		'neighbourhoods' => 'Neighbourhood map',
		'permits_live'   => 'Building permits (live GIS)',
		'permit_stats'   => 'Building permits (monthly PDFs)',
		'ocp'            => 'Official Community Plan',
	);

	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'refresh' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_shortcode( 'wk_neighbourhood_map', array( __CLASS__, 'shortcode_neighbourhoods' ) );
		add_shortcode( 'wk_building_permits', array( __CLASS__, 'shortcode_permits' ) );
		add_shortcode( 'wk_ocp', array( __CLASS__, 'shortcode_ocp' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_upgrade' ) );
	}

	/**
	 * Updates (by upload or from GitHub) do not run the activation hook,
	 * so queue a refresh whenever the installed version changes.
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'wkcd_version' ) === WKCD_VERSION ) {
			return;
		}
		update_option( 'wkcd_version', WKCD_VERSION, false );
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( strtotime( 'tomorrow 11:00 UTC' ), 'daily', self::CRON_HOOK );
		}
		wp_schedule_single_event( time() + 5, self::CRON_HOOK );
	}

	public static function activate() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			// 3 a.m. Pacific is roughly 11:00 UTC.
			wp_schedule_event( strtotime( 'tomorrow 11:00 UTC' ), 'daily', self::CRON_HOOK );
		}
		wp_schedule_single_event( time() + 5, self::CRON_HOOK );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/** Status for every dataset. Older versions stored one flat status for the map. */
	public static function get_status() {
		$s = get_option( self::OPT_STATUS, array() );
		if ( isset( $s['last_attempt'] ) && ! isset( $s['neighbourhoods'] ) ) {
			$s = array( 'neighbourhoods' => $s );
		}
		return is_array( $s ) ? $s : array();
	}

	/** Pull fresh data from the City. Each dataset keeps its last good copy if its refresh fails. */
	public static function refresh( $only = null ) {
		$lock = get_option( self::LOCK );
		if ( $lock && (int) $lock > time() - 10 * MINUTE_IN_SECONDS ) {
			return new WP_Error( 'wkcd_locked', 'A refresh is already running. Try again in a minute.' );
		}
		delete_option( self::LOCK ); // Clear a stale lock left by a crashed run.
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			return new WP_Error( 'wkcd_locked', 'A refresh is already running. Try again in a minute.' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$status = self::get_status();
		$errors = array();

		foreach ( self::DATASETS as $key => $opt ) {
			if ( $only && $only !== $key ) {
				continue;
			}
			$st                 = $status[ $key ] ?? array();
			$st['last_attempt'] = time();

			try {
				switch ( $key ) {
					case 'neighbourhoods':
						$data = WKCD_Neighbourhoods::build();
						break;
					case 'permits_live':
						$data = WKCD_Permits_Live::build( get_option( self::DATASETS['neighbourhoods'] ) );
						break;
					case 'permit_stats':
						$data = WKCD_Permit_Stats::build();
						break;
					case 'ocp':
						$data = WKCD_OCP::build( get_option( self::DATASETS['neighbourhoods'] ) );
						break;
					default:
						$data = new WP_Error( 'wkcd_unknown', 'Unknown dataset' );
				}
			} catch ( \Throwable $e ) {
				$data = new WP_Error( 'wkcd_exception', $e->getMessage() );
			}

			if ( is_wp_error( $data ) ) {
				$st['last_error'] = $data->get_error_message();
				$errors[]         = $key . ': ' . $st['last_error'];
			} else {
				update_option( $opt, $data, false );
				$st['last_success'] = time();
				$st['last_error']   = '';
				$st['issues']       = $data['issues'] ?? array();
			}
			$status[ $key ] = $st;
		}

		update_option( self::OPT_STATUS, $status, false );
		delete_option( self::LOCK );
		return $errors ? new WP_Error( 'wkcd_partial', implode( ' | ', $errors ) ) : true;
	}

	/**
	 * Cached data only. Public visitors never trigger a City fetch directly;
	 * if nothing is cached yet, a background refresh is queued instead.
	 */
	public static function get_data( $key ) {
		$data = get_option( self::DATASETS[ $key ] );
		if ( empty( $data ) ) {
			$next = wp_next_scheduled( self::CRON_HOOK );
			if ( ! $next || $next - time() > 10 * MINUTE_IN_SECONDS ) {
				wp_schedule_single_event( time() + 10, self::CRON_HOOK );
			}
			return new WP_Error( 'wkcd_empty', 'Data is being prepared.' );
		}
		return $data;
	}

	private static function respond( $data ) {
		if ( is_wp_error( $data ) ) {
			$err = new WP_REST_Response( array( 'error' => 'Data is not available right now.' ), 503 );
			$err->header( 'Retry-After', '120' );
			$err->header( 'Cache-Control', 'no-store' );
			return $err;
		}
		$res = new WP_REST_Response( $data, 200 );
		$res->header( 'Cache-Control', 'public, max-age=600' );
		return $res;
	}

	public static function routes() {
		register_rest_route(
			'wkcd/v1',
			'/neighbourhoods',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => function () {
					return self::respond( self::get_data( 'neighbourhoods' ) );
				},
			)
		);
		register_rest_route(
			'wkcd/v1',
			'/ocp',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => function () {
					$d = self::get_data( 'ocp' );
					if ( ! is_wp_error( $d ) ) {
						$d['content'] = WKCD_OCP::content();
						$d['actuals'] = self::ocp_actuals();
					}
					return self::respond( $d );
				},
			)
		);
		register_rest_route(
			'wkcd/v1',
			'/ocp/search',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'args'                => array(
					'q' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => function ( $v ) {
							return substr( sanitize_text_field( $v ), 0, 60 );
						},
					),
				),
				'callback'            => function ( $req ) {
					$res = new WP_REST_Response( WKCD_OCP::search( $req['q'] ), 200 );
					$res->header( 'Cache-Control', 'public, max-age=3600' );
					return $res;
				},
			)
		);
		register_rest_route(
			'wkcd/v1',
			'/ocp/lookup',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'args'                => array(
					'lat' => array( 'type' => 'number', 'required' => true ),
					'lon' => array( 'type' => 'number', 'required' => true ),
				),
				'callback'            => function ( $req ) {
					$r = WKCD_OCP::lookup( $req['lat'], $req['lon'] );
					if ( is_wp_error( $r ) ) {
						$code = 'wkcd_rate' === $r->get_error_code() ? 429 : ( 'wkcd_bounds' === $r->get_error_code() ? 400 : 503 );
						return new WP_REST_Response( array( 'error' => $r->get_error_message() ), $code );
					}
					$res = new WP_REST_Response( $r, 200 );
					$res->header( 'Cache-Control', 'public, max-age=86400' );
					return $res;
				},
			)
		);
		register_rest_route(
			'wkcd/v1',
			'/permits',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => function () {
					return self::respond( self::assemble_permits() );
				},
			)
		);
	}

	/** Combine the PDF statistics and the live GIS data into what the dashboard needs. */
	/** New homes in building permits issued each year, from the City's monthly summaries. */
	public static function ocp_actuals() {
		$p = self::assemble_permits();
		if ( empty( $p['monthly']['annual'] ) ) {
			return null;
		}
		$years = array();
		foreach ( $p['monthly']['annual'] as $y => $a ) {
			if ( null !== $a['units'] ) {
				$years[ $y ] = array( 'units' => (int) $a['units'], 'through' => (int) $a['through'] );
			}
		}
		ksort( $years );
		return array( 'homes' => $years, 'source' => WKCD_Permit_Stats::PAGE_URL );
	}

	public static function assemble_permits() {
		$stats = get_option( self::DATASETS['permit_stats'] );
		$live  = get_option( self::DATASETS['permits_live'] );
		if ( empty( $stats ) && empty( $live ) ) {
			self::get_data( 'permit_stats' ); // Queues a refresh.
			return new WP_Error( 'wkcd_empty', 'Data is being prepared.' );
		}

		$out = array(
			'updated' => max( $stats['updated'] ?? '', $live['updated'] ?? '' ),
			'source'  => WKCD_Permit_Stats::PAGE_URL,
			'monthly' => null,
			'live'    => null,
		);

		if ( ! empty( $stats['years'] ) ) {
			$series = array(); // year => month => {value, permits, units}
			$groups = array(); // year => group => {value, permits}
			$gmonth = array(); // year => months with a verified breakdown
			$units  = array(); // year => unit type => count
			$latest = array( 0, 0 );

			foreach ( $stats['years'] as $y => $yd ) {
				foreach ( $yd['months'] as $m => $d ) {
					$series[ $y ][ $m ] = array(
						'value'   => $d['value'],
						'permits' => $d['permits'],
						'units'   => $d['units_total'],
					);
					if ( $y > $latest[0] || ( $y === $latest[0] && $m > $latest[1] ) ) {
						$latest = array( (int) $y, (int) $m );
					}
					if ( ! empty( $d['groups'] ) ) {
						$gmonth[ $y ][] = (int) $m;
						foreach ( $d['groups'] as $g => $gv ) {
							$groups[ $y ][ $g ]['value']   = ( $groups[ $y ][ $g ]['value'] ?? 0 ) + $gv['value'];
							$groups[ $y ][ $g ]['permits'] = ( $groups[ $y ][ $g ]['permits'] ?? 0 ) + $gv['permits'];
						}
					}
					foreach ( (array) $d['units'] as $uk => $uv ) {
						$units[ $y ][ $uk ] = ( $units[ $y ][ $uk ] ?? 0 ) + (int) $uv;
					}
				}
			}
			// Fill gaps from the comparison box, but never reach back before the oldest yearly PDF:
			// the oldest reports repeat some rows for earlier years and those figures are unreliable.
			$oldest = min( array_keys( $stats['years'] ) );
			foreach ( $stats['years'] as $y => $yd ) {
				foreach ( $yd['months'] as $m => $d ) {
					foreach ( (array) $d['prior'] as $py => $pv ) {
						if ( $py >= $oldest && ! isset( $series[ $py ][ $m ] ) ) {
							$series[ $py ][ $m ] = array(
								'value'   => $pv['value'],
								'permits' => $pv['permits'],
								'units'   => null,
								'from'    => 'comparison',
							);
						}
					}
				}
			}
			ksort( $series );
			foreach ( $series as &$s ) {
				ksort( $s );
			}
			unset( $s );

			// Same-period comparison straight from the latest page.
			list( $ly, $lm ) = $latest;
			$latest_page     = $stats['years'][ $ly ]['months'][ $lm ];
			$prev            = $latest_page['prior'][ $ly - 1 ] ?? null;
			$ytd_units       = 0;
			$ytd_units_prev  = 0;
			$have_prev_units = true;
			for ( $m = 1; $m <= $lm; $m++ ) {
				$ytd_units += (int) ( $series[ $ly ][ $m ]['units'] ?? 0 );
				if ( isset( $series[ $ly - 1 ][ $m ]['units'] ) && null !== $series[ $ly - 1 ][ $m ]['units'] ) {
					$ytd_units_prev += (int) $series[ $ly - 1 ][ $m ]['units'];
				} else {
					$have_prev_units = false;
				}
			}

			// Annual totals use the City's own year-to-date figures (they include later revisions),
			// taken from the latest month available for each year.
			$annual = array();
			foreach ( $series as $y => $months ) {
				$ytd   = null;
				$own   = $stats['years'][ $y ]['months'] ?? array();
				if ( $own ) {
					$last = max( array_keys( $own ) );
					$ytd  = array( $own[ $last ]['ytd_value'], $own[ $last ]['ytd_permits'], $last );
				} else {
					// Year known only from a later PDF's comparison box.
					foreach ( $stats['years'] as $ly2 => $yd2 ) {
						if ( $ly2 <= $y ) {
							continue;
						}
						$last = max( array_keys( $yd2['months'] ) );
						if ( isset( $yd2['months'][ $last ]['prior'][ $y ] ) && ( ! $ytd || $last > $ytd[2] ) ) {
							$pv  = $yd2['months'][ $last ]['prior'][ $y ];
							$ytd = array( $pv['ytd_value'], $pv['ytd_permits'], $last );
						}
					}
				}
				$units       = 0;
				// Only total homes for a year when every month up to the total's last month is known.
				$units_known = $ytd && count( $months ) >= (int) $ytd[2];
				foreach ( $months as $d ) {
					if ( null === $d['units'] ) {
						$units_known = false;
					} else {
						$units += $d['units'];
					}
				}
				$annual[ $y ] = array(
					'value'   => $ytd ? $ytd[0] : null,
					'permits' => $ytd ? $ytd[1] : null,
					'through' => $ytd ? $ytd[2] : null, // Last month the total covers.
					'units'   => $units_known ? $units : null,
				);
			}

			$out['monthly'] = array(
				'latest'   => array( 'year' => $ly, 'month' => $lm ),
				'ytd'      => array(
					'value'          => $latest_page['ytd_value'],
					'permits'        => $latest_page['ytd_permits'],
					'units'          => $ytd_units,
					'prev_value'     => $prev['ytd_value'] ?? null,
					'prev_permits'   => $prev['ytd_permits'] ?? null,
					'prev_units'     => $have_prev_units ? $ytd_units_prev : null,
				),
				'series'   => $series,
				'annual'   => $annual,
				'groups'   => $groups,
				'g_months' => $gmonth,
				'units'    => $units,
				'pdfs'     => array_map(
					function ( $yd ) {
						return $yd['url'] ?? '';
					},
					$stats['years']
				),
			);
		}

		if ( ! empty( $live ) ) {
			$out['live'] = $live;
		}
		return $out;
	}

	public static function register_assets() {
		wp_register_style( 'wkcd-leaflet', WKCD_URL . 'assets/leaflet/leaflet.css', array(), '1.9.4' );
		wp_register_script( 'wkcd-leaflet', WKCD_URL . 'assets/leaflet/leaflet.js', array(), '1.9.4', true );
		wp_register_style( 'wkcd-map', WKCD_URL . 'assets/wkcd-map.css', array( 'wkcd-leaflet' ), WKCD_VERSION );
		wp_register_script( 'wkcd-map', WKCD_URL . 'assets/wkcd-map.js', array( 'wkcd-leaflet' ), WKCD_VERSION, true );
		wp_register_script( 'wkcd-permits', WKCD_URL . 'assets/wkcd-permits.js', array( 'wkcd-leaflet' ), WKCD_VERSION, true );
		wp_register_script( 'wkcd-ocp', WKCD_URL . 'assets/wkcd-ocp.js', array( 'wkcd-leaflet' ), WKCD_VERSION, true );
	}

	/**
	 * REST URL with a version tag from the data's last refresh, so browsers and page caches
	 * fetch fresh data as soon as it is rebuilt instead of keeping an old copy for an hour.
	 */
	private static function data_url( $route, $keys ) {
		$tag = '';
		foreach ( (array) $keys as $k ) {
			$d    = get_option( self::DATASETS[ $k ] );
			$tag .= is_array( $d ) ? ( $d['updated'] ?? '' ) : '';
		}
		return add_query_arg( 'v', substr( md5( $tag . WKCD_VERSION ), 0, 10 ), rest_url( $route ) );
	}

	private static function enqueue( $script ) {
		if ( ! wp_style_is( 'wkcd-map', 'registered' ) ) {
			self::register_assets();
		}
		wp_enqueue_style( 'wkcd-map' );
		wp_enqueue_script( $script );
	}

	public static function shortcode_neighbourhoods( $atts ) {
		$atts = shortcode_atts(
			array(
				'title'  => 'West Kelowna Neighbourhoods',
				'height' => '520',
			),
			$atts,
			'wk_neighbourhood_map'
		);
		self::enqueue( 'wkcd-map' );
		$id = 'wkcd-' . wp_rand( 1000, 999999 );

		ob_start();
		?>
		<section class="wkcd" id="<?php echo esc_attr( $id ); ?>"
			data-endpoint="<?php echo esc_url( self::data_url( 'wkcd/v1/neighbourhoods', 'neighbourhoods' ) ); ?>"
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

	public static function shortcode_permits( $atts ) {
		$atts = shortcode_atts(
			array(
				'title'  => 'West Kelowna Building Permits',
				'height' => '480',
			),
			$atts,
			'wk_building_permits'
		);
		self::enqueue( 'wkcd-permits' );
		$id = 'wkcd-' . wp_rand( 1000, 999999 );

		ob_start();
		?>
		<section class="wkcd wkcd-permits" id="<?php echo esc_attr( $id ); ?>"
			data-endpoint="<?php echo esc_url( self::data_url( 'wkcd/v1/permits', array( 'permit_stats', 'permits_live' ) ) ); ?>"
			data-height="<?php echo esc_attr( absint( $atts['height'] ) ); ?>"
			aria-label="<?php echo esc_attr( $atts['title'] ); ?>">
			<header class="wkcd-head">
				<h2 class="wkcd-title"><?php echo esc_html( $atts['title'] ); ?></h2>
				<p class="wkcd-sub" data-role="sub">Permits issued, construction value and new homes, from the City of West Kelowna's monthly building statistics and permit records.</p>
			</header>
			<div class="wkcd-kpis" data-role="kpis" aria-live="polite"></div>

			<div class="wkcd-block">
				<div class="wkcd-rank-head">
					<h3 class="wkcd-h3" data-role="month-title">Month by month</h3>
					<div class="wkcd-controls" role="group" aria-label="Choose a measure" data-role="metrics"></div>
				</div>
				<div class="wkcd-chart" data-role="months"></div>
				<div class="wkcd-legend" data-role="months-legend"></div>
			</div>

			<div class="wkcd-block">
				<h3 class="wkcd-h3" data-role="year-title">Year by year</h3>
				<div class="wkcd-chart" data-role="years"></div>
			</div>

			<div class="wkcd-block">
				<h3 class="wkcd-h3" data-role="group-title">What is being built</h3>
				<div class="wkcd-bars" data-role="groups"></div>
				<p class="wkcd-note" data-role="group-note"></p>
			</div>

			<div class="wkcd-block" data-role="live-block">
				<h3 class="wkcd-h3">Active permits right now</h3>
				<p class="wkcd-note">Permits in review, plus permits issued in the last two years that are not yet finaled.</p>
				<div class="wkcd-pipeline" data-role="pipeline"></div>
				<div class="wkcd-grid">
					<div class="wkcd-mapwrap">
						<div class="wkcd-map" data-role="map" style="height:<?php echo esc_attr( absint( $atts['height'] ) ); ?>px"></div>
						<div class="wkcd-layers" role="group" aria-label="Map layers" data-role="layers"></div>
					</div>
					<aside class="wkcd-detail" data-role="detail"></aside>
				</div>
			</div>

			<div class="wkcd-block">
				<div class="wkcd-rank-head">
					<h3 class="wkcd-h3">Monthly figures</h3>
					<button type="button" class="wkcd-link" data-role="toggle-table" aria-expanded="false">View as table</button>
				</div>
				<div class="wkcd-tablewrap" data-role="table" hidden></div>
			</div>

			<footer class="wkcd-foot" data-role="foot"></footer>
			<div class="wkcd-tip" data-role="tip" role="tooltip" hidden></div>
			<noscript><p>This dashboard needs JavaScript turned on.</p></noscript>
		</section>
		<?php
		return ob_get_clean();
	}

	public static function shortcode_ocp( $atts ) {
		$atts = shortcode_atts(
			array(
				'title'  => 'West Kelowna Official Community Plan',
				'height' => '560',
			),
			$atts,
			'wk_ocp'
		);
		self::enqueue( 'wkcd-ocp' );
		$id = 'wkcd-' . wp_rand( 1000, 999999 );

		ob_start();
		?>
		<section class="wkcd wkcd-ocp" id="<?php echo esc_attr( $id ); ?>"
			data-endpoint="<?php echo esc_url( self::data_url( 'wkcd/v1/ocp', array( 'ocp', 'permit_stats' ) ) ); ?>"
			data-search="<?php echo esc_url( rest_url( 'wkcd/v1/ocp/search' ) ); ?>"
			data-lookup="<?php echo esc_url( rest_url( 'wkcd/v1/ocp/lookup' ) ); ?>"
			aria-label="<?php echo esc_attr( $atts['title'] ); ?>">
			<header class="wkcd-head">
				<h2 class="wkcd-title"><?php echo esc_html( $atts['title'] ); ?></h2>
				<p class="wkcd-sub">What the City's Official Community Plan says about land use, growth and protected areas, built from the City of West Kelowna's public map data. This is an independent resident tool, not an official City consultation.</p>
			</header>
			<div class="wkcd-kpis" data-role="kpis" aria-live="polite"></div>

			<div class="wkcd-block wkcd-lookup">
				<h3 class="wkcd-h3">Look up an address</h3>
				<div class="wkcd-search">
					<label for="<?php echo esc_attr( $id ); ?>-q" class="wkcd-sr">Address</label>
					<input type="search" id="<?php echo esc_attr( $id ); ?>-q" data-role="q" placeholder="Start typing an address, e.g. 2760 Cameron Rd" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="<?php echo esc_attr( $id ); ?>-list" aria-autocomplete="list">
					<ul class="wkcd-suggest" id="<?php echo esc_attr( $id ); ?>-list" role="listbox" data-role="suggest" hidden></ul>
				</div>
				<div class="wkcd-result" data-role="result" aria-live="polite"></div>
			</div>

			<div class="wkcd-block">
				<div class="wkcd-rank-head">
					<h3 class="wkcd-h3">Land use map</h3>
					<div class="wkcd-controls" role="group" aria-label="Map view" data-role="views"></div>
				</div>
				<div class="wkcd-grid">
					<div class="wkcd-mapwrap">
						<div class="wkcd-map" data-role="map" style="height:<?php echo esc_attr( absint( $atts['height'] ) ); ?>px"></div>
						<div class="wkcd-legend" data-role="legend"></div>
						<div class="wkcd-layers" role="group" aria-label="Map layers" data-role="layers"></div>
					</div>
					<aside class="wkcd-detail" data-role="detail" aria-live="polite"></aside>
				</div>
			</div>

			<div class="wkcd-block">
				<div class="wkcd-rank-head">
					<h3 class="wkcd-h3" data-role="breakdown-title">How land is designated</h3>
					<label class="wkcd-select-wrap">Area <select data-role="area"></select></label>
				</div>
				<div class="wkcd-bars" data-role="bars"></div>
				<p class="wkcd-note" data-role="bars-note"></p>
			</div>

			<div class="wkcd-block">
				<h3 class="wkcd-h3">What changed from the previous OCP</h3>
				<p class="wkcd-note" data-role="change-note"></p>
				<div class="wkcd-tablewrap" data-role="changes"></div>
			</div>

			<div class="wkcd-block">
				<h3 class="wkcd-h3">Growth areas and protections</h3>
				<div class="wkcd-pipeline" data-role="coverage"></div>
			</div>

			<div class="wkcd-block">
				<h3 class="wkcd-h3">What each land use designation means</h3>
				<p class="wkcd-note">Plain-language summaries of the OCP's land use table. Open one to see its purpose, the uses it supports and its maximum height.</p>
				<div class="wkcd-explain" data-role="explain"></div>
			</div>

			<div class="wkcd-block">
				<h3 class="wkcd-h3">Growth the OCP plans for</h3>
				<div class="wkcd-targets" data-role="targets"></div>
			</div>

			<div class="wkcd-block">
				<h3 class="wkcd-h3">OCP maps and documents</h3>
				<div data-role="docs"></div>
			</div>

			<footer class="wkcd-foot" data-role="foot"></footer>
			<div class="wkcd-tip" data-role="tip" role="tooltip" hidden></div>
			<noscript><p>This dashboard needs JavaScript turned on.</p></noscript>
		</section>
		<?php
		return ob_get_clean();
	}
}
