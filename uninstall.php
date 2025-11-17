<?php
/**
 * Uninstall routine for HTML Professional Product Description Sync
 *
 * @package hppd
 */

if ( ! defined('WP_UNINSTALL_PLUGIN') ) {
    exit;
}

delete_option('hppd_options');

global $wpdb;
$nonce_table = $wpdb->prefix . 'hppd_nonce';
$req_table   = $wpdb->prefix . 'hppd_requests';

// Безпечно дропаємо, екземпляри таблиць префіксовані
$wpdb->query( "DROP TABLE IF EXISTS `{$nonce_table}`" );
$wpdb->query( "DROP TABLE IF EXISTS `{$req_table}`" );
