<?php
/**
 * Live building permit records from the City's public GIS service
 * (Public/BuildingPermits, "current and recently closed" permits from CityView).
 * No dollar values here; those come from the summary PDFs.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WKCD_Permits_Live {

	const LAYER = 'BuildingPermits/MapServer/0';

	/** Statuses that mean the permit is no longer active. */
	const CLOSED = array( 'finaled', 'expired', 'cancelled', 'canceled', 'withdrawn', 'void', 'closed' );

	/** Work group from the WorkClass code number. */
	public static function work_group( $work_class ) {
		$n = (int) preg_replace( '/\D.*$/', '', ltrim( (string) $work_class ) );
		$w = strtolower( (string) $work_class );
		if ( 1 === $n ) {
			return 'new';
		}
		if ( in_array( $n, array( 2, 3, 4, 7, 9 ), true ) ) {
			return 'renovation';
		}
		if ( in_array( $n, array( 12, 14, 15 ), true ) ) {
			return 'pools_accessory';
		}
		if ( ( 0 === $n && false !== strpos( $w, 'demolition' ) ) || 16 === $n ) {
			return 'demolition';
		}
		return 'other';
	}

	/** Housing or building type from the ConstructionType code. */
	public static function building_type( $construction_type ) {
		$code = (int) substr( trim( (string) $construction_type ), 0, 3 );
		if ( 110 === $code ) {
			return 'single';
		}
		if ( 130 === $code ) {
			return 'mobile';
		}
		if ( 210 === $code ) {
			return 'semi';
		}
		if ( 330 === $code ) {
			return 'townhouse';
		}
		if ( $code >= 300 && $code < 400 ) {
			return 'apartment';
		}
		if ( $code >= 400 && $code < 700 ) {
			return 'non_residential';
		}
		return 'unknown';
	}

	private static function date_ymd( $s ) {
		$s = trim( (string) $s );
		if ( preg_match( '#^(\d{4})[/-](\d{2})[/-](\d{2})#', $s, $m ) ) {
			return $m[1] . '-' . $m[2] . '-' . $m[3];
		}
		return '';
	}

	public static function build( $neighbourhoods = null ) {
		$base = apply_filters( 'wkcd_service_root', WKCD_Neighbourhoods::ROOT );
		$url  = add_query_arg(
			array(
				'where'             => '1=1',
				'outFields'         => 'WKFileNo,Status,dateEntered,dateFinalled,ApplicationType,WorkClass,ConstructionType',
				'outSR'             => '4326',
				'geometryPrecision' => '5',
				'f'                 => 'json',
			),
			$base . self::LAYER . '/query'
		);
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
			return new WP_Error( 'wkcd_http', 'City permit GIS layer returned HTTP ' . wp_remote_retrieve_response_code( $res ) );
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $data ) || isset( $data['error'] ) || ! isset( $data['features'] ) ) {
			return new WP_Error( 'wkcd_json', 'City permit GIS layer returned unexpected data' );
		}
		return self::compute( $data['features'], $neighbourhoods );
	}

	public static function compute( $features, $neighbourhoods = null ) {
		// Neighbourhood polygons from the neighbourhood dataset, if it is cached.
		$hoods = array();
		if ( $neighbourhoods && ! empty( $neighbourhoods['neighbourhoods']['features'] ) ) {
			foreach ( $neighbourhoods['neighbourhoods']['features'] as $f ) {
				$hoods[] = array(
					'name' => $f['properties']['name'],
					'geom' => $f['geometry'],
					'bbox' => WKCD_Geo::bbox( $f['geometry'] ),
				);
			}
		}

		$seen    = array();
		$points  = array();
		$status  = array();
		$groups  = array();
		$types   = array();
		$by_hood = array();
		$entered = array();
		$stale   = 0;
		// Issued permits older than this are left out: many stay "issued" for years waiting on a final inspection.
		$cutoff  = gmdate( 'Y-m-d', strtotime( '-2 years' ) );

		foreach ( $features as $f ) {
			$a  = $f['attributes'] ?? array();
			$id = trim( (string) ( $a['WKFileNo'] ?? '' ) );
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				continue; // One permit can have several sub-permit rows.
			}
			$seen[ $id ] = true;

			$st     = trim( (string) ( $a['Status'] ?? '' ) );
			$active = ! in_array( strtolower( $st ), self::CLOSED, true );
			$grp    = self::work_group( $a['WorkClass'] ?? '' );
			$typ    = 'new' === $grp ? self::building_type( $a['ConstructionType'] ?? '' ) : '';
			$ent    = self::date_ymd( $a['dateEntered'] ?? '' );

			if ( '' !== $ent ) {
				$ym             = substr( $ent, 0, 7 );
				$entered[ $ym ] = ( $entered[ $ym ] ?? 0 ) + 1;
			}
			if ( ! $active ) {
				continue;
			}
			if ( 'permit(s) issued' === strtolower( $st ) && ( '' === $ent || $ent < $cutoff ) ) {
				$stale++;
				continue;
			}

			$status[ $st ]   = ( $status[ $st ] ?? 0 ) + 1;
			$groups[ $grp ]  = ( $groups[ $grp ] ?? 0 ) + 1;
			if ( $typ ) {
				$types[ $typ ] = ( $types[ $typ ] ?? 0 ) + 1;
			}

			$x = $f['geometry']['x'] ?? null;
			$y = $f['geometry']['y'] ?? null;
			if ( ! is_numeric( $x ) || ! is_numeric( $y ) ) {
				continue;
			}
			$p = array( (float) $x, (float) $y );

			foreach ( $hoods as $h ) {
				if ( WKCD_Geo::in_bbox( $p, $h['bbox'] ) && WKCD_Geo::contains( $h['geom'], $p ) ) {
					$by_hood[ $h['name'] ] = ( $by_hood[ $h['name'] ] ?? 0 ) + 1;
					break;
				}
			}

			$points[] = array(
				'id'     => sanitize_text_field( $id ),
				'status' => sanitize_text_field( $st ),
				'group'  => $grp,
				'type'   => $typ,
				'work'   => sanitize_text_field( preg_replace( '/^\s*\d+\s*-\s*/', '', (string) ( $a['WorkClass'] ?? '' ) ) ),
				'app'    => sanitize_text_field( trim( (string) ( $a['ApplicationType'] ?? '' ) ) ),
				'date'   => $ent,
				'll'     => array( round( $p[1], 5 ), round( $p[0], 5 ) ),
			);
		}

		arsort( $status );
		arsort( $by_hood );
		ksort( $entered );

		return array(
			'updated'      => gmdate( 'c' ),
			'active'       => array_sum( $status ),
			'stale_issued' => $stale,
			'cutoff'       => $cutoff,
			'records'      => count( $seen ),
			'status'       => $status,
			'groups'       => $groups,
			'new_types'    => $types,
			'by_hood'      => $by_hood,
			'entered'      => $entered,
			'points'       => $points,
		);
	}
}
