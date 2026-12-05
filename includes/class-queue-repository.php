<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPCWS_Queue_Repository {

	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'wpcws_webhook_jobs';
	}

	public static function create_table(): void {
		global $wpdb;
		$table_name      = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			lead_id BIGINT UNSIGNED NOT NULL,
			endpoint_url VARCHAR(500) NOT NULL,
			payload_json LONGTEXT NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			attempts INT UNSIGNED NOT NULL DEFAULT 0,
			max_attempts INT UNSIGNED NOT NULL DEFAULT 5,
			next_retry_at DATETIME NOT NULL,
			last_error TEXT NULL,
			synced_at DATETIME NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY idx_status_retry (status, next_retry_at),
			KEY idx_lead_id (lead_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	public static function enqueue( int $lead_id, string $endpoint_url, array $payload, int $max_attempts = 5 ): int {
		global $wpdb;

		$envelope = [
			'event'        => 'lead.created',
			'occurred_at'  => gmdate( 'c' ),
			'site_url'     => home_url( '/' ),
			'lead_id'      => $lead_id,
			'data'         => $payload,
		];

		$encoded = wp_json_encode( $envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $encoded ) {
			return 0;
		}

		$inserted = $wpdb->insert(
			self::table_name(),
			[
				'lead_id'       => $lead_id,
				'endpoint_url'  => esc_url_raw( $endpoint_url ),
				'payload_json'  => $encoded,
				'status'        => 'pending',
				'attempts'      => 0,
				'max_attempts'  => max( 1, $max_attempts ),
				'next_retry_at' => current_time( 'mysql', true ),
			],
			[ '%d', '%s', '%s', '%s', '%d', '%d', '%s' ]
		);

		if ( false === $inserted ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[WPCWS] Falha ao inserir job na fila: ' . $wpdb->last_error );
			}
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	public static function get_due_jobs( int $limit = 20 ): array {
		global $wpdb;
		$table = self::table_name();
		$now   = current_time( 'mysql', true );

		$sql = $wpdb->prepare(
			"SELECT * FROM {$table}
			WHERE status IN ('pending', 'failed')
			  AND attempts < max_attempts
			  AND next_retry_at <= %s
			ORDER BY id ASC
			LIMIT %d",
			$now,
			$limit
		);

		$rows = $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}

	public static function mark_synced( int $job_id ): void {
		global $wpdb;
		$now_gmt = current_time( 'mysql', true );

		$wpdb->update(
			self::table_name(),
			[
				'status'     => 'synced',
				'last_error' => null,
				'synced_at'  => $now_gmt,
			],
			[ 'id' => $job_id ],
			[ '%s', '%s', '%s' ],
			[ '%d' ]
		);
	}

	public static function mark_retry_or_failed( array $job, string $error_message ): void {
		global $wpdb;

		$job_id       = (int) $job['id'];
		$attempts     = (int) $job['attempts'] + 1;
		$max_attempts = max( 1, (int) $job['max_attempts'] );
		$is_final     = $attempts >= $max_attempts;

		// Backoff exponencial: 30s, 60s, 120s, 240s... até 3600s
		$delay_seconds = min( 3600, (int) ( 30 * pow( 2, max( 0, $attempts - 1 ) ) ) );
		$next_retry    = gmdate( 'Y-m-d H:i:s', time() + $delay_seconds );

		$wpdb->update(
			self::table_name(),
			[
				'status'        => $is_final ? 'failed' : 'pending',
				'attempts'      => $attempts,
				'last_error'    => sanitize_text_field( mb_substr( $error_message, 0, 500 ) ),
				'next_retry_at' => $next_retry,
			],
			[ 'id' => $job_id ],
			[ '%s', '%d', '%s', '%s' ],
			[ '%d' ]
		);
	}

	public static function reset_for_manual_retry( int $job_id ): void {
		global $wpdb;

		$wpdb->update(
			self::table_name(),
			[
				'status'        => 'pending',
				'attempts'      => 0,
				'last_error'    => null,
				'next_retry_at' => current_time( 'mysql', true ),
			],
			[ 'id' => $job_id ],
			[ '%s', '%d', '%s', '%s' ],
			[ '%d' ]
		);
	}

	public static function get_recent_jobs( int $limit = 50 ): array {
		global $wpdb;
		$table = self::table_name();

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : [];
	}

	public static function get_stats(): array {
		global $wpdb;
		$table = self::table_name();

		$rows = $wpdb->get_results(
			"SELECT status, COUNT(*) AS total FROM {$table} GROUP BY status",
			ARRAY_A
		);

		$stats = [
			'pending' => 0,
			'synced'  => 0,
			'failed'  => 0,
		];

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$st = (string) ( $row['status'] ?? '' );
				if ( isset( $stats[ $st ] ) ) {
					$stats[ $st ] = (int) $row['total'];
				}
			}
		}

		return $stats;
	}
}
