<?php
/**
 * Geração do JSON completo das campanhas (tela "Criar JSON").
 *
 * Só lê o conteúdo do site. O que grava são o arquivo gerado, o estado da
 * geração em andamento e o registro de quem gerou (options do plugin).
 *
 * O arquivo é escrito em lotes: cada requisição acrescenta alguns registros
 * e guarda até que byte o arquivo está completo. Se um lote falhar no meio,
 * o seguinte corta a sobra e recomeça do mesmo ponto, sem repetir nem pular.
 *
 * @package CemadenInscricoes
 */

namespace CemadenInscricoes;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Exportador das campanhas em JSON.
 */
final class Exportador {

	/** Versão do formato do arquivo. */
	public const FORMATO = '1.0';

	/** Registros por requisição. */
	public const LOTE = 50;

	/** Prazo para apagar um arquivo que não foi baixado, em segundos. */
	public const VALIDADE = DAY_IN_SECONDS;

	/** Evento agendado que apaga os arquivos vencidos. */
	public const EVENTO_LIMPEZA = 'cedu_inscricoes_limpar_exportacoes';

	/** Option com o estado da geração de cada administrador (sufixo: ID do usuário). */
	public const PREFIXO_ESTADO = 'cedu_inscricoes_exportacao_';

	/** Option com o registro das gerações (sem os dados exportados). */
	public const OPCAO_REGISTRO = 'cedu_inscricoes_exportacoes_registro';

	/** Quantas gerações ficam no registro. */
	private const MAX_REGISTRO = 500;

	/** Quantos avisos são guardados com o texto (os demais só são contados). */
	private const MAX_AVISOS = 200;

	/** Opção "Sem edição" (não é um slug válido, então não colide com um termo). */
	public const SEM_EDICAO = '__sem_edicao__';

	/** Campanhas até 2024. */
	public const TIPO_ACAO = 'acao';

	/** Instituições vinculadas às campanhas até 2024. */
	private const TIPO_INSTITUICAO = 'organizacao';

	/** Taxonomia de edição de cada origem. */
	private const TAXONOMIAS = array(
		self::TIPO_ACAO    => 'edicao',
		Esquema::POST_TYPE => Esquema::TAX_EDICAO,
	);

	/** Metas que guardam o ID da instituição, em ordem de preferência ("institution" é o nome antigo). */
	private const METAS_INSTITUICAO = array( 'organizacao', '_pods_organizacao', 'institution' );

	/** Metas que guardam IDs de anexos, além das imagens públicas. */
	private const METAS_ANEXOS = array( '_thumbnail_id', 'photos', 'additional_files', 'authorization_image', 'arquivos', '_pods_additional_files', '_pods_arquivos', '_pods_photos' );

	/** Metas de plugins e do tema antigo que não começam com "_". */
	private const PADRAO_INTERNOS = '/^(_|cmplz_|arscialshare_|post_views_count$|post_grid_post_settings$|travelify_|enclosure$)/';

	/** Metas de usuário com credenciais: nunca vão para o arquivo. */
	private const PADRAO_CREDENCIAIS = '/token|secret|passw|_pass$|senha|api_?key|private_?key|auth_?key|activation_?key|2fa|totp|(^|_)otp|webauthn|passkey|backup_?code|recovery_?code|nonce|credential|auth_?data|client_?id/i';

	/** Parecem credenciais pelo nome, mas são só um sinal de tela. */
	private const NAO_CREDENCIAIS = array( 'default_password_nag' );

	/** Colunas numéricas das tabelas do WordPress. */
	private const COLUNAS_INTEIRAS = array( 'ID', 'post_author', 'post_parent', 'menu_order', 'comment_count', 'comment_ID', 'comment_post_ID', 'comment_karma', 'comment_parent', 'user_id', 'user_status' );

	private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

	/**
	 * Avisos do lote em curso.
	 *
	 * @var string[]
	 */
	private static array $avisos = array();

	/**
	 * Contagens do lote em curso.
	 *
	 * @var array{campos: int, arquivos: int, links: int}
	 */
	private static array $contagem = array(
		'campos'   => 0,
		'arquivos' => 0,
		'links'    => 0,
	);

	/** Registra o hook de limpeza. */
	public static function registrar(): void {
		add_action( self::EVENTO_LIMPEZA, array( self::class, 'limpar_vencidos' ) );
	}

	/*
	 * Escolha da origem e da edição.
	 */

	/**
	 * Origens aceitas.
	 *
	 * @return string[]
	 */
	public static function origens(): array {
		return array_keys( self::TAXONOMIAS );
	}

	/**
	 * Totais de uma origem: geral, por edição, sem edição e na lixeira.
	 *
	 * @param string $origem Post type de origem.
	 * @return array{total: int, sem_edicao: int, lixeira: array<string, int>, edicoes: array<int, array{slug: string, rotulo: string, total: int}>}
	 */
	public static function totais( string $origem ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$termos  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.slug, t.name, SUM(p.post_status <> 'trash') AS total, SUM(p.post_status = 'trash') AS lixeira
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
				 INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				 WHERE p.post_type = %s AND p.post_status <> 'auto-draft'
				 GROUP BY t.term_id, t.slug, t.name ORDER BY t.name",
				self::TAXONOMIAS[ $origem ],
				$origem
			)
		);
		$total   = count( self::ids( $origem, '', false ) );
		$sem     = count( self::ids( $origem, self::SEM_EDICAO, false ) );
		$lixeira = array(
			''               => count( self::ids( $origem, '', true ) ) - $total,
			self::SEM_EDICAO => count( self::ids( $origem, self::SEM_EDICAO, true ) ) - $sem,
		);

		$edicoes = array();
		foreach ( $termos as $t ) {
			$lixeira[ $t->slug ] = (int) $t->lixeira;
			$edicoes[]           = array(
				'slug'   => $t->slug,
				'rotulo' => self::rotulo_edicao( $origem, $t->slug, $t->name ),
				'total'  => (int) $t->total,
			);
		}

		return array(
			'total'      => $total,
			'sem_edicao' => $sem,
			'lixeira'    => $lixeira,
			'edicoes'    => $edicoes,
		);
	}

	/**
	 * Rótulo de exibição de uma edição.
	 *
	 * @param string $origem Post type de origem.
	 * @param string $slug   Slug do termo.
	 * @param string $nome   Nome do termo.
	 */
	private static function rotulo_edicao( string $origem, string $slug, string $nome ): string {
		return Esquema::POST_TYPE === $origem ? ( Esquema::rotulos( 'rotulos_edicao' )[ $slug ] ?? $nome ) : $nome;
	}

	/**
	 * IDs dos registros escolhidos. Entram todos os status, exceto
	 * auto-draft (rascunho vazio criado ao abrir a tela de novo post).
	 *
	 * @param string $origem  Post type de origem.
	 * @param string $edicao  Slug da edição, SEM_EDICAO ou '' (todas).
	 * @param bool   $lixeira Se inclui os itens da lixeira.
	 * @return int[]
	 */
	private static function ids( string $origem, string $edicao, bool $lixeira ): array {
		global $wpdb;

		$sql = $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status <> 'auto-draft'", $origem );
		if ( ! $lixeira ) {
			$sql .= " AND p.post_status <> 'trash'";
		}
		if ( '' !== $edicao ) {
			$termo = "EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				WHERE tr.object_id = p.ID AND tt.taxonomy = %s";
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $termo só tem nomes de tabela e um %s.
			$sql .= self::SEM_EDICAO === $edicao
				? $wpdb->prepare( " AND NOT {$termo} )", self::TAXONOMIAS[ $origem ] )
				: $wpdb->prepare( " AND {$termo} AND t.slug = %s )", self::TAXONOMIAS[ $origem ], $edicao );
			// phpcs:enable
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- preparado acima.
		return array_map( 'intval', $wpdb->get_col( $sql . ' ORDER BY p.ID' ) );
	}

	/*
	 * Geração em lotes.
	 */

	/**
	 * Começa uma geração. A anterior do mesmo administrador é descartada.
	 *
	 * @param string $origem  Post type de origem.
	 * @param string $edicao  Slug da edição, SEM_EDICAO ou '' (todas).
	 * @param bool   $lixeira Se inclui os itens da lixeira.
	 * @return array<string, mixed>|WP_Error Estado público.
	 */
	public static function iniciar( string $origem, string $edicao, bool $lixeira ) {
		$usuario = wp_get_current_user();
		$pasta   = self::pasta();
		if ( is_wp_error( $pasta ) ) {
			return $pasta;
		}

		$ids = self::ids( $origem, $edicao, $lixeira );
		if ( ! $ids ) {
			return new WP_Error( 'sem_registros', __( 'Não há registros para essa escolha.', 'cedu-inscricoes-campanhas' ), array( 'status' => 400 ) );
		}

		self::limpar_vencidos();
		self::apagar( $usuario->ID );

		$id     = bin2hex( random_bytes( 20 ) );
		$termo  = '' !== $edicao && self::SEM_EDICAO !== $edicao ? get_term_by( 'slug', $edicao, self::TAXONOMIAS[ $origem ] ) : null;
		$rotulo = array(
			''               => __( 'Todas', 'cedu-inscricoes-campanhas' ),
			self::SEM_EDICAO => __( 'Sem edição', 'cedu-inscricoes-campanhas' ),
		)[ $edicao ] ?? self::rotulo_edicao( $origem, $edicao, $termo ? $termo->name : $edicao );

		$cabecalho = array(
			'formato'                => self::FORMATO,
			'origem'                 => $origem,
			'edicao'                 => array(
				'termo'  => $termo ? $termo->slug : null,
				'rotulo' => $rotulo,
			),
			'inclui_lixeira'         => $lixeira,
			'gerado_em'              => wp_date( 'c' ),
			'gerado_por'             => $usuario->user_login,
			'site'                   => home_url( '/' ),
			'total'                  => count( $ids ),
			'dicionario'             => (object) self::dicionario( $origem ),
			'dicionario_instituicao' => (object) ( self::TIPO_ACAO === $origem ? self::rotulos_pods( self::TIPO_INSTITUICAO ) : array() ),
		);

		$inicio  = substr( (string) wp_json_encode( $cabecalho, self::JSON ), 0, -1 ) . ',"registros":[';
		$arquivo = $pasta . '/' . $id . '.json';
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- arquivo fora da pasta pública, escrito em partes: WP_Filesystem não atende.
		$gravou = @file_put_contents( $arquivo, $inicio, LOCK_EX );
		@chmod( $arquivo, 0600 );
		// phpcs:enable
		if ( strlen( $inicio ) !== $gravou ) {
			wp_delete_file( $arquivo );
			return self::erro_escrita();
		}

		$estado = array(
			'id'         => $id,
			'arquivo'    => $arquivo,
			'nome'       => sanitize_file_name( 'campanhas-' . $origem . '-' . ( '' === $edicao ? 'todas' : trim( $edicao, '_' ) ) . '-' . wp_date( 'Y-m-d-His' ) . '.json' ),
			'origem'     => $origem,
			'edicao'     => $edicao,
			'rotulo'     => $rotulo,
			'lixeira'    => $lixeira,
			'ids'        => $ids,
			'feitos'     => 0,
			'posicoes'   => array(),
			'bytes'      => strlen( $inicio ),
			'campos'     => 0,
			'arquivos'   => 0,
			'links'      => 0,
			'avisos'     => array(),
			'num_avisos' => 0,
			'pronto'     => false,
			'atualizado' => time(),
		);
		if ( ! self::salvar_estado( $usuario->ID, $estado ) ) {
			wp_delete_file( $arquivo );
			return self::erro_escrita();
		}

		self::registrar_geracao(
			$id,
			array(
				'usuario_id'    => $usuario->ID,
				'login'         => $usuario->user_login,
				'origem'        => $origem,
				'edicao'        => $rotulo,
				'registros'     => count( $ids ),
				'confirmado_em' => time(), // O administrador marcou a caixa de ciência (exigido na rota).
				'situacao'      => 'iniciada',
			)
		);
		return self::publico( $estado );
	}

	/**
	 * Grava o próximo lote. Pode ser repetido à vontade: continua sempre do
	 * último ponto confirmado.
	 *
	 * @param int $usuario_id Dono da geração.
	 * @return array<string, mixed>|WP_Error Estado público.
	 */
	public static function lote( int $usuario_id ) {
		$estado = self::estado( $usuario_id );
		if ( ! $estado ) {
			return self::erro_inexistente();
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions
		$f = fopen( $estado['arquivo'], 'r+b' );
		if ( ! $f ) {
			return self::erro_inexistente();
		}
		if ( ! flock( $f, LOCK_EX | LOCK_NB ) ) {
			fclose( $f );
			return new WP_Error( 'ocupado', __( 'O lote anterior ainda está sendo gravado. Aguarde alguns segundos e tente de novo.', 'cedu-inscricoes-campanhas' ), array( 'status' => 409 ) );
		}

		try {
			// Relê com a trava obtida: outra requisição pode ter avançado.
			wp_cache_delete( self::PREFIXO_ESTADO . $usuario_id, 'options' );
			$aberto = $estado['id'];
			$estado = self::estado( $usuario_id );
			if ( ! $estado || $estado['id'] !== $aberto ) { // Descartada, ou trocada por outra geração.
				return self::erro_inexistente();
			}
			if ( $estado['pronto'] ) {
				return self::publico( $estado );
			}

			$ids            = array_slice( $estado['ids'], $estado['feitos'], self::LOTE );
			self::$avisos   = array();
			self::$contagem = array_fill_keys( array_keys( self::$contagem ), 0 );
			$registros      = self::montar( $ids, $estado['origem'] );

			$texto = '';
			foreach ( $ids as $id ) {
				if ( ! isset( $registros[ $id ] ) ) {
					/* translators: %d: ID. */
					self::$avisos[] = sprintf( __( 'Registro #%d foi apagado do site durante a geração.', 'cedu-inscricoes-campanhas' ), $id );
					continue;
				}
				$json                 = json_encode( $registros[ $id ], self::JSON | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- wp_json_encode() altera em silêncio texto inválido.
				$texto               .= $estado['posicoes'] ? ",\n" : "\n";
				$estado['posicoes'][] = array( $estado['bytes'] + strlen( $texto ), strlen( $json ) );
				$texto               .= $json;
			}

			$estado['feitos'] += count( $ids );
			$ultimo            = $estado['feitos'] >= count( $estado['ids'] );
			if ( $ultimo ) {
				$texto .= "\n]}\n";
			}

			// Corta a sobra de um lote interrompido e acrescenta este.
			if ( ! ftruncate( $f, $estado['bytes'] ) || 0 !== fseek( $f, $estado['bytes'] ) || strlen( $texto ) !== fwrite( $f, $texto ) || ! fflush( $f ) ) {
				return self::erro_escrita();
			}

			$estado['bytes'] += strlen( $texto );
			foreach ( self::$contagem as $chave => $n ) {
				$estado[ $chave ] += $n;
			}
			$estado['num_avisos'] += count( self::$avisos );
			$estado['avisos']      = array_slice( array_merge( $estado['avisos'], self::$avisos ), 0, self::MAX_AVISOS );
			$estado['atualizado']  = time();

			if ( $ultimo ) {
				$estado['pronto']   = true;
				$estado['conferir'] = self::conferencia( $estado );
				rewind( $f );
				$hash = hash_init( 'sha256' );
				hash_update_stream( $hash, $f );
				$estado['sha256'] = hash_final( $hash );
				self::registrar_geracao(
					$estado['id'],
					array(
						'situacao'     => 'concluida',
						'concluida_em' => time(),
						'registros'    => count( $estado['posicoes'] ),
						'sha256'       => $estado['sha256'],
					)
				);
			}

			return self::salvar_estado( $usuario_id, $estado ) ? self::publico( $estado ) : self::erro_escrita();
		} catch ( \Throwable $e ) {
			error_log( 'cedu-inscricoes-campanhas: falha ao gerar JSON: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return new WP_Error( 'erro_lote', __( 'Não foi possível montar este lote. O detalhe está no log de erros do servidor.', 'cedu-inscricoes-campanhas' ), array( 'status' => 500 ) );
		} finally {
			flock( $f, LOCK_UN );
			fclose( $f );
		}
		// phpcs:enable
	}

	/**
	 * Compara o arquivo com o que está no banco no fim da geração.
	 *
	 * @param array<string, mixed> $estado Estado.
	 * @return array{registros: int, campos: int}
	 */
	private static function conferencia( array $estado ): array {
		global $wpdb;
		$lista = implode( ',', $estado['ids'] );
		return array(
			'registros' => count( self::ids( $estado['origem'], $estado['edicao'], $estado['lixeira'] ) ),
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- só inteiros.
			'campos'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id IN ({$lista})" ),
		);
	}

	/**
	 * Um registro do arquivo pronto, como texto JSON.
	 *
	 * @param int $usuario_id Dono da geração.
	 * @param int $n          Posição do registro (a partir de 0).
	 * @return string|WP_Error
	 */
	public static function registro( int $usuario_id, int $n ) {
		$estado = self::estado( $usuario_id );
		if ( ! $estado || ! $estado['pronto'] || ! isset( $estado['posicoes'][ $n ] ) ) {
			return self::erro_inexistente();
		}
		list( $inicio, $tamanho ) = $estado['posicoes'][ $n ];
		// phpcs:ignore WordPress.WP.AlternativeFunctions
		$texto = file_get_contents( $estado['arquivo'], false, null, $inicio, $tamanho );
		return false === $texto ? self::erro_inexistente() : $texto;
	}

	/**
	 * Entrega o arquivo e o apaga do servidor. Encerra a requisição.
	 *
	 * @param int $usuario_id Dono da geração.
	 */
	public static function baixar( int $usuario_id ): void {
		$estado = self::estado( $usuario_id );
		if ( ! $estado || ! $estado['pronto'] ) {
			wp_die( esc_html__( 'Este arquivo não existe mais no servidor. Gere o JSON de novo.', 'cedu-inscricoes-campanhas' ), '', array( 'response' => 404 ) );
		}

		ignore_user_abort( true );
		set_time_limit( 0 );
		while ( ob_get_level() ) {
			ob_end_clean();
		}

		// phpcs:ignore WordPress.PHP
		ini_set( 'zlib.output_compression', 'Off' ); // Comprimido, o Content-Length ficaria errado e o download, cortado.
		nocache_headers();
		header( 'X-Accel-Buffering: no' ); // Nginx: sem isto o PHP termina antes de o navegador receber tudo.
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $estado['nome'] . '"' );
		header( 'Content-Length: ' . $estado['bytes'] );
		header( 'X-Content-Type-Options: nosniff' );

		$enviados = readfile( $estado['arquivo'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		flush();

		// Se a conexão caiu no meio, o arquivo fica para uma nova tentativa.
		if ( $enviados === $estado['bytes'] && ! connection_aborted() ) {
			self::registrar_geracao( $estado['id'], array( 'baixada_em' => time() ) );
			self::apagar( $usuario_id );
		}
		exit;
	}

	/**
	 * Apaga o arquivo e o estado da geração de um administrador.
	 *
	 * @param int $usuario_id Dono da geração.
	 */
	public static function apagar( int $usuario_id ): bool {
		$estado = get_option( self::PREFIXO_ESTADO . $usuario_id );
		if ( ! is_array( $estado ) ) {
			return false;
		}
		// Espera o lote em curso: sem isto, ele regravaria o estado depois de apagado.
		// phpcs:disable WordPress.WP.AlternativeFunctions
		$f = is_file( $estado['arquivo'] ) ? fopen( $estado['arquivo'], 'r+b' ) : false;
		if ( $f ) {
			flock( $f, LOCK_EX );
		}
		delete_option( self::PREFIXO_ESTADO . $usuario_id );
		if ( $f ) {
			fclose( $f );
		}
		// phpcs:enable
		wp_delete_file( $estado['arquivo'] );
		self::registrar_geracao( $estado['id'], array( 'situacao' => $estado['pronto'] ? 'apagada' : 'cancelada' ) );
		return ! file_exists( $estado['arquivo'] );
	}

	/** Apaga gerações paradas há mais de 24 horas e arquivos sem dono. */
	public static function limpar_vencidos(): void {
		self::limpar( time() - self::VALIDADE );
	}

	/** Apaga todos os arquivos gerados (desativação do plugin). */
	public static function limpar_tudo(): void {
		self::limpar( PHP_INT_MAX );
		wp_unschedule_hook( self::EVENTO_LIMPEZA );
	}

	/**
	 * Apaga o que é anterior a um instante.
	 *
	 * @param int $antes_de Timestamp.
	 */
	private static function limpar( int $antes_de ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$nomes = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIXO_ESTADO ) . '%' ) );
		foreach ( $nomes as $nome ) {
			$estado = get_option( $nome );
			if ( is_array( $estado ) && $estado['atualizado'] < $antes_de ) {
				self::apagar( (int) substr( $nome, strlen( self::PREFIXO_ESTADO ) ) );
			}
		}

		$pasta = self::pasta();
		foreach ( is_wp_error( $pasta ) ? array() : (array) glob( $pasta . '/*.json' ) as $arquivo ) {
			if ( filemtime( $arquivo ) < $antes_de ) {
				wp_delete_file( $arquivo );
			}
		}
	}

	/*
	 * Estado, registro e pasta.
	 */

	/**
	 * Estado da geração de um administrador, se o arquivo ainda existir.
	 *
	 * @param int $usuario_id Dono da geração.
	 * @return array<string, mixed>|null
	 */
	private static function estado( int $usuario_id ): ?array {
		$estado = get_option( self::PREFIXO_ESTADO . $usuario_id );
		return is_array( $estado ) && is_file( $estado['arquivo'] ) ? $estado : null;
	}

	/**
	 * Estado resumido para a tela.
	 *
	 * @param int $usuario_id Dono da geração.
	 * @return array<string, mixed>|null
	 */
	public static function situacao( int $usuario_id ): ?array {
		$estado = self::estado( $usuario_id );
		return $estado ? self::publico( $estado ) : null;
	}

	/**
	 * Grava o estado, sem carregá-lo automaticamente nas páginas, e agenda a
	 * limpeza para depois do novo prazo (o WordPress ignora repetições em 10 minutos).
	 *
	 * @param int                  $usuario_id Dono da geração.
	 * @param array<string, mixed> $estado     Estado.
	 */
	private static function salvar_estado( int $usuario_id, array $estado ): bool {
		wp_schedule_single_event( time() + self::VALIDADE + HOUR_IN_SECONDS, self::EVENTO_LIMPEZA );
		return update_option( self::PREFIXO_ESTADO . $usuario_id, $estado, false );
	}

	/**
	 * Só o que a tela precisa (sem o caminho do arquivo nem os IDs).
	 *
	 * @param array<string, mixed> $e Estado.
	 * @return array<string, mixed>
	 */
	private static function publico( array $e ): array {
		return array(
			'origem'      => $e['origem'],
			'edicao'      => $e['rotulo'],
			'total'       => count( $e['ids'] ),
			'feitos'      => $e['feitos'],
			'pronto'      => $e['pronto'],
			'nome'        => $e['nome'],
			'bytes'       => $e['bytes'],
			'tamanho'     => (string) size_format( $e['bytes'], 1 ),
			'registros'   => count( $e['posicoes'] ),
			'campos'      => $e['campos'],
			'arquivos'    => $e['arquivos'],
			'links'       => $e['links'],
			'avisos'      => $e['avisos'],
			'num_avisos'  => $e['num_avisos'],
			'sha256'      => $e['sha256'] ?? '',
			'banco'       => $e['conferir'] ?? null,
			'apagar_apos' => wp_date( 'd/m/Y H:i', $e['atualizado'] + self::VALIDADE ),
		);
	}

	/**
	 * Acrescenta ou completa uma linha do registro de gerações.
	 *
	 * @param string               $id    Identificador da geração.
	 * @param array<string, mixed> $dados Dados da linha.
	 */
	private static function registrar_geracao( string $id, array $dados ): void {
		$registro = self::geracoes();
		// Só o início do identificador: o nome completo é o do arquivo.
		$chave              = substr( $id, 0, 12 );
		$registro[ $chave ] = array_merge( $registro[ $chave ] ?? array(), $dados );
		update_option( self::OPCAO_REGISTRO, array_slice( $registro, -self::MAX_REGISTRO, null, true ), false );
	}

	/**
	 * Registro das gerações, da mais antiga para a mais nova.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function geracoes(): array {
		$registro = get_option( self::OPCAO_REGISTRO, array() );
		return is_array( $registro ) ? $registro : array();
	}

	/**
	 * Pasta dos arquivos, sempre fora da pasta pública: a constante
	 * CEDU_INSCRICOES_PASTA_JSON ou a pasta temporária do sistema.
	 *
	 * @return string|WP_Error
	 */
	private static function pasta() {
		$base  = defined( 'CEDU_INSCRICOES_PASTA_JSON' ) ? (string) CEDU_INSCRICOES_PASTA_JSON : sys_get_temp_dir();
		$real  = realpath( $base );
		$real  = false === $real ? '' : wp_normalize_path( $real );
		$pasta = untrailingslashit( $real ) . '/cedu-json-' . substr( wp_hash( 'cedu-json' ), 0, 16 ); // Sem ABSPATH: o texto dele varia entre o site e o WP-CLI.

		$publicas = array( ABSPATH, WP_CONTENT_DIR, sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ?? '' ) ) );
		foreach ( array_filter( array_map( 'realpath', array_filter( $publicas ) ) ) as $publica ) {
			if ( '' === $real || str_starts_with( trailingslashit( $real ), trailingslashit( wp_normalize_path( $publica ) ) ) ) {
				$real = '';
			}
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		if ( '' === $real || ( ! is_dir( $pasta ) && ! @mkdir( $pasta, 0700 ) && ! is_dir( $pasta ) ) || ! is_writable( $pasta ) ) {
			return new WP_Error( 'sem_pasta', __( 'O servidor não tem uma pasta gravável fora da área pública. Defina CEDU_INSCRICOES_PASTA_JSON no wp-config.php com o caminho de uma.', 'cedu-inscricoes-campanhas' ), array( 'status' => 500 ) );
		}
		// phpcs:enable
		return $pasta;
	}

	/** Erro de gravação no disco. */
	private static function erro_escrita(): WP_Error {
		return new WP_Error( 'erro_escrita', __( 'Não foi possível gravar o arquivo no servidor (verifique o espaço em disco). Nada do que já foi gravado se perdeu.', 'cedu-inscricoes-campanhas' ), array( 'status' => 500 ) );
	}

	/** Erro de geração inexistente ou já apagada. */
	private static function erro_inexistente(): WP_Error {
		return new WP_Error( 'inexistente', __( 'Esta geração não existe mais no servidor. Comece de novo.', 'cedu-inscricoes-campanhas' ), array( 'status' => 404 ) );
	}

	/*
	 * Montagem dos registros. Todas as consultas são por lote.
	 */

	/**
	 * Registros completos de um lote.
	 *
	 * @param int[]  $ids    IDs dos posts.
	 * @param string $origem Post type de origem.
	 * @return array<int, array<string, mixed>>
	 */
	private static function montar( array $ids, string $origem ): array {
		global $wpdb;

		$posts = self::posts( 'ID', $ids );
		$metas = self::metas( 'post', array_keys( $posts ) );

		// Instituições vinculadas.
		$vinculos = array();
		if ( self::TIPO_ACAO === $origem ) {
			foreach ( $posts as $id => $post ) {
				$vinculos[ $id ] = self::id_instituicao( $metas[ $id ] ?? array() );
			}
		}
		$instituicoes = array_filter( self::posts( 'ID', array_filter( $vinculos ) ), static fn( array $p ): bool => self::TIPO_INSTITUICAO === $p['post_type'] );
		$metas       += self::metas( 'post', array_keys( $instituicoes ) );
		$todos        = $posts + $instituicoes;

		// Anexos e revisões (filhos) e anexos citados nos campos.
		$filhos  = self::posts( 'post_parent', array_keys( $todos ) );
		$citados = array();
		foreach ( $todos as $id => $post ) {
			$citados[ $id ] = self::anexos_citados( $metas[ $id ] ?? array() );
		}
		$outros  = array_diff( $citados ? array_unique( array_merge( ...array_values( $citados ) ) ) : array(), array_keys( $filhos ) );
		$filhos += array_filter( self::posts( 'ID', $outros ), static fn( array $p ): bool => 'attachment' === $p['post_type'] );
		$metas  += self::metas( 'post', array_keys( $filhos ) );

		$apoio = array(
			'metas'       => $metas,
			'filhos'      => $filhos,
			'citados'     => $citados,
			'termos'      => self::termos( array_keys( $todos ) ),
			'comentarios' => self::comentarios( array_keys( $todos ) ),
		);

		// Contas de quem cadastrou.
		$campo_email = Esquema::campo( 'email' );
		if ( self::TIPO_ACAO === $origem ) {
			$contas = self::contas( 'ID', array_column( $posts, 'post_author' ) );
		} else {
			$emails = array();
			foreach ( $posts as $id => $post ) {
				$emails[ $id ] = strtolower( trim( (string) ( $metas[ $id ][ $campo_email ][0] ?? '' ) ) );
			}
			$contas = array_column( self::contas( 'user_email', $emails ), null, 'chave_email' );
		}

		$registros = array();
		foreach ( $posts as $id => $post ) {
			$r = self::registro_do_post( $post, $apoio );

			self::$contagem['campos']   += array_sum( array_map( 'count', $metas[ $id ] ?? array() ) );
			self::$contagem['arquivos'] += count( $r['arquivos'] );
			self::$contagem['links']    += count( $r['links_externos'] );

			if ( self::TIPO_ACAO === $origem ) {
				$conta    = $contas[ (int) $post['post_author'] ] ?? null;
				$cadastro = $conta ? array(
					'fonte'    => 'autor_do_post',
					'conta_wp' => array( 'vinculo' => 'autor' ) + $conta['dados'],
				) : null;
				if ( ! $conta && (int) $post['post_author'] > 0 ) {
					/* translators: 1: ID do registro, 2: ID do usuário. */
					self::$avisos[] = sprintf( __( 'Registro #%1$d: a conta do autor (#%2$d) não existe mais.', 'cedu-inscricoes-campanhas' ), $id, $post['post_author'] );
				}
			} else {
				$conta    = '' !== $emails[ $id ] ? ( $contas[ $emails[ $id ] ] ?? null ) : null;
				$cadastro = array(
					'fonte'    => 'formulario',
					'dados'    => (object) array_intersect_key( (array) $r['campos'], array_flip( Esquema::pessoais() ) ),
					'conta_wp' => $conta ? array( 'vinculo' => 'email' ) + $conta['dados'] : null,
				);
			}

			$instituicao = null;
			$inst_id     = $vinculos[ $id ] ?? 0;
			if ( isset( $instituicoes[ $inst_id ] ) ) {
				$instituicao = self::registro_do_post( $instituicoes[ $inst_id ], $apoio );
			} elseif ( $inst_id > 0 ) {
				$instituicao = array(
					'id'         => $inst_id,
					'encontrada' => false,
				);
				/* translators: 1: ID do registro, 2: ID da instituição. */
				self::$avisos[] = sprintf( __( 'Registro #%1$d: a instituição vinculada (#%2$d) não existe mais no site.', 'cedu-inscricoes-campanhas' ), $id, $inst_id );
			}

			$registros[ $id ] = array(
				'registro'       => $r['registro'],
				'cadastrado_por' => $cadastro,
			) + $r + array( 'instituicao' => $instituicao );
		}

		return $registros;
	}

	/**
	 * Partes comuns de uma campanha ou instituição.
	 *
	 * @param array<string, mixed> $post  Linha da tabela de posts.
	 * @param array<string, mixed> $apoio Dados do lote.
	 * @return array<string, mixed>
	 */
	private static function registro_do_post( array $post, array $apoio ): array {
		$id       = (int) $post['ID'];
		$campos   = array();
		$internos = array();
		$repetido = array();

		foreach ( $apoio['metas'][ $id ] ?? array() as $chave => $valores ) {
			$chave = (string) $chave;
			$valor = self::valor_da_meta( $valores, "#{$id} {$chave}" );
			if ( count( $valores ) > 1 ) {
				$repetido[] = $chave;
			}
			if ( preg_match( self::PADRAO_INTERNOS, $chave ) ) {
				$internos[ $chave ] = $valor;
			} else {
				$campos[ $chave ] = $valor;
			}
		}

		$arquivos = array();
		$revisoes = array();
		$capa     = (int) ( $apoio['metas'][ $id ]['_thumbnail_id'][0] ?? 0 );
		foreach ( $apoio['filhos'] as $filho_id => $filho ) {
			$eh_filho = (int) $filho['post_parent'] === $id;
			if ( 'attachment' === $filho['post_type'] ) {
				if ( $eh_filho || in_array( $filho_id, $apoio['citados'][ $id ] ?? array(), true ) ) {
					$arquivos[] = self::arquivo( $filho, $apoio['metas'][ $filho_id ] ?? array(), $capa === $filho_id );
				}
			} elseif ( $eh_filho && $filho['post_type'] !== $post['post_type'] ) {
				$revisoes[] = self::linha( $filho, "#{$filho_id}" ) + array( 'metas' => (object) self::todas_as_metas( $apoio['metas'][ $filho_id ] ?? array(), "#{$filho_id}" ) );
			}
		}

		$registro = self::linha( $post, "#{$id}" ) + array(
			'link'       => (string) get_permalink( $id ),
			'taxonomias' => (object) ( $apoio['termos'][ $id ] ?? array() ),
		);

		return array(
			'registro'         => $registro,
			'campos'           => (object) $campos,
			'campos_internos'  => (object) $internos,
			'campos_repetidos' => $repetido,
			'arquivos'         => $arquivos,
			'links_externos'   => self::links_externos(
				array(
					'post_content' => $post['post_content'],
					'post_excerpt' => $post['post_excerpt'],
				) + $campos
			),
			'comentarios'      => $apoio['comentarios'][ $id ] ?? array(),
			'revisoes'         => $revisoes,
		);
	}

	/**
	 * Dados de um anexo.
	 *
	 * @param array<string, mixed>                   $anexo    Linha da tabela de posts.
	 * @param array<string, array<int, string|null>> $metas Metas brutas.
	 * @param bool                                   $destaque Se é a imagem destacada.
	 * @return array<string, mixed>
	 */
	private static function arquivo( array $anexo, array $metas, bool $destaque ): array {
		$id      = (int) $anexo['ID'];
		$caminho = (string) get_attached_file( $id );
		$existe  = '' !== $caminho && is_file( $caminho );

		return array(
			'id'                 => $id,
			'destacada'          => $destaque,
			'url'                => (string) wp_get_attachment_url( $id ),
			'nome'               => wp_basename( $caminho ),
			'tipo'               => $anexo['post_mime_type'],
			'tamanho'            => $existe ? (int) filesize( $caminho ) : null,
			'existe_no_servidor' => $existe,
			'titulo'             => self::texto( $anexo['post_title'], "#{$id}" ),
			'legenda'            => self::texto( $anexo['post_excerpt'], "#{$id}" ),
			'descricao'          => self::texto( $anexo['post_content'], "#{$id}" ),
			'texto_alternativo'  => self::texto( (string) ( $metas['_wp_attachment_image_alt'][0] ?? '' ), "#{$id}" ),
			'registro'           => array_diff_key( self::linha( $anexo, "#{$id}" ), array_flip( array( 'ID', 'post_title', 'post_excerpt', 'post_content', 'post_mime_type' ) ) ),
			'metas'              => (object) self::todas_as_metas( $metas, "#{$id}" ),
		);
	}

	/**
	 * ID da instituição vinculada (0 se não houver).
	 *
	 * @param array<string, array<int, string|null>> $metas Metas brutas.
	 */
	private static function id_instituicao( array $metas ): int {
		foreach ( self::METAS_INSTITUICAO as $chave ) {
			$ids = self::inteiros( $metas[ $chave ] ?? array() );
			if ( $ids ) {
				return $ids[0];
			}
		}
		return 0;
	}

	/**
	 * IDs de anexos citados nos campos (podem não ser filhos do post).
	 *
	 * @param array<string, array<int, string|null>> $metas Metas brutas.
	 * @return int[]
	 */
	private static function anexos_citados( array $metas ): array {
		$ids = array();
		foreach ( self::METAS_ANEXOS as $chave ) {
			$ids = array_merge( $ids, self::inteiros( $metas[ $chave ] ?? array() ) );
		}
		foreach ( Esquema::campos_imagem_publica() as $chave ) {
			$img   = json_decode( (string) ( $metas[ $chave ][0] ?? '' ), true );
			$ids[] = is_array( $img ) ? (int) ( $img['attachment_id'] ?? 0 ) : 0;
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Inteiros positivos de uma meta (número ou lista serializada).
	 *
	 * @param array<int, string|null> $valores Valores brutos.
	 * @return int[]
	 */
	private static function inteiros( array $valores ): array {
		$ids = array();
		foreach ( $valores as $valor ) {
			$valor = is_serialized( $valor ) ? @unserialize( $valor, array( 'allowed_classes' => false ) ) : $valor; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions, WordPress.PHP.NoSilencedErrors
			foreach ( (array) $valor as $item ) {
				if ( is_scalar( $item ) && ctype_digit( (string) $item ) && (int) $item > 0 ) {
					$ids[] = (int) $item;
				}
			}
		}
		return $ids;
	}

	/**
	 * Links para fora do site, com o campo de origem.
	 *
	 * @param array<string, mixed> $campos Campos já convertidos.
	 * @return array<int, array{campo: string, url: string}>
	 */
	private static function links_externos( array $campos ): array {
		$site  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$links = array();

		foreach ( $campos as $campo => $valor ) {
			$textos = array();
			$pilha  = array( $valor );
			while ( $pilha ) {
				$item = array_pop( $pilha );
				if ( is_string( $item ) ) {
					$textos[] = $item;
				} elseif ( is_array( $item ) || is_object( $item ) ) {
					foreach ( array_reverse( (array) $item ) as $sub ) {
						$pilha[] = $sub;
					}
				}
			}
			foreach ( $textos as $texto ) {
				preg_match_all( '~https?://[^\s"\'<>\\\\]+~i', $texto, $achados );
				foreach ( $achados[0] as $url ) {
					$url  = $url === $texto ? $url : html_entity_decode( rtrim( $url, '.,;:!?)]}' ) );
					$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
					if ( '' !== $host && $host !== $site ) {
						$links[ $campo . '|' . $url ] = array(
							'campo' => (string) $campo,
							'url'   => $url,
						);
					}
				}
			}
		}
		return array_values( $links );
	}

	/*
	 * Conversão de valores. O que não puder ser representado em JSON vai em
	 * base64, marcado, com aviso: nada é descartado.
	 */

	/**
	 * Valor de uma meta: um só valor, ou lista se a meta se repete.
	 *
	 * @param array<int, string|null> $valores Valores brutos.
	 * @param string                  $onde    Local, para o aviso.
	 * @return mixed
	 */
	private static function valor_da_meta( array $valores, string $onde ) {
		$convertidos = array();
		foreach ( $valores as $valor ) {
			$convertidos[] = null === $valor ? null : self::converter( (string) $valor, $onde );
		}
		return 1 === count( $convertidos ) ? $convertidos[0] : $convertidos;
	}

	/**
	 * Todas as metas de um objeto, sem separar internas.
	 *
	 * @param array<string, array<int, string|null>> $metas Metas brutas.
	 * @param string                                 $onde  Local, para o aviso.
	 * @return array<string, mixed>
	 */
	private static function todas_as_metas( array $metas, string $onde ): array {
		$resultado = array();
		foreach ( $metas as $chave => $valores ) {
			$resultado[ $chave ] = self::valor_da_meta( $valores, "{$onde} {$chave}" );
		}
		return $resultado;
	}

	/**
	 * Converte o texto gravado: serialização do PHP e JSON viram estrutura.
	 *
	 * @param string $bruto Texto gravado no banco.
	 * @param string $onde  Local, para o aviso.
	 * @return mixed
	 */
	private static function converter( string $bruto, string $onde ) {
		if ( is_serialized( $bruto ) ) {
			// Sem criar objetos: a classe vira só um rótulo.
			$valor = @unserialize( $bruto, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions, WordPress.PHP.NoSilencedErrors
			if ( false === $valor && 'b:0;' !== trim( $bruto ) ) {
				return self::base64( $bruto, 'serializacao_corrompida', $onde );
			}
			$valor = self::sem_objetos( $valor );
			return false === json_encode( $valor, self::JSON ) ? self::base64( $bruto, 'nao_representavel_em_json', $onde ) : $valor; // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		if ( '' !== $bruto && ( '[' === $bruto[0] || '{' === $bruto[0] ) ) {
			$valor = json_decode( $bruto );
			// Só expande se nada se perder: codificar de volta tem de dar o mesmo texto.
			foreach ( null === $valor ? array() : array( self::JSON, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES, 0 ) as $opcoes ) {
				if ( json_encode( $valor, $opcoes ) === $bruto ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
					return $valor;
				}
			}
		}

		return self::texto( $bruto, $onde );
	}

	/**
	 * Texto em UTF-8 válido, ou o original em base64.
	 *
	 * @param string $texto Texto.
	 * @param string $onde  Local, para o aviso.
	 * @return string|array<string, string>
	 */
	private static function texto( string $texto, string $onde ) {
		return mb_check_encoding( $texto, 'UTF-8' ) ? $texto : self::base64( $texto, 'utf8_invalido', $onde );
	}

	/**
	 * Valor original em base64, com aviso no relatório.
	 *
	 * @param string $bruto  Texto gravado.
	 * @param string $motivo Motivo.
	 * @param string $onde   Local, para o aviso.
	 * @return array<string, string>
	 */
	private static function base64( string $bruto, string $motivo, string $onde ): array {
		/* translators: 1: registro e campo, 2: motivo. */
		self::$avisos[] = sprintf( __( '%1$s: valor guardado em base64 (%2$s).', 'cedu-inscricoes-campanhas' ), $onde, $motivo );
		return array(
			'__codificacao' => 'base64',
			'__motivo'      => $motivo,
			'valor'         => base64_encode( $bruto ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		);
	}

	/**
	 * Troca objetos PHP serializados por arrays com o nome da classe.
	 *
	 * @param mixed $valor Valor.
	 * @return mixed
	 */
	private static function sem_objetos( $valor ) {
		if ( is_object( $valor ) ) {
			$valor = (array) $valor;
			$valor = array( '__classe' => $valor['__PHP_Incomplete_Class_Name'] ?? 'stdClass' ) + array_diff_key( $valor, array( '__PHP_Incomplete_Class_Name' => 1 ) );
		}
		return is_array( $valor ) ? array_map( array( self::class, 'sem_objetos' ), $valor ) : $valor;
	}

	/**
	 * Todas as colunas de uma linha de tabela.
	 *
	 * @param array<string, mixed> $linha Linha.
	 * @param string               $onde  Local, para o aviso.
	 * @return array<string, mixed>
	 */
	private static function linha( array $linha, string $onde ): array {
		foreach ( $linha as $coluna => $valor ) {
			if ( null !== $valor ) {
				$linha[ $coluna ] = in_array( $coluna, self::COLUNAS_INTEIRAS, true ) ? (int) $valor : self::texto( (string) $valor, "{$onde} {$coluna}" );
			}
		}
		return $linha;
	}

	/*
	 * Consultas por lote.
	 */

	/**
	 * Linhas da tabela de posts, indexadas pelo ID.
	 *
	 * @param string $coluna Coluna do filtro: ID ou post_parent.
	 * @param int[]  $ids    IDs.
	 * @return array<int, array<string, mixed>>
	 */
	private static function posts( string $coluna, array $ids ): array {
		global $wpdb;
		$lista = self::lista_sql( $ids );
		if ( '' === $lista ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- coluna fixa e só inteiros.
		$linhas = self::exigir( $wpdb->get_results( "SELECT * FROM {$wpdb->posts} WHERE {$coluna} IN ({$lista}) ORDER BY ID" ) );

		$posts = array();
		foreach ( $linhas as $linha ) {
			$posts[ (int) $linha->ID ] = (array) $linha;
		}
		update_post_cache( $linhas ); // get_permalink() e wp_get_attachment_url() não consultam de novo.
		return $posts;
	}

	/**
	 * Metas brutas (como estão no banco) por objeto.
	 *
	 * @param string $tipo "post", "user" ou "comment".
	 * @param int[]  $ids  IDs.
	 * @return array<int, array<string, array<int, string|null>>>
	 */
	private static function metas( string $tipo, array $ids ): array {
		if ( ! $ids ) {
			return array();
		}
		global $wpdb;
		$wpdb->last_error = '';
		$metas            = update_meta_cache( $tipo, $ids );
		self::exigir( $metas );
		return (array) $metas;
	}

	/**
	 * Termos de todas as taxonomias, por post.
	 *
	 * @param int[] $ids IDs.
	 * @return array<int, array<string, array<int, array{id: int, nome: string, slug: string}>>>
	 */
	private static function termos( array $ids ): array {
		global $wpdb;
		$lista = self::lista_sql( $ids );
		if ( '' === $lista ) {
			return array();
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- só inteiros.
		$linhas = self::exigir(
			$wpdb->get_results(
				"SELECT tr.object_id, tt.taxonomy, t.term_id, t.name, t.slug FROM {$wpdb->term_relationships} tr
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				 INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				 WHERE tr.object_id IN ({$lista}) ORDER BY tt.taxonomy, t.term_id"
			)
		);
		// phpcs:enable
		$termos = array();
		foreach ( $linhas as $l ) {
			$termos[ (int) $l->object_id ][ $l->taxonomy ][] = array(
				'id'   => (int) $l->term_id,
				'nome' => self::texto( $l->name, "#{$l->object_id} {$l->taxonomy}" ),
				'slug' => $l->slug,
			);
		}
		return $termos;
	}

	/**
	 * Comentários (de qualquer situação), com as metas, por post.
	 *
	 * @param int[] $ids IDs.
	 * @return array<int, array<int, array<string, mixed>>>
	 */
	private static function comentarios( array $ids ): array {
		global $wpdb;
		$lista = self::lista_sql( $ids );
		if ( '' === $lista ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- só inteiros.
		$linhas = self::exigir( $wpdb->get_results( "SELECT * FROM {$wpdb->comments} WHERE comment_post_ID IN ({$lista}) ORDER BY comment_ID", ARRAY_A ) );
		$metas  = self::metas( 'comment', array_map( 'intval', array_column( $linhas, 'comment_ID' ) ) );

		$comentarios = array();
		foreach ( $linhas as $l ) {
			$onde = 'comentário #' . $l['comment_ID'];
			$comentarios[ (int) $l['comment_post_ID'] ][] = self::linha( $l, $onde ) + array( 'metas' => (object) self::todas_as_metas( $metas[ (int) $l['comment_ID'] ] ?? array(), $onde ) );
		}
		return $comentarios;
	}

	/**
	 * Contas de usuário, com perfil e campos, sem credenciais.
	 *
	 * @param string            $coluna  ID ou user_email.
	 * @param array<int|string> $valores Valores procurados.
	 * @return array<int, array{chave_email: string, dados: array<string, mixed>}> Indexado pelo ID.
	 */
	private static function contas( string $coluna, array $valores ): array {
		global $wpdb;
		$valores = array_unique( array_filter( $valores ) );
		if ( ! $valores ) {
			return array();
		}
		$marcas = implode( ',', array_fill( 0, count( $valores ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- coluna fixa; $marcas só tem %s. Ordem decrescente: com e-mail repetido, fica a conta mais antiga.
		$linhas = self::exigir( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->users} WHERE {$coluna} IN ({$marcas}) ORDER BY ID DESC", $valores ), ARRAY_A ) );
		$metas  = self::metas( 'user', array_map( 'intval', array_column( $linhas, 'ID' ) ) );

		$contas = array();
		foreach ( $linhas as $l ) {
			$id       = (int) $l['ID'];
			$onde     = "usuário #{$id}";
			$omitidos = array();
			$perfil   = array_diff_key( $l, array_flip( array( 'user_pass', 'user_activation_key' ) ) );
			$perfil   = self::sem_credenciais( self::linha( $perfil, $onde ), $omitidos );
			$campos   = self::sem_credenciais( self::todas_as_metas( $metas[ $id ] ?? array(), $onde ), $omitidos );

			$contas[ $id ] = array(
				'chave_email' => strtolower( trim( $l['user_email'] ) ),
				'dados'       => array(
					'perfil'               => $perfil,
					'campos'               => (object) $campos,
					'credenciais_omitidas' => $omitidos,
				),
			);
		}
		return $contas;
	}

	/**
	 * Remove credenciais em qualquer nível, anotando só o nome do que saiu.
	 *
	 * @param mixed    $valor    Valor.
	 * @param string[] $omitidos Nomes removidos (preenchido aqui).
	 * @param string   $caminho  Caminho até o valor.
	 * @return mixed
	 */
	private static function sem_credenciais( $valor, array &$omitidos, string $caminho = '' ) {
		if ( ! is_array( $valor ) && ! is_object( $valor ) ) {
			return $valor;
		}
		$limpo = array();
		foreach ( (array) $valor as $chave => $item ) {
			$aqui = '' === $caminho ? (string) $chave : "{$caminho}.{$chave}";
			if ( is_string( $chave ) && preg_match( self::PADRAO_CREDENCIAIS, $chave ) && ! in_array( $chave, self::NAO_CREDENCIAIS, true ) ) {
				$omitidos[] = $aqui;
				continue;
			}
			$limpo[ $chave ] = self::sem_credenciais( $item, $omitidos, $aqui );
		}
		return is_object( $valor ) ? (object) $limpo : $limpo;
	}

	/**
	 * Lista de inteiros para uma cláusula IN ('' se vazia).
	 *
	 * @param array<int|string> $ids IDs.
	 */
	private static function lista_sql( array $ids ): string {
		return implode( ',', array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Interrompe o lote se a consulta falhou: um erro de banco devolve lista
	 * vazia, e o arquivo sairia incompleto sem ninguém perceber.
	 *
	 * @param mixed $resultado Resultado da consulta.
	 * @return mixed
	 * @throws \RuntimeException Se houve erro no banco.
	 */
	private static function exigir( $resultado ) {
		global $wpdb;
		if ( '' !== $wpdb->last_error || ! is_array( $resultado ) ) {
			throw new \RuntimeException( 'consulta: ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput -- só vai para o log.
		}
		return $resultado;
	}

	/*
	 * Dicionário.
	 */

	/**
	 * Rótulos dos campos de uma origem.
	 *
	 * @param string $origem Post type de origem.
	 * @return array<string, string>
	 */
	private static function dicionario( string $origem ): array {
		if ( self::TIPO_ACAO === $origem ) {
			return self::rotulos_pods( $origem );
		}
		$rotulos = Esquema::rotulos( 'rotulos' );
		foreach ( Esquema::campos_imagem_publica() as $i => $campo ) {
			/* translators: %d: número da imagem. */
			$rotulos[ $campo ] = sprintf( __( 'Imagem pública %d', 'cedu-inscricoes-campanhas' ), $i + 1 );
		}
		return $rotulos;
	}

	/**
	 * Rótulos cadastrados no Pods para um tipo de post.
	 *
	 * @param string $tipo Post type.
	 * @return array<string, string>
	 */
	private static function rotulos_pods( string $tipo ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$linhas = $wpdb->get_results( $wpdb->prepare( "SELECT f.post_name, f.post_title FROM {$wpdb->posts} f INNER JOIN {$wpdb->posts} p ON p.ID = f.post_parent AND p.post_type = '_pods_pod' WHERE f.post_type = '_pods_field' AND p.post_name = %s ORDER BY f.menu_order, f.ID", $tipo ) );
		return array_column( $linhas, 'post_title', 'post_name' );
	}
}
