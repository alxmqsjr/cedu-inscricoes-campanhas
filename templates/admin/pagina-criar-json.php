<?php
/**
 * Tela "Criar JSON".
 *
 * @package CemadenInscricoes
 *
 * @var array<string, array<string, mixed>> $cedu_inscricoes_origens Cartões, com os totais de cada origem.
 */

namespace CemadenInscricoes;

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap icamp icamp-json">
	<h1><?php esc_html_e( 'Criar JSON', 'cedu-inscricoes-campanhas' ); ?></h1>
	<p class="icamp-json-intro"><?php esc_html_e( 'Gera um arquivo JSON completo das campanhas, para levar os dados a outros sistemas. O arquivo tem todos os campos de cada campanha, quem a cadastrou, a instituição, os links das imagens e os comentários. Nada é alterado no site.', 'cedu-inscricoes-campanhas' ); ?></p>

	<noscript>
		<div class="notice notice-error inline"><p><?php esc_html_e( 'A criação do JSON depende de JavaScript.', 'cedu-inscricoes-campanhas' ); ?></p></div>
	</noscript>

	<form id="icamp-json-escolha" autocomplete="off" hidden>
		<h2 id="icamp-json-t1" tabindex="-1"><?php esc_html_e( '1. Escolha as campanhas', 'cedu-inscricoes-campanhas' ); ?></h2>
		<div class="icamp-cartoes" role="radiogroup" aria-labelledby="icamp-json-t1">
			<?php foreach ( $cedu_inscricoes_origens as $cedu_inscricoes_origem => $cedu_inscricoes_c ) : ?>
				<?php $cedu_inscricoes_id = 'icamp-json-' . $cedu_inscricoes_origem; ?>
				<div class="icamp-cartao">
					<label class="icamp-cartao-titulo" for="<?php echo esc_attr( $cedu_inscricoes_id ); ?>">
						<input type="radio" name="origem" id="<?php echo esc_attr( $cedu_inscricoes_id ); ?>" value="<?php echo esc_attr( $cedu_inscricoes_origem ); ?>" aria-describedby="<?php echo esc_attr( $cedu_inscricoes_id ); ?>-texto">
						<?php echo esc_html( $cedu_inscricoes_c['titulo'] ); ?>
					</label>
					<div id="<?php echo esc_attr( $cedu_inscricoes_id ); ?>-texto">
						<p class="icamp-cartao-total">
							<strong><?php echo esc_html( number_format_i18n( $cedu_inscricoes_c['total'] ) ); ?></strong>
							<?php echo esc_html( _n( 'registro', 'registros', $cedu_inscricoes_c['total'], 'cedu-inscricoes-campanhas' ) ); ?>
						</p>
						<p><?php echo esc_html( $cedu_inscricoes_c['texto'] ); ?></p>
					</div>
					<label for="<?php echo esc_attr( $cedu_inscricoes_id ); ?>-edicao"><?php esc_html_e( 'Edição', 'cedu-inscricoes-campanhas' ); ?></label>
					<select id="<?php echo esc_attr( $cedu_inscricoes_id ); ?>-edicao" data-origem="<?php echo esc_attr( $cedu_inscricoes_origem ); ?>">
						<option value="" data-total="<?php echo (int) $cedu_inscricoes_c['total']; ?>" data-lixeira="<?php echo (int) $cedu_inscricoes_c['lixeira']['']; ?>">
							<?php
							/* translators: %s: quantidade. */
							echo esc_html( sprintf( __( 'Todas (%s)', 'cedu-inscricoes-campanhas' ), number_format_i18n( $cedu_inscricoes_c['total'] ) ) );
							?>
						</option>
						<?php foreach ( $cedu_inscricoes_c['edicoes'] as $cedu_inscricoes_e ) : ?>
							<option value="<?php echo esc_attr( $cedu_inscricoes_e['slug'] ); ?>" data-total="<?php echo (int) $cedu_inscricoes_e['total']; ?>" data-lixeira="<?php echo (int) $cedu_inscricoes_c['lixeira'][ $cedu_inscricoes_e['slug'] ]; ?>">
								<?php echo esc_html( $cedu_inscricoes_e['rotulo'] . ' (' . number_format_i18n( $cedu_inscricoes_e['total'] ) . ')' ); ?>
							</option>
						<?php endforeach; ?>
						<?php if ( $cedu_inscricoes_c['sem_edicao'] + $cedu_inscricoes_c['lixeira'][ Exportador::SEM_EDICAO ] > 0 ) : ?>
							<option value="<?php echo esc_attr( Exportador::SEM_EDICAO ); ?>" data-total="<?php echo (int) $cedu_inscricoes_c['sem_edicao']; ?>" data-lixeira="<?php echo (int) $cedu_inscricoes_c['lixeira'][ Exportador::SEM_EDICAO ]; ?>">
								<?php
								/* translators: %s: quantidade. */
								echo esc_html( sprintf( __( 'Sem edição (%s)', 'cedu-inscricoes-campanhas' ), number_format_i18n( $cedu_inscricoes_c['sem_edicao'] ) ) );
								?>
							</option>
						<?php endif; ?>
					</select>
				</div>
			<?php endforeach; ?>
		</div>

		<div id="icamp-json-resumo" hidden>
			<h2><?php esc_html_e( '2. Confira e confirme', 'cedu-inscricoes-campanhas' ); ?></h2>
			<p class="icamp-json-quantidade" aria-live="polite"></p>
			<p class="icamp-json-lixeira" hidden>
				<label><input type="checkbox" id="icamp-json-lixeira"> <span></span></label>
			</p>

			<div class="icamp-lgpd">
				<h3><span class="dashicons dashicons-warning" aria-hidden="true"></span> <?php esc_html_e( 'Atenção: este arquivo contém dados pessoais e sensíveis', 'cedu-inscricoes-campanhas' ); ?></h3>
				<?php foreach ( $cedu_inscricoes_origens as $cedu_inscricoes_origem => $cedu_inscricoes_c ) : ?>
					<p data-alerta="<?php echo esc_attr( $cedu_inscricoes_origem ); ?>" hidden><?php echo esc_html( $cedu_inscricoes_c['alerta'] ); ?></p>
				<?php endforeach; ?>
				<ul>
					<li><?php esc_html_e( 'Use o arquivo somente para a finalidade autorizada pela instituição.', 'cedu-inscricoes-campanhas' ); ?></li>
					<li><?php esc_html_e( 'Guarde-o em local seguro, com acesso restrito, e apague as cópias que não forem mais necessárias.', 'cedu-inscricoes-campanhas' ); ?></li>
					<li><?php esc_html_e( 'Não o envie por e-mail ou aplicativos de mensagem, nem o publique.', 'cedu-inscricoes-campanhas' ); ?></li>
					<li><?php esc_html_e( 'Em caso de perda ou acesso indevido, avise imediatamente o encarregado de dados da instituição.', 'cedu-inscricoes-campanhas' ); ?></li>
				</ul>
				<p><label><input type="checkbox" id="icamp-json-ciente"> <strong><?php esc_html_e( 'Estou ciente e me responsabilizo pelo uso adequado destes dados.', 'cedu-inscricoes-campanhas' ); ?></strong></label></p>
			</div>

			<p><button type="submit" class="button button-primary button-hero" id="icamp-json-criar" disabled><?php esc_html_e( 'Criar JSON', 'cedu-inscricoes-campanhas' ); ?></button></p>
		</div>
		<p class="icamp-json-erro" role="alert"></p>
	</form>

	<section id="icamp-json-andamento" class="icamp-progresso icamp-geracao" aria-labelledby="icamp-json-t3" hidden>
		<h2 id="icamp-json-t3" tabindex="-1"><?php esc_html_e( '3. Andamento', 'cedu-inscricoes-campanhas' ); ?></h2>
		<p class="icamp-json-origem"></p>
		<div class="icamp-barra" role="progressbar" aria-labelledby="icamp-json-t3" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><div class="icamp-barra-preenchida"></div></div>
		<p class="icamp-status" role="status" aria-live="polite"></p>
		<p>
			<button type="button" class="button" data-acao="cancelar"><?php esc_html_e( 'Cancelar', 'cedu-inscricoes-campanhas' ); ?></button>
			<button type="button" class="button button-primary" data-acao="continuar" hidden></button>
			<button type="button" class="button icamp-perigo" data-acao="apagar" hidden><?php esc_html_e( 'Descartar e apagar do servidor', 'cedu-inscricoes-campanhas' ); ?></button>
		</p>
	</section>

	<section id="icamp-json-resultado" aria-labelledby="icamp-json-t4" hidden>
		<h2 id="icamp-json-t4" tabindex="-1"><?php esc_html_e( '4. Resultado', 'cedu-inscricoes-campanhas' ); ?></h2>
		<p class="icamp-json-veredito" role="status"></p>
		<table class="widefat striped icamp-json-conferencia">
			<tbody></tbody>
		</table>
		<details class="icamp-json-avisos" hidden>
			<summary></summary>
			<ul class="icamp-log"></ul>
		</details>

		<form id="icamp-json-baixar" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( Rest_Exportacao::ACAO_BAIXAR ); ?>">
			<?php wp_nonce_field( Rest_Exportacao::ACAO_BAIXAR ); ?>
			<p class="icamp-json-botoes">
				<button type="submit" class="button button-primary button-hero"><?php esc_html_e( 'Baixar JSON', 'cedu-inscricoes-campanhas' ); ?></button>
				<span class="icamp-json-curto"><span class="dashicons dashicons-warning" aria-hidden="true"></span> <?php esc_html_e( 'Contém dados pessoais e sensíveis. Use conforme a LGPD.', 'cedu-inscricoes-campanhas' ); ?></span>
			</p>
			<p>
				<button type="button" class="button icamp-perigo" data-acao="apagar"><?php esc_html_e( 'Apagar do servidor', 'cedu-inscricoes-campanhas' ); ?></button>
				<span class="description icamp-json-prazo"></span>
			</p>
		</form>

		<div class="icamp-json-exemplo">
			<h3 id="icamp-json-t5"><?php esc_html_e( 'Exemplo do JSON', 'cedu-inscricoes-campanhas' ); ?></h3>
			<p class="icamp-json-navegar">
				<button type="button" class="button" data-acao="anterior"><?php esc_html_e( 'Anterior', 'cedu-inscricoes-campanhas' ); ?></button>
				<label for="icamp-json-n"><?php esc_html_e( 'Registro', 'cedu-inscricoes-campanhas' ); ?></label>
				<input type="number" id="icamp-json-n" class="small-text" min="1" value="1">
				<span class="icamp-json-de"></span>
				<button type="button" class="button" data-acao="proximo"><?php esc_html_e( 'Próximo', 'cedu-inscricoes-campanhas' ); ?></button>
				<button type="button" class="button" data-acao="copiar"><?php esc_html_e( 'Copiar', 'cedu-inscricoes-campanhas' ); ?></button>
				<span class="icamp-json-copiado" role="status" aria-live="polite"></span>
			</p>
			<pre class="icamp-json-codigo" tabindex="0" role="region" aria-labelledby="icamp-json-t5"></pre>
		</div>

		<p><button type="button" class="button" data-acao="novo"><?php esc_html_e( 'Criar outro JSON', 'cedu-inscricoes-campanhas' ); ?></button></p>
	</section>

	<?php if ( Exportador::geracoes() ) : ?>
		<details class="icamp-json-historico">
			<summary><?php esc_html_e( 'Gerações anteriores', 'cedu-inscricoes-campanhas' ); ?></summary>
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Ciência confirmada em', 'cedu-inscricoes-campanhas' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Administrador', 'cedu-inscricoes-campanhas' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Campanhas', 'cedu-inscricoes-campanhas' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Edição', 'cedu-inscricoes-campanhas' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Registros', 'cedu-inscricoes-campanhas' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Situação', 'cedu-inscricoes-campanhas' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( array_slice( array_reverse( Exportador::geracoes() ), 0, 20 ) as $cedu_inscricoes_g ) : ?>
						<tr>
							<td><?php echo esc_html( wp_date( 'd/m/Y H:i:s', $cedu_inscricoes_g['confirmado_em'] ?? 0 ) ); ?></td>
							<td><?php echo esc_html( $cedu_inscricoes_g['login'] ?? '' ); ?></td>
							<td><?php echo esc_html( $cedu_inscricoes_origens[ $cedu_inscricoes_g['origem'] ?? '' ]['titulo'] ?? '' ); ?></td>
							<td><?php echo esc_html( $cedu_inscricoes_g['edicao'] ?? '' ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $cedu_inscricoes_g['registros'] ?? 0 ) ); ?></td>
							<td>
								<?php
								if ( isset( $cedu_inscricoes_g['baixada_em'] ) ) {
									/* translators: %s: data e hora. */
									echo esc_html( sprintf( __( 'Baixada em %s', 'cedu-inscricoes-campanhas' ), wp_date( 'd/m/Y H:i:s', $cedu_inscricoes_g['baixada_em'] ) ) );
								} elseif ( 'apagada' === ( $cedu_inscricoes_g['situacao'] ?? '' ) ) {
									esc_html_e( 'Apagada sem baixar', 'cedu-inscricoes-campanhas' );
								} elseif ( 'concluida' === ( $cedu_inscricoes_g['situacao'] ?? '' ) ) {
									esc_html_e( 'Concluída, não baixada', 'cedu-inscricoes-campanhas' );
								} elseif ( 'cancelada' === ( $cedu_inscricoes_g['situacao'] ?? '' ) ) {
									esc_html_e( 'Descartada antes do fim', 'cedu-inscricoes-campanhas' );
								} else {
									esc_html_e( 'Não concluída', 'cedu-inscricoes-campanhas' );
								}
								?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</details>
	<?php endif; ?>
</div>
