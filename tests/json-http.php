<?php
/**
 * Permissões, falhas, retomada e download da tela "Criar JSON", por HTTP.
 *
 *   wp eval-file tests/json-http.php
 *
 * Cria dois usuários de teste (administrador e assinante) e os apaga no fim.
 * Não toca em nenhum conteúdo do site.
 */

use CemadenInscricoes\Exportador;
use CemadenInscricoes\Rest_Exportacao;

require_once ABSPATH . 'wp-admin/includes/user.php';

$falhas = 0;
$ver    = static function ( bool $certo, string $o_que ) use ( &$falhas ): void {
	echo ( $certo ? '  ok     ' : '  FALHOU ' ) . $o_que . "\n";
	$falhas += $certo ? 0 : 1;
};

$registro = get_option( Exportador::OPCAO_REGISTRO );
$criar    = static function ( string $papel ): array {
	$id = wp_insert_user(
		array(
			'user_login' => 'teste-json-' . strtolower( wp_generate_password( 10, false ) ),
			'user_pass'  => wp_generate_password( 32 ),
			'role'       => $papel,
		)
	);
	$fim   = time() + HOUR_IN_SECONDS;
	$token = WP_Session_Tokens::get_instance( $id )->create( $fim );
	$log   = wp_generate_auth_cookie( $id, $fim, 'logged_in', $token );
	// O nonce depende da sessão: calcula como se fosse esse usuário.
	$_COOKIE[ LOGGED_IN_COOKIE ] = $log;
	wp_set_current_user( $id );
	$dados = array(
		'id'     => $id,
		'cookie' => LOGGED_IN_COOKIE . '=' . rawurlencode( $log ) . '; ' . AUTH_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $id, $fim, 'auth', $token ) ),
		'nonce'  => wp_create_nonce( 'wp_rest' ),
		'baixar' => wp_create_nonce( Rest_Exportacao::ACAO_BAIXAR ),
	);
	unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	wp_set_current_user( 0 );
	return $dados;
};

$preparar = static function ( string $metodo, string $url, ?array $quem, ?array $corpo = null, bool $com_nonce = true ) {
	$c = curl_init( $url );
	$h = array( 'Content-Type: application/json' );
	if ( $quem ) {
		$h[] = 'Cookie: ' . $quem['cookie'];
		if ( $com_nonce ) {
			$h[] = 'X-WP-Nonce: ' . $quem['nonce'];
		}
	}
	if ( 'DELETE' === $metodo ) {
		$metodo = 'POST';
		$h[]    = 'X-HTTP-Method-Override: DELETE';
	}
	curl_setopt_array( $c, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60 ) );
	if ( 'POST' === $metodo ) {
		curl_setopt( $c, CURLOPT_POSTFIELDS, $corpo ? wp_json_encode( $corpo ) : '' );
	}
	return $c;
};
$ler = static function ( $c, string $bruto ): array {
	$n     = curl_getinfo( $c, CURLINFO_HEADER_SIZE );
	$corpo = substr( $bruto, $n );
	return array( 'http' => curl_getinfo( $c, CURLINFO_RESPONSE_CODE ), 'cabecalhos' => substr( $bruto, 0, $n ), 'corpo' => $corpo, 'j' => json_decode( $corpo, true ) );
};
$http = static function ( ...$a ) use ( $preparar, $ler ): array {
	$c = $preparar( ...$a );
	return $ler( $c, (string) curl_exec( $c ) );
};
$rota   = static fn( string $r = '' ): string => rest_url( 'cedu-inscricoes/v1/exportacao' . $r );
$estado = static function ( int $id ) {
	wp_cache_flush();
	return get_option( Exportador::PREFIXO_ESTADO . $id );
};
$ids_do_arquivo = static fn( string $texto ): array => array_map( static fn( $x ) => $x['registro']['ID'], json_decode( $texto, true )['registros'] ?? array() );

$adm = $criar( 'administrator' );
$ass = $criar( 'subscriber' );
try {
	$pedido = array( 'origem' => 'acao', 'edicao' => '2024', 'ciente' => true );

	echo "Permissões\n";
	foreach ( array( 'sem login' => null, 'assinante' => $ass ) as $nome => $quem ) {
		$codigos = array();
		foreach ( array( array( 'POST', $rota(), $quem, $pedido ), array( 'GET', $rota(), $quem ), array( 'POST', $rota( '/lote' ), $quem ), array( 'GET', add_query_arg( 'n', 0, $rota( '/registro' ) ), $quem ), array( 'DELETE', $rota(), $quem ) ) as $a ) {
			$codigos[] = $http( ...$a )['http'];
		}
		$ver( ! array_diff( $codigos, array( 401, 403 ) ), "{$nome}: gerar, situação, lote, exemplo e apagar recusados (" . implode( ' ', $codigos ) . ')' );
	}
	$ver( in_array( $http( 'POST', $rota(), $adm, $pedido, false )['http'], array( 401, 403 ), true ), 'administrador sem nonce: recusado' );
	$ver( 400 === $http( 'POST', $rota(), $adm, array( 'ciente' => false ) + $pedido )['http'], 'sem a confirmação de ciência: recusado no servidor' );
	$ver( 400 === $http( 'POST', $rota(), $adm, array( 'origem' => 'acao' ) )['http'], 'confirmação ausente: recusado no servidor' );
	$ver( 400 === $http( 'POST', $rota(), $adm, array( 'origem' => 'post' ) + $pedido )['http'], 'origem desconhecida: recusada' );
	$ver( 400 === $http( 'POST', $rota(), $adm, array( 'edicao' => "2024' OR 1=1 -- " ) + $pedido )['http'], 'edição inexistente: nenhum registro' );

	echo "Falhas e retomada (acao/2024, 101 registros, 3 lotes)\n";
	$ini = $http( 'POST', $rota(), $adm, $pedido );
	$e   = $estado( $adm['id'] );
	$ver( 200 === $ini['http'] && 0 === $ini['j']['feitos'] && ! str_contains( $ini['corpo'], $e['id'] ), 'geração iniciada; a resposta não revela o nome do arquivo' );
	$real = wp_normalize_path( realpath( $e['arquivo'] ) );
	$ver( ! str_starts_with( $real, wp_normalize_path( ABSPATH ) ) && ! str_starts_with( $real, wp_normalize_path( dirname( ABSPATH ) ) ), 'arquivo fora da pasta pública' );
	$ver( 404 === $http( 'GET', add_query_arg( 'n', 0, $rota( '/registro' ) ), $adm )['http'], 'exemplo indisponível antes do fim' );
	$url_baixar = static fn( array $q ): string => add_query_arg( array( 'action' => Rest_Exportacao::ACAO_BAIXAR, '_wpnonce' => $q['baixar'] ), admin_url( 'admin-post.php' ) );
	$ver( 404 === $http( 'GET', $url_baixar( $adm ), $adm )['http'], 'download indisponível antes do fim' );

	$um = $http( 'POST', $rota( '/lote' ), $adm );
	$ver( 50 === $um['j']['feitos'], 'primeiro lote: 50 registros' );
	file_put_contents( $e['arquivo'], '{"registro":{"ID":999', FILE_APPEND );
	$ver( 50 === $http( 'GET', $rota(), $adm )['j']['estado']['feitos'], 'página reaberta: a geração continua de onde parou' );

	$f = fopen( $e['arquivo'], 'r+b' );
	flock( $f, LOCK_EX );
	$ver( 409 === $http( 'POST', $rota( '/lote' ), $adm )['http'], 'lote em curso: outro pedido espera (409)' );
	flock( $f, LOCK_UN );
	fclose( $f );

	// Dois pedidos ao mesmo tempo, como um clique repetido ou uma resposta perdida.
	$m  = curl_multi_init();
	$cs = array( $preparar( 'POST', $rota( '/lote' ), $adm ), $preparar( 'POST', $rota( '/lote' ), $adm ) );
	foreach ( $cs as $c ) {
		curl_multi_add_handle( $m, $c );
	}
	do {
		curl_multi_exec( $m, $ativos );
		curl_multi_select( $m );
	} while ( $ativos );
	$rs = array_map( static fn( $c ) => $ler( $c, (string) curl_multi_getcontent( $c ) ), $cs );
	$ver( in_array( 200, array_column( $rs, 'http' ), true ), 'dois lotes simultâneos: ' . implode( ' e ', array_column( $rs, 'http' ) ) );

	for ( $i = 0; $i < 5 && ! ( $fim = $http( 'POST', $rota( '/lote' ), $adm ) )['j']['pronto']; $i++ );
	$texto = file_get_contents( $e['arquivo'] );
	$ids   = $ids_do_arquivo( $texto );
	$ver( 101 === count( $ids ) && $ids === $e['ids'], 'sobra de lote interrompido, bloqueio e concorrência: 101 registros, na ordem, sem repetir' );
	$ver( hash( 'sha256', $texto ) === $fim['j']['sha256'], 'SHA-256 confere' );
	$depois = $http( 'POST', $rota( '/lote' ), $adm );
	$ver( 200 === $depois['http'] && file_get_contents( $e['arquivo'] ) === $texto, 'lote pedido depois do fim não altera o arquivo' );

	echo "Exemplo e download\n";
	$ex = $http( 'GET', add_query_arg( 'n', 100, $rota( '/registro' ) ), $adm );
	$ver( ( json_decode( $ex['j']['json'], true )['registro']['ID'] ?? 0 ) === end( $ids ), 'exemplo: último registro' );
	$ver( str_contains( strtolower( $ex['cabecalhos'] ), 'no-store' ), 'exemplo: sem cache' );
	$ver( 404 === $http( 'GET', add_query_arg( 'n', 101, $rota( '/registro' ) ), $adm )['http'], 'exemplo além do fim: 404' );
	$sem = $http( 'GET', $url_baixar( $adm ), null );
	$ver( 200 !== $sem['http'] || '' === $sem['corpo'], "download sem login: recusado ({$sem['http']})" );
	$ver( 403 === $http( 'GET', $url_baixar( $ass ), $ass )['http'], 'download por assinante: 403' );
	$ver( 403 === $http( 'GET', $url_baixar( array( 'baixar' => 'x' ) ), $adm )['http'], 'download sem nonce válido: 403' );
	$ver( is_file( $e['arquivo'] ), 'tentativas recusadas não apagam o arquivo' );
	$dl = $http( 'GET', $url_baixar( $adm ), $adm );
	$ver( 200 === $dl['http'] && $dl['corpo'] === $texto, 'download: idêntico ao arquivo gerado' );
	$ver( str_contains( $dl['cabecalhos'], 'attachment' ) && str_contains( strtolower( $dl['cabecalhos'] ), 'no-store' ), 'download: anexo, sem cache' );
	clearstatcache();
	$ver( ! is_file( $e['arquivo'] ) && false === $estado( $adm['id'] ), 'arquivo e estado apagados do servidor após o download' );
	$ver( array( 'estado' => null ) === $http( 'GET', $rota(), $adm )['j'], 'situação após o download: a tela fica sabendo que o arquivo saiu' );
	$ver( 404 === $http( 'GET', $url_baixar( $adm ), $adm )['http'], 'segundo download: 404' );

	echo "Descarte durante um lote\n";
	$http( 'POST', $rota(), $adm, $pedido );
	$velho = $estado( $adm['id'] );
	$f     = fopen( $velho['arquivo'], 'r+b' );
	flock( $f, LOCK_EX ); // Faz o papel de um lote lento.
	$m = curl_multi_init();
	$c = $preparar( 'DELETE', $rota(), $adm );
	curl_multi_add_handle( $m, $c );
	for ( $fim = microtime( true ) + 3; microtime( true ) < $fim; ) {
		curl_multi_exec( $m, $ativos );
		curl_multi_select( $m, 0.1 );
	}
	$ver( 1 === $ativos && is_array( $estado( $adm['id'] ) ), 'descartar espera o lote em curso' );
	flock( $f, LOCK_UN );
	fclose( $f );
	do {
		curl_multi_exec( $m, $ativos );
		curl_multi_select( $m, 0.1 );
	} while ( $ativos );
	clearstatcache();
	$ver( false === $estado( $adm['id'] ) && ! is_file( $velho['arquivo'] ), 'depois dele, apaga arquivo e estado' );

	// Lote e nova geração ao mesmo tempo: a nova não pode herdar nada da antiga.
	$http( 'POST', $rota(), $adm, $pedido );
	$cs = array( $preparar( 'POST', $rota( '/lote' ), $adm ), $preparar( 'POST', $rota(), $adm, array( 'edicao' => '2023' ) + $pedido ) );
	array_map( static fn( $c ) => curl_multi_add_handle( $m, $c ), $cs );
	do {
		curl_multi_exec( $m, $ativos );
		curl_multi_select( $m, 0.1 );
	} while ( $ativos );
	for ( $i = 0; $i < 5 && ! ( $fim = $http( 'POST', $rota( '/lote' ), $adm ) )['j']['pronto']; $i++ );
	$e = $estado( $adm['id'] );
	$ver( '2023' === $e['edicao'] && $ids_do_arquivo( file_get_contents( $e['arquivo'] ) ) === $e['ids'], 'nova geração durante um lote da antiga: arquivo íntegro' );

	echo "Descarte e prazo\n";
	$http( 'POST', $rota(), $adm, $pedido );
	$http( 'POST', $rota( '/lote' ), $adm );
	$e = $estado( $adm['id'] );
	$ver( true === $http( 'DELETE', $rota(), $adm )['j']['apagado'], 'descartar no meio' );
	clearstatcache();
	$ver( ! is_file( $e['arquivo'] ), 'arquivo parcial apagado' );

	$http( 'POST', $rota(), $adm, $pedido );
	$e               = $estado( $adm['id'] );
	$ver( (bool) wp_next_scheduled( Exportador::EVENTO_LIMPEZA ), 'limpeza agendada' );
	Exportador::limpar_vencidos();
	$ver( is_file( $e['arquivo'] ), 'limpeza mantém o arquivo recente' );
	$e['atualizado'] = time() - Exportador::VALIDADE - 1;
	update_option( Exportador::PREFIXO_ESTADO . $adm['id'], $e, false );
	$orfao = dirname( $e['arquivo'] ) . '/teste-orfao.json';
	touch( $orfao, time() - Exportador::VALIDADE - 1 );
	Exportador::limpar_vencidos();
	clearstatcache();
	$ver( ! is_file( $e['arquivo'] ) && ! is_file( $orfao ) && false === $estado( $adm['id'] ), 'após 24 horas: arquivo, sobra e estado apagados' );

	$linhas = array_slice( Exportador::geracoes(), -6 );
	$ver( 6 === count( $linhas ) && isset( $linhas[ array_key_first( $linhas ) ]['confirmado_em'], $linhas[ array_key_first( $linhas ) ]['baixada_em'] ), 'registro: confirmação e download com data e hora' );
	$ver( strlen( serialize( $linhas ) ) < 3000, 'registro: sem os dados exportados' );
} finally {
	Exportador::apagar( $adm['id'] );
	wp_delete_user( $adm['id'] );
	wp_delete_user( $ass['id'] );
	false === $registro ? delete_option( Exportador::OPCAO_REGISTRO ) : update_option( Exportador::OPCAO_REGISTRO, $registro, false );
	wp_unschedule_hook( Exportador::EVENTO_LIMPEZA );
}
echo $falhas ? "\n{$falhas} FALHA(S)\n" : "\nTudo certo.\n";
exit( $falhas ? 1 : 0 );
