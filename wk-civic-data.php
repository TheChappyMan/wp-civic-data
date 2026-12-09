<?php
/**
 * Plugin Name:       West Kelowna Civic Data
 * Description:       Civic data dashboards built from City of West Kelowna open GIS data. Shortcodes: [wk_neighbourhood_map], [wk_building_permits] and [wk_ocp]. Data refreshes automatically once a day.
 * Version:           1.3.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Justin Chapman
 * License:           GPL-2.0-or-later
 * Update URI:        https://github.com/TheChappyMan/wp-civic-data
 * Text Domain:       wk-civic-data
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WKCD_VERSION', '1.3.1' );

// GitHub repo that holds the releases.
define( 'WKCD_GITHUB_REPO', 'https://github.com/TheChappyMan/wp-civic-data/' );
// Update info file attached to every release. Downloaded from github.com, not the
// rate-limited GitHub API, so shared hosting does not run into 403 errors.
define( 'WKCD_UPDATE_JSON', 'https://github.com/TheChappyMan/wp-civic-data/releases/latest/download/update.json' );
define( 'WKCD_FILE', __FILE__ );
define( 'WKCD_DIR', plugin_dir_path( __FILE__ ) );
define( 'WKCD_URL', plugin_dir_url( __FILE__ ) );

require_once WKCD_DIR . 'includes/class-wkcd-geo.php';
require_once WKCD_DIR . 'includes/class-wkcd-neighbourhoods.php';
require_once WKCD_DIR . 'includes/class-wkcd-permits-live.php';
require_once WKCD_DIR . 'includes/class-wkcd-permit-stats.php';
require_once WKCD_DIR . 'includes/class-wkcd-ocp.php';
require_once WKCD_DIR . 'includes/class-wkcd-plugin.php';
require_once WKCD_DIR . 'includes/class-wkcd-admin.php';

register_activation_hook( __FILE__, array( 'WKCD_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WKCD_Plugin', 'deactivate' ) );

// Updates from GitHub releases (Plugin Update Checker by Janis Elsts, MIT licence).
require_once WKCD_DIR . 'lib/plugin-update-checker/plugin-update-checker.php';
$wkcd_updates = \YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker(
	WKCD_UPDATE_JSON,
	__FILE__,
	'wk-civic-data'
);
WKCD_Admin::$updater = $wkcd_updates;

// Keep the last update error so it can be shown on Tools > WK Civic Data.
add_action(
	'puc_api_error',
	function ( $error, $response = null, $url = null, $slug = null ) {
		if ( null !== $slug && 'wk-civic-data' !== $slug ) {
			return;
		}
		$msg = is_wp_error( $error ) ? $error->get_error_message() : 'Unknown error';
		if ( is_array( $response ) ) {
			$code = wp_remote_retrieve_response_code( $response );
			if ( $code ) {
				$msg .= ' (HTTP ' . $code . ')';
			}
		}
		update_option( 'wkcd_update_error', array( 'time' => time(), 'message' => sanitize_text_field( $msg ) ), false );
	},
	10,
	4
);

WKCD_Plugin::init();
WKCD_Admin::init();

