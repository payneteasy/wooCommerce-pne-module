<?php

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// drop a custom database table
global $wpdb;
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}payneteasy_transactions");

// plugin settings (the plugin has no option to keep its data)
delete_option('woocommerce_payneteasy_settings');

// request windows of the result addresses (options payneteasy_win_*)
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('payneteasy_win_').'%'));

// order meta created by the plugin (orders in posts and in the order tables)
$meta_like = array($wpdb->esc_like('_paynet_sale_').'%', $wpdb->esc_like('_paynet_refund_').'%', $wpdb->esc_like('_paynet_nonpayment_').'%');

$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s", $meta_like[0], $meta_like[1], $meta_like[2]));

$orders_meta = $wpdb->prefix.'wc_orders_meta';

if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($orders_meta))) === $orders_meta) {
	$wpdb->query($wpdb->prepare("DELETE FROM {$orders_meta} WHERE meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s", $meta_like[0], $meta_like[1], $meta_like[2]));
}
