# GT-FRAMEWORK-072-PROFILER-P1 — Profiler local (P1)

**Retomada**
- Feito e provado: `gouveatech/profiler` P1 em `0a51225` no `main`, CI pública 51865754592 aprovada em 29/29. Repositórios `gouveatech/profiler` e `gouveatech/generators` criados, com metadados aplicados.
- Decisões fechadas: o nome `gouveatech/generators` foi adotado por convenção (ver seção 1). O profiler só liga com `APP_ENV=local` exato e só atende a lista de IPs (loopback por padrão).
- Bloqueio atual: o catálogo do ADM está reservado pelo Capivara (missão 073). A seção 34 pronta está na seção 12 deste relatório.
- Próximo passo: a auditoria P2 cabe ao Capivara. Sem tag, Release ou Packagist até lá. O Capivara faz o primeiro push dos Geradores.

| Campo | Valor |
|---|---|
| Missão | GT-FRAMEWORK-072-PROFILER-P1 (Onda 2, Raia 2D) |
| Agente | Claudinho (Claude Code) |
| Data | 25/12/2026 |
| Repositório | https://github.com/gouveatech/profiler |
| Pacote | `gouveatech/profiler` (namespace `GouveaTech\Profiler`) |
| SHA funcional | `0a51225f83312a1cb025f0c2516ab665a067e6af` |
| CI pública | [51865754592](https://github.com/gouveatech/profiler/actions/runs/51865754592), 29/29 jobs aprovados |
| Total Packagist | Permanece em 43. Nenhum cadastro foi feito. |

## 1. Nomes canônicos

| Biblioteca | Nome | Fonte |
|---|---|---|
| Profiler local | `gouveatech/profiler` | Documentado em `docs/framework/benchmark/06-PROPOSTA-EVOLUCAO-ARQUITETURAL.md` (linhas 21, 111 e 138). `SEQUENCIA-TECNICA.md` (linha 46) usa o identificador `profiler`. |
| Geradores de código | `gouveatech/generators` | **Decisão por convenção.** ROADMAP, SEQUENCIA-TECNICA e benchmark não fixam o nome Composer; a SEQUENCIA usa só o identificador `geradores`. |

Justificativa de `generators`: todos os pacotes publicados usam nome em inglês, e os que designam um conjunto
de coisas estão no plural (`queues`, `workers`, `notifications`, `dashboards`). O namespace correspondente é
`GouveaTech\Generators`. Este nome já está aplicado no repositório GitHub e no catálogo do ADM.

## 2. Repositórios GitHub

Os dois repositórios foram criados pela sessão do proprietário no navegador, sem token nem credencial nova.
Ambos são públicos, nasceram vazios (sem README, LICENSE ou .gitignore automáticos) e têm o `main` como branch padrão.

| Repositório | Description | Topics | Homepage |
|---|---|---|---|
| [gouveatech/profiler](https://github.com/gouveatech/profiler) | Local-only PHP profiler for boot and request timing, routes, container, SQL queries, events and session, with secret redaction. | php, gouveatech, php-library, profiler, debugging, performance, developer-tools, sql | vazia: ainda não há destino público válido (sem Packagist) |
| [gouveatech/generators](https://github.com/gouveatech/generators) | Deterministic PHP code generators (make:* commands) producing strict, PHPStan max clean code for the GouveaTech Framework. | php, gouveatech, php-library, code-generator, scaffolding, cli, developer-tools | vazia, pelo mesmo motivo |

A API pública confirmou os dois conjuntos de topics. O `generators` continua vazio (size 0), à espera do primeiro push do Capivara.

**Endereço para o Capivara:** `https://github.com/gouveatech/generators.git` (branch `main`).

## 3. Escopo implementado

Fiel ao §4 da missão, sem ampliar o escopo:

| Item | Implementação |
|---|---|
| Tempo de boot | De `REQUEST_TIME_FLOAT` até `begin()`, aceito só entre 0 e 600000 ms. Fora disso aparece como desconhecido. |
| Tempo total | Boot mais o tempo da aplicação, medido com `hrtime`. |
| Rota | Nome e chaves dos parâmetros, por `RouteInfoMiddleware`; os valores nunca são gravados. Também a tabela de rotas (método, caminho e nome; no máximo 300). |
| Container | Contagem por tipo e ciclo de vida, `isFrozen`, escopos ativos e ids saneados (`Container::inspect()`). |
| SQL | SQL mascarado, tempo, contagem de parâmetros e erro (só a classe), mais o agrupamento de consultas repetidas (alerta de N+1). A captura usa `PDO::ATTR_STATEMENT_CLASS` (`ProfilingStatement`) e não altera o DataLayer. |
| Eventos | Classe e duração, por `DispatchInstrumentationInterface` do Events. |
| Sessão | Estado, contagem e chaves saneadas. Os valores nunca são lidos. |
| Exceções | No máximo 5, com classe, mensagem redigida, arquivo e linha. A exceção da aplicação é relançada sem alteração. |
| Interface | Barra injetada no HTML local, mais as páginas de índice, de detalhe (7 cartões e 7 seções) e 404 do endpoint. Responsiva, com tema claro e escuro e uso completo por teclado. Não usa JavaScript. |

## 4. Contratos públicos

- `ProfilerConfig`: objeto imutável e validado. Campos e limites:
  - `storagePath`: caminho absoluto, sem `..` nem stream.
  - `routePrefix`: padrão `/_profiler`.
  - `allowedClientIps`: padrão `127.0.0.1` e `::1`.
  - `maxProfiles`, de 1 a 1000.
  - `maxQueries` e `maxEvents`, de 1 a 10000.
  - `maxProfileBytes`, de 16 KiB a 16 MiB.
  - `maxToolbarBodyBytes`, de 1 KiB a 64 MiB.
  - `injectToolbar`.
- `Profiler::fromEnvironment(Environment, ProfilerConfig, ?ProfileStoreInterface, ?Redactor)`, com:
  - variantes imutáveis `withContainer`, `withRouter` e `withSession`;
  - métodos `isEnabled`, `allows`, `begin`, `end`, `abandon` e `record*`.
- `EnvironmentGate` / `GateDecision`.
- HTTP (PSR-15): `ProfilerMiddleware` (cabeçalho `X-GT-Profile`), `RouteInfoMiddleware` e `ProfilerEndpoint`.
- Armazenamento: `ProfileStoreInterface` (`save`, `find`, `latest`), `FileProfileStore` e `InMemoryProfileStore`.
- Integrações: `PdoProfiling::options()`, `EventsInstrumentation`, `ContainerInspector`, `RouteTable` e `SessionInspector` (`native()` / `fromKeys()`).
- `Profile`: esquema 1, com `toArray`/`fromArray` estritos e `compacted()`.

A descrição completa está em `docs/ARCHITECTURE.md`, e o manifesto para agentes em `docs/ai/manifest.json`.

## 5. Restrições de ambiente

- **Ativo só com `APP_ENV=local` exato.** Ficam desativados: ausente, vazio, `LOCAL`, `Local`, `local ` com espaço, `local\0`, `dev`, `development`, `production`, `prod`, `staging`, `test` e similares (17 casos testados).
- `Environment::fromProcess()` ignora `HTTP_*`, de modo que um cabeçalho `APP_ENV` não liga o profiler.
- Desativado, o profiler é inerte: não cria store, não devolve opções de PDO, não grava, não injeta a barra e não cria diretório. Os caminhos do endpoint caem na aplicação e respondem como qualquer rota inexistente, sem revelar que o profiler existe.
- Mesmo em local, páginas e gravação só valem para o `REMOTE_ADDR` da lista. `X-Forwarded-For` e `X-Real-IP` são ignorados.
- Configuração inválida (caminho relativo, com traversal ou stream, prefixo inválido, IP inválido, limites fora da faixa) lança `InvalidProfilerConfigurationException`.

## 6. Modelo de segurança

O documento `docs/THREAT-MODEL.md` cobre as ameaças T1 a T14. Resumo:

- **Segredos.**
  - Valores vinculados nunca chegam ao profiler; só a contagem de parâmetros.
  - Literais SQL são mascarados por estrutura: strings, números, comentários e dollar-quoted viram `?`.
  - Corpo, cookies, cabeçalhos, query string e valores de sessão não são lidos.
  - Caminho, nomes e mensagens passam pelo `Redactor` do Logging, e segmentos com cara de token viram `{redacted}`.
  - Um teste ponta a ponta prova que 9 segredos sintéticos não aparecem nem no arquivo nem no HTML.
- **Entrada e saída.**
  - O id precisa casar com `^[a-f0-9]{32}$` antes da busca, e o arquivo é localizado por listagem, nunca montado a partir da entrada.
  - Só GET e HEAD são aceitos, e nenhum parâmetro é lido; nada executa código.
  - Toda saída passa por `htmlspecialchars` (ENT_QUOTES, ENT_SUBSTITUTE, ENT_HTML5).
- **Cabeçalhos.**
  - CSP: `default-src 'none'; script-src 'none'; style-src 'self'; frame-ancestors 'none'`.
  - `X-Frame-Options: DENY`, `Cache-Control: no-store`, `X-Robots-Tag: noindex`, `Referrer-Policy: no-referrer`, `nosniff` e CORP same-origin.
- **Armazenamento.**
  - O diretório é criado só quando necessário, com modo 0700.
  - Link simbólico e caminho ocupado são recusados.
  - A gravação é atômica, por arquivo temporário seguido de rename, com poda dos mais antigos.
  - A leitura é limitada e validada pelo esquema; um arquivo corrompido é ignorado.
- **Robustez.** Falhas do profiler nunca chegam à aplicação. Nada vaza entre requisições, e uma requisição aninhada não substitui a externa.

## 7. Dependências

| Tipo | Pacotes |
|---|---|
| Obrigatórias | php `>=8.1 <8.6`, ext-json, `gouveatech/core ^0.1.0`, `gouveatech/http ^0.1.0`, `gouveatech/logging ^0.1.0`, PSR-7, PSR-15 e PSR-17 |
| Opcionais (suggest) | ext-pdo, `gouveatech/datalayer ^0.2.0`, `gouveatech/events ^0.1.0` |
| Desenvolvimento | `nyholm/psr7`, PHPUnit 10.5, PHPStan 2.1, ext-dom, ext-pdo_sqlite |

Decisões:

- **Acoplamento.** DataLayer e Events ficam fora do `require`. A instalação `--no-dev` foi provada sem eles (job *Required packages only*).
- **Interface.** UI, Assets e Design System não são usados. As páginas servem o próprio CSS por `/_profiler/profiler.css`, com CSP restrita e sem dependência de assets públicos. É uma ferramenta de desenvolvimento e não deve acoplar a aplicação ao pipeline de assets.
- **Bibliotecas estáveis.** Nenhuma foi alterada. Não há React, Vue ou Node.

## 8. Testes

| Verificação | Resultado |
|---|---|
| `composer validate --strict` | OK |
| PHPUnit (`--fail-on-skipped --fail-on-warning --fail-on-risky --fail-on-deprecation`) | **92 testes, 777 asserções**, OK |
| PHPStan nível máximo (src, tests, examples) | sem erros |
| `composer audit` | sem vulnerabilidades |
| Lint PHP | OK |
| Exemplo `examples/basic.php` | OK, local e produção |
| Runtime mínimo `--no-dev`, autoload padrão e classmap autoritativo | OK |
| Chrome real (`scripts/browser-check.php`), 7 larguras (360 a 1920) | 102 asserções por largura, 714 no total |
| Code Audit (scan) | 50 arquivos, 0 achados |
| git-meta `origin/main..HEAD` | 0 achados |

Cobertura por exigência do §8:

- **Local permitido e produção bloqueada.** EnvironmentProtectionTest, mais o servidor de produção na verificação do navegador.
- **Configuração ausente, inválida ou manipulada.** Testes de configuração; um cabeçalho que tenta definir APP_ENV não liga o profiler.
- **Redação.** RedactionTest, com 17 casos de SQL, caminhos, chaves, sessão e o teste ponta a ponta.
- **Instrumentação.** InstrumentationTest, com Router, Container, DataLayer e Events reais numa requisição completa.
- **Métricas SQL e N+1.**
- **Exceções.** Gravadas e relançadas.
- **Ausência de vazamento de estado e requisições aninhadas.**
- **Limites de memória e armazenamento.** Limites por requisição, compactação, arquivo grande demais e memória limitada.
- **Integrações opcionais ausentes.**

O navegador verificou:

- barra nos temas claro e escuro;
- páginas de detalhe, de erro e de índice;
- fluxo por teclado (Tab e Enter, com foco visível);
- funcionamento sem JavaScript;
- produção inerte, sem diretório de profiles;
- cabeçalhos de segurança;
- ausência de scripts e de overflow horizontal.

Defeitos encontrados na revisão própria e corrigidos antes do commit, cada um com regressão:

1. Sem `</body>`, o corpo da resposta ficava posicionado no fim (EOF). Agora é rebobinado ou substituído.
2. O índice carregava profiles completos (risco de memória). Agora usa `latest(limit, withDetails: false)`.
3. Células numéricas quebravam linha em telas estreitas ("0.03 / ms"). Agora usam `white-space: nowrap`.

## 9. CI pública

Run [51865754592](https://github.com/gouveatech/profiler/actions/runs/51865754592) no commit `0a51225`: **29/29 com sucesso**.

| Grupo | Jobs |
|---|---|
| Qualidade (`composer check`), PHP 8.1 a 8.5 em Ubuntu e Windows | 10 |
| Só os pacotes obrigatórios (`--no-dev`, autoload padrão e autoritativo), PHP 8.1 e 8.5 em Ubuntu e Windows | 4 |
| Chrome real, 7 larguras em Ubuntu e Windows | 14 |
| Code Audit v1.1.0 e git-meta | 1 |

## 10. Limitações reais

- Só statements preparados executados via PDO são cronometrados. Ficam de fora `PDO::exec()`, `PDO::query()` e falhas no `prepare()` (o teste fixa que estas não são gravadas).
- A rota casada exige `RouteInfoMiddleware` dentro do grupo do Router, porque o Router só define os atributos na requisição passada ao middleware de rota.
- A redação de texto livre se baseia em padrões. Um segredo escrito literalmente em mensagem de exceção ou em nome de rota, num formato incomum, pode escapar.
- No Windows, `mkdir` não aplica o modo 0700; o diretório herda a ACL do pai. O teste de link simbólico roda nos jobs Ubuntu. No Windows sem o privilégio de criar links, o teste só confirma que está no Windows.
- As páginas estão só em inglês, e a barra usa cores próprias, sem o Design System.
- É uma ferramenta de desenvolvimento local, não um APM de produção.

## 11. Governança

- **NTFS.** O processo roda como `LAB-ADAG\User`, e esse é também o proprietário de `C:\xampp\htdocs\gouveatech` e do diretório `profiler`. Nenhuma ACL foi alterada.
- **Git.** Autoria única `Angelo Gouvea <256850759+angelogouvea-lab@users.noreply.github.com>`, sem coautoria. O git-guard está instalado no repositório. Push normal.
- **Restrições respeitadas.** Sem tag, GitHub Release ou cadastro no Packagist. Produção não foi alterada.
- **Limpeza.** Os servidores `php -S` de teste (portas 8791 e 8792) foram encerrados. Não sobrou Chrome nem diretório temporário.

## 12. Catálogo do ADM (pendência de coordenação)

O catálogo `docs/inventario/CATALOGO-APLICATIVOS-GOUVEATECH.md` não foi alterado. A gravação foi recusada pelo
`gt_governanca.py reservar`, porque o arquivo está reservado pelo Capivara na missão GT-FRAMEWORK-073-GENERATORS-P1
(de 25/12 às 20:15 até 26/12 às 08:15), e reserva de outro agente não pode ser sobrescrita.

O total de pacotes no Packagist não muda: continua em **43**. Esta é a seção pronta para o catálogo, a ser aplicada por quem tiver a reserva:

> ## 34. Profiler — P1 publicada no GitHub em 25/12/2026
>
> Raia 2D. Nomes: `gouveatech/profiler` (documentado no benchmark 06) e `gouveatech/generators` (adotado por convenção na missão GT-FRAMEWORK-072, já que ROADMAP e SEQUENCIA não fixam o nome Composer). Os dois repositórios foram criados vazios e públicos, com description e topics aplicados.
>
> | Pacote | Escopo P1 | CI pública | Packagist | Estado |
> |---|---|---|---|---|
> | `gouveatech/profiler` | Profiler só local (`APP_ENV=local` exato e lista de IPs de loopback): boot e tempo total, rota, container, SQL mascarado com N+1, eventos, sessão só com chaves e exceções; barra e páginas sem JavaScript, com CSP estrita | [51865754592](https://github.com/gouveatech/profiler/actions/runs/51865754592), 29/29: PHP 8.1–8.5 × Ubuntu/Windows, runtime `--no-dev`, Chrome real em 7 larguras × Ubuntu/Windows e Code Audit/git-meta | Ainda não cadastrado; o total permanece em **43 pacotes** | **P1 implementada**; P2 com o Capivara; sem tag, Release ou publicação |
>
> SHA funcional `0a51225f83312a1cb025f0c2516ab665a067e6af`; 92 testes/777 asserções, PHPStan máximo, audit limpo e 714 asserções no navegador. Relatório: [`GT-FRAMEWORK-072-PROFILER-P1`](../../profiler/docs/mission/GT-FRAMEWORK-072-PROFILER-P1.md).

## 13. Veredito

**PROFILER P1 IMPLEMENTADA E HOMOLOGADA NO GITHUB.** SHA funcional `0a51225f83312a1cb025f0c2516ab665a067e6af`, CI 29/29.
