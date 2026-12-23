=== Cemaden Educação: Inscrições de Campanhas ===
Contributors: alxmqsjr
Tags: inscrições, formulário, rest api, gerenciador
Requires at least: 6.6
Tested up to: 6.8
Requires PHP: 8.0
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Recebe as inscrições das campanhas de um formulário externo (JSON via REST) e gerencia o CPT "inscricoes".

== Description ==

* Endpoint `POST /wp-json/cedu/v1/inscricao`, autenticado pelo cabeçalho `X-CEDU-API-KEY`.
* Recebimento que pode ser aberto e fechado nas Configurações.
* Campos do formulário configurados num único arquivo, `config/campos.php`. Veja `docs/CAMPOS.md`.
* Cria ou atualiza a inscrição pelo identificador do envio.
* Baixa a capa e as imagens públicas para a Biblioteca de Mídia. As evidências internas ficam só como URL e legenda.
* Inscrições que não autorizam expor as imagens usam uma imagem padrão única, compartilhada.
* Atribui a edição configurada (taxonomia `edicao_inscricao`) às inscrições novas.
* Tela "Gerenciar": busca, filtros, possíveis duplicadas e exclusão definitiva em lotes, com a mídia de cada inscrição.
* Tela "Mídias": consulta por origem, somente leitura.
* Tela "Criar JSON": gera e baixa um arquivo com todos os dados das campanhas, de qualquer edição, para levar a outros sistemas.
* Tela "Informações": situação atual, formato do JSON, campos não configurados e tutorial para novas edições.
* Comandos WP-CLI: `wp inscricoes importar|listar|apagar|chave`.
* Atualizações pelo painel a partir das releases do GitHub, ou à mão com o zip da release.

O CPT `inscricoes` e as taxonomias `status_inscricao` e `edicao_inscricao` são registrados pelo tema. O plugin só os registra se ninguém o tiver feito.

= Chave da API =

Nenhuma chave vem no código. Configure uma das opções:

1. No `wp-config.php` (recomendado): `define( 'CEDU_INSCRICOES_API_KEY', 'COLE-A-CHAVE-AQUI' );`, trocando o marcador pela chave.
2. Em Inscrições → Configurações. O banco guarda só o hash SHA-256.

Sem chave configurada, o endpoint responde 503 a todos os envios.

== Installation ==

1. Baixe o `cedu-inscricoes-campanhas-X.Y.Z.zip` anexado à release mais recente em https://github.com/alxmqsjr/cedu-inscricoes-campanhas/releases.
2. Em Plugins → Adicionar novo → Enviar plugin, envie o zip e ative. Também dá para copiar a pasta `cedu-inscricoes-campanhas` para `wp-content/plugins/` por FTP.
3. Configure a chave da API (ver acima).
4. Confira a edição e o recebimento em Inscrições → Configurações.

= Atualização =

* Pelo painel: quando há uma release mais nova no GitHub, ela aparece em Plugins com "Atualizar agora".
* À mão: baixe o zip da release, envie em Plugins → Adicionar novo → Enviar plugin e confirme "Substituir o atual pelo enviado", ou substitua a pasta por FTP.

As configurações, a chave e as inscrições não são afetadas. Para desligar as verificações automáticas: `define( 'CEDU_INSCRICOES_ATUALIZAR', false );` no `wp-config.php`.

== Changelog ==

= 1.2.0 =
* Nova tela "Criar JSON": gera e baixa um arquivo com todos os dados das campanhas até 2024 (Ações) ou a partir de 2025 (Inscrições), por edição ou todas, para levar a outros sistemas. Só lê: nada é alterado no site.
* O arquivo contém dados pessoais: só administradores geram e baixam, com confirmação de ciência (LGPD). Ele fica fora da pasta pública e é apagado depois do download ou após 24 horas.
* Senhas, sessões e tokens das contas nunca são exportados.

= 1.1.1 =
* Link do autor atualizado para https://alxmqsjr.com.br.

= 1.1.0 =
* Formulário de 2026 em diante: o campo `wordpressPostId` vincula o envio a uma inscrição já existente (inclusive as antigas, sem identificador gravado), que é atualizada em vez de duplicada. Se o post pertencer a outro identificador, o envio é recusado (409).
* Edição pelo campo `edicao` (ano): o termo é criado automaticamente se não existir.
* Status sincronizado com o formulário: `premiacao.tipo` (Destaque Nacional e Prática Inspiradora marcam também Premiada; Menção Honrosa) e `sorteada`. Sem o campo no envio, o Status não é alterado.
* Novos campos gravados: `categoria`, `categoriaSlug`, `sorteioCiclo` e `atualizadoEm`. Um envio mais antigo que o último gravado é ignorado (200, `"ignorada": true`).
* Reenvios reaproveitam as imagens com a mesma URL (sem novo download) e a capa usa o anexo da imagem pública de mesma URL, sem cópia. As cópias antigas deixam de existir no reenvio.
* Imagens usadas em outras partes do site (imagem de destaque de outro post, fotos do Portal de Resultados) nunca são apagadas pelo plugin.
* Capa pela imagem de destaque do formulário (`imagensDestaque`), com prioridade sobre `imagemCapaUrl`. Sem nenhuma imagem liberada, a capa é a imagem padrão (a inscrição nunca fica sem capa).
* A imagem padrão reaproveita o anexo que já existe na Biblioteca do site com a mesma URL, sem baixar cópia.
* Novos campos gravados: quantidades de "Outro", elegibilidade, auditoria, justificativa da menção honrosa, imagem de destaque e o registro do consentimento de uso de imagem e voz.
* Lista `ignorar` em `config/campos.php`: campos do formulário que não devem ser gravados (controle interno, conta de quem preencheu) deixam de aparecer como "não configurados".

= 1.0.1 =
* Correção: as URLs das imagens públicas, da capa e das evidências perdiam a codificação "%2F" (usada nos caminhos do Firebase Storage) e as imagens não eram baixadas; o site exibia um endereço quebrado. Inscrições recebidas na 1.0.0 com imagens precisam ser reenviadas pelo formulário.

= 1.0.0 =
* Primeira versão: recebimento por API, gerenciador de inscrições, consulta de mídias, liga/desliga do recebimento, campos configuráveis em `config/campos.php`, tela de informações e atualizações pelo painel a partir das releases do GitHub.
