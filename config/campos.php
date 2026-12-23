<?php
/**
 * CAMPOS DO FORMULÁRIO: o único arquivo a editar quando o JSON mudar.
 *
 * Guia completo, com exemplos: docs/CAMPOS.md
 *
 * Regras rápidas
 * - A chave à esquerda é o nome do campo no JSON. Exceto onde indicado, a
 *   meta gravada no post tem o MESMO nome, e é esse nome que o tema lê
 *   (single-inscricoes.php, archive-inscricoes.php, Portal de Resultados).
 * - Campo novo: acrescente o nome na lista do tipo certo.
 * - Campo removido do formulário: pode deixar aqui (ele só deixa de chegar).
 *   Se apagar a linha, as inscrições antigas mantêm a meta, mas um reenvio
 *   delas não a limpa mais (só os campos listados aqui são limpos).
 * - Campo renomeado no formulário: NÃO renomeie aqui. Acrescente um apelido
 *   em 'apelidos' ('nomeNovo' => 'nomeAntigo'): a meta continua com o nome
 *   antigo e nem o tema nem as inscrições antigas precisam mudar.
 * - Campo que chegar e não estiver aqui é ignorado, e o nome dele aparece em
 *   Inscrições → Informações ("Campos recebidos e não configurados").
 * - Não use nomes que comecem com "_" (reservados ao WordPress).
 *
 * Edite no repositório do plugin, não direto no servidor: uma atualização
 * do plugin substitui este arquivo. Alternativa sem editar o plugin: o
 * filtro 'cedu_inscricoes_campos' (ver docs/CAMPOS.md).
 *
 * @package CemadenInscricoes
 */

defined( 'ABSPATH' ) || exit;

return array(

	/*
	 * Campos com papel especial na importação.
	 */
	'papeis'           => array(
		// Identificador único do envio. Reenvio com o mesmo valor atualiza a
		// inscrição em vez de criar outra. Gravado na meta indicada.
		'id'           => array(
			'campo' => 'id',
			'meta'  => 'firebase_id',
		),

		// Vira o título do post (não é gravado como meta).
		'titulo'       => 'tituloCampanha',

		// Imagem(ns) de destaque escolhida(s) no formulário: a primeira vira a
		// capa (imagem de destaque do post, usada na hero da página da
		// inscrição). Aceita lista de URLs ou de objetos com "url". Tem
		// prioridade sobre o campo de capa abaixo.
		'capa_destaque' => 'imagensDestaque',

		// URL da imagem de capa (baixada e definida como imagem de destaque),
		// usada quando não há imagem de destaque.
		'capa'         => 'imagemCapaUrl',

		// Quando 'campo' tiver o valor 'oculta', a capa é a imagem padrão
		// (Configurações) e as imagens do participante não viram capa.
		'protecao'     => array(
			'campo'  => 'termoImagemProtecaoOpcao',
			'oculta' => 'opcao3',
		),

		// Data do envio: objeto com o número de segundos (formato Firebase).
		'enviado_em'   => array(
			'campo'    => 'submittedAt',
			'subcampo' => 'seconds',
			'meta'     => 'submitted_at',
		),

		// Número do post no WordPress que o formulário guardou de um envio
		// anterior. Usado quando o identificador acima ainda não está gravado
		// (inscrições antigas): o post é atualizado e passa a ter o
		// identificador. Não é gravado como meta.
		'post_wp'      => 'wordpressPostId',

		// Ano da edição (2026, 2027…): vira o termo da taxonomia Edição com o
		// mesmo slug, criado se ainda não existir. Sem o campo, vale a edição
		// das Configurações. Não é gravado como meta.
		'edicao'       => 'edicao',

		// Premiação: o valor de 'subcampo' escolhe os termos da taxonomia
		// Status. Quando o campo vem no envio, os termos de premiação da
		// inscrição ficam exatamente como indicado (null = nenhum). Sem o
		// campo, o Status de premiação não é alterado. Termos que não existem
		// no site são ignorados.
		'premiacao'    => array(
			'campo'    => 'premiacao',
			'subcampo' => 'tipo',
			'termos'   => array(
				'destaque_nacional'   => array( 'premiada', 'destaque' ),
				'pratica_inspiradora' => array( 'premiada', 'inspiradora' ),
				'mencao_honrosa'      => array( 'honrosa' ),
			),
		),

		// Sorteio: true marca o termo indicado no Status, false o remove.
		// Sem o campo, o sorteio não é alterado. O ciclo é gravado pela lista
		// 'numero' abaixo.
		'sorteio'      => array(
			'campo' => 'sorteada',
			'termo' => 'sorteada',
		),

		// Data/hora do envio (ISO 8601). Um envio mais antigo que o último
		// já gravado é recusado, para não desfazer uma atualização.
		'atualizado_em' => 'atualizadoEm',

		// Campos usados nas telas do painel (colunas, busca e duplicadas).
		'nome'         => 'nomeCompleto',
		'email'        => 'email',
		'instituicao'  => 'nomeInstituicao',
		'municipio'    => 'municipio',
		'estado'       => 'estado',
		'pontuacao'    => 'pontuacao',
	),

	/*
	 * Texto (string). Gravado com sanitize_textarea_field().
	 */
	'texto'            => array(
		// Identificação pessoal.
		'nomeCompleto', 'nomeSocial', 'identidadeGenero', 'identidadeGeneroOutro', 'racaCor', 'cpf',
		'cargoFuncao', 'cargoFuncaoOutro', 'telefone', 'email', 'redeNosPerifricos', 'redeCemadenEducacao',
		// Proponente.
		'tipoProponente', 'tipoProponenteOutrasDetalhe', 'nomeInstituicao', 'obsIES', 'cnpjStatus',
		'cnpjNumero', 'inep', 'emailInstitucional',
		// Localização.
		'estado', 'municipio', 'cep', 'temCEP', 'bairro', 'comunidade', 'logradouro', 'numeroImovel',
		'pontoReferencia',
		// Campanha.
		'paraQue', 'comQuem', 'paraQuem', 'onde', 'como', 'quando', 'riscosOutro', 'grupoOrganizadorOutro',
		'parceriasOutro', 'alcanceSocialOutro', 'descricaoUso', 'acoesOutro', 'dadosOutro', 'materiaisOutro',
		'resultadosOutro',
		// Reflexão.
		'reflexaoFinal', 'reflexaoDeuCerto', 'reflexaoMelhorar', 'reflexaoContinuidade',
		// Imagem de capa e proteção (gravados também como meta).
		'imagemCapaUrl', 'termoImagemProtecaoOpcao',
		// Classificação e controle (formulário de 2026 em diante).
		'categoria', 'categoriaSlug', 'atualizadoEm',
		// Quantidades informadas em "Outro" e avaliação.
		'grupoOrganizadorOutroQuantidade', 'parceriasOutroQuantidade', 'materiaisOutroQuantidade',
		'acoesOutroQuantidade', 'elegibilidadeStatus', 'auditoriaStatus', 'mencaoHonrosaJustificativa',
	),

	/*
	 * Número inteiro.
	 */
	'numero'           => array(
		'pontuacao', 'sorteioCiclo',
	),

	/*
	 * Lista simples (array). Gravada como JSON; ignorada se não vier como array.
	 */
	'lista'            => array(
		'eixosTematicos', 'riscosDesastres', 'diversidadeInclusao', 'dadosUtilizados', 'resultados',
		'linksMateriais', 'linksAcoes', 'tipoProponenteSegmento',
	),

	/*
	 * Objeto ou lista de objetos. Gravado como JSON (textos internos sanitizados).
	 */
	'objeto'           => array(
		'grupoOrganizador', 'parcerias', 'alcanceSocial', 'materiais', 'acoes', 'pontuacaoDetalhada',
		// Imagem de destaque (também define a capa: ver 'capa_destaque').
		'imagensDestaque',
		// Avaliação.
		'pontuacaoAuditoria',
		// Registro do consentimento de uso de imagem e voz.
		'termoAutorizacaoImagemVoz', 'aceiteTermoUsoImagemVozProtecaoDados',
		// Verdadeiro/falso (gravado como JSON: true ou false).
		'semNumero',
	),

	/*
	 * Evidências: lista de { "url": "…", "caption": "…" }. Só URL e legenda
	 * são gravadas; as imagens NÃO são baixadas.
	 */
	'evidencia'        => array(
		'evidenciasAcoes', 'evidenciasGrupoOrganizador', 'evidenciasParcerias', 'evidenciasAlcanceSocial',
		'evidenciasDiversidade', 'evidenciasMateriais', 'evidenciasDados',
	),

	/*
	 * Imagens públicas: campos {prefixo}1{sufixo} … {prefixo}N{sufixo}, cada um
	 * { "url": "…", "caption": "…", "source": "evidenciasAcoes", "sourceIndex": 0 }.
	 * São baixadas para a Biblioteca de Mídia.
	 */
	'imagens_publicas' => array(
		'prefixo'    => 'imagem_',
		'sufixo'     => '_publica',
		'quantidade' => 5,
	),

	/*
	 * Apelidos: 'nome novo no JSON' => 'nome configurado acima'.
	 * Exemplo: o formulário passou a mandar "titulo" em vez de "tituloCampanha":
	 *     'titulo' => 'tituloCampanha',
	 */
	'apelidos'         => array(),

	/*
	 * Campos que o formulário envia e que, de propósito, NÃO são gravados
	 * (controle interno do formulário, dados da conta de quem preencheu, ou
	 * informação que já chega em outro campo). Ficam fora da lista de
	 * "campos recebidos e não configurados".
	 */
	'ignorar'          => array(
		// Sincronização com o WordPress (controle do formulário).
		'wordpressSyncedAt', 'wordpressSyncStatus', 'wordpressLastSyncAttemptAt', 'wordpressSyncError',
		// Fluxo de envio e auditoria (controle do formulário).
		'submissionStatus', 'returnedToDraftAt', 'returnedToDraftBy', 'returnReason',
		'elegibilidadeUpdatedAt', 'elegibilidadeUpdatedBy', 'auditoriaAtual', 'auditoriaUpdatedAt',
		'auditoriaUpdatedBy',
		// Menção honrosa: já chega em "premiacao".
		'mencaoHonrosa', 'mencaoHonrosaPor',
		// Conta de quem preencheu (dado pessoal; nome e e-mail do proponente já são gravados).
		'userId', 'userEmail', 'userName',
	),

	/*
	 * Campos que identificam quem fez a inscrição. No JSON da tela "Criar JSON",
	 * aparecem também em "cadastrado_por".
	 */
	'pessoais'         => array(
		'nomeCompleto', 'nomeSocial', 'identidadeGenero', 'identidadeGeneroOutro', 'racaCor', 'cpf',
		'cargoFuncao', 'cargoFuncaoOutro', 'telefone', 'email', 'redeNosPerifricos', 'redeCemadenEducacao',
	),

	/*
	 * Rótulo das edições cujo nome no site difere do nome da campanha
	 * ('slug do termo' => 'rótulo').
	 */
	'rotulos_edicao'   => array(
		'2026' => '2025/26',
	),

	/*
	 * Rótulo de cada campo, para o dicionário da tela "Criar JSON". Campo sem
	 * rótulo é exportado do mesmo jeito; só não aparece no dicionário.
	 */
	'rotulos'          => array(
		'firebase_id'                          => 'Identificador no formulário',
		'submitted_at'                         => 'Data do envio (segundos desde 1970)',
		'nomeCompleto'                         => 'Nome completo',
		'nomeSocial'                           => 'Nome social',
		'identidadeGenero'                     => 'Identidade de gênero',
		'identidadeGeneroOutro'                => 'Identidade de gênero (outra)',
		'racaCor'                              => 'Raça/cor',
		'cpf'                                  => 'CPF',
		'cargoFuncao'                          => 'Cargo ou função',
		'cargoFuncaoOutro'                     => 'Cargo ou função (outro)',
		'telefone'                             => 'Telefone',
		'email'                                => 'E-mail',
		'redeNosPerifricos'                    => 'Rede Nós Periféricos',
		'redeCemadenEducacao'                  => 'Rede Cemaden Educação',
		'tipoProponente'                       => 'Tipo de proponente',
		'tipoProponenteOutrasDetalhe'          => 'Tipo de proponente (detalhe)',
		'tipoProponenteSegmento'               => 'Segmento do proponente',
		'nomeInstituicao'                      => 'Nome da instituição',
		'obsIES'                               => 'Observação sobre a instituição de ensino superior',
		'cnpjStatus'                           => 'Situação do CNPJ',
		'cnpjNumero'                           => 'CNPJ',
		'inep'                                 => 'Código INEP',
		'emailInstitucional'                   => 'E-mail institucional',
		'estado'                               => 'Estado',
		'municipio'                            => 'Município',
		'cep'                                  => 'CEP',
		'temCEP'                               => 'Tem CEP',
		'bairro'                               => 'Bairro',
		'comunidade'                           => 'Comunidade',
		'logradouro'                           => 'Logradouro',
		'numeroImovel'                         => 'Número',
		'semNumero'                            => 'Sem número',
		'pontoReferencia'                      => 'Ponto de referência',
		'paraQue'                              => 'Para quê',
		'comQuem'                              => 'Com quem',
		'paraQuem'                             => 'Para quem',
		'onde'                                 => 'Onde',
		'como'                                 => 'Como',
		'quando'                               => 'Quando',
		'eixosTematicos'                       => 'Eixos temáticos',
		'riscosDesastres'                      => 'Riscos de desastres',
		'riscosOutro'                          => 'Riscos de desastres (outro)',
		'diversidadeInclusao'                  => 'Diversidade e inclusão',
		'grupoOrganizador'                     => 'Grupo organizador',
		'grupoOrganizadorOutro'                => 'Grupo organizador (outro)',
		'grupoOrganizadorOutroQuantidade'      => 'Grupo organizador (outro): quantidade',
		'parcerias'                            => 'Parcerias',
		'parceriasOutro'                       => 'Parcerias (outra)',
		'parceriasOutroQuantidade'             => 'Parcerias (outra): quantidade',
		'alcanceSocial'                        => 'Alcance social',
		'alcanceSocialOutro'                   => 'Alcance social (outro)',
		'descricaoUso'                         => 'Descrição do uso',
		'acoes'                                => 'Ações',
		'acoesOutro'                           => 'Ações (outra)',
		'acoesOutroQuantidade'                 => 'Ações (outra): quantidade',
		'dadosUtilizados'                      => 'Dados utilizados',
		'dadosOutro'                           => 'Dados utilizados (outro)',
		'materiais'                            => 'Materiais',
		'materiaisOutro'                       => 'Materiais (outro)',
		'materiaisOutroQuantidade'             => 'Materiais (outro): quantidade',
		'resultados'                           => 'Resultados',
		'resultadosOutro'                      => 'Resultados (outro)',
		'linksMateriais'                       => 'Links dos materiais',
		'linksAcoes'                           => 'Links das ações',
		'reflexaoFinal'                        => 'Reflexão final',
		'reflexaoDeuCerto'                     => 'Reflexão: o que deu certo',
		'reflexaoMelhorar'                     => 'Reflexão: o que melhorar',
		'reflexaoContinuidade'                 => 'Reflexão: continuidade',
		'evidenciasAcoes'                      => 'Evidências das ações',
		'evidenciasGrupoOrganizador'           => 'Evidências do grupo organizador',
		'evidenciasParcerias'                  => 'Evidências das parcerias',
		'evidenciasAlcanceSocial'              => 'Evidências do alcance social',
		'evidenciasDiversidade'                => 'Evidências de diversidade e inclusão',
		'evidenciasMateriais'                  => 'Evidências dos materiais',
		'evidenciasDados'                      => 'Evidências dos dados utilizados',
		'imagemCapaUrl'                        => 'Imagem de capa (URL)',
		'imagensDestaque'                      => 'Imagens de destaque',
		'termoImagemProtecaoOpcao'             => 'Opção de proteção das imagens',
		'termoAutorizacaoImagemVoz'            => 'Termo de autorização de imagem e voz',
		'aceiteTermoUsoImagemVozProtecaoDados' => 'Aceite do termo de uso de imagem, voz e proteção de dados',
		'categoria'                            => 'Categoria',
		'categoriaSlug'                        => 'Categoria (identificador)',
		'elegibilidadeStatus'                  => 'Situação da elegibilidade',
		'auditoriaStatus'                      => 'Situação da auditoria',
		'pontuacao'                            => 'Pontuação',
		'pontuacaoDetalhada'                   => 'Pontuação detalhada',
		'pontuacaoAuditoria'                   => 'Pontuação da auditoria',
		'mencaoHonrosaJustificativa'           => 'Justificativa da menção honrosa',
		'sorteioCiclo'                         => 'Ciclo do sorteio',
		'atualizadoEm'                         => 'Última atualização pelo formulário',
	),
);
