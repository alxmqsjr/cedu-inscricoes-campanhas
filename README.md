# Cemaden Educação: Inscrições de Campanhas

Plugin WordPress que recebe as inscrições das campanhas enviadas por um formulário externo (JSON via REST) e oferece um gerenciador para o CPT `inscricoes`.

- **Campos do formulário:** [`config/campos.php`](config/campos.php), com guia em [`docs/CAMPOS.md`](docs/CAMPOS.md). O mesmo guia aparece no painel, em *Inscrições → Informações → Guia dos campos*.
- **Tutorial de uso:** no painel, *Inscrições → Informações*.
- **Autor:** [Alexandre Marques](https://alxmqsjr.com.br)

## Instalação

Baixe o `cedu-inscricoes-campanhas-X.Y.Z.zip` anexado à [release mais recente](https://github.com/alxmqsjr/cedu-inscricoes-campanhas/releases) (o arquivo anexado, não o "Source code"). Depois, em *Plugins → Adicionar novo → Enviar plugin*, envie o zip e ative.

## Atualização

Há duas formas. Nas duas, as configurações, a chave e as inscrições ficam no banco e não são afetadas.

- **Pelo painel (automática):** o plugin consulta as releases deste repositório no máximo a cada 12 horas. Quando há uma versão mais nova, ela aparece em *Plugins* com "Atualizar agora".
- **À mão:** baixe o zip da release, envie em *Plugins → Adicionar novo → Enviar plugin* e confirme **"Substituir o atual pelo enviado"**. Por FTP também funciona: substitua a pasta `wp-content/plugins/cedu-inscricoes-campanhas/`.

Para desligar as verificações automáticas num site: `define( 'CEDU_INSCRICOES_ATUALIZAR', false );` no `wp-config.php`.

> A atualização substitui todos os arquivos do plugin, inclusive `config/campos.php`. Por isso, mudanças nos campos devem ser feitas aqui no repositório e publicadas como nova versão.

O servidor precisa permitir que o PHP grave em `wp-content/plugins`. Se a atualização pelo painel falhar com "não foi possível copiar alguns arquivos", ajuste o dono e as permissões da pasta ou use `FS_METHOD` no `wp-config.php`.

### Publicando uma versão

1. Suba a versão nos três lugares: `Version:` no cabeçalho de `cedu-inscricoes-campanhas.php`, `const VERSAO` no mesmo arquivo e `Stable tag:` no `readme.txt`. Registre a mudança no changelog do `readme.txt`.
2. Faça o commit.
3. Rode `bash bin/montar-zip.sh`. O script confere as versões e gera `dist/cedu-inscricoes-campanhas-X.Y.Z.zip` a partir do último commit.
4. `git tag vX.Y.Z && git push origin main vX.Y.Z`.
5. Crie a release `vX.Y.Z` no GitHub (não marque como pre-release) e **anexe o `.zip`**. Sem o zip anexado, o painel não oferece a atualização. O texto da release aparece em "Ver detalhes" no painel.

## Chave da API

Nenhuma chave fica no código. Defina no `wp-config.php` do site:

```php
define( 'CEDU_INSCRICOES_API_KEY', 'COLE-A-CHAVE-AQUI' );
```

`COLE-A-CHAVE-AQUI` é só um marcador: troque pelo texto da chave, que deve ser igual à usada no formulário. A tela *Inscrições → Configurações* gera uma chave nova já na linha pronta para copiar. Como alternativa, a chave pode ser salva nessa tela, e o banco guarda só o hash.

## API

```
POST /wp-json/cedu/v1/inscricao
X-CEDU-API-KEY: <chave>
Content-Type: application/json
```

| Status | Quando |
|---|---|
| 201 | inscrição criada |
| 200 | inscrição atualizada (mesmo identificador ou `wordpressPostId`); com `"ignorada": true`, o envio era mais antigo que o último registrado e nada mudou |
| 400 | corpo vazio, JSON inválido ou lista em vez de objeto |
| 401 | chave ausente ou inválida |
| 403 | recebimento fechado nas Configurações |
| 409 | o mesmo identificador está sendo processado por outro envio, ou o `wordpressPostId` pertence a outra inscrição do formulário |
| 503 | nenhuma chave configurada |

Resposta: `{"message": "…", "post_id": 123, "ignorada": false}`.

Edição, Status (premiação e sorteio) e o vínculo com inscrições antigas vêm do próprio JSON; ver `docs/CAMPOS.md`.

## Estrutura

```
cedu-inscricoes-campanhas.php     cabeçalho, constantes e carga dos módulos
uninstall.php                     remove só as options do plugin
config/campos.php                 ← campos do formulário (único arquivo a editar)
docs/CAMPOS.md                    como adaptar o plugin a um formulário novo
includes/
  class-plugin.php                inicialização, ativação, hook de exclusão
  class-esquema.php               lê e valida config/campos.php
  class-config.php                options e valores padrão
  class-post-type.php             registro de reserva do CPT e das taxonomias
  class-importador.php            JSON → post + metas + mídia
  class-midia.php                 download, imagem padrão compartilhada, limpeza
  class-repositorio.php           consultas e exclusão
  class-exportador.php            JSON completo das campanhas, em lotes (só leitura)
  class-cli.php                   wp inscricoes …
  class-atualizador.php           atualizações pelo painel (releases do GitHub)
  api/class-autenticacao.php      chave da API
  api/class-rest-controller.php   POST cedu/v1/inscricao
  api/class-rest-admin.php        rotas internas de exclusão em lotes
  api/class-rest-exportacao.php   rotas internas e download do "Criar JSON"
  admin/                          telas Gerenciar, Mídias, Criar JSON, Configurações e Informações; colunas; guia
templates/admin/                  HTML das telas
assets/admin/                     CSS e JS do painel (sem etapa de build)
tests/smoke.php                   teste de ponta a ponta (wp eval-file)
tests/prova-json.php              compara o banco com o JSON, registro a registro
tests/json-http.php               permissões, retomada e download do "Criar JSON"
bin/montar-zip.sh                 gera o .zip da release
```

## Criar JSON

*Inscrições → Criar JSON* gera um arquivo com todos os dados das campanhas até 2024 (`acao`) ou a partir de 2025 (`inscricoes`), por edição ou todas. Só lê: não altera nenhum conteúdo do site.

- Cada registro traz `registro` (colunas, termos e link), `cadastrado_por`, `campos`, `campos_internos` (WordPress e outros plugins), `campos_repetidos` (nomes das metas gravadas mais de uma vez, que viram lista), `arquivos`, `links_externos`, `comentarios`, `revisoes` e `instituicao`.
- Um valor que não cabe em JSON (texto que não é UTF-8, serialização corrompida) vai em base64, como `{"__codificacao":"base64","__motivo":…,"valor":…}`, e aparece nos avisos.
- Das contas de usuário, ficam de fora só as credenciais (senha, sessões, tokens). Os nomes do que saiu ficam em `credenciais_omitidas`.
- O arquivo é gravado fora da pasta pública, na pasta temporária do sistema. Para usar outra, defina `CEDU_INSCRICOES_PASTA_JSON` no `wp-config.php` com o caminho de uma pasta gravável que não seja pública.
- Ele é apagado depois do download, ou após 24 horas. O plugin guarda quem gerou, quando, a edição e a quantidade, nunca os dados.

**O arquivo contém dados pessoais e sensíveis. Use conforme a LGPD.**

## Hooks

| Filtro | Para quê |
|---|---|
| `cedu_inscricoes_campos` | alterar os campos sem editar o plugin (ver `docs/CAMPOS.md`) |
| `cedu_inscricoes_imagem_padrao_url` | trocar a URL da imagem padrão |
| `cedu_inscricoes_metas_com_anexos` | metas (padrões LIKE) que guardam listas de IDs de anexos que nunca devem ser apagados; padrão: fotos do Portal (`_portal_fotos_*`) |
| `cedu_inscricoes_anexo_usado_fora` | marcar outros usos de um anexo, para o plugin não apagá-lo |

## WP-CLI

```
wp inscricoes importar inscricao.json
wp inscricoes listar --edicao=2026 --format=csv
wp inscricoes listar --duplicadas
wp inscricoes apagar 123 456
wp inscricoes apagar --todas --edicao=2026 --dry-run
wp inscricoes chave status
```

## Testes

```
wp eval-file wp-content/plugins/cedu-inscricoes-campanhas/tests/smoke.php
wp eval-file wp-content/plugins/cedu-inscricoes-campanhas/tests/prova-json.php
wp eval-file wp-content/plugins/cedu-inscricoes-campanhas/tests/json-http.php
```

O `smoke.php` cria inscrições (com download de imagens) e confere metas, reenvio, imagem padrão, recebimento fechado, campos não configurados, telas e exclusão. No fim, apaga tudo o que criou. Rode só em ambiente de desenvolvimento. O zip da release não leva a pasta `tests/`.
