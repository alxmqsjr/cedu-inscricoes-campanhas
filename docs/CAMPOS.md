# Campos do formulário

Guia para quem precisa adaptar o plugin a um formulário que mudou: campos novos, removidos ou renomeados.

**Resumo:** tudo o que depende dos nomes dos campos do JSON está em **um único arquivo**, [`config/campos.php`](../config/campos.php). Nenhum outro arquivo do plugin tem nomes de campos escritos. Para exibir um campo novo no site, ajuste também o tema (`single-inscricoes.php`).

> **Edite no repositório, não no servidor.** Uma atualização do plugin substitui `config/campos.php`. Faça a mudança aqui, publique uma nova versão e instale-a. Se preferir não mexer no plugin, use o [filtro](#alternativa-filtro-no-tema).

## Como o plugin usa o arquivo

O JSON que chega é um objeto. Para cada campo:

1. Se o nome estiver em `apelidos`, ele é trocado pelo nome configurado.
2. Se o nome estiver em alguma lista (`texto`, `numero`, `lista`, `objeto`, `evidencia`) ou em `papeis`, o valor é tratado conforme o tipo e gravado como **meta do post com o mesmo nome**.
3. Se não estiver em lugar nenhum, é **ignorado**, e o nome aparece em *Inscrições → Informações → Campos recebidos e não configurados*. Só o nome é registrado, nunca o valor.

O tema lê as metas pelo nome (`get_post_meta( $id, 'municipio', true )`). Por isso, **o nome da meta é o contrato entre o plugin e o tema**.

## Tipos

| Lista | Aceita | Grava |
|---|---|---|
| `texto` | string, número ou booleano | texto sem HTML (`sanitize_textarea_field`) |
| `numero` | número ou string numérica | inteiro |
| `lista` | array | JSON (textos internos sem HTML); ignorado se não vier array |
| `objeto` | qualquer valor | JSON (textos internos sem HTML) |
| `evidencia` | lista de `{ "url", "caption" }` | JSON só com `url`, `caption` e `local: false`; as imagens **não** são baixadas |

As **imagens públicas** (`imagens_publicas`) são campos `{prefixo}N{sufixo}`, por exemplo `imagem_1_publica` a `imagem_5_publica`, cada um `{ "url", "caption", "source", "sourceIndex" }`. Elas são baixadas para a Biblioteca de Mídia e a meta fica assim:

```json
{"attachment_id":123,"url":"https://…/uploads/…","url_original":"https://…","caption":"…","source":"evidenciasAcoes","sourceIndex":0,"local":true}
```

Se o download falhar: `attachment_id` 0, `url` igual a `url_original` e `local` false.

## Papéis especiais (`papeis`)

| Papel | O que faz |
|---|---|
| `id` | `campo`: identificador único do envio. Reenvio com o mesmo valor **atualiza** a inscrição. `meta`: onde o valor é gravado (hoje `firebase_id`). |
| `titulo` | Vira o título do post. Não é gravado como meta. |
| `capa` | URL baixada e definida como imagem de destaque. Liste-o também em `texto` se o tema precisar da URL. |
| `protecao` | Quando `campo` tem o valor `oculta`, a capa é a imagem padrão das Configurações e as imagens do participante não viram capa. |
| `enviado_em` | Data do envio. `campo` + `subcampo` (ex.: `submittedAt.seconds`) gravado como inteiro em `meta`. Sem subcampo, use `''`. |
| `capa_destaque` | Imagem de destaque escolhida no formulário (hoje `imagensDestaque`). A primeira vira a capa e a hero da página da inscrição, com prioridade sobre `capa`. Aceita uma URL, um objeto com `url` ou uma lista de URLs/objetos. Liste-o também em `objeto` para guardar o valor. |
| `post_wp` | Número do post já criado no WordPress (hoje `wordpressPostId`). Usado só quando nenhuma inscrição tem o identificador do envio, como nas inscrições antigas. O post é atualizado e passa a guardar o identificador. Se ele já guardar **outro** identificador, o envio é recusado com 409. Se não for uma inscrição, o campo é ignorado. |
| `edicao` | Ano da edição (hoje `edicao`). Vira o termo da taxonomia Edição com o mesmo slug, criado se não existir, e substitui a edição da inscrição. Sem o campo, ou com um valor que não é ano, vale a edição das Configurações. |
| `premiacao` | `campo` + `subcampo` (hoje `premiacao.tipo`) e `termos`, que diz quais termos de Status cada valor marca. Quando o campo vem no envio, os termos de premiação ficam exatamente como indicado; `null` retira todos. Valor fora do mapa: nada muda. |
| `sorteio` | `campo` (hoje `sorteada`): `true` marca o `termo` (`sorteada`) e `false` o retira. Sem o campo, nada muda. |
| `atualizado_em` | Data do envio em ISO 8601 (hoje `atualizadoEm`). Um envio mais antigo que o gravado é ignorado (resposta 200 com `"ignorada": true`). Liste-o também em `texto` para que seja gravado. |
| `nome`, `email`, `instituicao`, `municipio`, `estado`, `pontuacao` | Usados só nas telas do painel: colunas, busca e "possíveis duplicadas". Devem apontar para campos que também estejam nas listas. |

Deixe um papel vazio (`''`) para desligá-lo.

### Mapa da premiação

```php
'premiacao' => array(
	'campo'    => 'premiacao',
	'subcampo' => 'tipo',
	'termos'   => array(
		'destaque_nacional'   => array( 'premiada', 'destaque' ),
		'pratica_inspiradora' => array( 'premiada', 'inspiradora' ),
		'mencao_honrosa'      => array( 'honrosa' ),
	),
),
```

À esquerda fica o valor enviado pelo formulário; à direita, os slugs dos termos de Status. Uma nova categoria de prêmio é uma linha nova aqui, desde que o termo exista em *Inscrições → Status* e o tema saiba exibi-lo. Termos de Status que não aparecem neste mapa nem no sorteio nunca são alterados pelo formulário.

## Campos ignorados de propósito (`ignorar`)

Campos que o formulário envia e que **não devem** ser gravados ficam na lista `ignorar`: controle interno do formulário, dados da conta de quem preencheu ou informação que já chega em outro campo. Eles não são gravados e não aparecem em "Campos recebidos e não configurados". Para passar a gravar um deles, tire-o de `ignorar` e coloque-o na lista do tipo certo.

## Rótulos e dados pessoais (`rotulos`, `rotulos_edicao`, `pessoais`)

Usados só pela tela *Criar JSON*. Nenhum deles decide o que é exportado: **todos** os campos gravados vão para o arquivo, com ou sem rótulo.

- `rotulos`: nome legível de cada campo, no `dicionario` do arquivo.
- `rotulos_edicao`: nome da edição quando difere do termo, por exemplo `'2026' => '2025/26'`.
- `pessoais`: campos que identificam quem se inscreveu, repetidos em `cadastrado_por`.

Ao acrescentar um campo novo, acrescente também o rótulo dele.

## Capa

Ordem usada para definir a imagem de destaque:

1. Se a inscrição oculta as imagens (`protecao`): a imagem padrão.
2. A primeira imagem de `capa_destaque`; sem ela, a URL de `capa`.
3. A primeira imagem pública baixada.
4. Sem nenhuma imagem liberada: a imagem padrão. A inscrição nunca fica sem capa.

A imagem padrão é a URL definida em Configurações. Se ela já estiver na Biblioteca de Mídia do próprio site, o anexo existente é usado, sem baixar uma cópia.

## Imagens em reenvios

Num reenvio, uma imagem com a **mesma URL** de um envio anterior é reaproveitada: o anexo continua o mesmo, com título, legenda e curadoria, e nada é baixado de novo. Se a capa tiver a mesma URL de uma imagem pública, ela usa esse mesmo anexo, sem uma cópia separada. Só imagens novas são baixadas. Imagens que deixaram de ser usadas são apagadas, **exceto** as usadas em outra parte do site: como imagem de destaque de outro post ou nas listas de fotos do Portal de Resultados (metas `_portal_fotos_*`, filtro `cedu_inscricoes_metas_com_anexos`).

## Receitas

### Campo novo

O formulário passou a mandar `"publicoAlvo": "Estudantes"`.

```php
'texto' => array(
	// …
	'publicoAlvo',
),
```

Para exibir no site, no `single-inscricoes.php`:

```php
$publico = get_post_meta( get_the_ID(), 'publicoAlvo', true );
if ( $publico ) {
	echo '<p>' . esc_html( $publico ) . '</p>';
}
```

Lista ou objeto (`"temas": ["a", "b"]`): coloque em `lista` ou `objeto` e leia com `json_decode( get_post_meta( … ), true )`.

### Campo removido

Nada é obrigatório: ele deixa de chegar e as inscrições antigas mantêm o valor. Se apagar a linha do arquivo, um **reenvio** de uma inscrição antiga deixa de limpar aquela meta (só os campos listados são limpos num reenvio).

### Campo renomeado

O formulário trocou `municipio` por `cidade`. **Não renomeie na lista.** Acrescente um apelido:

```php
'apelidos' => array(
	'cidade' => 'municipio',
),
```

O valor de `cidade` é gravado na meta `municipio`. O tema, as telas e as inscrições antigas continuam funcionando. Se os dois nomes vierem no mesmo envio, vale o configurado (`municipio`).

O mesmo vale para campos com papel: se `tituloCampanha` virar `titulo`, use `'titulo' => 'tituloCampanha'`.

### Identificador, título ou capa com outro nome

Também dá para mudar direto em `papeis`, mas o apelido é preferível, porque não muda o nome de nenhuma meta. Mude `papeis` quando o significado mudar, por exemplo outro campo passar a ser o identificador.

> Mudar `papeis.id.meta` faz as inscrições antigas não serem mais reconhecidas num reenvio: elas guardam o identificador na meta antiga.

### Mais ou menos imagens públicas

Altere `quantidade` em `imagens_publicas` (máximo 20). O tema precisa exibir as novas.

### Proteção de imagens com outro valor

Se a opção que oculta as imagens passar a ser `"naoAutorizo"`:

```php
'protecao' => array(
	'campo'  => 'termoImagemProtecaoOpcao',
	'oculta' => 'naoAutorizo',
),
```

## Regras dos nomes

- Letras, números, `_` e `-`, com até 100 caracteres.
- **Não podem começar com `_`**, que é reservado para metas internas do WordPress, como `_thumbnail_id`. Nomes inválidos são descartados em silêncio.
- Diferenciam maiúsculas de minúsculas: `Email` e `email` são campos diferentes.

## Alternativa: filtro no tema

Sem editar o plugin, no `functions.php` do tema:

```php
add_filter( 'cedu_inscricoes_campos', function ( array $campos ) {
	$campos['texto'][]            = 'publicoAlvo';
	$campos['apelidos']['cidade'] = 'municipio';
	return $campos;
} );
```

O filtro recebe o array de `config/campos.php` e deve devolvê-lo na mesma estrutura.

## Conferindo

1. Envie um JSON de teste, ou use `wp inscricoes importar teste.json`.
2. Em *Inscrições → Informações*, confira a tabela de campos e a lista de "campos não configurados".
3. Abra a inscrição de teste em *Gerenciar* e confira as metas, por exemplo com o plugin *Show Post Meta*.
4. Apague a inscrição de teste.

O teste automatizado (`tests/smoke.php`) também deve continuar passando:

```
wp eval-file wp-content/plugins/cedu-inscricoes-campanhas/tests/smoke.php
```
