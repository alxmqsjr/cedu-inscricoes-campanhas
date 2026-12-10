<?php
/**
 * Transforma o JSON do formulário externo em uma inscrição (post + metas + mídia).
 *
 * Independe da REST: é usado pelo endpoint e pelo comando WP-CLI. Os nomes
 * dos campos vêm de config/campos.php (classe Esquema).
 *
 * @package CemadenInscricoes
 */

namespace CemadenInscricoes;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Importação de uma inscrição.
 */
final class Importador {

	/** Segundos após os quais uma trava esquecida é descartada. */
	private const TRAVA_EXPIRA = 300;

	/** Prefixo das options de trava. */
	public const PREFIXO_TRAVA = 'cedu_inscricoes_trava_';

	/** Profundidade máxima aceita em listas e objetos. */
	private const PROFUNDIDADE = 10;

	/** Quantos nomes de campos ignorados são guardados. */
	private const MAX_IGNORADOS = 50;

	/**
	 * Metas gravadas no envio em curso (as demais do esquema são apagadas).
	 *
	 * @var array<string, true>
	 */
	private static array $gravadas = array();

	/**
	 * Se o envio em curso alterou algo na inscrição.
	 *
	 * @var bool
	 */
	private static bool $mudou = false;

	/**
	 * Cria ou atualiza a inscrição descrita por $dados.
	 *
	 * @param array<string, mixed> $dados JSON decodificado.
	 * @return array{criada: bool, post_id: int}|WP_Error
	 */
	public static function importar( array $dados ) {
		if ( empty( $dados ) ) {
			return new WP_Error( 'dados_vazios', __( 'Nenhum dado recebido.', 'cedu-inscricoes-campanhas' ), array( 'status' => 400 ) );
		}

		$dados = self::aplicar_apelidos( $dados );
		self::registrar_ignorados( $dados );

		$titulo = self::texto( $dados[ Esquema::campo( 'titulo' ) ] ?? '' );
		if ( '' === $titulo ) {
			$titulo = __( 'Inscrição sem título', 'cedu-inscricoes-campanhas' );
		}

		$id_externo = self::texto( $dados[ Esquema::papel( 'id' )['campo'] ?? '' ] ?? '' );
		$post_wp    = self::post_wp( $dados );

		// Trava pelo identificador ou, na falta dele, pelo post indicado.
		$chave_trava = '' !== $id_externo ? $id_externo : ( $post_wp ? 'post-' . $post_wp : '' );
		$trava       = '';
		if ( '' !== $chave_trava ) {
			$trava = self::travar( $chave_trava );
			if ( '' === $trava ) {
				return new WP_Error( 'em_processamento', __( 'Esta inscrição já está sendo processada. Tente novamente em instantes.', 'cedu-inscricoes-campanhas' ), array( 'status' => 409 ) );
			}
		}

		try {
			return self::gravar( $dados, $titulo, $id_externo );
		} finally {
			if ( '' !== $trava ) {
				delete_option( $trava );
			}
		}
	}

	/**
	 * Troca os nomes novos (apelidos) pelos nomes configurados.
	 * Se os dois vierem, vale o nome configurado.
	 *
	 * @param array<string, mixed> $dados JSON decodificado.
	 * @return array<string, mixed>
	 */
	private static function aplicar_apelidos( array $dados ): array {
		foreach ( Esquema::apelidos() as $novo => $configurado ) {
			if ( array_key_exists( $novo, $dados ) ) {
				if ( ! array_key_exists( $configurado, $dados ) ) {
					$dados[ $configurado ] = $dados[ $novo ];
				}
				unset( $dados[ $novo ] );
			}
		}
		return $dados;
	}

	/**
	 * Guarda os NOMES (nunca os valores) dos campos recebidos que não estão em
	 * config/campos.php, para aparecerem em Informações.
	 *
	 * @param array<string, mixed> $dados JSON decodificado.
	 */
	private static function registrar_ignorados( array $dados ): void {
		$conhecidos = array_flip( Esquema::campos_conhecidos() );
		$novos      = array();

		foreach ( array_keys( $dados ) as $chave ) {
			$chave = (string) $chave;
			if ( isset( $conhecidos[ $chave ] ) ) {
				continue;
			}
			// Nome exibido no painel: só caracteres seguros e tamanho limitado.
			$nome = substr( (string) preg_replace( '/[^A-Za-z0-9_.-]/', '?', $chave ), 0, 64 );
			if ( '' !== $nome ) {
				$novos[ $nome ] = gettype( $dados[ $chave ] );
			}
		}

		if ( ! $novos ) {
			return;
		}

		$registro = get_option( Config::OPCAO_CAMPOS_IGNORADOS, array() );
		$registro = is_array( $registro ) ? $registro : array();
		foreach ( $novos as $nome => $tipo ) {
			$registro[ $nome ] = array(
				'tipo'   => $tipo,
				'vezes'  => (int) ( $registro[ $nome ]['vezes'] ?? 0 ) + 1,
				'ultima' => time(),
			);
		}

		// Mantém só os mais recentes.
		uasort( $registro, static fn( $a, $b ) => (int) $b['ultima'] <=> (int) $a['ultima'] );
		update_option( Config::OPCAO_CAMPOS_IGNORADOS, array_slice( $registro, 0, self::MAX_IGNORADOS, true ), false );
	}

	/**
	 * Grava a inscrição (já com a trava obtida).
	 *
	 * @param array<string, mixed> $dados      JSON decodificado.
	 * @param string               $titulo     Título da campanha.
	 * @param string               $id_externo Identificador do envio.
	 * @return array{criada: bool, post_id: int}|WP_Error
	 */
	private static function gravar( array $dados, string $titulo, string $id_externo ) {
		$post_id = self::localizar( $dados, $id_externo );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		// Envio mais antigo que o último gravado: não desfaz a atualização.
		if ( $post_id && self::envio_antigo( $post_id, $dados ) ) {
			return array(
				'criada'   => false,
				'post_id'  => (int) $post_id,
				'ignorada' => true,
			);
		}

		$criada       = 0 === $post_id;
		$antigos      = array();
		$reaproveitar = array();

		if ( $criada ) {
			// wp_insert_post()/wp_update_post() esperam dados com barras (wp_slash).
			$post_id = wp_insert_post(
				wp_slash(
					array(
						'post_title'  => $titulo,
						'post_type'   => Esquema::POST_TYPE,
						'post_status' => 'publish',
						'post_author' => Config::autor(),
					)
				),
				true
			);
			if ( is_wp_error( $post_id ) ) {
				// O detalhe pode conter informação do banco: fica só no log.
				error_log( 'cedu-inscricoes-campanhas: falha ao criar inscrição: ' . $post_id->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				return new WP_Error( 'erro_post', __( 'Não foi possível gravar a inscrição.', 'cedu-inscricoes-campanhas' ), array( 'status' => 500 ) );
			}
		} else {
			// Imagens já baixadas que podem ser reaproveitadas (mesma URL de
			// origem): não são baixadas de novo nem trocadas. Lidas antes de
			// gravar, pois as metas guardam essas URLs.
			$antigos      = Midia::anexos_do_importador( $post_id );
			$reaproveitar = Midia::reaproveitaveis( $post_id );
		}

		// Só o que muda é gravado: um reenvio idêntico não escreve nada.
		self::$gravadas = array();
		self::$mudou    = false;

		if ( '' !== $id_externo && '' !== Esquema::meta_id() ) {
			self::meta( $post_id, Esquema::meta_id(), $id_externo );
		}

		$usados = array();
		self::gravar_metas( $post_id, $dados );
		self::gravar_imagens_publicas( $post_id, $dados, $titulo, $reaproveitar, $usados );
		self::definir_capa( $post_id, $dados, $titulo, $reaproveitar, $usados );
		self::atribuir_edicao( $post_id, $dados );
		self::sincronizar_status( $post_id, $dados );

		// Metas do esquema que não vieram neste envio: apagadas (campo que
		// deixou de vir some, como antes).
		foreach ( array_diff( Esquema::todas_as_metas(), array_keys( self::$gravadas ) ) as $chave ) {
			if ( delete_post_meta( $post_id, $chave ) ) {
				self::$mudou = true;
			}
		}

		// Só no fim, e só o que deixou de ser usado (e não é usado em outro lugar).
		$apagar = array_diff( $antigos, $usados );
		if ( in_array( (int) get_post_thumbnail_id( $post_id ), $apagar, true ) ) {
			delete_post_thumbnail( $post_id ); // Sem capa nova possível: não aponta para um anexo apagado.
		}
		if ( Midia::apagar( $apagar, $post_id ) ) {
			self::$mudou = true;
		}

		// Atualiza o post (título, data de modificação e ganchos como a limpeza
		// do cache da página) só quando algo mudou.
		if ( ! $criada && ( self::$mudou || get_post_field( 'post_title', $post_id, 'raw' ) !== $titulo ) ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'         => $post_id,
						'post_title' => $titulo,
					)
				)
			);
		}

		return array(
			'criada'  => $criada,
			'post_id' => (int) $post_id,
		);
	}

	/**
	 * Campos de texto, números, listas, objetos, data do envio e evidências.
	 *
	 * @param int                  $post_id ID da inscrição.
	 * @param array<string, mixed> $dados   JSON decodificado.
	 */
	private static function gravar_metas( int $post_id, array $dados ): void {
		foreach ( Esquema::campos( 'texto' ) as $campo ) {
			if ( isset( $dados[ $campo ] ) && is_scalar( $dados[ $campo ] ) ) {
				// A URL da capa é gravada como URL: sanitize_textarea_field() apagaria os "%2F".
				$valor = Esquema::campo( 'capa' ) === $campo
					? self::url( $dados[ $campo ] )
					: sanitize_textarea_field( (string) $dados[ $campo ] );
				self::meta( $post_id, $campo, $valor );
			}
		}

		foreach ( Esquema::campos( 'numero' ) as $campo ) {
			if ( isset( $dados[ $campo ] ) && is_numeric( $dados[ $campo ] ) ) {
				self::meta( $post_id, $campo, (int) $dados[ $campo ] );
			}
		}

		foreach ( Esquema::campos( 'lista' ) as $campo ) {
			if ( isset( $dados[ $campo ] ) && is_array( $dados[ $campo ] ) ) {
				self::meta( $post_id, $campo, self::json( self::limpar( $dados[ $campo ] ) ) );
			}
		}

		foreach ( Esquema::campos( 'objeto' ) as $campo ) {
			if ( isset( $dados[ $campo ] ) ) {
				self::meta( $post_id, $campo, self::json( self::limpar( $dados[ $campo ] ) ) );
			}
		}

		$enviado = Esquema::papel( 'enviado_em' );
		$valor   = $dados[ $enviado['campo'] ?? '' ] ?? null;
		if ( '' !== ( $enviado['subcampo'] ?? '' ) ) {
			$valor = is_array( $valor ) ? ( $valor[ $enviado['subcampo'] ] ?? null ) : null;
		}
		if ( '' !== ( $enviado['meta'] ?? '' ) && is_numeric( $valor ) ) {
			self::meta( $post_id, $enviado['meta'], (int) $valor );
		}

		// Evidências internas: só URL e legenda, sem baixar as imagens.
		foreach ( Esquema::campos( 'evidencia' ) as $grupo ) {
			if ( empty( $dados[ $grupo ] ) || ! is_array( $dados[ $grupo ] ) ) {
				continue;
			}

			$itens = array();
			foreach ( $dados[ $grupo ] as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$url = self::url( $item['url'] ?? '' );
				if ( '' === $url ) {
					continue;
				}
				$itens[] = array(
					'url'     => $url,
					'caption' => self::texto( $item['caption'] ?? '' ),
					'local'   => false,
				);
			}

			self::meta( $post_id, $grupo, self::json( $itens ) );
		}
	}


	/**
	 * Baixa as imagens públicas (ou reaproveita as já baixadas, quando a URL
	 * de origem é a mesma) e grava a meta de cada uma.
	 *
	 * Formato da meta (contrato com o tema):
	 * {"attachment_id":123,"url":"…","url_original":"…","caption":"…","source":"…","sourceIndex":0,"local":true}
	 * Se o download falha: attachment_id 0, url = url_original e local false.
	 *
	 * @param int                  $post_id      ID da inscrição.
	 * @param array<string, mixed> $dados        JSON decodificado.
	 * @param string               $titulo       Título da campanha.
	 * @param array<string, mixed> $reaproveitar Imagens reaproveitáveis (Midia::reaproveitaveis()); recebe as novas.
	 * @param int[]                $usados       Recebe os anexos usados por este envio.
	 */
	private static function gravar_imagens_publicas( int $post_id, array $dados, string $titulo, array &$reaproveitar, array &$usados ): void {
		for ( $n = 1; $n <= Esquema::total_imagens_publicas(); $n++ ) {
			$campo = Esquema::meta_imagem_publica( $n );
			$img   = $dados[ $campo ] ?? null;

			if ( ! is_array( $img ) ) {
				continue;
			}

			$url = self::url( $img['url'] ?? '' );
			if ( '' === $url ) {
				continue;
			}

			$legenda = self::texto( $img['caption'] ?? '' );
			$origem  = Esquema::nome( self::texto( $img['source'] ?? '' ) );
			$indice  = isset( $img['sourceIndex'] ) && is_numeric( $img['sourceIndex'] ) ? (int) $img['sourceIndex'] : null;

			$anexo = self::anexo_existente( $reaproveitar['urls'][ $url ] ?? 0 );
			if ( ! $anexo ) {
				// Título da mídia (só no admin; a legenda pública continua sendo $legenda):
				// 1) legenda da própria imagem; 2) legenda da evidência de origem;
				// 3) "{título} – Imagem N", para nunca ficar com o nome do arquivo.
				$titulo_midia = $legenda;
				if ( '' === $titulo_midia && '' !== $origem && null !== $indice && is_array( $dados[ $origem ][ $indice ] ?? null ) ) {
					$titulo_midia = self::texto( $dados[ $origem ][ $indice ]['caption'] ?? '' );
				}
				if ( '' === $titulo_midia ) {
					$titulo_midia = trim( $titulo . ' – Imagem ' . $n );
				}
				$anexo = Midia::baixar( $url, $post_id, $titulo_midia );
			}

			if ( $anexo ) {
				$reaproveitar['urls'][ $url ] = $anexo; // A mesma URL em outro campo (ou na capa) usa este anexo.
				$usados[]                     = $anexo;
			}

			self::meta(
				$post_id,
				$campo,
				self::json(
					array(
						'attachment_id' => $anexo,
						'url'           => $anexo ? (string) wp_get_attachment_url( $anexo ) : $url,
						'url_original'  => $url,
						'caption'       => $legenda,
						'source'        => $origem,
						'sourceIndex'   => $indice,
						'local'         => (bool) $anexo,
					)
				)
			);
		}
	}

	/**
	 * Define a imagem de destaque.
	 *
	 * - Se a inscrição oculta as imagens (papel "protecao"): sempre a imagem
	 *   padrão compartilhada, sem usar as imagens do participante.
	 * - Senão, pela URL da imagem de destaque (papel "capa_destaque") ou, sem
	 *   ela, pela URL de capa, nesta ordem: a imagem pública com a mesma URL
	 *   (sem baixar uma cópia); a capa já baixada antes com a mesma URL; um
	 *   download novo. Sem URL, ou se tudo falhar, a primeira imagem pública.
	 * - Sem nenhuma imagem liberada: a imagem padrão compartilhada.
	 *
	 * @param int                  $post_id      ID da inscrição.
	 * @param array<string, mixed> $dados        JSON decodificado.
	 * @param string               $titulo       Título da campanha.
	 * @param array<string, mixed> $reaproveitar Imagens reaproveitáveis.
	 * @param int[]                $usados       Recebe o anexo usado.
	 */
	private static function definir_capa( int $post_id, array $dados, string $titulo, array &$reaproveitar, array &$usados ): void {
		$protecao = Esquema::papel( 'protecao' );
		if ( '' !== ( $protecao['oculta'] ?? '' ) && self::texto( $dados[ $protecao['campo'] ?? '' ] ?? '' ) === $protecao['oculta'] ) {
			$padrao = Midia::imagem_padrao();
			if ( $padrao ) {
				self::capa( $post_id, $padrao );
			}
			return;
		}

		$capa_url = self::url_destaque( $dados );
		if ( '' === $capa_url ) {
			$capa_url = self::url( $dados[ Esquema::campo( 'capa' ) ] ?? '' );
		}
		if ( '' !== $capa_url ) {
			$capa = self::anexo_existente( $reaproveitar['urls'][ $capa_url ] ?? 0 );

			// Capa gravada pelo plugin antigo: a meta guardou a URL sem os "%xx"
			// (sanitize_textarea_field); compara do mesmo jeito.
			$legada = $reaproveitar['capa_legada'] ?? array();
			if ( ! $capa && ! empty( $legada['chave'] ) && sanitize_textarea_field( $capa_url ) === $legada['chave'] ) {
				$capa = self::anexo_existente( (int) $legada['id'] );
			}

			if ( ! $capa ) {
				$capa = Midia::baixar( $capa_url, $post_id, $titulo );
			}

			if ( $capa ) {
				$reaproveitar['urls'][ $capa_url ] = $capa;
				$usados[]                          = $capa;
				self::capa( $post_id, $capa );
				return;
			}
		}

		foreach ( Esquema::campos_imagem_publica() as $campo ) {
			$img = json_decode( (string) get_post_meta( $post_id, $campo, true ), true );
			if ( is_array( $img ) && ! empty( $img['local'] ) && ! empty( $img['attachment_id'] ) ) {
				self::capa( $post_id, (int) $img['attachment_id'] );
				return;
			}
		}

		// Nenhuma imagem liberada: a imagem padrão (a inscrição não fica sem capa).
		$padrao = Midia::imagem_padrao();
		if ( $padrao ) {
			self::capa( $post_id, $padrao );
		}
	}

	/**
	 * URL da primeira imagem de destaque (papel "capa_destaque"), aceitando
	 * uma URL, um objeto com "url" ou uma lista de URLs/objetos. '' se não houver.
	 *
	 * @param array<string, mixed> $dados JSON decodificado.
	 */
	private static function url_destaque( array $dados ): string {
		$campo = Esquema::campo( 'capa_destaque' );
		$valor = '' !== $campo ? ( $dados[ $campo ] ?? null ) : null;
		if ( is_array( $valor ) && ! isset( $valor['url'] ) ) {
			$valor = reset( $valor );
		}
		if ( is_array( $valor ) ) {
			$valor = $valor['url'] ?? ( $valor['src'] ?? '' );
		}
		return self::url( $valor );
	}

	/**
	 * ID do anexo se ele ainda existir como imagem; 0 caso contrário.
	 *
	 * @param int $id ID do anexo.
	 */
	private static function anexo_existente( int $id ): int {
		return $id > 0 && 'attachment' === get_post_type( $id ) && wp_attachment_is_image( $id ) ? $id : 0;
	}

	/**
	 * Atribui a edição. Com o campo de edição no envio (ano de quatro
	 * dígitos), a inscrição passa a ter exatamente essa edição, e o termo é
	 * criado se ainda não existir. Sem o campo, vale a edição das
	 * Configurações, e só se a inscrição ainda não tiver nenhuma.
	 *
	 * @param int                  $post_id ID da inscrição.
	 * @param array<string, mixed> $dados   JSON decodificado.
	 */
	private static function atribuir_edicao( int $post_id, array $dados ): void {
		if ( ! taxonomy_exists( Esquema::TAX_EDICAO ) ) {
			return;
		}

		$campo = Esquema::campo( 'edicao' );
		$ano   = '' !== $campo && is_scalar( $dados[ $campo ] ?? null ) ? trim( (string) $dados[ $campo ] ) : '';
		if ( preg_match( '/^(19|20|21)\d{2}$/', $ano ) ) {
			$termo = get_term_by( 'slug', $ano, Esquema::TAX_EDICAO );
			if ( ! $termo ) {
				$novo  = wp_insert_term( $ano, Esquema::TAX_EDICAO, array( 'slug' => $ano ) );
				$termo = is_wp_error( $novo ) ? false : get_term( (int) $novo['term_id'], Esquema::TAX_EDICAO );
			}
			if ( $termo instanceof \WP_Term ) {
				if ( array( (int) $termo->term_id ) !== array_map( 'intval', (array) wp_get_object_terms( $post_id, Esquema::TAX_EDICAO, array( 'fields' => 'ids' ) ) ) ) {
					wp_set_object_terms( $post_id, array( (int) $termo->term_id ), Esquema::TAX_EDICAO );
					self::$mudou = true;
				}
				return;
			}
		}

		$slug = Config::edicao();
		if ( '' === $slug ) {
			return;
		}

		$atuais = wp_get_object_terms( $post_id, Esquema::TAX_EDICAO, array( 'fields' => 'ids' ) );
		if ( is_wp_error( $atuais ) || ! empty( $atuais ) ) {
			return;
		}

		$termo = get_term_by( 'slug', $slug, Esquema::TAX_EDICAO );
		if ( $termo ) {
			wp_set_object_terms( $post_id, array( (int) $termo->term_id ), Esquema::TAX_EDICAO );
			self::$mudou = true;
		}
	}

	/**
	 * Sincroniza o Status com o formulário (premiação e sorteio).
	 *
	 * Cada parte só é aplicada quando o campo correspondente vem no envio;
	 * sem ele, os termos dessa parte não são tocados. Termos de Status fora
	 * dessas duas partes nunca são alterados. Termos que não existem no site
	 * são ignorados (não são criados).
	 *
	 * @param int                  $post_id ID da inscrição.
	 * @param array<string, mixed> $dados   JSON decodificado.
	 */
	private static function sincronizar_status( int $post_id, array $dados ): void {
		if ( ! taxonomy_exists( Esquema::TAX_STATUS ) ) {
			return;
		}

		$atuais = wp_get_object_terms( $post_id, Esquema::TAX_STATUS, array( 'fields' => 'slugs' ) );
		if ( is_wp_error( $atuais ) ) {
			return;
		}
		$novos = $atuais;

		// Premiação.
		$premiacao = Esquema::papel( 'premiacao' );
		$campo     = $premiacao['campo'] ?? '';
		if ( '' !== $campo && array_key_exists( $campo, $dados ) ) {
			$valor = $dados[ $campo ];
			$tipo  = is_array( $valor ) ? ( $valor[ $premiacao['subcampo'] ?? '' ] ?? null ) : null;
			$mapa  = $premiacao['termos'] ?? array();

			// Só aplica valores conhecidos: null (nenhuma premiação) ou um tipo do mapa.
			if ( null === $tipo || ( is_scalar( $tipo ) && isset( $mapa[ (string) $tipo ] ) ) ) {
				$novos = array_diff( $novos, Esquema::termos_de_premiacao() );
				if ( null !== $tipo ) {
					$novos = array_merge( $novos, $mapa[ (string) $tipo ] );
				}
			}
		}

		// Sorteio.
		$sorteio = Esquema::papel( 'sorteio' );
		$campo   = $sorteio['campo'] ?? '';
		$termo   = $sorteio['termo'] ?? '';
		if ( '' !== $campo && '' !== $termo && array_key_exists( $campo, $dados ) ) {
			$valor = filter_var( $dados[ $campo ], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
			if ( null === $dados[ $campo ] ) {
				$valor = false;
			}
			if ( true === $valor ) {
				$novos[] = $termo;
			} elseif ( false === $valor ) {
				$novos = array_diff( $novos, array( $termo ) );
			}
		}

		$novos = array_values( array_unique( $novos ) );
		sort( $novos );
		$comparar = $atuais;
		sort( $comparar );
		if ( $novos === $comparar ) {
			return;
		}

		$ids = array();
		foreach ( $novos as $slug ) {
			$t = get_term_by( 'slug', $slug, Esquema::TAX_STATUS );
			if ( $t ) {
				$ids[] = (int) $t->term_id;
			}
		}
		wp_set_object_terms( $post_id, $ids, Esquema::TAX_STATUS );
		self::$mudou = true;
	}

	/**
	 * Localiza a inscrição a atualizar: primeiro pelo identificador do envio;
	 * se não houver, pelo número do post informado pelo formulário, desde que
	 * seja uma inscrição sem outro identificador gravado.
	 *
	 * @param array<string, mixed> $dados      JSON decodificado.
	 * @param string               $id_externo Identificador do envio.
	 * @return int|WP_Error ID do post (0 = criar uma nova) ou erro de conflito.
	 */
	private static function localizar( array $dados, string $id_externo ) {
		$post_id = Repositorio::buscar_por_id_externo( $id_externo );
		if ( $post_id ) {
			return $post_id;
		}

		$post_wp = self::post_wp( $dados );
		if ( ! $post_wp ) {
			return 0;
		}

		$gravado = '' !== Esquema::meta_id() ? (string) get_post_meta( $post_wp, Esquema::meta_id(), true ) : '';
		if ( '' !== $gravado && $gravado !== $id_externo ) {
			return new WP_Error(
				'conflito_post_wp',
				__( 'O post informado em wordpressPostId pertence a outra inscrição do formulário. Nada foi alterado.', 'cedu-inscricoes-campanhas' ),
				array( 'status' => 409 )
			);
		}

		return $post_wp;
	}

	/**
	 * Número do post informado pelo formulário, se for uma inscrição existente
	 * (fora da lixeira); 0 caso contrário.
	 *
	 * @param array<string, mixed> $dados JSON decodificado.
	 */
	private static function post_wp( array $dados ): int {
		$campo = Esquema::campo( 'post_wp' );
		$valor = '' !== $campo ? ( $dados[ $campo ] ?? null ) : null;
		$id    = is_numeric( $valor ) ? (int) $valor : 0;
		if ( $id <= 0 || get_post_type( $id ) !== Esquema::POST_TYPE ) {
			return 0;
		}
		return in_array( get_post_status( $id ), array( 'trash', 'auto-draft' ), true ) ? 0 : $id;
	}

	/**
	 * Diz se o envio é mais antigo que o último já gravado na inscrição
	 * (campo de data de atualização). Sem data válida em um dos lados, não é.
	 *
	 * @param int                  $post_id ID da inscrição.
	 * @param array<string, mixed> $dados   JSON decodificado.
	 */
	private static function envio_antigo( int $post_id, array $dados ): bool {
		$campo = Esquema::campo( 'atualizado_em' );
		if ( '' === $campo || ! is_scalar( $dados[ $campo ] ?? null ) ) {
			return false;
		}
		$novo   = strtotime( (string) $dados[ $campo ] );
		$antigo = strtotime( (string) get_post_meta( $post_id, $campo, true ) );

		// Uma data gravada no futuro (erro de fuso ou de relógio) não pode
		// bloquear as próximas atualizações: nesse caso, não compara.
		if ( $antigo && $antigo > time() + DAY_IN_SECONDS ) {
			return false;
		}
		return $novo && $antigo && $novo < $antigo;
	}

	/**
	 * Obtém uma trava por identificador, para que dois envios simultâneos do
	 * mesmo formulário não criem duas inscrições.
	 *
	 * @param string $id_externo Identificador do envio.
	 * @return string Nome da option da trava, ou '' se já está travado.
	 */
	private static function travar( string $id_externo ): string {
		$nome = self::PREFIXO_TRAVA . md5( $id_externo );

		if ( add_option( $nome, time(), '', false ) ) {
			return $nome;
		}

		// Trava esquecida (processo interrompido): descarta e tenta de novo.
		if ( time() - (int) get_option( $nome, 0 ) > self::TRAVA_EXPIRA ) {
			delete_option( $nome );
			if ( add_option( $nome, time(), '', false ) ) {
				return $nome;
			}
		}

		return '';
	}

	/**
	 * Limpa recursivamente listas e objetos: textos sem HTML,
	 * números e booleanos mantidos, chaves inválidas e níveis profundos demais
	 * descartados.
	 *
	 * @param mixed $valor       Valor recebido.
	 * @param int   $profundidade Nível atual.
	 * @return mixed
	 */
	private static function limpar( $valor, int $profundidade = 0 ) {
		if ( is_string( $valor ) ) {
			// Só remove HTML (como wp_strip_all_tags(), mas sem aparar espaços,
			// para o texto ficar idêntico ao enviado). Não usa
			// sanitize_textarea_field(), que apagaria sequências "%xx" e
			// estragaria URLs (ex.: linksMateriais).
			$valor = wp_check_invalid_utf8( $valor );
			$valor = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $valor );
			return strip_tags( $valor );
		}
		if ( is_int( $valor ) || is_float( $valor ) || is_bool( $valor ) || null === $valor ) {
			return $valor;
		}
		if ( ! is_array( $valor ) || $profundidade >= self::PROFUNDIDADE ) {
			return null;
		}

		$limpo = array();
		foreach ( $valor as $chave => $item ) {
			$chave           = is_int( $chave ) ? $chave : strip_tags( wp_check_invalid_utf8( (string) $chave ) );
			$limpo[ $chave ] = self::limpar( $item, $profundidade + 1 );
		}
		return $limpo;
	}

	/**
	 * Grava uma meta preservando barras invertidas: update_post_meta() aplica
	 * wp_unslash() ao valor, o que corromperia o JSON (\" e \n) e textos com "\".
	 *
	 * @param int        $post_id ID da inscrição.
	 * @param string     $chave   Nome da meta.
	 * @param string|int $valor   Valor.
	 */
	private static function meta( int $post_id, string $chave, $valor ): void {
		// Como texto: o banco guarda texto, e o WordPress compara o valor novo com
		// o gravado de forma estrita (87 !== "87" contaria como mudança).
		$valor                    = is_string( $valor ) ? $valor : (string) $valor;
		self::$gravadas[ $chave ] = true;
		if ( update_post_meta( $post_id, $chave, wp_slash( $valor ) ) ) {
			self::$mudou = true;
		}
	}

	/**
	 * Define a imagem de destaque, registrando se mudou.
	 *
	 * @param int $post_id ID da inscrição.
	 * @param int $anexo   ID do anexo.
	 */
	private static function capa( int $post_id, int $anexo ): void {
		if ( (int) get_post_thumbnail_id( $post_id ) !== $anexo && set_post_thumbnail( $post_id, $anexo ) ) {
			self::$mudou = true;
		}
	}

	/**
	 * Texto de uma linha, aceitando só valores escalares.
	 *
	 * Não use para URLs: sanitize_text_field() remove sequências "%xx", o que
	 * quebra, por exemplo, os caminhos do Firebase Storage ("rascunhos%2F…").
	 *
	 * @param mixed $valor Valor recebido.
	 */
	private static function texto( $valor ): string {
		return is_scalar( $valor ) ? sanitize_text_field( (string) $valor ) : '';
	}

	/**
	 * URL http(s), preservando a codificação ("%2F" etc.). Vazio se inválida.
	 *
	 * @param mixed $valor Valor recebido.
	 */
	private static function url( $valor ): string {
		return is_scalar( $valor ) ? esc_url_raw( trim( (string) $valor ), array( 'http', 'https' ) ) : '';
	}

	/**
	 * JSON no formato usado pelas metas (sem escapar Unicode e barras).
	 *
	 * @param mixed $valor Valor a codificar.
	 */
	private static function json( $valor ): string {
		return (string) wp_json_encode( $valor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}
}
