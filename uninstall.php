<?php
/**
 * Removes everything the plugin stored when it is deleted from Plugins.
 * (Deactivating keeps it all, so a reactivation picks up where it left off.)
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$arosis_options = array(
	'arosis_api_key',
	'arosis_api_url', // Settings field removed in 1.1.0; cleaned up for older installs.
	'arosis_kb_cache',
	'arosis_content_cache',
	'arosis_last_sync',
	'arosis_last_content_sync',
	'arosis_site_verification_token',
	'arosis_site_verification_pending',
	'arosis_schema_enabled',
	'arosis_account_inactive',
	'arosis_kb_unpublished',
	'arosis_sync_consent',
	'arosis_plugin_version',
);
foreach ( $arosis_options as $arosis_option ) {
	delete_option( $arosis_option );
}

wp_clear_scheduled_hook( 'arosis_visibility_daily_sync' );
