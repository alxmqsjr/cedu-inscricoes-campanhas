<?php
/**
 * Menus, telas e recursos do painel.
 *
 * @package CemadenInscricoes
 */

namespace CemadenInscricoes;

defined( 'ABSPATH' ) || exit;

/**
 * Telas do gerenciador.
 */
final class Admin {

	public const PAGINA_GERENCIAR     = 'cedu-inscricoes-gerenciar';
	public const PAGINA_MIDIAS        = 'cedu-inscricoes-midias';
	public const PAGINA_CRIAR_JSON    = 'cedu-inscricoes-criar-json';
	public const PAGINA_CONFIGURACOES = 'cedu-inscricoes-configuracoes';
	public const PAGINA_INFORMACOES   = 'cedu-inscricoes-informacoes';

	/** Opção de tela com itens por página. */
	public const OPCAO_POR_PAGINA = 'cedu_inscricoes_por_pagina';

	/** Capacidade exigida em todas as telas. */
	public const CAPACIDADE = 'manage_options';

	/**
	 * Hooks das telas criadas (para carregar CSS/JS só nelas).
	 *
	 * @var string[]
	 */
	private static array $telas = array();

	/**
	 * Tabela da tela atual (montada no load-*, antes de imprimir).
	 *
	 * @var Tabela_Inscricoes|Tabela_Midias|null
	 */
	private static ?\WP_List_Table $tabela = null;

	/** Registra os hooks. */
	public static function registrar(): void {
		add_action( 'admin_menu', array( self::class, 'menus' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'recursos' ) );
		add_action( 'admin_notices', array( self::class, 'aviso_chave' ) );
		add_filter( 'set-screen-option', array( self::class, 'salvar_opcao_tela' ), 10, 3 );
		add_filter( 'plugin_action_links_' . plugin_basename( ARQUIVO ), array( self::class, 'links_plugin' ) );
	}

	/** Submenus em "Inscrições". */
	public static function menus(): void {
		$pai = 'edit.php?post_type=' . Esquema::POST_TYPE;

		$gerenciar = add_submenu_page(
			$pai,
			__( 'Gerenciar inscrições', 'cedu-inscricoes-campanhas' ),
			__( 'Gerenciar', 'cedu-inscricoes-campanhas' ),
			self::CAPACIDADE,
			self::PAGINA_GERENCIAR,
			array( self::class, 'pagina_gerenciar' )
		);

		$midias = add_submenu_page(
			$pai,
			__( 'Mídias das inscrições', 'cedu-inscricoes-campanhas' ),
			__( 'Mídias', 'cedu-inscricoes-campanhas' ),
			self::CAPACIDADE,
			self::PAGINA_MIDIAS,
			array( self::class, 'pagina_midias' )
		);

		$json = add_submenu_page(
			$pai,
			__( 'Criar JSON', 'cedu-inscricoes-campanhas' ),
			__( 'Criar JSON', 'cedu-inscricoes-campanhas' ),
			self::CAPACIDADE,
			self::PAGINA_CRIAR_JSON,
			array( self::class, 'pagina_criar_json' )
		);

		$config = add_submenu_page(
			$pai,
			__( 'Configurações das inscrições', 'cedu-inscricoes-campanhas' ),
			__( 'Configurações', 'cedu-inscricoes-campanhas' ),
			self::CAPACIDADE,
			self::PAGINA_CONFIGURACOES,
			array( Configuracoes::class, 'pagina' )
		);

		$info = add_submenu_page(
			$pai,
			__( 'Informações e tutorial', 'cedu-inscricoes-campanhas' ),
			__( 'Informações', 'cedu-inscricoes-campanhas' ),
			self::CAPACIDADE,
			self::PAGINA_INFORMACOES,
			array( Informacoes::class, 'pagina' )
		);

		self::$telas = array_filter( array( $gerenciar, $midias, $json, $config, $info ) );

		if ( $info ) {
			add_action( "load-{$info}", array( Informacoes::class, 'processar_acoes' ) );
		}

		if ( $gerenciar ) {
			add_action( "load-{$gerenciar}", array( self::class, 'carregar_gerenciar' ) );
		}
		if ( $midias ) {
			add_action( "load-{$midias}", array( self::class, 'carregar_midias' ) );
		}
		if ( $config ) {
			add_action( "load-{$config}", array( Configuracoes::class, 'processar_acoes' ) );
		}
	}

	/** Prepara a tela de inscrições (opção de tela + tabela). */
	public static function carregar_gerenciar(): void {
		add_screen_option(
			'per_page',
			array(
				'default' => 50,
				'option'  => self::OPCAO_POR_PAGINA,
			)
		);
		self::$tabela = new Tabela_Inscricoes();
	}

	/** Prepara a tela de mídias. */
	public static function carregar_midias(): void {
		add_screen_option(
			'per_page',
			array(
				'default' => 50,
				'option'  => self::OPCAO_POR_PAGINA,
			)
		);
		self::$tabela = new Tabela_Midias();
	}

	/**
	 * Aceita a opção de itens por página.
	 *
	 * @param mixed  $status Valor atual.
	 * @param string $opcao  Nome da opção.
	 * @param mixed  $valor  Valor enviado.
	 * @return mixed
	 */
	public static function salvar_opcao_tela( $status, $opcao, $valor ) {
		return self::OPCAO_POR_PAGINA === $opcao ? min( 500, max( 1, (int) $valor ) ) : $status;
	}

	/** Tela "Gerenciar". */
	public static function pagina_gerenciar(): void {
		self::exigir_permissao();
		$tabela = self::$tabela instanceof Tabela_Inscricoes ? self::$tabela : new Tabela_Inscricoes();
		$tabela->prepare_items();
		require DIR . '/templates/admin/pagina-gerenciar.php';
	}

	/** Tela "Mídias". */
	public static function pagina_midias(): void {
		self::exigir_permissao();
		$tabela = self::$tabela instanceof Tabela_Midias ? self::$tabela : new Tabela_Midias();
		$tabela->prepare_items();
		require DIR . '/templates/admin/pagina-midias.php';
	}

	/** Tela "Criar JSON". */
	public static function pagina_criar_json(): void {
		self::exigir_permissao();
		$cedu_inscricoes_origens = self::origens_json();
		foreach ( $cedu_inscricoes_origens as $origem => $cartao ) {
			$cedu_inscricoes_origens[ $origem ] += Exportador::totais( $origem );
		}
		require DIR . '/templates/admin/pagina-criar-json.php';
	}

	/**
	 * Textos dos cartões da tela "Criar JSON". O alerta cita só os dados
	 * que existem em cada origem.
	 *
	 * @return array<string, array{titulo: string, texto: string, alerta: string}>
	 */
	private static function origens_json(): array {
		return array(
			Exportador::TIPO_ACAO => array(
				'titulo' => __( 'Campanhas até 2024 (Ações)', 'cedu-inscricoes-campanhas' ),
				'texto'  => __( 'Campanhas das edições antigas, cadastradas direto no site, com a conta de quem cadastrou e a instituição vinculada.', 'cedu-inscricoes-campanhas' ),
				'alerta' => __( 'O JSON inclui nome, documento (CPF), e-mail, telefone e função das pessoas que cadastraram campanhas, além do endereço e do responsável da instituição e do e-mail e endereço IP de quem comentou. A Lei Geral de Proteção de Dados (LGPD, Lei nº 13.709/2018) protege esses dados.', 'cedu-inscricoes-campanhas' ),
			),
			Esquema::POST_TYPE    => array(
				'titulo' => __( 'Campanhas a partir de 2025 (Inscrições)', 'cedu-inscricoes-campanhas' ),
				'texto'  => __( 'Inscrições recebidas do formulário novo, com os dados de quem se inscreveu, as respostas e os links das evidências.', 'cedu-inscricoes-campanhas' ),
				'alerta' => __( 'O JSON inclui nome, CPF, e-mail, telefone, endereço, gênero e raça/cor das pessoas que cadastraram campanhas. A Lei Geral de Proteção de Dados (LGPD, Lei nº 13.709/2018) protege esses dados.', 'cedu-inscricoes-campanhas' ),
			),
		);
	}

	/**
	 * CSS e JS só nas telas do plugin.
	 *
	 * @param string $hook Hook da tela atual.
	 */
	public static function recursos( string $hook ): void {
		if ( ! in_array( $hook, self::$telas, true ) ) {
			return;
		}

		$url = plugin_dir_url( ARQUIVO ) . 'assets/admin/';
		wp_enqueue_style( 'icamp-admin', $url . 'gerenciador.css', array(), VERSAO );

		if ( str_ends_with( $hook, self::PAGINA_CRIAR_JSON ) ) {
			Exportador::limpar_vencidos();
			wp_enqueue_script( 'icamp-criar-json', $url . 'criar-json.js', array(), VERSAO, true );
			// Não usa wp_localize_script(): ela transformaria os números do estado em texto.
			wp_add_inline_script(
				'icamp-criar-json',
				'window.icampJson = ' . wp_json_encode(
					array(
						'rest'    => esc_url_raw( rest_url( Rest_Admin::NAMESPACE . '/' ) ),
						'nonce'   => wp_create_nonce( 'wp_rest' ),
						'lote'    => Exportador::LOTE,
						'estado'  => Exportador::situacao( get_current_user_id() ),
						'origens' => wp_list_pluck( self::origens_json(), 'titulo' ),
						'textos'  => self::textos_json(),
					),
					JSON_HEX_TAG | JSON_HEX_AMP
				) . ';',
				'before'
			);
			return;
		}

		if ( ! self::$tabela instanceof Tabela_Inscricoes ) {
			return;
		}

		wp_enqueue_script( 'icamp-gerenciador', $url . 'gerenciador.js', array(), VERSAO, true );
		wp_localize_script(
			'icamp-gerenciador',
			'icampGerenciador',
			array(
				'rest'    => esc_url_raw( rest_url( Rest_Admin::NAMESPACE . '/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'lote'    => 5,
				'filtros' => self::$tabela->filtros(),
				'total'   => Repositorio::contar( self::$tabela->filtros() ),
				'textos'  => array(
					/* translators: %d: quantidade. */
					'confirmarSelecionadas' => __( 'Apagar %d inscrição(ões) e toda a mídia delas? Não há como desfazer.', 'cedu-inscricoes-campanhas' ),
					/* translators: %d: quantidade. */
					'confirmarTodas'        => __( "Isto apaga as %d inscrições da lista atual (com os filtros aplicados), suas metas e sua mídia, sem recuperação.\n\nDigite APAGAR TUDO para confirmar:", 'cedu-inscricoes-campanhas' ),
					'fraseConfirmacao'      => 'APAGAR TUDO',
					'fraseIncorreta'        => __( 'Texto de confirmação incorreto. Nada foi apagado.', 'cedu-inscricoes-campanhas' ),
					'nenhumaSelecionada'    => __( 'Selecione ao menos uma inscrição.', 'cedu-inscricoes-campanhas' ),
					'apagando'              => __( 'Apagando…', 'cedu-inscricoes-campanhas' ),
					/* translators: 1: processadas, 2: total. */
					'progresso'             => __( 'Processadas: %1$d de %2$d', 'cedu-inscricoes-campanhas' ),
					/* translators: 1: inscrições apagadas, 2: mídias apagadas. */
					'concluido'             => __( 'Concluído: %1$d inscrição(ões) e %2$d mídia(s) apagadas. Atualizando a lista…', 'cedu-inscricoes-campanhas' ),
					'erro'                  => __( 'Processo interrompido:', 'cedu-inscricoes-campanhas' ),
				),
			)
		);
	}

	/**
	 * Textos do JavaScript da tela "Criar JSON".
	 *
	 * @return array<string, string>
	 */
	private static function textos_json(): array {
		return array(
			/* translators: 1: quantidade, 2: campanhas, 3: edição. */
			'resumo'          => __( 'Serão exportados %1$s registros. %2$s. Edição: %3$s.', 'cedu-inscricoes-campanhas' ),
			/* translators: %s: quantidade. */
			'lixeira'         => __( 'Há %s registro(s) desta escolha na lixeira. Incluir também.', 'cedu-inscricoes-campanhas' ),
			/* translators: 1: feitos, 2: total. */
			'progresso'       => __( '%1$s de %2$s registros.', 'cedu-inscricoes-campanhas' ),
			'gravando'        => __( 'Lendo as campanhas e gravando o arquivo…', 'cedu-inscricoes-campanhas' ),
			'finalizando'     => __( 'Gravando o último lote e conferindo com o banco…', 'cedu-inscricoes-campanhas' ),
			'cancelando'      => __( 'Cancelando assim que o lote atual terminar…', 'cedu-inscricoes-campanhas' ),
			'cancelado'       => __( 'Geração interrompida. Você pode retomar do mesmo ponto ou descartar.', 'cedu-inscricoes-campanhas' ),
			'retomar'         => __( 'Retomar', 'cedu-inscricoes-campanhas' ),
			'tentar'          => __( 'Tentar de novo', 'cedu-inscricoes-campanhas' ),
			'erro'            => __( 'O lote falhou:', 'cedu-inscricoes-campanhas' ),
			'campanhas'       => __( 'Campanhas', 'cedu-inscricoes-campanhas' ),
			'registros'       => __( 'Registros', 'cedu-inscricoes-campanhas' ),
			'campos'          => __( 'Campos gravados', 'cedu-inscricoes-campanhas' ),
			'arquivos'        => __( 'Arquivos do site', 'cedu-inscricoes-campanhas' ),
			'links'           => __( 'Links externos', 'cedu-inscricoes-campanhas' ),
			'avisos'          => __( 'Avisos', 'cedu-inscricoes-campanhas' ),
			'tamanho'         => __( 'Tamanho do arquivo', 'cedu-inscricoes-campanhas' ),
			/* translators: 1: quantidade no banco, 2: quantidade no arquivo. */
			'comparar'        => __( '%1$s no banco, %2$s no arquivo', 'cedu-inscricoes-campanhas' ),
			'igual'           => __( 'JSON criado. As quantidades do banco e do arquivo são iguais.', 'cedu-inscricoes-campanhas' ),
			'diferente'       => __( 'As quantidades do banco e do arquivo são diferentes: o conteúdo do site mudou durante a geração. Crie o JSON de novo.', 'cedu-inscricoes-campanhas' ),
			/* translators: %s: quantidade. */
			'verAvisos'       => __( 'Ver avisos (%s)', 'cedu-inscricoes-campanhas' ),
			/* translators: %s: quantidade. */
			'maisAvisos'      => __( '… e mais %s.', 'cedu-inscricoes-campanhas' ),
			/* translators: %s: data e hora. */
			'prazo'           => __( 'O arquivo é apagado depois do download ou, se não for baixado, após %s.', 'cedu-inscricoes-campanhas' ),
			/* translators: %s: quantidade. */
			'de'              => __( 'de %s', 'cedu-inscricoes-campanhas' ),
			'copiado'         => __( 'Copiado.', 'cedu-inscricoes-campanhas' ),
			'selecionado'     => __( 'Texto selecionado: use Ctrl+C para copiar.', 'cedu-inscricoes-campanhas' ),
			'confirmarApagar' => __( 'Apagar o arquivo gerado do servidor? As campanhas do site não são afetadas.', 'cedu-inscricoes-campanhas' ),
			'apagado'         => __( 'Arquivo apagado do servidor.', 'cedu-inscricoes-campanhas' ),
			'baixado'         => __( 'Arquivo baixado e apagado do servidor.', 'cedu-inscricoes-campanhas' ),
		);
	}

	/** Aviso quando a API está sem chave. */
	public static function aviso_chave(): void {
		if ( ! current_user_can( self::CAPACIDADE ) ) {
			return;
		}

		$tela = get_current_screen();
		if ( ! $tela || ! ( 'plugins' === $tela->id || Esquema::POST_TYPE === $tela->post_type ) ) {
			return;
		}

		// Na própria tela de Configurações o estado já aparece em destaque.
		if ( str_ends_with( (string) $tela->id, self::PAGINA_CONFIGURACOES ) ) {
			return;
		}

		$avisos = array();
		if ( ! Autenticacao::configurada() ) {
			$avisos[] = __( 'a API está recusando envios porque nenhuma chave foi configurada.', 'cedu-inscricoes-campanhas' );
		}
		if ( ! Config::recebimento_aberto() ) {
			$avisos[] = __( 'o recebimento de envios está fechado.', 'cedu-inscricoes-campanhas' );
		}

		foreach ( $avisos as $aviso ) {
			printf(
				'<div class="notice notice-warning"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
				esc_html__( 'Inscrições de Campanhas:', 'cedu-inscricoes-campanhas' ),
				esc_html( $aviso ),
				esc_url( self::url( self::PAGINA_CONFIGURACOES ) ),
				esc_html__( 'Ver configurações', 'cedu-inscricoes-campanhas' )
			);
		}
	}

	/**
	 * Link "Configurações" na lista de plugins.
	 *
	 * @param string[] $links Links atuais.
	 * @return string[]
	 */
	public static function links_plugin( array $links ): array {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( self::url( self::PAGINA_CONFIGURACOES ) ), esc_html__( 'Configurações', 'cedu-inscricoes-campanhas' ) ),
			sprintf( '<a href="%s">%s</a>', esc_url( self::url( self::PAGINA_INFORMACOES ) ), esc_html__( 'Informações', 'cedu-inscricoes-campanhas' ) )
		);
		return $links;
	}

	/**
	 * URL de uma tela do plugin.
	 *
	 * @param string               $pagina Slug da tela.
	 * @param array<string, mixed> $args   Parâmetros extras.
	 */
	public static function url( string $pagina, array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'post_type' => Esquema::POST_TYPE,
					'page'      => $pagina,
				),
				$args
			),
			admin_url( 'edit.php' )
		);
	}

	/** Interrompe se o usuário não puder ver as telas. */
	public static function exigir_permissao(): void {
		if ( ! current_user_can( self::CAPACIDADE ) ) {
			wp_die( esc_html__( 'Você não tem permissão para acessar esta página.', 'cedu-inscricoes-campanhas' ), 403 );
		}
	}
}
