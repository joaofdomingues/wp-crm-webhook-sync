<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPCWS_REST_Controller extends WP_REST_Controller {

	protected $namespace = 'suite/v1';
	protected $rest_base = 'leads';

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'create_lead' ],
					'permission_callback' => [ $this, 'create_lead_permissions_check' ],
					'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::CREATABLE ),
				],
			]
		);
	}

	public function create_lead_permissions_check( WP_REST_Request $request ) {
		// Aceita utilizador autenticado com capacidade edit_posts ou header X-Suite-Api-Key
		if ( current_user_can( 'edit_posts' ) ) {
			return true;
		}

		$provided_key = sanitize_text_field( (string) $request->get_header( 'X-Suite-Api-Key' ) );
		$expected_key = (string) get_option( 'wpcws_rest_api_key', '' );

		if ( '' !== $expected_key && '' !== $provided_key && hash_equals( $expected_key, $provided_key ) ) {
			return true;
		}

		return new WP_Error(
			'wpcws_rest_forbidden',
			__( 'Autenticação inválida para ingestão de leads via REST API.', 'wp-crm-webhook-sync' ),
			[ 'status' => rest_authorization_required_code() ]
		);
	}

	public function create_lead( WP_REST_Request $request ) {
		$name    = sanitize_text_field( (string) $request->get_param( 'name' ) );
		$email   = sanitize_email( (string) $request->get_param( 'email' ) );
		$area    = sanitize_text_field( (string) $request->get_param( 'area' ) );
		$message = sanitize_textarea_field( (string) $request->get_param( 'message' ) );

		if ( '' === $name || ! is_email( $email ) ) {
			return new WP_Error(
				'wpcws_invalid_lead',
				__( 'Nome e email válido são obrigatórios.', 'wp-crm-webhook-sync' ),
				[ 'status' => 400 ]
			);
		}

		$payload = [
			'source'  => 'rest_api',
			'name'    => $name,
			'email'   => $email,
			'area'    => '' !== $area ? $area : 'Geral',
			'message' => $message,
		];

		$lead_id = (int) apply_filters( 'wpcws_persist_rest_lead', 0, $payload );
		if ( $lead_id <= 0 ) {
			$lead_id = (int) wp_insert_post(
				[
					'post_type'    => 'post',
					'post_status'  => 'private',
					'post_title'   => sprintf( 'Lead REST: %s (%s)', $name, $email ),
					'post_content' => wp_json_encode( $payload, JSON_UNESCAPED_UNICODE ),
				],
				true
			);
			if ( is_wp_error( $lead_id ) ) {
				$lead_id = time();
			}
		}

		do_action( 'campetra_lead_created', $lead_id, $payload );

		$response = new WP_REST_Response(
			[
				'status'  => 'queued',
				'lead_id' => $lead_id,
			],
			202
		);

		return $response;
	}

	public function get_item_schema(): array {
		return [
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'lead',
			'type'       => 'object',
			'properties' => [
				'name'    => [ 'type' => 'string', 'required' => true ],
				'email'   => [ 'type' => 'string', 'format' => 'email', 'required' => true ],
				'area'    => [ 'type' => 'string', 'required' => false ],
				'message' => [ 'type' => 'string', 'required' => false ],
			],
		];
	}
}
