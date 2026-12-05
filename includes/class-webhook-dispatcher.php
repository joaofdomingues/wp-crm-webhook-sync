<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPCWS_Webhook_Dispatcher {

	public static function process_due_jobs( int $limit = 20 ): array {
		$jobs    = WPCWS_Queue_Repository::get_due_jobs( $limit );
		$summary = [
			'processed' => 0,
			'succeeded' => 0,
			'failed'    => 0,
		];

		foreach ( $jobs as $job ) {
			$summary['processed']++;
			if ( self::dispatch_job( $job ) ) {
				$summary['succeeded']++;
			} else {
				$summary['failed']++;
			}
		}

		return $summary;
	}

	public static function dispatch_job( array $job ): bool {
		$job_id   = (int) ( $job['id'] ?? 0 );
		$url      = esc_url_raw( (string) ( $job['endpoint_url'] ?? '' ) );
		$body     = (string) ( $job['payload_json'] ?? '' );
		$attempts = (int) ( $job['attempts'] ?? 0 ) + 1;

		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			WPCWS_Queue_Repository::mark_retry_or_failed( $job, 'URL de webhook inválida ou bloqueada pela validação HTTP.' );
			return false;
		}

		$timestamp = (string) time();
		$headers   = [
			'Content-Type'      => 'application/json; charset=utf-8',
			'User-Agent'        => 'WP-CRM-Webhook-Sync/' . WPCWS_VERSION . '; ' . home_url( '/' ),
			'X-Suite-Event'     => 'lead.created',
			'X-Suite-Timestamp' => $timestamp,
			'X-Suite-Attempt'   => (string) $attempts,
			'Idempotency-Key'   => 'lead-' . (int) ( $job['lead_id'] ?? 0 ) . '-job-' . $job_id,
		];

		$secret = wpcws_get_webhook_secret();
		if ( '' !== $secret ) {
			$signed_payload             = $timestamp . '.' . $body;
			$headers['X-Suite-Signature'] = 'sha256=' . hash_hmac( 'sha256', $signed_payload, $secret );
		}

		$response = wp_remote_post(
			$url,
			[
				'timeout'     => 8,
				'redirection' => 2,
				'headers'     => $headers,
				'body'        => $body,
			]
		);

		if ( is_wp_error( $response ) ) {
			WPCWS_Queue_Repository::mark_retry_or_failed( $job, $response->get_error_message() );
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( $code >= 200 && $code < 300 ) {
			WPCWS_Queue_Repository::mark_synced( $job_id );
			return true;
		}

		$resp_body = wp_remote_retrieve_body( $response );
		$clean_msg = trim( wp_strip_all_tags( (string) $resp_body ) );
		$error     = sprintf( 'HTTP %d%s', $code, '' !== $clean_msg ? ': ' . mb_substr( $clean_msg, 0, 200 ) : '' );

		WPCWS_Queue_Repository::mark_retry_or_failed( $job, $error );
		return false;
	}
}
