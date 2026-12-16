<?php
/**
 * Official Community Plan explorer data, from the City of West Kelowna's public GIS services.
 *
 * Daily build (cached):
 *  - OCP Land Use Bylaw 300 (current) and Bylaw 100 (previous) designations
 *  - OCP centres, growth boundary, ALR, business park, development permit areas
 *  - Civic addresses (for the address search)
 *  - A 1 hectare sample grid across the city, used for coverage percentages,
 *    land use by neighbourhood and the old-versus-new comparison.
 *
 * Address lookups ask the City's map server what applies at one point (three requests),
 * cached for a day and rate limited per visitor.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WKCD_OCP {

	const OPT_ADDR = 'wkcd_ocp_addresses';

	/** Land use groups shared by both bylaws. Order is the legend order. */
	const GROUPS = array(
		'low'        => array( 'label' => 'Low density residential', 'color' => '#f2a600' ),
		'growth'     => array( 'label' => 'Multi-family and centres', 'color' => '#ec4647' ),
		'employment' => array( 'label' => 'Commercial, industrial and institutional', 'color' => '#257de0' ),
		'parks'      => array( 'label' => 'Parks and natural areas', 'color' => '#008a17' ),
		'rural'      => array( 'label' => 'Agriculture, rural and resource', 'color' => '#00b894' ),
		'cda'        => array( 'label' => 'Comprehensive development areas', 'color' => '#bdb5ae' ),
	);

	/** Bylaw 300 (current) code => group. */
	const MAP_300 = array(
		'LDR' => 'low',
		'MDR' => 'growth', 'BUC' => 'growth', 'GNC' => 'growth', 'GPNC' => 'growth', 'LHNC' => 'growth',
		'RVNC' => 'growth', 'SSNC' => 'growth', 'WUC-CC' => 'growth', 'WUC-MUC' => 'growth', 'WUC-RS' => 'growth',
		'C' => 'employment', 'TC' => 'employment', 'BP' => 'employment', 'IND' => 'employment', 'INS' => 'employment',
		'NPP' => 'parks',
		'AG' => 'rural', 'RR' => 'rural', 'RL' => 'rural',
		'CDA' => 'cda',
	);

	/** Bylaw 100 (previous) code => group. */
	const MAP_100 = array(
		'SFR' => 'low', 'WCLDR' => 'low',
		'LDMF' => 'growth', 'MDMF' => 'growth', 'CCMF' => 'growth', 'MU' => 'growth',
		'C' => 'employment', 'TC' => 'employment', 'BP' => 'employment', 'IND' => 'employment', 'INST' => 'employment',
		'PNA' => 'parks',
		'AG' => 'rural', 'RR' => 'rural', 'RL' => 'rural',
		'CDA' => 'cda',
	);

	/** Development permit area layers in the OpenData service. */
	const DPA = array(
		16 => 'Slope',
		17 => 'Aquatic ecosystem',
		18 => 'Wildfire interface',
		19 => 'Form and character',
		20 => 'Terrestrial ecosystem',
	);

	/* --------------------------------------------------------------------- */

	private static function fetch( $service, $layer, $fields, $offset = null ) {
		$args = array(
			'where'             => '1=1',
			'outFields'         => $fields,
			'outSR'             => '4326',
			'geometryPrecision' => '5',
			'f'                 => 'geojson',
		);
		if ( $offset ) {
			$args['maxAllowableOffset'] = $offset;
		}
		$url = add_query_arg( $args, apply_filters( 'wkcd_service_root', WKCD_Neighbourhoods::ROOT ) . $service . '/MapServer/' . intval( $layer ) . '/query' );
		$res = wp_remote_get(
			$url,
			array(
				'timeout'             => 60,
				'redirection'         => 0,
				'limit_response_size' => 25 * MB_IN_BYTES,
				'user-agent'          => 'WK-Civic-Data/' . WKCD_VERSION . '; ' . home_url(),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return new WP_Error( 'wkcd_http', sprintf( 'City GIS %s/%d returned HTTP %d', $service, $layer, wp_remote_retrieve_response_code( $res ) ) );
		}
		$d = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $d ) || isset( $d['error'] ) || ! isset( $d['features'] ) ) {
			return new WP_Error( 'wkcd_json', sprintf( 'City GIS %s/%d returned unexpected data', $service, $layer ) );
		}
		return $d;
	}

	private static function index( $features ) {
		$out = array();
		foreach ( $features as $f ) {
			if ( empty( $f['geometry'] ) ) {
				continue;
			}
			$out[] = array(
				'geom' => $f['geometry'],
				'bbox' => WKCD_Geo::bbox( $f['geometry'] ),
				'p'    => $f['properties'] ?? array(),
			);
		}
		return $out;
	}

	private static function hit( $idx, $p ) {
		foreach ( $idx as $k => $o ) {
			if ( WKCD_Geo::in_bbox( $p, $o['bbox'] ) && WKCD_Geo::contains( $o['geom'], $p ) ) {
				return $k;
			}
		}
		return -1;
	}

	private static function code( $v ) {
		return strtoupper( trim( (string) $v ) );
	}

	/* --------------------------------------------------------------------- */

	public static function build( $neighbourhoods = null ) {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$lu300 = self::fetch( 'OCPReview', 8, 'Code,Description,Shape.STArea()', 0.0001 );
		if ( is_wp_error( $lu300 ) ) {
			return $lu300;
		}
		$lu100 = self::fetch( 'OCPReview', 9, 'OCP_CODE,Description', 0.0001 );
		if ( is_wp_error( $lu100 ) ) {
			return $lu100;
		}
		$city = self::fetch( 'OpenData', 23, 'OBJECTID', 0.0002 );
		if ( is_wp_error( $city ) ) {
			return $city;
		}
		$centres = self::fetch( 'OCPReview', 1, 'Name,Type', 0.0001 );
		$growth  = self::fetch( 'OCPReview', 5, 'Name', 0.0001 );
		$alr     = self::fetch( 'OCPReview', 4, 'STATUS', 0.0002 );
		$bpark   = self::fetch( 'OCPReview', 6, 'Name', 0.0001 );
		$dpa     = array();
		foreach ( self::DPA as $id => $name ) {
			if ( 16 === $id ) {
				continue; // Slope area is too detailed to map or sample; the address lookup still checks it.
			}
			$dpa[ $id ] = self::fetch( 'OpenData', $id, 'AREA_NAME', 0.0003 );
		}
		// If any layer failed, keep yesterday's complete data rather than saving a partial set.
		foreach ( array_merge( array( $centres, $growth, $alr, $bpark ), array_values( $dpa ) ) as $layer ) {
			if ( is_wp_error( $layer ) ) {
				return $layer;
			}
		}
		$apps = self::applications();
		if ( is_wp_error( $apps ) ) {
			return $apps;
		}

		// Addresses for the search box.
		$addr = self::fetch( 'OpenData', 0, 'PREFIX,NAME,TYPE,CIVIC_TEXT,ADDR_NBR' );
		if ( ! is_wp_error( $addr ) ) {
			self::store_addresses( $addr['features'] );
		}
		unset( $addr );

		$empty = array( 'features' => array() );
		$out   = self::compute(
			$lu300,
			$lu100,
			$city,
			is_wp_error( $centres ) ? $empty : $centres,
			is_wp_error( $growth ) ? $empty : $growth,
			is_wp_error( $alr ) ? $empty : $alr,
			is_wp_error( $bpark ) ? $empty : $bpark,
			array_map(
				function ( $d ) use ( $empty ) {
					return is_wp_error( $d ) ? $empty : $d;
				},
				$dpa
			),
			$neighbourhoods
		);
		if ( is_array( $out ) ) {
			$out['apps'] = $apps;
		}
		return $out;
	}

	/** Plain-language OCP content (designations, development permit areas, targets, schedules). */
	public static function content() {
		static $c = null;
		if ( null === $c ) {
			$c = include WKCD_DIR . 'includes/ocp-content.php';
		}
		return $c;
	}

	/**
	 * Open development applications from the City's map.
	 * Each row: [lat, lon, type, status, summary, file number, date entered (Y-m-d)].
	 */
	public static function applications() {
		$rows = array();
		$seen = array();
		for ( $layer = 0; $layer <= 12; $layer++ ) {
			$d = self::fetch( 'WM_DevelopmentApplications', $layer, 'WKFileNo,Type,Status,PublicNotSummary,dateEntered' );
			if ( is_wp_error( $d ) ) {
				return $d;
			}
			foreach ( $d['features'] as $f ) {
				$c = $f['geometry']['coordinates'] ?? null;
				if ( ( $f['geometry']['type'] ?? '' ) !== 'Point' || ! is_array( $c ) ) {
					continue;
				}
				$p    = $f['properties'] ?? array();
				$file = sanitize_text_field( (string) ( $p['WKFileNo'] ?? '' ) );
				$type = sanitize_text_field( (string) ( $p['Type'] ?? '' ) );
				$key  = $file . '|' . $type;
				if ( '' !== $file && isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$sum          = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) ( $p['PublicNotSummary'] ?? '' ) ) ) );
				if ( strlen( $sum ) > 400 ) {
					$sum = substr( $sum, 0, 397 ) . '...';
				}
				$date   = is_numeric( $p['dateEntered'] ?? null ) ? gmdate( 'Y-m-d', (int) ( $p['dateEntered'] / 1000 ) ) : '';
				$rows[] = array(
					round( (float) $c[1], 5 ),
					round( (float) $c[0], 5 ),
					$type,
					sanitize_text_field( (string) ( $p['Status'] ?? '' ) ),
					sanitize_text_field( $sum ),
					$file,
					$date,
				);
			}
		}
		return $rows;
	}

	private static function store_addresses( $features ) {
		$list = array();
		$seen = array();
		foreach ( $features as $f ) {
			if ( empty( $f['geometry']['coordinates'] ) || 'Point' !== ( $f['geometry']['type'] ?? '' ) ) {
				continue;
			}
			$a   = $f['properties'];
			$num = trim( (string) ( $a['CIVIC_TEXT'] ?? '' ) );
			if ( '' === $num || 'null' === strtolower( $num ) ) {
				$num = trim( (string) ( $a['ADDR_NBR'] ?? '' ) );
			}
			$parts = array();
			foreach ( array( $num, $a['PREFIX'] ?? '', $a['NAME'] ?? '', $a['TYPE'] ?? '' ) as $p ) {
				$p = trim( (string) $p );
				if ( '' !== $p && 'null' !== strtolower( $p ) ) {
					$parts[] = $p;
				}
			}
			if ( count( $parts ) < 2 ) {
				continue;
			}
			$label = strtoupper( preg_replace( '/\s+/', ' ', implode( ' ', $parts ) ) );
			if ( isset( $seen[ $label ] ) ) {
				continue;
			}
			$seen[ $label ] = true;
			$c              = $f['geometry']['coordinates'];
			$list[]         = array( $label, round( $c[1], 5 ), round( $c[0], 5 ) );
		}
		update_option( self::OPT_ADDR, $list, false );
	}

	public static function compute( $lu300, $lu100, $city, $centres, $growth, $alr, $bpark, $dpa, $neighbourhoods = null ) {
		$i300 = self::index( $lu300['features'] );
		$i100 = self::index( $lu100['features'] );
		$icty = self::index( $city['features'] );
		$icen = self::index( $centres['features'] );
		$igro = self::index( $growth['features'] );
		$ialr = self::index( $alr['features'] );
		$idpa = array();
		foreach ( $dpa as $id => $d ) {
			$idpa[ $id ] = self::index( $d['features'] );
		}
		$ihood = array();
		if ( $neighbourhoods && ! empty( $neighbourhoods['neighbourhoods']['features'] ) ) {
			foreach ( $neighbourhoods['neighbourhoods']['features'] as $f ) {
				$ihood[] = array( 'geom' => $f['geometry'], 'bbox' => WKCD_Geo::bbox( $f['geometry'] ), 'p' => array( 'name' => $f['properties']['name'] ) );
			}
		}

		// Designation areas from the City's own polygon areas (square metres in UTM).
		$desig = array();
		foreach ( $lu300['features'] as $f ) {
			$code = self::code( $f['properties']['Code'] ?? '' );
			if ( '' === $code ) {
				continue;
			}
			if ( ! isset( $desig[ $code ] ) ) {
				$desig[ $code ] = array(
					'code'  => $code,
					'name'  => sanitize_text_field( (string) ( $f['properties']['Description'] ?? $code ) ),
					'group' => self::MAP_300[ $code ] ?? 'cda',
					'ha'    => 0.0,
				);
			}
			$m2 = WKCD_Geo::num( $f['properties']['Shape.STArea()'] ?? 0 );
			// Fall back to measuring the shape if the City's area field is missing.
			$desig[ $code ]['ha'] += $m2 > 0 ? $m2 / 10000 : WKCD_Geo::area_km2( $f['geometry'] ) * 100;
		}
		$desig100 = array();
		foreach ( $lu100['features'] as $f ) {
			$code = self::code( $f['properties']['OCP_CODE'] ?? '' );
			if ( '' !== $code && ! isset( $desig100[ $code ] ) ) {
				$desig100[ $code ] = sanitize_text_field( (string) ( $f['properties']['Description'] ?? $code ) );
			}
		}

		// 1 hectare sample grid over the city.
		$cb = array( 180, 90, -180, -90 );
		foreach ( $icty as $c ) {
			$cb = array( min( $cb[0], $c['bbox'][0] ), min( $cb[1], $c['bbox'][1] ), max( $cb[2], $c['bbox'][2] ), max( $cb[3], $c['bbox'][3] ) );
		}
		$dlat  = 100 / 110574;                                                // 100 m
		$dlon  = 100 / ( 111320 * cos( deg2rad( ( $cb[1] + $cb[3] ) / 2 ) ) ); // 100 m
		$cells = 0;
		$cover = array( 'growth' => 0, 'alr' => 0, 'centres' => 0 );
		foreach ( $idpa as $id => $ix ) {
			$cover[ 'dpa' . $id ] = 0;
		}
		$trans    = array(); // "old>new" group => ha
		$trans_c  = array(); // "OLDCODE>NEWCODE" => ha, only where the group changed
		$by_hood  = array(); // hood => code => ha
		$poly_chg = array(); // 300 polygon index => array( changed, total )

		for ( $y = $cb[1] + $dlat / 2; $y < $cb[3]; $y += $dlat ) {
			for ( $x = $cb[0] + $dlon / 2; $x < $cb[2]; $x += $dlon ) {
				$p = array( $x, $y );
				if ( self::hit( $icty, $p ) < 0 ) {
					continue;
				}
				$cells++;
				$k3 = self::hit( $i300, $p );
				$k1 = self::hit( $i100, $p );
				$c3 = $k3 >= 0 ? self::code( $i300[ $k3 ]['p']['Code'] ?? '' ) : '';
				$c1 = $k1 >= 0 ? self::code( $i100[ $k1 ]['p']['OCP_CODE'] ?? '' ) : '';
				$g3 = '' !== $c3 ? ( self::MAP_300[ $c3 ] ?? 'cda' ) : '';
				$g1 = '' !== $c1 ? ( self::MAP_100[ $c1 ] ?? 'cda' ) : '';
				if ( $g3 && $g1 ) {
					$key           = $g1 . '>' . $g3;
					$trans[ $key ] = ( $trans[ $key ] ?? 0 ) + 1;
					if ( $g1 !== $g3 ) {
						$ck             = $c1 . '>' . $c3;
						$trans_c[ $ck ] = ( $trans_c[ $ck ] ?? 0 ) + 1;
					}
					$poly_chg[ $k3 ][0] = ( $poly_chg[ $k3 ][0] ?? 0 ) + ( $g1 !== $g3 ? 1 : 0 );
					$poly_chg[ $k3 ][1] = ( $poly_chg[ $k3 ][1] ?? 0 ) + 1;
				}
				if ( $ihood && '' !== $c3 ) {
					$h = self::hit( $ihood, $p );
					if ( $h >= 0 ) {
						$hn                     = $ihood[ $h ]['p']['name'];
						$by_hood[ $hn ][ $c3 ]  = ( $by_hood[ $hn ][ $c3 ] ?? 0 ) + 1;
					}
				}
				if ( self::hit( $igro, $p ) >= 0 ) {
					$cover['growth']++;
				}
				if ( self::hit( $ialr, $p ) >= 0 ) {
					$cover['alr']++;
				}
				if ( self::hit( $icen, $p ) >= 0 ) {
					$cover['centres']++;
				}
				foreach ( $idpa as $id => $ix ) {
					if ( $ix && self::hit( $ix, $p ) >= 0 ) {
						$cover[ 'dpa' . $id ]++;
					}
				}
			}
		}

		// Map features for the current bylaw, flagged where the land use group changed.
		$features = array();
		foreach ( $i300 as $k => $o ) {
			$code       = self::code( $o['p']['Code'] ?? '' );
			$chg        = $poly_chg[ $k ] ?? array( 0, 0 );
			$features[] = array(
				'type'       => 'Feature',
				'geometry'   => $o['geom'],
				'properties' => array(
					'c' => $code,
					'g' => self::MAP_300[ $code ] ?? 'cda',
					'x' => $chg[1] > 0 && $chg[0] / $chg[1] >= 0.5 ? 1 : 0, // Group changed from the previous OCP.
				),
			);
		}

		$slim = function ( $d, $prop = null ) {
			$out = array();
			foreach ( $d['features'] as $f ) {
				if ( empty( $f['geometry'] ) ) {
					continue;
				}
				$out[] = array(
					'type'       => 'Feature',
					'geometry'   => $f['geometry'],
					'properties' => $prop ? array( 'n' => sanitize_text_field( (string) ( $f['properties'][ $prop ] ?? '' ) ) ) : new stdClass(),
				);
			}
			return array( 'type' => 'FeatureCollection', 'features' => $out );
		};

		$layers = array(
			'centres' => $slim( $centres, 'Name' ),
			'growth'  => $slim( $growth ),
			'alr'     => $slim( $alr ),
			'bpark'   => $slim( $bpark ),
			'city'    => $slim( $city ),
		);
		foreach ( $dpa as $id => $d ) {
			$layers[ 'dpa' . $id ] = $slim( $d );
		}

		$pct = function ( $n ) use ( $cells ) {
			return $cells ? round( $n / $cells * 100, 1 ) : 0;
		};
		$coverage = array(
			'growth'  => $pct( $cover['growth'] ),
			'alr'     => $pct( $cover['alr'] ),
			'centres' => $pct( $cover['centres'] ),
		);
		foreach ( $idpa as $id => $ix ) {
			$coverage[ 'dpa' . $id ] = $pct( $cover[ 'dpa' . $id ] );
		}

		foreach ( $desig as &$d ) {
			$d['ha'] = round( $d['ha'], 1 );
		}
		unset( $d );
		uasort(
			$desig,
			function ( $a, $b ) {
				return $b['ha'] <=> $a['ha'];
			}
		);
		$changed = 0;
		foreach ( $trans as $k => $v ) {
			list( $from, $to ) = explode( '>', $k );
			if ( $from !== $to ) {
				$changed += $v;
			}
		}
		arsort( $trans );
		arsort( $trans_c );
		$trans_c = array_slice( $trans_c, 0, 25, true );
		ksort( $by_hood );

		return array(
			'updated'      => gmdate( 'c' ),
			'groups'       => self::GROUPS,
			'designations' => array_values( $desig ),
			'prev_names'   => $desig100,
			'city_ha'      => $cells,
			'coverage'     => $coverage,
			'dpa_names'    => self::DPA,
			'changed_ha'   => $changed,
			'compared_ha'  => array_sum( $trans ),
			'transitions'  => $trans,
			'transitions_codes' => $trans_c,
			'by_hood'      => $by_hood,
			'landuse'      => array( 'type' => 'FeatureCollection', 'features' => $features ),
			'layers'       => $layers,
		);
	}

	/* --------------------------------------------------------------------- */
	/* Address search and point lookup                                       */
	/* --------------------------------------------------------------------- */

	public static function search( $q ) {
		$q = strtoupper( preg_replace( '/[^A-Za-z0-9 \-]/', ' ', (string) $q ) );
		$q = trim( preg_replace( '/\s+/', ' ', $q ) );
		if ( strlen( $q ) < 3 ) {
			return array();
		}
		$tokens = explode( ' ', $q );
		$list   = get_option( self::OPT_ADDR, array() );
		$hits   = array();
		foreach ( $list as $a ) {
			$label = ' ' . str_replace( '-', ' ', $a[0] ) . ' '; // "12-2528 MAIN ST" also matches "2528 main".
			$ok    = true;
			foreach ( $tokens as $i => $t ) {
				// The first token must start a word; later tokens can match anywhere in a word.
				if ( false === strpos( $label, ( 0 === $i ? ' ' : '' ) . $t ) ) {
					$ok = false;
					break;
				}
			}
			if ( $ok ) {
				$hits[] = $a;
				if ( count( $hits ) >= 40 ) {
					break;
				}
			}
		}
		usort(
			$hits,
			function ( $a, $b ) {
				return strlen( $a[0] ) <=> strlen( $b[0] ) ?: strcmp( $a[0], $b[0] );
			}
		);
		return array_map(
			function ( $a ) {
				return array( 'label' => ucwords( strtolower( $a[0] ) ), 'lat' => $a[1], 'lon' => $a[2] );
			},
			array_slice( $hits, 0, 8 )
		);
	}

	/** Allow 30 lookups per 10 minutes per visitor. */
	public static function rate_ok() {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'x';
		$key = 'wkcd_rl_' . md5( $ip . wp_salt( 'nonce' ) );
		$n   = (int) get_transient( $key );
		if ( $n >= 30 ) {
			return false;
		}
		set_transient( $key, $n + 1, 10 * MINUTE_IN_SECONDS );
		return true;
	}

	private static function identify( $service, $layers, $lat, $lon ) {
		$url = add_query_arg(
			array(
				'geometry'       => $lon . ',' . $lat,
				'geometryType'   => 'esriGeometryPoint',
				'sr'             => '4326',
				'layers'         => 'all:' . $layers,
				'tolerance'      => '0',
				'mapExtent'      => ( $lon - 0.01 ) . ',' . ( $lat - 0.01 ) . ',' . ( $lon + 0.01 ) . ',' . ( $lat + 0.01 ),
				'imageDisplay'   => '400,400,96',
				'returnGeometry' => 'false',
				'f'              => 'json',
			),
			apply_filters( 'wkcd_service_root', WKCD_Neighbourhoods::ROOT ) . $service . '/MapServer/identify'
		);
		$res = wp_remote_get( $url, array( 'timeout' => 8, 'redirection' => 0, 'limit_response_size' => 2 * MB_IN_BYTES ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		$d = json_decode( wp_remote_retrieve_body( $res ), true );
		return isset( $d['results'] ) && is_array( $d['results'] ) ? $d['results'] : null;
	}

	public static function lookup( $lat, $lon ) {
		$lat = round( (float) $lat, 5 );
		$lon = round( (float) $lon, 5 );
		// Only points in and around West Kelowna.
		if ( $lat < 49.75 || $lat > 49.98 || $lon < -119.85 || $lon > -119.45 ) {
			return new WP_Error( 'wkcd_bounds', 'That point is outside West Kelowna.' );
		}
		$ck     = 'wkcd_ocp_' . md5( $lat . ',' . $lon . '|' . WKCD_VERSION );
		$cached = get_transient( $ck );
		if ( false !== $cached ) {
			return $cached;
		}
		if ( ! self::rate_ok() ) {
			return new WP_Error( 'wkcd_rate', 'Too many lookups. Please wait a few minutes and try again.' );
		}

		// When the City's map server is down, answer quickly instead of making every visitor wait.
		if ( get_transient( 'wkcd_gis_down' ) ) {
			return new WP_Error( 'wkcd_gis', 'The City map service is not responding right now.' );
		}
		$a = self::identify( 'OCPReview', '1,4,5,6,8,9', $lat, $lon );
		if ( null === $a ) {
			set_transient( 'wkcd_gis_down', 1, 3 * MINUTE_IN_SECONDS );
			return new WP_Error( 'wkcd_gis', 'The City map service is not responding right now.' );
		}
		$b = self::identify( 'OpenData', '13,14,16,17,18,19,20', $lat, $lon );
		$c = self::identify( 'ZoningBylaw320', '224', $lat, $lon );

		$attr = function ( $r, $keys ) {
			foreach ( $keys as $k ) {
				if ( isset( $r['attributes'][ $k ] ) && '' !== trim( (string) $r['attributes'][ $k ] ) && 'Null' !== $r['attributes'][ $k ] ) {
					return sanitize_text_field( (string) $r['attributes'][ $k ] );
				}
			}
			return '';
		};

		$out = array(
			'ocp'          => null,
			'ocp_prev'     => null,
			'zoning'       => null,
			'centre'       => null,
			'in_growth'    => false,
			'in_alr'       => false,
			'business_park'=> false,
			'land_use_contract' => false,
			'dpa'          => array(),
			'neighbourhood'=> null,
		);
		foreach ( (array) $a as $r ) {
			switch ( (int) $r['layerId'] ) {
				case 8:
					$code       = self::code( $attr( $r, array( 'Code' ) ) );
					$out['ocp'] = array( 'code' => $code, 'name' => $attr( $r, array( 'Description' ) ), 'group' => self::MAP_300[ $code ] ?? 'cda' );
					break;
				case 9:
					$code            = self::code( $attr( $r, array( 'OCP_CODE' ) ) );
					// The previous bylaw's field name comes back truncated ("Descriptio") from identify.
					$out['ocp_prev'] = array( 'code' => $code, 'name' => $attr( $r, array( 'Description', 'Descriptio' ) ), 'group' => self::MAP_100[ $code ] ?? 'cda' );
					break;
				case 1:
					$out['centre'] = trim( $attr( $r, array( 'Name' ) ) . ' ' . $attr( $r, array( 'Type' ) ) );
					break;
				case 5:
					$out['in_growth'] = true;
					break;
				case 4:
					$out['in_alr'] = true;
					break;
				case 6:
					$out['business_park'] = true;
					break;
			}
		}
		foreach ( (array) $b as $r ) {
			$id = (int) $r['layerId'];
			if ( 13 === $id ) {
				$out['neighbourhood'] = trim( $attr( $r, array( 'Name', 'NAME' ) ) );
			} elseif ( 14 === $id ) {
				$out['land_use_contract'] = true;
			} elseif ( isset( self::DPA[ $id ] ) ) {
				$out['dpa'][] = self::DPA[ $id ];
			}
		}
		foreach ( (array) $c as $r ) {
			if ( 224 === (int) $r['layerId'] ) {
				$out['zoning'] = array( 'code' => $attr( $r, array( 'Zone' ) ), 'name' => $attr( $r, array( 'Description' ) ) );
			}
		}
		$out['dpa'] = array_values( array_unique( $out['dpa'] ) );
		set_transient( $ck, $out, DAY_IN_SECONDS );
		return $out;
	}
}
