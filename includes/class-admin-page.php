<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPCWS_Admin_Page {

	const PAGE_SLUG = 'wpcws-webhook-sync';

	public function register_menu(): void {
		add_menu_page(
			__( 'CRM Webhook Sync', 'wp-crm-webhook-sync' ),
			__( 'CRM Webhook Sync', 'wp-crm-webhook-sync' ),
			'manage_options',
			self::PAGE_SLUG,
			[ $this, 'render_page' ],
			'dashicons-update-alt',
			58
		);
	}

	public static function handle_save_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sem permissão para alterar definições.', 'wp-crm-webhook-sync' ) );
		}
		check_admin_referer( 'wpcws_save_settings_action', 'wpcws_nonce' );

		$url     = isset( $_POST['wpcws_webhook_url'] ) ? esc_url_raw( wp_unslash( $_POST['wpcws_webhook_url'] ) ) : '';
		$secret  = isset( $_POST['wpcws_webhook_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['wpcws_webhook_secret'] ) ) : '';
		$api_key = isset( $_POST['wpcws_rest_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['wpcws_rest_api_key'] ) ) : '';

		update_option( 'wpcws_webhook_url', $url, false );
		if ( '' !== $secret ) {
			update_option( 'wpcws_webhook_secret', $secret, false );
		}
		update_option( 'wpcws_rest_api_key', $api_key, false );

		wp_safe_redirect(
			add_query_arg(
				[
					'page'        => self::PAGE_SLUG,
					'wpcws_saved' => '1',
				],
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public static function handle_retry_job(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sem permissão para reenviar jobs.', 'wp-crm-webhook-sync' ) );
		}
		$job_id = isset( $_GET['job_id'] ) ? (int) $_GET['job_id'] : 0;
		check_admin_referer( 'wpcws_retry_job_' . $job_id );

		if ( $job_id > 0 ) {
			WPCWS_Queue_Repository::reset_for_manual_retry( $job_id );
			WPCWS_Webhook_Dispatcher::process_due_jobs( 10 );
		}

		wp_safe_redirect(
			add_query_arg(
				[
					'page'          => self::PAGE_SLUG,
					'wpcws_retried' => '1',
				],
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public static function handle_run_queue_now(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sem permissão para executar a fila.', 'wp-crm-webhook-sync' ) );
		}
		check_admin_referer( 'wpcws_run_queue_now_action' );

		$summary = WPCWS_Webhook_Dispatcher::process_due_jobs( 25 );

		wp_safe_redirect(
			add_query_arg(
				[
					'page'       => self::PAGE_SLUG,
					'wpcws_ran'  => '1',
					'processed'  => (int) $summary['processed'],
					'succeeded'  => (int) $summary['succeeded'],
				],
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$stats = WPCWS_Queue_Repository::get_stats();
		$jobs  = WPCWS_Queue_Repository::get_recent_jobs( 50 );

		$url_locked    = defined( 'WPCWS_WEBHOOK_URL' ) && '' !== trim( (string) WPCWS_WEBHOOK_URL );
		$secret_locked = defined( 'WPCWS_WEBHOOK_SECRET' ) && '' !== (string) WPCWS_WEBHOOK_SECRET;

		$current_url     = wpcws_get_webhook_url();
		$current_api_key = (string) get_option( 'wpcws_rest_api_key', '' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'CRM Webhook Sync — Fila & Integração', 'wp-crm-webhook-sync' ); ?></h1>

			<?php if ( isset( $_GET['wpcws_saved'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Definições guardadas com sucesso.', 'wp-crm-webhook-sync' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['wpcws_retried'] ) ) : ?>
				<div class="notice notice-info is-dismissible"><p><?php esc_html_e( 'Job reenfileirado e processado.', 'wp-crm-webhook-sync' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['wpcws_ran'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php
					printf(
						/* translators: 1: processed count, 2: succeeded count */
						esc_html__( 'Processamento concluído: %1$d job(s) processado(s), %2$d entregue(s) com sucesso.', 'wp-crm-webhook-sync' ),
						isset( $_GET['processed'] ) ? (int) $_GET['processed'] : 0,
						isset( $_GET['succeeded'] ) ? (int) $_GET['succeeded'] : 0
					);
					?>
				</p></div>
			<?php endif; ?>

			<p>
				<strong><?php esc_html_e( 'Pendentes:', 'wp-crm-webhook-sync' ); ?></strong> <?php echo (int) $stats['pending']; ?> |
				<strong><?php esc_html_e( 'Sincronizados:', 'wp-crm-webhook-sync' ); ?></strong> <?php echo (int) $stats['synced']; ?> |
				<strong><?php esc_html_e( 'Falhados:', 'wp-crm-webhook-sync' ); ?></strong> <?php echo (int) $stats['failed']; ?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-bottom:20px;">
				<input type="hidden" name="action" value="wpcws_run_queue_now" />
				<?php wp_nonce_field( 'wpcws_run_queue_now_action' ); ?>
				<?php submit_button( __( 'Executar Fila Agora', 'wp-crm-webhook-sync' ), 'secondary', 'submit', false ); ?>
			</form>

			<h2><?php esc_html_e( 'Histórico de Entregas', 'wp-crm-webhook-sync' ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'ID', 'wp-crm-webhook-sync' ); ?></th>
						<th><?php esc_html_e( 'Lead ID', 'wp-crm-webhook-sync' ); ?></th>
						<th><?php esc_html_e( 'Destino', 'wp-crm-webhook-sync' ); ?></th>
						<th><?php esc_html_e( 'Estado', 'wp-crm-webhook-sync' ); ?></th>
						<th><?php esc_html_e( 'Tentativas', 'wp-crm-webhook-sync' ); ?></th>
						<th><?php esc_html_e( 'Último Erro', 'wp-crm-webhook-sync' ); ?></th>
						<th><?php esc_html_e( 'Ação', 'wp-crm-webhook-sync' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $jobs ) ) : ?>
						<tr><td colspan="7"><?php esc_html_e( 'Sem jobs registados na fila.', 'wp-crm-webhook-sync' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $jobs as $job ) : ?>
							<?php
							$job_id   = (int) $job['id'];
							$retry_url = wp_nonce_url(
								add_query_arg(
									[
										'action' => 'wpcws_retry_job',
										'job_id' => $job_id,
									],
									admin_url( 'admin-post.php' )
								),
								'wpcws_retry_job_' . $job_id
							);
							?>
							<tr>
								<td><?php echo $job_id; ?></td>
								<td><?php echo (int) $job['lead_id']; ?></td>
								<td><?php echo esc_html( (string) $job['endpoint_url'] ); ?></td>
								<td><?php echo esc_html( strtoupper( (string) $job['status'] ) ); ?></td>
								<td><?php echo (int) $job['attempts'] . ' / ' . (int) $job['max_attempts']; ?></td>
								<td><?php echo esc_html( (string) ( $job['last_error'] ?? '—' ) ); ?></td>
								<td><a class="button button-small" href="<?php echo esc_url( $retry_url ); ?>"><?php esc_html_e( 'Reenviar', 'wp-crm-webhook-sync' ); ?></a></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<h2 style="margin-top:32px;"><?php esc_html_e( 'Configuração de Integração', 'wp-crm-webhook-sync' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wpcws_save_settings" />
				<?php wp_nonce_field( 'wpcws_save_settings_action', 'wpcws_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wpcws_webhook_url"><?php esc_html_e( 'URL do Webhook (CRM / Automação)', 'wp-crm-webhook-sync' ); ?></label></th>
						<td>
							<input type="url" id="wpcws_webhook_url" name="wpcws_webhook_url" class="regular-text" value="<?php echo esc_attr( $current_url ); ?>" <?php disabled( $url_locked ); ?> />
							<?php if ( $url_locked ) : ?>
								<p class="description"><?php esc_html_e( 'Definido via constante WPCWS_WEBHOOK_URL em wp-config.php.', 'wp-crm-webhook-sync' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpcws_webhook_secret"><?php esc_html_e( 'Segredo HMAC-SHA256', 'wp-crm-webhook-sync' ); ?></label></th>
						<td>
							<input type="password" id="wpcws_webhook_secret" name="wpcws_webhook_secret" class="regular-text" autocomplete="new-password" placeholder="<?php echo $secret_locked ? '•••••••• (wp-config.php)' : 'Deixar vazio para manter atual'; ?>" <?php disabled( $secret_locked ); ?> />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpcws_rest_api_key"><?php esc_html_e( 'Chave REST API (X-Suite-Api-Key)', 'wp-crm-webhook-sync' ); ?></label></th>
						<td>
							<input type="text" id="wpcws_rest_api_key" name="wpcws_rest_api_key" class="regular-text" value="<?php echo esc_attr( $current_api_key ); ?>" />
							<p class="description"><?php esc_html_e( 'Endpoint: POST /wp-json/suite/v1/leads', 'wp-crm-webhook-sync' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Guardar Definições', 'wp-crm-webhook-sync' ) ); ?>
			</form>
		</div>
		<?php
	}
}
