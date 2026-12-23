<?php
/**
 * Prova de que nada fica de fora do JSON da tela "Criar JSON".
 *
 *   wp eval-file tests/prova-json.php              (todas as origens)
 *   wp eval-file tests/prova-json.php acao 0       (uma origem, com o 1º administrador)
 *   wp eval-file tests/prova-json.php inscricoes 1 (outra, ao mesmo tempo, com o 2º)
 *
 * Gera cada origem e edição pelas rotas REST e compara, registro a registro,
 * cada linha do banco (lida direto por SQL) com o arquivo. Mostra só nomes de
 * campos e quantidades, nunca valores. Não altera nenhum conteúdo do site.
 */

global $wpdb;
use CemadenInscricoes\Exportador;

$falhas = array();
$ok     = 0;
$conferir = static function ( bool $certo, string $o_que ) use ( &$falhas, &$ok ): void {
	if ( $certo ) {
		++$ok;
	} else {
		$falhas[ $o_que ] = ( $falhas[ $o_que ] ?? 0 ) + 1;
	}
};
$tabelas  = "{$wpdb->posts}, {$wpdb->postmeta}, {$wpdb->users}, {$wpdb->terms}, {$wpdb->term_taxonomy}, {$wpdb->term_relationships}, {$wpdb->comments}, {$wpdb->commentmeta}";
// O Yoast reescreve os avisos do administrador em qualquer acesso dele ao painel: não é a exportação.
$somas    = static fn(): array => array_merge(
	array_column( $wpdb->get_results( "CHECKSUM TABLE {$tabelas}", ARRAY_A ), 'Checksum', 'Table' ),
	array( 'usermeta' => $wpdb->get_var( "SELECT CONCAT( COUNT(*), '-', BIT_XOR( CRC32( CONCAT_WS( '|', umeta_id, user_id, meta_key, meta_value ) ) ) ) FROM {$wpdb->usermeta} WHERE meta_key <> '{$wpdb->prefix}yoast_notifications'" ) )
);
$antes    = $somas();
$registro = get_option( Exportador::OPCAO_REGISTRO );
$admin    = (int) get_users( array( 'role' => 'administrator', 'orderby' => 'ID', 'fields' => 'ID' ) )[ (int) ( $args[1] ?? 0 ) ];
wp_set_current_user( $admin );
if ( Exportador::situacao( $admin ) ) {
	exit( "Há uma geração deste administrador no servidor. Baixe-a ou apague-a antes de rodar a prova.\n" );
}

$rest = static function ( string $metodo, string $rota, array $corpo = array() ): WP_REST_Response {
	$r = new WP_REST_Request( $metodo, '/cedu-inscricoes/v1/' . $rota );
	$r->set_header( 'Content-Type', 'application/json' );
	$r->set_body( wp_json_encode( $corpo ) );
	if ( 'GET' === $metodo ) {
		$r->set_query_params( $corpo );
	}
	return rest_do_request( $r );
};

// O valor do JSON precisa permitir voltar ao texto gravado no banco.
$equivale = static function ( $json, ?string $bruto ) use ( &$equivale ): bool {
	if ( null === $bruto || is_string( $json ) ) {
		return $json === $bruto;
	}
	if ( is_object( $json ) && 'base64' === ( $json->__codificacao ?? '' ) ) {
		return base64_decode( $json->valor ) === $bruto;
	}
	if ( is_serialized( $bruto ) ) {
		// Compara pela forma JSON: chaves, ordem, tipos e valores.
		return json_encode( unserialize( $bruto, array( 'allowed_classes' => false ) ) ) === json_encode( $json );
	}
	foreach ( array( 0, 64, 256, 320 ) as $opcoes ) {
		if ( json_encode( $json, $opcoes ) === $bruto ) {
			return true;
		}
	}
	return false;
};

// Metas de um objeto: todas as linhas do banco e nenhuma a mais no JSON.
$metas = static function ( string $tabela, string $coluna, string $ordem, int $id, array $json, string $o_que, array $omitidas = array() ) use ( $wpdb, $conferir, $equivale ): int {
	$linhas = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$tabela} WHERE {$coluna} = %d ORDER BY {$ordem}", $id ) );
	$grupos = array();
	foreach ( $linhas as $l ) {
		$grupos[ $l->meta_key ][] = $l->meta_value;
	}
	foreach ( $grupos as $chave => $valores ) {
		if ( in_array( (string) $chave, $omitidas, true ) ) {
			$conferir( ! array_key_exists( $chave, $json ), "{$o_que}: credencial {$chave} presente" );
			continue;
		}
		if ( ! array_key_exists( $chave, $json ) ) {
			$conferir( false, "{$o_que}: falta {$chave}" );
			continue;
		}
		$aninhadas = array_filter( $omitidas, static fn( $o ) => str_starts_with( $o, "{$chave}." ) );
		if ( $aninhadas ) {
			continue; // Estrutura com credencial dentro: conferida pela busca dos valores secretos.
		}
		foreach ( $valores as $i => $bruto ) {
			$conferir( $equivale( count( $valores ) > 1 ? ( $json[ $chave ][ $i ] ?? null ) : $json[ $chave ], $bruto ), "{$o_que}: difere {$chave}" );
		}
		if ( count( $valores ) > 1 ) {
			$conferir( count( $json[ $chave ] ) === count( $valores ), "{$o_que}: repetições de {$chave}" );
		}
	}
	$conferir( ! array_diff_key( $json, $grupos ), "{$o_que}: campo que não existe no banco" );
	return count( $linhas );
};

$colunas = static function ( string $tabela, string $chave, int $id, array $json, string $o_que, array $fora = array() ) use ( $wpdb, $conferir ): void {
	foreach ( $wpdb->get_row( "SELECT * FROM {$tabela} WHERE {$chave} = {$id}", ARRAY_A ) ?? array( 'linha' => 'ausente' ) as $c => $v ) {
		if ( ! in_array( $c, $fora, true ) ) {
			$conferir( array_key_exists( $c, $json ) && (string) $json[ $c ] === (string) $v, "{$o_que}: coluna {$c}" );
		}
	}
};

$bloco = static function ( object $r, int $id, string $o_que ) use ( $wpdb, $conferir, $metas, $colunas ): int {
	$colunas( $wpdb->posts, 'ID', $id, (array) $r->registro, $o_que );
	$linhas = $metas( $wpdb->postmeta, 'post_id', 'meta_id', $id, (array) $r->campos + (array) $r->campos_internos, $o_que );
	$conferir( ! array_intersect_key( (array) $r->campos, (array) $r->campos_internos ), "{$o_que}: campo repetido nos dois grupos" );

	$termos = array();
	foreach ( (array) $r->registro->taxonomias as $tax => $lista ) {
		foreach ( $lista as $t ) {
			$termos[] = "{$tax}|{$t->id}|{$t->nome}|{$t->slug}";
		}
	}
	$banco = $wpdb->get_col( "SELECT CONCAT_WS('|', tt.taxonomy, t.term_id, t.name, t.slug) FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt USING (term_taxonomy_id) JOIN {$wpdb->terms} t USING (term_id) WHERE tr.object_id = {$id}" );
	sort( $termos );
	sort( $banco );
	$conferir( $termos === $banco, "{$o_que}: termos" );

	$no_json = array_map( static fn( $a ) => (int) $a->id, $r->arquivos );
	// Duas consultas: numa só, com OR, o MySQL varre todos os anexos do site a cada registro.
	$anexos = array_merge(
		$wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = {$id} AND post_type = 'attachment'" ),
		$wpdb->get_col( "SELECT p.ID FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = CAST( m.meta_value AS UNSIGNED ) AND p.post_type = 'attachment' WHERE m.post_id = {$id} AND m.meta_key IN ( '_thumbnail_id', 'additional_files', 'photos', 'authorization_image' ) AND m.meta_value REGEXP '^[0-9]+$'" )
	);
	foreach ( $anexos as $anexo ) {
		$conferir( in_array( (int) $anexo, $no_json, true ), "{$o_que}: anexo ausente" );
	}
	foreach ( $r->arquivos as $a ) {
		$metas( $wpdb->postmeta, 'post_id', 'meta_id', $a->id, (array) $a->metas, "{$o_que}: anexo" );
		$colunas( $wpdb->posts, 'ID', $a->id, (array) $a->registro + array( 'ID' => $a->id, 'post_title' => $a->titulo, 'post_excerpt' => $a->legenda, 'post_content' => $a->descricao, 'post_mime_type' => $a->tipo ), "{$o_que}: anexo" );
		$conferir( '' !== $a->url, "{$o_que}: anexo sem URL" );
	}
	foreach ( $r->revisoes as $v ) {
		$colunas( $wpdb->posts, 'ID', $v->ID, (array) $v, "{$o_que}: revisão" );
	}
	$filhos = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = {$id} AND post_type NOT IN ( 'attachment', '{$r->registro->post_type}' )" );
	$conferir( count( $r->revisoes ) === $filhos, "{$o_que}: quantidade de revisões" );

	$conferir( count( $r->comentarios ) === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_post_ID = {$id}" ), "{$o_que}: quantidade de comentários" );
	foreach ( $r->comentarios as $c ) {
		$colunas( $wpdb->comments, 'comment_ID', $c->comment_ID, (array) $c, "{$o_que}: comentário" );
		$metas( $wpdb->commentmeta, 'comment_id', 'meta_id', $c->comment_ID, (array) $c->metas, "{$o_que}: comentário" );
	}

	// Todo link do Firebase gravado precisa estar em links_externos.
	$urls = array_map( static fn( $l ) => $l->url, $r->links_externos );
	foreach ( $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = {$id} AND meta_value LIKE '%firebasestorage%' AND meta_key NOT LIKE '\\_%'" ) as $v ) {
		preg_match_all( '~https://firebasestorage[^"\s]+~', stripslashes( $v ), $m );
		$conferir( ! array_diff( $m[0], $urls ), "{$o_que}: link do Firebase fora de links_externos" );
	}
	return $linhas;
};

$casos = array();
foreach ( isset( $args[0] ) ? array( $args[0] ) : Exportador::origens() as $origem ) {
	$totais  = Exportador::totais( $origem );
	$casos[] = array( $origem, '', $totais['total'] );
	foreach ( $totais['edicoes'] as $e ) {
		$casos[] = array( $origem, $e['slug'], $e['total'] );
	}
	if ( $totais['sem_edicao'] > 0 ) {
		$casos[] = array( $origem, Exportador::SEM_EDICAO, $totais['sem_edicao'] );
	}
	echo "{$origem}: {$totais['total']} registros, {$totais['lixeira']['']} na lixeira\n";
}

$contas = array();
foreach ( $casos as list( $origem, $edicao, $total ) ) {
	$t0 = microtime( true );
	$r  = $rest( 'POST', 'exportacao', array( 'origem' => $origem, 'edicao' => $edicao, 'ciente' => true ) );
	$e  = $r->get_data();
	while ( 200 === $r->get_status() && ! $e['pronto'] ) {
		$r = $rest( 'POST', 'exportacao/lote' );
		$e = $r->get_data();
	}
	$tempo = microtime( true ) - $t0;
	if ( 200 !== $r->get_status() ) {
		$conferir( false, "geração {$origem} {$edicao}: " . ( $e['message'] ?? '?' ) );
		continue;
	}

	$estado  = get_option( Exportador::PREFIXO_ESTADO . $admin );
	$texto   = file_get_contents( $estado['arquivo'] );
	$j       = json_decode( $texto );
	$nome    = "{$origem}/" . ( '' === $edicao ? 'todas' : $edicao );
	$conferir( is_object( $j ), "{$nome}: JSON inválido" );
	$conferir( mb_check_encoding( $texto, 'UTF-8' ) && ! str_contains( $texto, "\u{FFFD}" ), "{$nome}: acentos" );
	$conferir( hash( 'sha256', $texto ) === $e['sha256'] && strlen( $texto ) === $e['bytes'], "{$nome}: tamanho ou SHA-256" );
	$conferir( $total === $j->total && $total === count( $j->registros ) && $total === $e['registros'], "{$nome}: total" );
	$conferir( $e['banco']['registros'] === $e['registros'] && $e['banco']['campos'] === $e['campos'], "{$nome}: conferência da tela" );
	$ids = array_map( static fn( $x ) => $x->registro->ID, $j->registros );
	$conferir( count( array_unique( $ids ) ) === $total, "{$nome}: registro repetido" );
	foreach ( array( 0, intdiv( $total, 2 ), $total - 1 ) as $n ) {
		$conferir( json_encode( json_decode( $rest( 'GET', 'exportacao/registro', array( 'n' => $n ) )->get_data()['json'] ) ) === json_encode( $j->registros[ $n ] ), "{$nome}: exemplo {$n}" );
	}

	$linhas = 0;
	$sem    = 0;
	$vinc   = 0;
	$inst   = 0;
	// As edições repetem os registros de "todas": lá a comparação já é completa.
	foreach ( '' === $edicao ? $j->registros : array() as $x ) {
		$id      = $x->registro->ID;
		$linhas += $bloco( $x, $id, $origem );

		if ( $x->instituicao ) {
			++$inst;
			if ( isset( $x->instituicao->registro ) ) {
				$bloco( $x->instituicao, $x->instituicao->registro->ID, 'instituicao' );
			}
		}
		$conta = $x->cadastrado_por->conta_wp ?? null;
		$conta ? ++$vinc : ++$sem;
		if ( $conta && ! isset( $contas[ $conta->perfil->ID ] ) ) {
			$u            = $conta->perfil->ID;
			$contas[ $u ] = true;
			$colunas( $wpdb->users, 'ID', $u, (array) $conta->perfil, 'conta', array( 'user_pass', 'user_activation_key' ) );
			$conferir( ! isset( $conta->perfil->user_pass ) && ! isset( $conta->perfil->user_activation_key ), 'conta: senha no perfil' );
			$metas( $wpdb->usermeta, 'user_id', 'umeta_id', $u, (array) $conta->campos, 'conta', $conta->credenciais_omitidas );
			foreach ( $conta->credenciais_omitidas as $o ) {
				$omitidas[ $o ] = ( $omitidas[ $o ] ?? 0 ) + 1;
			}
		}
		if ( 'acao' === $origem ) {
			$conferir( ( null === $x->cadastrado_por ) === ( 0 === $x->registro->post_author ), 'acao: autor' );
			$conferir( ! $conta || $conta->perfil->ID === $x->registro->post_author, 'acao: conta do autor' );
		} else {
			$existe = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_email = %s AND user_email <> ''", $x->campos->email ?? '' ) );
			$conferir( $existe === (int) ( $conta->perfil->ID ?? 0 ), 'inscricoes: conta pelo e-mail' );
		}
	}

	// Nenhuma credencial real de nenhum usuário do site aparece no arquivo.
	if ( '' === $edicao ) {
		$segredos = $wpdb->get_col( "SELECT user_pass FROM {$wpdb->users} UNION SELECT user_activation_key FROM {$wpdb->users}" );
		foreach ( $wpdb->get_col( "SELECT meta_value FROM {$wpdb->usermeta} WHERE meta_key IN ( 'session_tokens', '_application_passwords', 'wp_googlesitekit_access_token', 'wp_googlesitekit_refresh_token', 'wp_elementor_connect_common_data' )" ) as $v ) {
			preg_match_all( '/[A-Za-z0-9_.\/$+=-]{24,}/', $v, $m );
			$segredos = array_merge( $segredos, $m[0] );
		}
		$achados = count( array_filter( array_unique( $segredos ), static fn( $s ) => strlen( $s ) >= 16 && ( str_contains( $texto, $s ) || str_contains( $texto, str_replace( '/', '\/', $s ) ) ) ) );
		$conferir( 0 === $achados, "{$nome}: credencial encontrada no arquivo ({$achados})" );
	}

	printf( "%-32s %4d registros %6.1f MB %5.1f s, pico %d MB, %d avisos%s\n", $nome, $total, strlen( $texto ) / 1048576, $tempo, memory_get_peak_usage() / 1048576, $e['num_avisos'], '' === $edicao ? "; {$linhas} campos comparados, {$vinc} com conta, {$sem} sem conta, {$inst} com instituição" : '' );
	foreach ( '' === $edicao ? $e['avisos'] : array() as $aviso ) {
		echo "    aviso: {$aviso}\n";
	}

	$rest( 'DELETE', 'exportacao' );
	$conferir( ! file_exists( $estado['arquivo'] ) && null === Exportador::situacao( $admin ), "{$nome}: arquivo não foi apagado" );
	unset( $texto, $j );
}

// Valores que o banco local não tem: conversão direta, sem gravar nada.
$converter = new ReflectionMethod( Exportador::class, 'converter' );
foreach ( array(
	'UTF-8 inválido'          => "caf\xe9",
	'serialização corrompida' => 'a:1:{s:5:"abc";i:1;}',
	'serializado com latin1'  => serialize( array( "caf\xe9" ) ),
	'número infinito'         => serialize( array( INF ) ),
) as $o_que => $bruto ) {
	$v = $converter->invoke( null, $bruto, 'teste' );
	$conferir( is_array( $v ) && 'base64' === ( $v['__codificacao'] ?? '' ) && base64_decode( $v['valor'] ) === $bruto, "conversão: {$o_que}" );
}
foreach ( array( '{"a": 1}', '[1.0]', '{"a":1,"a":2}', '[12345678901234567890]', '{{unknown}}', '007' ) as $bruto ) {
	$conferir( $converter->invoke( null, $bruto, 'teste' ) === $bruto, 'conversão: texto que não pode ser reescrito' );
}
$conferir( '{"a":{},"b":[]}' === json_encode( $converter->invoke( null, '{"a":{},"b":[]}', 'teste' ) ), 'conversão: {} e []' );
$conferir( false === $converter->invoke( null, 'b:0;', 'teste' ), 'conversão: falso serializado' );

false === $registro ? delete_option( Exportador::OPCAO_REGISTRO ) : update_option( Exportador::OPCAO_REGISTRO, $registro, false );
wp_unschedule_hook( Exportador::EVENTO_LIMPEZA );
$conferir( $somas() === $antes, 'conteúdo do banco mudou: ' . implode( ', ', array_keys( array_diff_assoc( $somas(), $antes ) ) ) );

echo count( $contas ) . " contas conferidas. Credenciais omitidas (nome: contas):\n";
foreach ( $omitidas ?? array() as $o => $n ) {
	echo "    {$o}: {$n}\n";
}
echo "\n{$ok} comparações iguais, " . array_sum( $falhas ) . " diferenças\n";
foreach ( $falhas as $o_que => $n ) {
	echo "  DIFERENÇA {$o_que} ({$n}x)\n";
}
exit( $falhas ? 1 : 0 );
