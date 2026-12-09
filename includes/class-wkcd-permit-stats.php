<?php
/**
 * Monthly building permit statistics, read from the City of West Kelowna's
 * yearly "Building Statistics Summary" PDFs (one page per month).
 *
 * Every number is cross-checked before it is used:
 *  - the month's total in the comparison box must match the TOTAL row,
 *  - the category breakdown is kept only if it adds up to the TOTAL row.
 * Anything that fails a check is flagged on the Tools page instead of shown.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WKCD_Permit_Stats {

	const PAGE_URL  = 'https://www.westkelownacity.ca/building-business-development/building-permits-and-inspections/';
	const HOST      = 'www.westkelownacity.ca';
	const OPT_CACHE = 'wkcd_permit_pdf_cache'; // Parsed years, keyed by PDF URL.
	const PARSER    = 2;                       // Bump when parsing changes, so cached years are re-read.
	const MAX_BYTES = 8388608;                 // 8 MB per PDF (City files are under 2 MB).

	const MONTHS = array( 'january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december' );

	/**
	 * Categories in the left table. Key => label as printed (after normalising dashes).
	 * Order matters: longer labels that contain shorter ones come first.
	 */
	const CATEGORIES = array(
		'sfd_suite'        => 'SINGLE FAMILY DWELLINGS W/SUITE',
		'sfd'              => 'SINGLE FAMILY DWELLINGS',
		'carriage_conv'    => 'CARRIAGE HOUSE - CONVERSION TO',
		'carriage_decom'   => 'CARRIAGE HOUSE - DECOMMISSION',
		'carriage'         => 'CARRIAGE HOUSES',
		'suite_conv'       => 'SECONDARY SUITES - CONVERSION TO INCLUDE',
		'suite_decom'      => 'SECONDARY SUITES - DECOMMISSION',
		'res_demo'         => 'RESIDENTIAL - DEMO',
		'res_alter'        => 'RESIDENTIAL ADDITIONS / ALTERATIONS',
		'mobile'           => 'MOBILE/MODULAR HOME',
		'accessory'        => 'DETACHED ACCESSORY BUILDINGS',
		'retaining'        => 'RETAINING WALLS',
		'signs'            => 'SIGNS',
		'pools'            => 'SWIMMING POOLS',
		'sewer_res'        => 'SEWER CONNECTIONS - RESIDENTIAL',
		'sewer_nonres'     => 'SEWER CONNECTIONS - NON RESIDENTIAL',
		'wood'             => 'WOOD BURNING APPLIANCES',
		'com_new'          => 'COMMERCIAL - NEW',
		'com_alter'        => 'COMMERCIAL ADDITIONS / ALTERATIONS',
		'com_demo'         => 'COMMERCIAL - DEMO',
		'ind_new'          => 'INDUSTRIAL - NEW',
		'ind_alter'        => 'INDUSTRIAL ADDITIONS / ALTERATIONS',
		'ind_demo'         => 'INDUSTRIAL - DEMO',
		'inst_new'         => 'INSTITUTIONAL - NEW',
		'inst_alter'       => 'INSTITUTIONAL - ADDITIONS / ALTERATIONS',
		'inst_demo'        => 'INSTITUTIONAL - DEMO',
		'farm_new'         => 'FARM/AGRI - NEW CONSTRUCTION',
		'farm_alter'       => 'FARM/ AGRI.ADDITIONS / ALTERATIONS',
		'blasting'         => 'BLASTING',
		'water'            => 'WATER SERVICE CONNECTION (REPLACEMENT)',
		'strata'           => 'STRATA CONVERSION',
	);

	/** How categories roll up on the dashboard. */
	const GROUPS = array(
		'new_homes'   => array( 'sfd', 'sfd_suite', 'carriage', 'multi_family', 'mobile' ),
		'residential' => array( 'carriage_conv', 'carriage_decom', 'suite_conv', 'suite_decom', 'res_demo', 'res_alter', 'accessory', 'retaining', 'pools', 'wood', 'sewer_res' ),
		'commercial'  => array( 'com_new', 'com_alter', 'com_demo', 'ind_new', 'ind_alter', 'ind_demo', 'inst_new', 'inst_alter', 'inst_demo', 'farm_new', 'farm_alter', 'sewer_nonres' ),
		'other'       => array( 'signs', 'blasting', 'water', 'strata' ),
	);

	/* --------------------------------------------------------------------- */
	/* Fetching                                                              */
	/* --------------------------------------------------------------------- */

	public static function load_library() {
		if ( class_exists( '\Smalot\PdfParser\Parser' ) ) {
			return true;
		}
		if ( ! function_exists( 'mb_strlen' ) || ! function_exists( 'gzuncompress' ) ) {
			return new WP_Error( 'wkcd_php_ext', 'Your host is missing the PHP mbstring or zlib extension, needed to read the City PDFs.' );
		}
		spl_autoload_register(
			function ( $class ) {
				if ( 0 !== strpos( $class, 'Smalot\\PdfParser\\' ) ) {
					return;
				}
				$file = WKCD_DIR . 'lib/pdfparser/' . str_replace( '\\', '/', $class ) . '.php';
				if ( is_file( $file ) ) {
					require $file;
				}
			}
		);
		return true;
	}

	private static function http_get( $url ) {
		$res = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 60,
				'redirection'         => 1,
				'limit_response_size' => self::MAX_BYTES,
				'user-agent'          => 'WK-Civic-Data/' . WKCD_VERSION . '; ' . home_url(),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			return new WP_Error( 'wkcd_http', sprintf( 'City website returned HTTP %d for %s', $code, $url ) );
		}
		return wp_remote_retrieve_body( $res );
	}

	/** Only accept PDFs hosted on the City's own website under /media/. */
	private static function is_city_pdf( $url ) {
		$p = wp_parse_url( $url );
		return ! empty( $p['host'] ) && self::HOST === strtolower( $p['host'] )
			&& 'https' === strtolower( $p['scheme'] ?? '' )
			&& ! empty( $p['path'] ) && 0 === strpos( $p['path'], '/media/' )
			&& preg_match( '/\.pdf$/i', $p['path'] );
	}

	/** Find "YYYY Building Statistics Summary" links on the City page. Returns year => URL. */
	public static function discover() {
		$html = self::http_get( apply_filters( 'wkcd_permits_page_url', self::PAGE_URL ) );
		if ( is_wp_error( $html ) ) {
			return $html;
		}
		$found = array();
		if ( preg_match_all( '#<a\b[^>]*href=["\']([^"\']+\.pdf)["\'][^>]*>(.*?)</a>#is', $html, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $a ) {
				$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $a[2] ) ) );
				if ( ! preg_match( '/^(20\d{2})\s+Building Statistics\s+Summary/i', $text, $y ) ) {
					continue;
				}
				$url = html_entity_decode( $a[1], ENT_QUOTES );
				if ( 0 === strpos( $url, '/' ) ) {
					$url = 'https://' . self::HOST . $url;
				}
				if ( self::is_city_pdf( $url ) && ! isset( $found[ (int) $y[1] ] ) ) {
					$found[ (int) $y[1] ] = esc_url_raw( $url );
				}
			}
		}
		if ( ! $found ) {
			return new WP_Error( 'wkcd_no_links', 'Could not find any "Building Statistics Summary" PDFs on the City page. The page layout may have changed.' );
		}
		ksort( $found );
		return $found;
	}

	/** Build the full dataset. Past years are parsed once and cached; the current year is re-read each run. */
	public static function build() {
		$ok = self::load_library();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$links = self::discover();
		if ( is_wp_error( $links ) ) {
			return $links;
		}

		$cache    = get_option( self::OPT_CACHE, array() );
		$cur_year = (int) wp_date( 'Y' );
		$years    = array();
		$issues   = array();

		foreach ( $links as $year => $url ) {
			$is_recent = $year >= $cur_year - 1; // The City can still revise last year early in a new year.
			if ( ! $is_recent && isset( $cache[ $url ] ) && self::PARSER === ( $cache[ $url ]['parser'] ?? 0 ) ) {
				$years[ $year ] = $cache[ $url ];
				continue;
			}
			$bytes = self::http_get( $url );
			if ( is_wp_error( $bytes ) ) {
				$issues[] = $year . ': ' . $bytes->get_error_message();
				if ( isset( $cache[ $url ] ) ) {
					$years[ $year ] = $cache[ $url ]; // Keep the last good copy.
				}
				continue;
			}
			$parsed = self::parse_pdf( $bytes, $year );
			unset( $bytes );
			if ( is_wp_error( $parsed ) ) {
				$issues[] = $year . ': ' . $parsed->get_error_message();
				if ( isset( $cache[ $url ] ) ) {
					$years[ $year ] = $cache[ $url ];
				}
				continue;
			}
			$parsed['url']    = $url;
			$parsed['parser'] = self::PARSER;
			$years[ $year ]  = $parsed;
			$cache[ $url ]   = $parsed;
		}

		// Drop cache entries for PDFs the City no longer links to.
		$live = array_flip( $links );
		foreach ( array_keys( $cache ) as $u ) {
			if ( ! isset( $live[ $u ] ) ) {
				unset( $cache[ $u ] );
			}
		}
		update_option( self::OPT_CACHE, $cache, false );

		if ( ! $years ) {
			return new WP_Error( 'wkcd_no_years', 'None of the City PDFs could be read. ' . implode( ' ', $issues ) );
		}

		foreach ( $years as $y => $d ) {
			foreach ( $d['flags'] as $f ) {
				$issues[] = $y . ': ' . $f;
			}
		}

		ksort( $years );
		return array(
			'updated' => gmdate( 'c' ),
			'source'  => self::PAGE_URL,
			'years'   => $years,
			'issues'  => $issues,
		);
	}

	/* --------------------------------------------------------------------- */
	/* Parsing                                                               */
	/* --------------------------------------------------------------------- */

	/** Parse one yearly summary PDF. Returns array( 'months' => [m => data], 'flags' => [] ) or WP_Error. */
	public static function parse_pdf( $bytes, $year ) {
		try {
			$parser = new \Smalot\PdfParser\Parser();
			$pdf    = $parser->parseContent( $bytes );
			$pages  = $pdf->getPages();
			// Some older files have a broken page tree. If loose page objects outnumber
			// the pages in the tree, read those instead and rely on each page's month name.
			$ordered = true;
			$loose   = $pdf->getObjectsByType( 'Page' );
			if ( is_array( $loose ) && count( $loose ) > count( $pages ) ) {
				$pages   = array_values( $loose );
				$ordered = false;
			}
		} catch ( \Throwable $e ) {
			return new WP_Error( 'wkcd_pdf', 'PDF could not be read (' . $e->getMessage() . ')' );
		}

		$months = array();
		$flags  = array();
		foreach ( $pages as $i => $page ) {
			try {
				$text = $page->getText();
			} catch ( \Throwable $e ) {
				$flags[] = 'page ' . ( $i + 1 ) . ' could not be read';
				continue;
			}
			$r = self::parse_page( $text, $year, $ordered ? $i + 1 : 0 );
			if ( is_wp_error( $r ) ) {
				$flags[] = 'page ' . ( $i + 1 ) . ': ' . $r->get_error_message();
				continue;
			}
			if ( isset( $months[ $r['month'] ] ) ) {
				$flags[] = 'page ' . ( $i + 1 ) . ' repeats month ' . $r['month'];
				continue;
			}
			foreach ( $r['flags'] as $f ) {
				$flags[] = ucfirst( self::MONTHS[ $r['month'] - 1 ] ) . ': ' . $f;
			}
			unset( $r['flags'] );
			$months[ $r['month'] ] = $r;
		}
		if ( ! $months ) {
			return new WP_Error( 'wkcd_pdf_empty', 'No monthly pages could be read. The PDF layout may have changed.' );
		}
		ksort( $months );

		// Year-to-date should only go up.
		$prev = null;
		foreach ( $months as $m => $d ) {
			if ( null !== $prev && $d['ytd_value'] + 1 < $prev ) {
				$flags[] = ucfirst( self::MONTHS[ $m - 1 ] ) . ': year-to-date value went down from the month before';
			}
			$prev = $d['ytd_value'];
		}

		return array(
			'months' => $months,
			'flags'  => $flags,
		);
	}

	private static function money( $s ) {
		return round( (float) str_replace( ',', '', $s ), 2 );
	}

	/** Normalise PDF text so labels and numbers match reliably. */
	public static function normalise( $text ) {
		$t = str_replace( array( "\xE2\x80\x93", "\xE2\x80\x94", "\xC2\xA0" ), array( '-', '-', ' ' ), $text );
		$t = preg_replace( '/\s+/', ' ', $t );
		$t = preg_replace( '/\s*-\s*/', ' - ', $t );
		// Older reports use accounting style with the $ after the number: "13,080,913.00$" -> "$13,080,913.00".
		$t = preg_replace( '/(?<![\d,.$])(\d[\d,]*\.\d{2}) ?\$(?!\s*\d[\d,]*\.\d)/', '\$$1', $t );
		// Rejoin cents split across a line break: "$3,450,000.0 0" -> "$3,450,000.00".
		$t = preg_replace( '/(\$[\d,]+\.\d) (\d)(?!\d)/', '$1$2', $t );
		return $t;
	}

	public static function parse_page( $raw, $year, $page_no ) {
		$t     = self::normalise( $raw );
		$flags = array();

		if ( false === stripos( $t, 'BUILDING STATISTICS SUMMARY' ) ) {
			return new WP_Error( 'wkcd_not_summary', 'not a summary page' );
		}
		if ( preg_match( '/Year:\s*(20\d{2})/', $t, $ym ) && (int) $ym[1] !== (int) $year ) {
			return new WP_Error( 'wkcd_year', 'page says ' . $ym[1] . ', expected ' . $year );
		}

		// Month: from "Period From: November 1-30", else from page order.
		$month = 0;
		if ( preg_match( '/Period From:\s*([A-Za-z]{3,})/', $t, $pm ) ) {
			// Full names or short forms: "November", "Nov", "Sept".
			$short = array_map(
				function ( $m ) {
					return substr( $m, 0, 3 );
				},
				self::MONTHS
			);
			$idx   = array_search( substr( strtolower( $pm[1] ), 0, 3 ), $short, true );
			if ( false !== $idx ) {
				$month = $idx + 1;
			}
		}
		if ( ! $month ) {
			if ( $page_no >= 1 && $page_no <= 12 ) {
				$month = $page_no;
				$flags[] = 'month name not found, used page order';
			} else {
				return new WP_Error( 'wkcd_month', 'month not found' );
			}
		}

		// Comparison box: "2026 $13,484,652.00 49 $111,918,769.31 556".
		$cmp = array();
		if ( preg_match_all( '/(20\d{2})\s*\$\s*([\d,]+\.\d{2})\s*(\d{1,5})\s*\$\s*([\d,]+\.\d{2})\s*(\d{1,6})/', $t, $mm, PREG_SET_ORDER ) ) {
			foreach ( $mm as $c ) {
				$y = (int) $c[1];
				if ( $y > $year || $y < $year - 3 || isset( $cmp[ $y ] ) ) {
					continue;
				}
				$cmp[ $y ] = array(
					'value'       => self::money( $c[2] ),
					'permits'     => (int) $c[3],
					'ytd_value'   => self::money( $c[4] ),
					'ytd_permits' => (int) $c[5],
				);
			}
		}
		if ( ! isset( $cmp[ $year ] ) ) {
			return new WP_Error( 'wkcd_cmp', 'comparison box not found' );
		}
		$cur = $cmp[ $year ];

		// TOTAL row, used to check the comparison box.
		$total = null;
		if ( preg_match( '/T\s?O\s?T\s?A\s?L\s*(\d{1,5})\s*\$\s*([\d,]+\.\d{2})/', $t, $tm ) ) {
			$total = array(
				'permits' => (int) $tm[1],
				'value'   => self::money( $tm[2] ),
			);
			if ( abs( $total['value'] - $cur['value'] ) > 1 || $total['permits'] !== $cur['permits'] ) {
				$flags[] = sprintf(
					'TOTAL row (%d permits, $%s) does not match comparison box (%d permits, $%s)',
					$total['permits'],
					number_format( $total['value'], 2 ),
					$cur['permits'],
					number_format( $cur['value'], 2 )
				);
			}
		} else {
			$flags[] = 'TOTAL row not found, so the month total could not be double-checked';
		}

		// Units created.
		$units_total = null;
		if ( preg_match( '/Total Residential units created this month:\s*(\d{1,4})/i', $t, $um ) ) {
			$units_total = (int) $um[1];
		}
		$units = array();
		$unit_rows = array(
			'townhouse'    => '/TOWNHOUSE UNITS\s+(\d{1,4})\s*\$/',
			'apartment'    => '/APARTMENT UNITS\s+(\d{1,4})\s*\$/',
			'duplex_suite' => '/DUPLEX WITH Suite\s*(\d{1,4})\s*\$/i',
			'duplex'       => '/DUPLEX\s*(\d{1,4})\s*\$/',
		);
		foreach ( $unit_rows as $k => $re ) {
			if ( preg_match( $re, $t, $x ) ) {
				$units[ $k ] = (int) $x[1];
			}
		}
		if ( preg_match( '/NEW CONST\. SFD W\/ SUITES\s*(\d{1,4})/', $t, $x ) ) {
			$units['new_suites'] = (int) $x[1];
		}
		if ( preg_match( '/ALTERATION TO INCLUDE SUITE\s*(\d{1,4})/', $t, $x ) ) {
			$units['added_suites'] = (int) $x[1];
		}

		// Category breakdown. Kept only if it adds up to the TOTAL row.
		$cats = self::parse_categories( $t );
		if ( null !== $cats && null !== $total ) {
			$sum_v = 0;
			$sum_p = 0;
			foreach ( $cats as $c ) {
				$sum_v += $c['value'];
				$sum_p += $c['permits'];
			}
			if ( abs( $sum_v - $total['value'] ) > 1 || $sum_p !== $total['permits'] ) {
				$cats    = null;
				$flags[] = 'category rows did not add up to the TOTAL row, so the breakdown is hidden for this month';
			}
		} else {
			$cats = null;
		}

		$out = array(
			'month'       => $month,
			'permits'     => $cur['permits'],
			'value'       => $cur['value'],
			'ytd_permits' => $cur['ytd_permits'],
			'ytd_value'   => $cur['ytd_value'],
			'units_total' => $units_total,
			'units'       => $units,
			'categories'  => $cats,
			'groups'      => $cats ? self::group( $cats ) : null,
			'verified'    => null !== $total && abs( $total['value'] - $cur['value'] ) <= 1 && $total['permits'] === $cur['permits'],
			'prior'       => array(),
			'flags'       => $flags,
		);
		foreach ( $cmp as $y => $c ) {
			if ( $y !== (int) $year ) {
				$out['prior'][ $y ] = $c;
			}
		}
		return $out;
	}

	/** Read the left-hand category table. Returns key => array(permits, value) or null. */
	private static function parse_categories( $t ) {
		$cats = array();
		$work = $t;

		// Multi-family row: "TOWNHOUSE UNITS: 0 APARTMENT UNITS: 0 DUPLEX: 0 DUPLEX W/SUITE: 1 1 $900,000.00".
		// Multi-family row. Its label changed over the years, so try each form in turn.
		// The unit count after "DUPLEX W/SUITE:" is sometimes missing from the text, so it is optional.
		$multi = array(
			'/DUPLEX W\s*\/\s*SUITE:\s*(?:\d{1,4}\s+)?(\d{1,4})\s*\$\s*([\d,]+\.\d{2})/',
			'/DUPLEX:\s*\d{1,4}\s+(\d{1,4})\s*\$\s*([\d,]+\.\d{2})/',
			'/APARTMENT UNITS:\s*\d{1,4}\s+(\d{1,4})\s*\$\s*([\d,]+\.\d{2})/',
			'/MULTI - FAMILY DWELLINGS \(\d+ Units\) - Duplex\s+(\d{1,4})\s*\$\s*([\d,]+\.\d{2})/i',
		);
		foreach ( $multi as $re ) {
			if ( preg_match( $re, $work, $m ) ) {
				$cats['multi_family'] = array( 'permits' => (int) $m[1], 'value' => self::money( $m[2] ) );
				break;
			}
		}

		foreach ( self::CATEGORIES as $key => $label ) {
			$lab = self::normalise( $label );
			$re  = '/' . preg_quote( $lab, '/' ) . '(?!\s*W\/)(?![A-Z])\s*(\d{1,4})\s*\$\s*([\d,]+\.\d{2})/';
			if ( preg_match( $re, $work, $m, PREG_OFFSET_CAPTURE ) ) {
				$permits = (int) $m[1][0];
				// A 4-digit "permits" value is really a year from the comparison box.
				if ( $permits > 500 ) {
					$work = substr_replace( $work, str_repeat( '#', strlen( $lab ) ), $m[0][1], strlen( $lab ) );
					continue;
				}
				$cats[ $key ] = array( 'permits' => $permits, 'value' => self::money( $m[2][0] ) );
				// Blank out the label so a shorter label cannot match it again.
				$work = substr_replace( $work, str_repeat( '#', strlen( $lab ) ), $m[0][1], strlen( $lab ) );
			} elseif ( false !== ( $pos = strpos( $work, $lab ) ) ) {
				$work = substr_replace( $work, str_repeat( '#', strlen( $lab ) ), $pos, strlen( $lab ) );
			}
		}
		return $cats ? $cats : null;
	}

	private static function group( $cats ) {
		$g = array();
		foreach ( self::GROUPS as $gk => $keys ) {
			$g[ $gk ] = array( 'permits' => 0, 'value' => 0.0 );
			foreach ( $keys as $k ) {
				if ( isset( $cats[ $k ] ) ) {
					$g[ $gk ]['permits'] += $cats[ $k ]['permits'];
					$g[ $gk ]['value']   += $cats[ $k ]['value'];
				}
			}
			$g[ $gk ]['value'] = round( $g[ $gk ]['value'], 2 );
		}
		return $g;
	}
}
