<?php
/**
 * Rotas internas da tela "Criar JSON" e o download do arquivo.
 *
 * Só para administradores (manage_options), com nonce. Cada administrador só
 * enxerga a própria geração.
 *
 * @package CemadenInscricoes
 */

namespace CemadenInscricoes;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Rotas da exportação.
 */
final class Rest_Exportacao {

	/** Ação do download (admin-post.php) e do nonce dele. */
	public const ACAO_BAIXAR = 'cedu_inscricoes_baixar_json';

	/** Registra as rotas e o download. */
	public static function registrar(): void {
		add_action( 'rest_api_init', array( self::class, 'registrar_rotas' ) );
		add_action( 'admin_post_' . self::ACAO_BAIXAR, array( self::class, 'baixar' ) );
	}

	/** Registra as rotas. */
	public static function registrar_rotas(): void {
		$pode = array( Rest_Admin::class, 'pode' );

		register_rest_route(
			Rest_Admin::NAMESPACE,
			'/exportacao',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static fn() => self::responder( array( 'estado' => Exportador::situacao( get_current_user_id() ) ) ), // Em objeto: null sozinho sai com corpo vazio.
					'permission_callback' => $pode,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'iniciar' ),
					'permission_callback' => $pode,
					'args'                => array(
						'origem'  => array(
							'type'     => 'string',
							'enum'     => Exportador::origens(),
							'required' => true,
						),
						'edicao'  => array(
							'type'      => 'string',
							'default'   => '',
							'maxLength' => 200,
						),
						'lixeira' => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'ciente'  => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => static fn() => self::responder( array( 'apagado' => Exportador::apagar( get_current_user_id() ) ) ),
					'permission_callback' => $pode,
				),
			)
		);

		register_rest_route(
			Rest_Admin::NAMESPACE,
			'/exportacao/lote',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => static fn() => self::responder( Exportador::lote( get_current_user_id() ) ),
				'permission_callback' => $pode,
			)
		);

		register_rest_route(
			Rest_Admin::NAMESPACE,
			'/exportacao/registro',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'registro' ),
				'permission_callback' => $pode,
				'args'                => array(
					'n' => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
				),
			)
		);
	}

	/**
	 * Começa uma geração. Exige a confirmação de ciência em cada uma.
	 *
	 * @param WP_REST_Request $request Requisição.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function iniciar( WP_REST_Request $request ) {
		if ( true !== $request['ciente'] ) {
			return new WP_Error( 'sem_ciencia', __( 'Confirme que está ciente do uso adequado dos dados pessoais.', 'cedu-inscricoes-campanhas' ), array( 'status' => 400 ) );
		}
		return self::responder( Exportador::iniciar( $request['origem'], $request['edicao'], $request['lixeira'] ) );
	}

	/**
	 * Um registro do arquivo, para o exemplo na tela. Vai como texto: a tela
	 * formata, sem passar de novo pela conversão do PHP.
	 *
	 * @param WP_REST_Request $request Requisição.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function registro( WP_REST_Request $request ) {
		$texto = Exportador::registro( get_current_user_id(), $request['n'] );
		return self::responder( is_wp_error( $texto ) ? $texto : array( 'json' => $texto ) );
	}

	/** Entrega o arquivo ao administrador que o gerou. */
	public static function baixar(): void {
		if ( ! Rest_Admin::pode() ) {
			wp_die( esc_html__( 'Você não tem permissão para baixar este arquivo.', 'cedu-inscricoes-campanhas' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACAO_BAIXAR );
		Exportador::baixar( get_current_user_id() );
	}

	/**
	 * Resposta que nunca fica em cache (contém dados pessoais).
	 *
	 * @param mixed $dados Dados ou erro.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function responder( $dados ) {
		return is_wp_error( $dados ) ? $dados : new WP_REST_Response( $dados, 200, array( 'Cache-Control' => 'no-store, private' ) );
	}
}
