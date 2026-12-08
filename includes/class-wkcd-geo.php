<?php
/**
 * Small geometry helpers for GeoJSON in lon/lat (EPSG:4326).
 * No external libraries, so the plugin works on any host.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WKCD_Geo {

	/** Return a list of polygons (each a list of rings) for Polygon or MultiPolygon. */
	public static function polygons( $geom ) {
		if ( empty( $geom['type'] ) || empty( $geom['coordinates'] ) ) {
			return array();
		}
		if ( 'Polygon' === $geom['type'] ) {
			return array( $geom['coordinates'] );
		}
		if ( 'MultiPolygon' === $geom['type'] ) {
			return $geom['coordinates'];
		}
		return array();
	}

	public static function bbox( $geom ) {
		$b = array( 180, 90, -180, -90 );
		foreach ( self::polygons( $geom ) as $poly ) {
			foreach ( $poly[0] as $c ) {
				$b[0] = min( $b[0], $c[0] );
				$b[1] = min( $b[1], $c[1] );
				$b[2] = max( $b[2], $c[0] );
				$b[3] = max( $b[3], $c[1] );
			}
		}
		return $b;
	}

	public static function in_bbox( $p, $b ) {
		return $p[0] >= $b[0] && $p[0] <= $b[2] && $p[1] >= $b[1] && $p[1] <= $b[3];
	}

	private static function in_ring( $p, $ring ) {
		$x   = $p[0];
		$y   = $p[1];
		$in  = false;
		$n   = count( $ring );
		for ( $i = 0, $j = $n - 1; $i < $n; $j = $i++ ) {
			$xi = $ring[ $i ][0];
			$yi = $ring[ $i ][1];
			$xj = $ring[ $j ][0];
			$yj = $ring[ $j ][1];
			if ( ( ( $yi > $y ) !== ( $yj > $y ) ) && ( $x < ( $xj - $xi ) * ( $y - $yi ) / ( $yj - $yi ) + $xi ) ) {
				$in = ! $in;
			}
		}
		return $in;
	}

	/** Point in Polygon/MultiPolygon, respecting holes. */
	public static function contains( $geom, $p ) {
		foreach ( self::polygons( $geom ) as $poly ) {
			if ( ! self::in_ring( $p, $poly[0] ) ) {
				continue;
			}
			$in_hole = false;
			for ( $h = 1; $h < count( $poly ); $h++ ) {
				if ( self::in_ring( $p, $poly[ $h ] ) ) {
					$in_hole = true;
					break;
				}
			}
			if ( ! $in_hole ) {
				return true;
			}
		}
		return false;
	}

	/** Area-weighted centroid of the polygon set. */
	public static function centroid( $geom ) {
		$a = 0;
		$cx = 0;
		$cy = 0;
		foreach ( self::polygons( $geom ) as $poly ) {
			$r = $poly[0];
			$n = count( $r );
			for ( $i = 0, $j = $n - 1; $i < $n; $j = $i++ ) {
				$f   = $r[ $j ][0] * $r[ $i ][1] - $r[ $i ][0] * $r[ $j ][1];
				$a  += $f;
				$cx += ( $r[ $j ][0] + $r[ $i ][0] ) * $f;
				$cy += ( $r[ $j ][1] + $r[ $i ][1] ) * $f;
			}
		}
		if ( 0 == $a ) {
			$b = self::bbox( $geom );
			return array( ( $b[0] + $b[2] ) / 2, ( $b[1] + $b[3] ) / 2 );
		}
		return array( $cx / ( 3 * $a ), $cy / ( 3 * $a ) );
	}

	/** A representative point: centroid if inside, else the first grid point inside. */
	public static function inner_point( $geom ) {
		$c = self::centroid( $geom );
		if ( self::contains( $geom, $c ) ) {
			return $c;
		}
		$pts = self::grid_points( $geom, 12 );
		return $pts ? $pts[0] : $c;
	}

	/** Evenly spaced points inside the geometry (s x s grid over its bbox). */
	public static function grid_points( $geom, $s = 16 ) {
		$b   = self::bbox( $geom );
		$out = array();
		for ( $i = 0; $i < $s; $i++ ) {
			for ( $j = 0; $j < $s; $j++ ) {
				$p = array(
					$b[0] + ( $i + 0.5 ) * ( $b[2] - $b[0] ) / $s,
					$b[1] + ( $j + 0.5 ) * ( $b[3] - $b[1] ) / $s,
				);
				if ( self::contains( $geom, $p ) ) {
					$out[] = $p;
				}
			}
		}
		return $out;
	}

	/** Approximate area in km2 (equirectangular projection, fine at city scale). */
	public static function area_km2( $geom ) {
		$total = 0;
		foreach ( self::polygons( $geom ) as $poly ) {
			foreach ( $poly as $k => $ring ) {
				$a   = self::ring_area_km2( $ring );
				$total += ( 0 === $k ) ? abs( $a ) : -abs( $a );
			}
		}
		return max( 0, $total );
	}

	private static function ring_area_km2( $ring ) {
		$n = count( $ring );
		if ( $n < 3 ) {
			return 0;
		}
		$lat0 = deg2rad( $ring[0][1] );
		$kx   = 111.320 * cos( $lat0 );
		$ky   = 110.574;
		$sum  = 0;
		for ( $i = 0, $j = $n - 1; $i < $n; $j = $i++ ) {
			$sum += ( $ring[ $j ][0] * $kx ) * ( $ring[ $i ][1] * $ky ) - ( $ring[ $i ][0] * $kx ) * ( $ring[ $j ][1] * $ky );
		}
		return $sum / 2;
	}

	/** Parse "9,134" or 9134 into a number. */
	public static function num( $v ) {
		if ( is_numeric( $v ) ) {
			return (float) $v;
		}
		$v = preg_replace( '/[^0-9.\-]/', '', (string) $v );
		return '' === $v ? 0.0 : (float) $v;
	}
}
