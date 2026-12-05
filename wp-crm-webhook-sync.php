<?php
/**
 * Plugin Name: WP CRM Webhook Sync
 * Plugin URI: https://github.com/joaofdomingues/wp-crm-webhook-sync
 * Description: Envio assíncrono de leads via webhook assinado (HMAC-SHA256), endpoint REST e retentativas com backoff exponencial.
 * Version: 1.0.0
 * Author: João Francisco Carreira Domingues
 * License: GPL-2.0-or-later
 * Text Domain: wp-crm-webhook-sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPCWS_VERSION', '1.0.0' );
define( 'WPCWS_PLUGIN_FILE', __FILE__ );
define( 'WPCWS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPCWS_CRON_HOOK', 'wpcws_process_webhook_queue' );
define( 'WPCWS_SINGLE_BATCH_HOOK', 'wpcws_process_single_batch' );

// Podem ser definidos em wp-config.php ou configurados no painel WP Admin -> CRM Webhook Sync
if ( ! defined( 'WPCWS_WEBHOOK_URL' ) ) {
	define( 'WPCWS_WEBHOOK_URL', '' );
}
if ( ! defined( 'WPCWS_WEBHOOK_SECRET' ) ) {
	define( 'WPCWS_WEBHOOK_SECRET', '' );
}

require_once WPCWS_PLUGIN_DIR . 'includes/class-queue-repository.php';
require_once WPCWS_PLUGIN_DIR . 'includes/class-webhook-dispatcher.php';
require_once WPCWS_PLUGIN_DIR . 'includes/class-rest-controller.php';
require_once WPCWS_PLUGIN_DIR . 'includes/class-admin-page.php';

register_activation_hook( __FILE__, static function () {
	WPCWS_Queue_Repository::create_table();

	if ( ! wp_next_scheduled( WPCWS_CRON_HOOK ) ) {
		wp_schedule_event( time() + 60, 'wpcws_every_five_minutes', WPCWS_CRON_HOOK );
	}

	flush_rewrite_rules();
} );

register_deactivation_hook( __FILE__, static function () {
	foreach ( [ WPCWS_CRON_HOOK, WPCWS_SINGLE_BATCH_HOOK ] as $hook ) {
		$timestamp = wp_next_scheduled( $hook );
		while ( $timestamp ) {
			wp_unschedule_event( $timestamp, $hook );
			$timestamp = wp_next_scheduled( $hook );
		}
	}
} );

add_filter( 'cron_schedules', static function ( array $schedules ): array {
	if ( ! isset( $schedules['wpcws_every_five_minutes'] ) ) {
		$schedules['wpcws_every_five_minutes'] = [
			'interval' => 300,
			'display'  => __( 'A cada 5 minutos (CRM Webhook Sync)', 'wp-crm-webhook-sync' ),
		];
	}
	return $schedules;
} );

/**
 * Resolve o URL efetivo do webhook: constante em wp-config.php tem prioridade,
 * seguindo-se a opção guardada no painel de definições.
 */
function wpcws_get_webhook_url(): string {
	if ( defined( 'WPCWS_WEBHOOK_URL' ) && '' !== trim( (string) WPCWS_WEBHOOK_URL ) ) {
		return esc_url_raw( (string) WPCWS_WEBHOOK_URL );
	}
	$opt = get_option( 'wpcws_webhook_url', '' );
	return is_string( $opt ) ? esc_url_raw( $opt ) : '';
}

/**
 * Resolve o segredo HMAC efetivo.
 */
function wpcws_get_webhook_secret(): string {
	if ( defined( 'WPCWS_WEBHOOK_SECRET' ) && '' !== (string) WPCWS_WEBHOOK_SECRET ) {
		return (string) WPCWS_WEBHOOK_SECRET;
	}
	$opt = get_option( 'wpcws_webhook_secret', '' );
	return is_string( $opt ) ? $opt : '';
}

/**
 * Listener do evento de criação de lead (compatível com campetra_lead_created
 * ou endpoint REST POST /wp-json/suite/v1/leads).
 */
add_action( 'campetra_lead_created', static function ( $lead_id, array $payload ): void {
	$endpoint = wpcws_get_webhook_url();
	if ( '' === $endpoint ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( sprintf( '[WPCWS] Lead #%d ignorado: nenhum endpoint de webhook configurado.', (int) $lead_id ) );
		}
		return;
	}

	$job_id = WPCWS_Queue_Repository::enqueue( (int) $lead_id, $endpoint, $payload );
	if ( $job_id > 0 && ! wp_next_scheduled( WPCWS_SINGLE_BATCH_HOOK ) ) {
		wp_schedule_single_event( time() + 3, WPCWS_SINGLE_BATCH_HOOK );
	}
}, 10, 2 );

add_action( WPCWS_CRON_HOOK, [ 'WPCWS_Webhook_Dispatcher', 'process_due_jobs' ] );
add_action( WPCWS_SINGLE_BATCH_HOOK, [ 'WPCWS_Webhook_Dispatcher', 'process_due_jobs' ] );

add_action( 'rest_api_init', static function (): void {
	$controller = new WPCWS_REST_Controller();
	$controller->register_routes();
} );

add_action( 'admin_menu', static function (): void {
	$admin = new WPCWS_Admin_Page();
	$admin->register_menu();
} );

add_action( 'admin_post_wpcws_save_settings', [ 'WPCWS_Admin_Page', 'handle_save_settings' ] );
add_action( 'admin_post_wpcws_retry_job', [ 'WPCWS_Admin_Page', 'handle_retry_job' ] );
add_action( 'admin_post_wpcws_run_queue_now', [ 'WPCWS_Admin_Page', 'handle_run_queue_now' ] );
