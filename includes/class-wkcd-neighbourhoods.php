<?php
/**
 * Builds the neighbourhood dataset from the City of West Kelowna public GIS service.
 *
 * Source layers (Public/CWKPublic MapServer):
 *   6   Neighbourhood Boundary
 *   103 Dissemination Areas (2021) with Statistics Canada population and dwellings
 *   77  Municipal Parks
 *   0   Community Facility
 *   65  Bus Stops
 *
 * Public/OpenData MapServer:
 *   0   Civic Address points
 *   23  City Boundary (polygon)
 *
 * Population per neighbourhood is an estimate. Census dissemination areas inside the
 * city are split across neighbourhoods by where their civic addresses sit, so people
 * are placed where homes are. An area with no addresses falls back to a land-area split.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WKCD_Neighbourhoods {

	const ROOT = 'https://gis.westkelownacity.ca/arcgis/rest/services/Public/';

	const LAYER_NEIGHBOURHOODS = 6;
	const LAYER_DISSEMINATION  = 103;
	const LAYER_PARKS          = 77;
	const LAYER_FACILITIES     = 0;
	const LAYER_BUS_STOPS      = 65;
	const LAYER_ADDRESSES      = 0;  // OpenData service.
	const LAYER_CITY_BOUNDARY  = 23; // OpenData service.

	/** Fetch one layer as GeoJSON in lon/lat. Returns array or WP_Error. */
	public static function fetch_layer( $layer_id, $out_fields = '*', $service = 'CWKPublic' ) {
		$base = apply_filters( 'wkcd_service_root', self::ROOT ) . $service . '/MapServer';
		$url  = add_query_arg(
			array(
				'where'             => '1=1',
				'outFields'         => $out_fields,
				'outSR'             => '4326',
				'geometryPrecision' => '5',
				'f'                 => 'geojson',
			),
			trailingslashit( $base ) . intval( $layer_id ) . '/query'
		);

		$res = wp_remote_get(
			$url,
			array(
				'timeout'    => 60,
				'limit_response_size' => 25 * MB_IN_BYTES, // Guard against a runaway response.
				'redirection' => 0, // Never follow the City server somewhere else.
				'user-agent' => 'WK-Civic-Data/' . WKCD_VERSION . '; ' . home_url(),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		if ( 200 !== (int) $code ) {
			return new WP_Error( 'wkcd_http', sprintf( 'City GIS layer %d returned HTTP %d', $layer_id, $code ) );
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $data ) || isset( $data['error'] ) || ! isset( $data['features'] ) ) {
			return new WP_Error( 'wkcd_json', sprintf( 'City GIS layer %d returned unexpected data', $layer_id ) );
		}
		return $data;
	}

	/** Fetch everything and build the dataset. Returns array or WP_Error. */
	public static function build() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$nb = self::fetch_layer( self::LAYER_NEIGHBOURHOODS, 'Name,Zone' );
		if ( is_wp_error( $nb ) ) {
			return $nb;
		}
		$da = self::fetch_layer( self::LAYER_DISSEMINATION, 'DAUID,POP2021,TOTPRIVDWELL2021,OCCPRIVDWELL2021' );
		if ( is_wp_error( $da ) ) {
			return $da;
		}
		// City boundary and addresses improve the population split. Without them we fall back to land area.
		$city = self::fetch_layer( self::LAYER_CITY_BOUNDARY, 'OBJECTID', 'OpenData' );
		$addr = self::fetch_layer( self::LAYER_ADDRESSES, 'OBJECTID', 'OpenData' );
		$addr_points = array();
		if ( ! is_wp_error( $addr ) ) {
			foreach ( $addr['features'] as $f ) {
				if ( ! empty( $f['geometry']['coordinates'] ) && 'Point' === $f['geometry']['type'] ) {
					$addr_points[] = $f['geometry']['coordinates'];
				}
			}
		}
		unset( $addr ); // Free memory before the heavy work.

		// Point layers are nice to have. If one fails, keep going without it.
		$parks = self::fetch_layer( self::LAYER_PARKS, 'PARK_Name,Type,Hectares,Playground,Dog_Type,Swimming_Beach,Trails,Toilet_Type,WebLink' );
		$fac   = self::fetch_layer( self::LAYER_FACILITIES, 'Name,Type,Location' );
		$stops = self::fetch_layer( self::LAYER_BUS_STOPS, 'STOPNAME,STOPID,SHELTER,BENCH,ROUTE' );

		return self::compute(
			$nb,
			$da,
			is_wp_error( $parks ) ? array( 'features' => array() ) : $parks,
			is_wp_error( $fac ) ? array( 'features' => array() ) : $fac,
			is_wp_error( $stops ) ? array( 'features' => array() ) : $stops,
			is_wp_error( $city ) ? null : $city,
			$addr_points
		);
	}

	/** Pure computation, separated so it can be tested without WordPress HTTP. */
	public static function compute( $nb, $da, $parks, $fac, $stops, $city = null, $addr_points = array() ) {
		// 1. Neighbourhoods.
		$hoods = array();
		foreach ( $nb['features'] as $f ) {
			if ( empty( $f['geometry'] ) ) {
				continue;
			}
			$name    = trim( (string) ( $f['properties']['Name'] ?? '' ) );
			$hoods[] = array(
				'name'      => '' === $name ? 'Unnamed' : $name,
				'zone'      => trim( (string) ( $f['properties']['Zone'] ?? '' ) ),
				'geom'      => $f['geometry'],
				'bbox'      => WKCD_Geo::bbox( $f['geometry'] ),
				'area_km2'  => WKCD_Geo::area_km2( $f['geometry'] ),
				'pop'       => 0.0,
				'dwell'     => 0.0,
				'occupied'  => 0.0,
				'parks'     => 0,
				'park_ha'   => 0.0,
				'playgrounds' => 0,
				'facilities' => 0,
				'stops'     => 0,
			);
		}

		$find = function ( $p ) use ( &$hoods ) {
			foreach ( $hoods as $k => $h ) {
				if ( WKCD_Geo::in_bbox( $p, $h['bbox'] ) && WKCD_Geo::contains( $h['geom'], $p ) ) {
					return $k;
				}
			}
			return -1;
		};

		// 2. Which census areas are inside the city? (At least half their land.)
		$city_polys = array();
		if ( $city && ! empty( $city['features'] ) ) {
			foreach ( $city['features'] as $f ) {
				if ( ! empty( $f['geometry'] ) ) {
					$city_polys[] = array( 'geom' => $f['geometry'], 'bbox' => WKCD_Geo::bbox( $f['geometry'] ) );
				}
			}
		}
		$in_city = function ( $p ) use ( $city_polys ) {
			if ( ! $city_polys ) {
				return true;
			}
			foreach ( $city_polys as $c ) {
				if ( WKCD_Geo::in_bbox( $p, $c['bbox'] ) && WKCD_Geo::contains( $c['geom'], $p ) ) {
					return true;
				}
			}
			return false;
		};

		$das = array();
		foreach ( $da['features'] as $f ) {
			if ( empty( $f['geometry'] ) ) {
				continue;
			}
			$g = WKCD_Geo::grid_points( $f['geometry'], 14 );
			if ( ! $g ) {
				continue;
			}
			$inside = 0;
			foreach ( $g as $p ) {
				if ( $in_city( $p ) ) {
					$inside++;
				}
			}
			if ( $inside / count( $g ) < 0.5 ) {
				continue; // Westbank First Nation, Electoral Area or Kelowna.
			}
			$das[] = array(
				'geom'   => $f['geometry'],
				'bbox'   => WKCD_Geo::bbox( $f['geometry'] ),
				'pop'    => WKCD_Geo::num( $f['properties']['POP2021'] ?? 0 ),
				'dwell'  => WKCD_Geo::num( $f['properties']['TOTPRIVDWELL2021'] ?? 0 ),
				'occ'    => WKCD_Geo::num( $f['properties']['OCCPRIVDWELL2021'] ?? 0 ),
				'n'      => 0,
				'counts' => array(),
			);
		}

		// 3. Place each civic address in its census area and neighbourhood.
		// Only census areas already inside the city are searched, so no boundary test is needed here.
		foreach ( $addr_points as $p ) {
			foreach ( $das as $i => $d ) {
				if ( WKCD_Geo::in_bbox( $p, $d['bbox'] ) && WKCD_Geo::contains( $d['geom'], $p ) ) {
					$das[ $i ]['n']++;
					$k = $find( $p );
					if ( $k >= 0 ) {
						$das[ $i ]['counts'][ $k ] = ( $das[ $i ]['counts'][ $k ] ?? 0 ) + 1;
					}
					break;
				}
			}
		}

		// 4. Split each census area's people and homes across neighbourhoods.
		$city_pop = 0.0;
		$method   = $addr_points ? 'addresses' : 'area';
		foreach ( $das as $d ) {
			$city_pop += $d['pop'];
			if ( $d['n'] > 0 ) {
				$counts = $d['counts'];
				$n      = $d['n'];
			} else {
				// No addresses: split by land area inside the city.
				$counts = array();
				$n      = 0;
				foreach ( WKCD_Geo::grid_points( $d['geom'], 18 ) as $p ) {
					if ( ! $in_city( $p ) ) {
						continue;
					}
					$n++;
					$k = $find( $p );
					if ( $k >= 0 ) {
						$counts[ $k ] = ( $counts[ $k ] ?? 0 ) + 1;
					}
				}
			}
			if ( ! $n ) {
				continue;
			}
			foreach ( $counts as $k => $c ) {
				$share                    = $c / $n;
				$hoods[ $k ]['pop']      += $d['pop'] * $share;
				$hoods[ $k ]['dwell']    += $d['dwell'] * $share;
				$hoods[ $k ]['occupied'] += $d['occ'] * $share;
			}
		}

		// 5. Points: parks, facilities, bus stops.
		$park_points = array();
		foreach ( $parks['features'] as $f ) {
			if ( empty( $f['geometry'] ) ) {
				continue;
			}
			$p  = ( 'Point' === $f['geometry']['type'] ) ? $f['geometry']['coordinates'] : WKCD_Geo::inner_point( $f['geometry'] );
			$pr = $f['properties'];
			$k  = $find( $p );
			$ha = WKCD_Geo::num( $pr['Hectares'] ?? 0 );
			$pg = self::yes( $pr['Playground'] ?? '' );
			if ( $k >= 0 ) {
				$hoods[ $k ]['parks']++;
				$hoods[ $k ]['park_ha'] += $ha;
				if ( $pg ) {
					$hoods[ $k ]['playgrounds']++;
				}
			}
			$park_points[] = array(
				'name'       => self::clean( $pr['PARK_Name'] ?? 'Park' ),
				'type'       => self::clean( $pr['Type'] ?? '' ),
				'ha'         => round( $ha, 2 ),
				'playground' => $pg,
				'dogs'       => self::clean( $pr['Dog_Type'] ?? '' ),
				'beach'      => self::yes( $pr['Swimming_Beach'] ?? '' ),
				'trails'     => self::yes( $pr['Trails'] ?? '' ),
				'toilet'     => self::clean( $pr['Toilet_Type'] ?? '' ),
				'link'       => esc_url_raw( (string) ( $pr['WebLink'] ?? '' ), array( 'http', 'https' ) ),
				'll'         => array( round( $p[1], 5 ), round( $p[0], 5 ) ),
			);
		}

		$fac_points = array();
		foreach ( $fac['features'] as $f ) {
			if ( empty( $f['geometry'] ) || 'Point' !== $f['geometry']['type'] ) {
				continue;
			}
			$p = $f['geometry']['coordinates'];
			$k = $find( $p );
			if ( $k >= 0 ) {
				$hoods[ $k ]['facilities']++;
			}
			$fac_points[] = array(
				'name' => self::clean( $f['properties']['Name'] ?? '' ),
				'type' => self::clean( $f['properties']['Type'] ?? '' ),
				'll'   => array( round( $p[1], 5 ), round( $p[0], 5 ) ),
			);
		}

		$stop_points = array();
		foreach ( $stops['features'] as $f ) {
			if ( empty( $f['geometry'] ) || 'Point' !== $f['geometry']['type'] ) {
				continue;
			}
			$p = $f['geometry']['coordinates'];
			$k = $find( $p );
			if ( $k >= 0 ) {
				$hoods[ $k ]['stops']++;
			}
			$stop_points[] = array(
				'name'    => self::clean( $f['properties']['STOPNAME'] ?? '' ),
				'route'   => self::clean( $f['properties']['ROUTE'] ?? '' ),
				'shelter' => self::yes( $f['properties']['SHELTER'] ?? '' ),
				'll'      => array( round( $p[1], 5 ), round( $p[0], 5 ) ),
			);
		}

		// 6. Output.
		$features = array();
		$tot      = array( 'pop' => 0, 'dwell' => 0, 'parks' => 0, 'park_ha' => 0, 'stops' => 0, 'facilities' => 0, 'area_km2' => 0 );
		foreach ( $hoods as $h ) {
			$pop  = (int) round( $h['pop'] );
			$area = round( $h['area_km2'], 2 );
			$features[] = array(
				'type'       => 'Feature',
				'geometry'   => $h['geom'],
				'properties' => array(
					'name'        => $h['name'],
					'zone'        => $h['zone'],
					'pop'         => $pop,
					'dwell'       => (int) round( $h['dwell'] ),
					'occupied'    => (int) round( $h['occupied'] ),
					'area_km2'    => $area,
					'density'     => $area > 0 ? (int) round( $h['pop'] / $area ) : 0,
					'parks'       => $h['parks'],
					'park_ha'     => round( $h['park_ha'], 1 ),
					'park_ha_per_1000' => $pop >= 100 ? round( $h['park_ha'] / ( $pop / 1000 ), 2 ) : null,
					'playgrounds' => $h['playgrounds'],
					'facilities'  => $h['facilities'],
					'stops'       => $h['stops'],
				),
			);
			$tot['pop']        += $pop;
			$tot['dwell']      += (int) round( $h['dwell'] );
			$tot['parks']      += $h['parks'];
			$tot['park_ha']    += $h['park_ha'];
			$tot['stops']      += $h['stops'];
			$tot['facilities'] += $h['facilities'];
			$tot['area_km2']   += $h['area_km2'];
		}
		$tot['park_ha']  = round( $tot['park_ha'], 1 );
		$tot['area_km2'] = round( $tot['area_km2'], 1 );
		$tot['parks_all'] = count( $park_points );
		$tot['stops_all'] = count( $stop_points );
		$tot['city_pop_2021'] = (int) round( $city_pop );
		$tot['method']    = $method;
		$tot['addresses'] = count( $addr_points );

		return array(
			'version'        => WKCD_VERSION,
			'updated'        => gmdate( 'c' ),
			'source'         => apply_filters( 'wkcd_service_root', self::ROOT ),
			'neighbourhoods' => array(
				'type'     => 'FeatureCollection',
				'features' => $features,
			),
			'parks'          => $park_points,
			'facilities'     => $fac_points,
			'stops'          => $stop_points,
			'totals'         => $tot,
		);
	}

	private static function yes( $v ) {
		$v = strtolower( trim( (string) $v ) );
		if ( '' === $v ) {
			return false;
		}
		return ! in_array( $v, array( 'no', 'n', '0', 'none', 'false', 'null' ), true );
	}

	private static function clean( $v ) {
		$v = trim( wp_strip_all_tags( (string) $v ) );
		return in_array( strtolower( $v ), array( 'null', '<null>' ), true ) ? '' : $v;
	}
}
