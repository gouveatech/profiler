# GT-FRAMEWORK-075-PROFILER-AUDIT — auditoria independente P2

**Retomada**
- Feito e provado: correções P2 no SHA `f867487f0536888e874e024aa51f82e298ec05c8`; suíte 106/830; Chrome 714; CI funcional 51880792923 e CI do relatório 51881617991, ambas 29/29.
- Decisões fechadas: APIs públicas preservadas; só o SHA exato do `main` público foi usado no consumidor VCS; nenhum cadastro Packagist, tag ou Release.
- Bloqueio atual: nenhum; a seção 35 está no catálogo ADM pelo commit `9dcca1f9b15e9d8b4d9ba05f40e90246cdb48ddb`, preservando a seção 34 e o total de 43 pacotes.
- Próximo passo: P3/P4 de release; esta missão não cria tag, Release ou publicação Packagist.

| Campo | Valor |
|---|---|
| Missão | GT-FRAMEWORK-075-PROFILER-AUDIT |
| Auditor | Capivara (Codex), auditoria independente P2 |
| Repositório | https://github.com/gouveatech/profiler |
| Pacote | `gouveatech/profiler` |
| SHA funcional P1 | `0a51225f83312a1cb025f0c2516ab665a067e6af` |
| HEAD documental P1 | `1e650447ee2932a5872d83e31bad2b03d4be75cb` |
| SHA funcional aprovado P2 | `f867487f0536888e874e024aa51f82e298ec05c8` |
| CI P1 | 51865754592 e 51866243894, ambas 29/29 |
| CI P2 funcional | [51880792923](https://github.com/gouveatech/profiler/actions/runs/51880792923), 29/29 no SHA P2 |
| Packagist | Não publicado; contagem do framework permanece 43 |

## Escopo e método

A revisão partiu do relatório `GT-FRAMEWORK-072-PROFILER-P1.md`, dos contratos públicos e das provas adversariais abaixo. Não repetiu os casos da P1 sem motivo: a suíte integral foi executada após as correções, e os casos novos cobrem comentários SQL, limites de entrada, Fibers, armazenamento, contexto de sessão e cabeçalhos de proxy. Nenhuma dependência publicada foi alterada.

As regressões novas foram executadas contra o estado corrigido. As reproduções de memória e redação abaixo usam os comportamentos observados na P1; o teste de concorrência foi adicionalmente executado contra a classe de armazenamento extraída do SHA P1 em processo separado.

## Achados, prova e correção

| ID / gravidade | Prova no estado P1 | Correção e regressão |
|---|---|---|
| D1 — alta, alocação ao analisar query string | `parse_str()` recebeu uma URI sintética de 16 MiB sob `memory_limit=64M` e terminou em fatal; alocou aproximadamente 18,8 MiB antes da falha. | Extração limitada aos nomes, sem materializar valores; query acima de 16 KiB é omitida, no máximo 50 nomes. `testQueryKeysAreExtractedWithoutMaterializingValuesAndOversizedQueriesAreOmitted`; a mesma entrada agora termina normalmente. |
| D2 — alta, limites e redação SQL | SQL sintético de 16 MiB sob `memory_limit=48M` terminou em fatal antes do truncamento. Comentário de bloco aninhado deixou `exposed=password=outer-secret` fora do comentário mascarado. | Recusa antes de varrer entradas acima de 4 KiB e acompanha a profundidade dos comentários de bloco. Regressões em `RedactionTest`; o resultado do SQL longo é `/* query omitted */`. |
| D3 — alta, leitura de JSON hostil | Perfil válido de 1,84 MiB com 80 mil eventos encerrou o processo sob `memory_limit=48M` ao expandir arrays PHP. | Pré-verificação de bytes, strings e tokens estruturais antes de `json_decode`, seguida de limites de linhas e strings do schema. A mesma fixture retorna `null`, sem fatal; `testAnOversizedStoredListIsRejectedBeforeCopyingItsRows`. |
| D4 — alta, estado de requisição em Fibers | Duas requisições intercaladas em Fibers compartilhavam o recorder singleton e cruzavam ou perdiam queries. | `WeakMap` por Fiber, mantendo separado o contexto principal e as chamadas aninhadas. `testConcurrentFibersKeepRequestContextsIndependent` verifica paths, queries e chaves de sessão. |
| D5 — alta, confiança em proxy | Com `REMOTE_ADDR=127.0.0.1`, um request que também trazia IP encaminhado continuava autorizado pela allow-list local. Um proxy loopback podia expor o painel a clientes externos. | Negação quando `Forwarded`, `X-Forwarded-For`, `X-Real-IP`, `X-Client-IP`, `CF-Connecting-IP` ou `True-Client-IP` aparece. Teste em `EnvironmentProtectionTest`; sem confiar no conteúdo desses headers. |
| D6 — média, caminho e token | Um caminho de mais de 1 KiB era cortado no meio de um segmento opaco e podia deixar parte do token no perfil. O construtor público do store aceitava caminhos relativos, wrappers e segmentos `..`. | Caminhos longos viram `[path omitted]`; o store exige path absoluto local, limita o comprimento e recusa traversal e wrappers. Regressões em `RedactionTest` e `StorageAndEndpointTest`. |
| D7 — média, link ancestral | O teste físico de symlink no Linux mostrou que validar só o diretório final não impedia seguir um ancestral simbólico. | Verificação de todos os componentes existentes antes de ler ou gravar. `testAStoragePathBelowASymbolicLinkAncestorIsRefused` roda com link físico em Linux; a política de link do Windows depende do privilégio disponível no runner. |
| D8 — média, permissões de armazenamento | Em POSIX, criar o perfil com `umask=022` podia resultar em arquivo 0644. Um diretório existente com bits de grupo/outros era aceito sem inspeção. | Arquivos são criados sob `umask=0077`; diretórios existentes POSIX com bits de grupo/outros falham fechado. `testStoredProfileFilesHavePrivatePosixModeEvenInAnExistingDirectory` e `testStorageDirectoryPermissionsFailClosedOnPosixAndDeferToNtfsOnWindows`. |
| D9 — média, gravação interrompida e substituição | A escrita fazia uma chamada `fwrite`, ignorava o resultado de `fflush` e removia o arquivo anterior de mesmo ID antes do `rename` terminar. | Escrita em loop com verificação de flush; o novo arquivo é renomeado antes de remover o anterior. Falhas de escrita removem apenas o temporário próprio. |
| D10 — média, escritores concorrentes | O SHA P1 não serializava o inventário de perfis: processos podiam medir o limite antes de cada gravação e ultrapassar `maxProfiles`. Prova isolada contra a classe P1: o writer terminou enquanto outro processo mantinha o lock externo (resultado `true`). | `.profiler.lock` com `flock(LOCK_EX)` serializa writers e o lock é liberado pelo sistema quando o processo encerra. `testConcurrentWritersWaitForTheStoreLock` observa o filho esperando até liberar o lock. |
| D11 — média, varredura do diretório | `scandir()` materializava toda a listagem, ainda que `maxProfiles` fosse baixo. | `opendir/readdir` para no limite `max(64, maxProfiles * 4 + 32)`; diretório acima dele não é lido nem recebe gravação. Regressão `testAnOverfullDirectoryIsBoundedAndRejectsNewWrites`. |
| D12 — média, iterables e sessão | Iterables de chaves sem limite podiam ser infinitos. A sessão nativa também copiava todos os nomes via `array_keys()` antes do limite. | `Sanitizer::keys` e `SessionInspector` limitam a enumeração em 10 mil; a sessão nativa entrega um gerador lazy. `testSessionKeyEnumerationStopsAtItsResourceLimit` verifica exatamente 10 mil itens. |
| D13 — média, `Content-Type` e dados adulterados | Parâmetros de `Content-Type` eram preservados. Um arquivo JSON estruturalmente válido podia pôr mensagem de segredo em campo de exceção e ser mostrado, pois só o schema era conferido. | Guarda-se apenas media type validado; `Profile::fromArray()` re-redige todos os campos de texto ao carregar. `testContentTypeParametersAreNotStored` e `testTamperedStoredProfilesAreRedactedAgainWhenRead`. |

## Integrações e comportamento

- **Produção:** `APP_ENV=local` continua exigindo igualdade exata. A P1 já verificava valores ausentes, manipulados e produção; o P2 preservou a negação sem criar storage, header ou endpoint. Nenhum código de produção foi alterado.
- **Acesso:** endereços são normalizados como IP literal e comparados com `allowedClientIps`. Headers encaminhados são negados. Um proxy que remova todos os headers é indistinguível do peer direto; não se deve expor uma aplicação `APP_ENV=local` por proxy público.
- **SQL/PDO:** parâmetros vinculados não chegam ao profiler; queries preparadas, duração, erro e repetição seguem instrumentados. `PDO::exec()`, `PDO::query()` e falha em `prepare()` continuam fora da observação, como documentado. DataLayer e Events foram exercitados pela suíte de integração do pacote, sem alteração nas dependências.
- **HTTP:** a suíte cobre respostas HTML, JSON, vazias, binárias/comprimidas, erro, body sem `</body>`, stream não rebobinável, `Content-Length`, cabeçalhos, métodos e IDs. O Chrome cobriu páginas, toolbar, focus, navegação e ausência de JavaScript.
- **Contratos:** `Profiler`, `ProfilerConfig`, middleware, stores e integrações preservam suas assinaturas públicas. As mudanças de Fiber, limites e lock são internas.

## Evidências de qualidade e consumidor

**Execução local (Windows, PHP 8.5.13):**

- `composer validate --strict`: passou.
- `composer check`: passou; 106 testes, 830 asserções, lint de 34 arquivos, PHPStan máximo sem erros, `composer audit --locked` online sem avisos e exemplo funcional local/produção.
- Code Audit `scan --changed`: 17 arquivos, zero achados.
- Chrome real, cada largura `1920, 1440, 1024, 768, 430, 390, 360`: 102 asserções por largura, 714 no total, temas claro/escuro, viewport CSS efetivo, contraste, foco, Tab/Enter, ordem de foco, regiões/títulos, sem overflow, sem JavaScript e produção inerte.
- Uma medição local com 10 mil queries e 10 mil eventos: 187,715 ms incluindo gravação, arquivo de 1.180.620 bytes, 37.748.736 bytes de delta de pico e 294,273 ms para uma listagem resumida. É uma observação única desta máquina, não uma garantia de desempenho em outros ambientes.

**Consumidor Composer descartável diretamente do GitHub:**

- Repositório configurado: `https://github.com/gouveatech/profiler.git` (VCS). Composer Home/cache isolados; `COMPOSER_AUTH` removido do processo. Sem `path`, alias ou substituição de `vendor`.
- Resolveu `dev-main` no commit `f867487f0536888e874e024aa51f82e298ec05c8`; `source.reference` e `dist.reference` são ambos esse SHA. O dist foi baixado como ZIP do GitHub.
- 12 pacotes instalados: Core, HTTP, Logging, PSR e Nyholm; DataLayer, Events e PHPUnit ausentes.
- `composer validate --strict`, `composer audit --locked` online e `composer install --no-dev` passaram.
- Smoke de middleware, toolbar, página de perfil, integração Core Container e comportamento desabilitado passou com autoload padrão e depois com classmap autoritativo.

**CI pública:** run 51880792923 no SHA `f867487f0536888e874e024aa51f82e298ec05c8`, conclusão `success`, 29/29: qualidade em PHP 8.1–8.5 × Ubuntu/Windows; runtime mínimo em PHP 8.1/8.5 × Ubuntu/Windows com os dois autoloads; Chrome real nas sete larguras × Ubuntu/Windows; Code Audit e git-meta.

## Limitações residuais

- Redação de texto livre é baseada em padrões; conteúdo arbitrário ou segredo em formato incomum ainda pode sobreviver. Não se declara proteção absoluta.
- `SessionInspector::native()` observa a `$_SESSION` do processo. Servidores com Fibers precisam fornecer chaves da sessão de cada request com `SessionInspector::fromKeys()` para preservar contexto/tenant.
- PHP portátil não inspeciona a ACL NTFS efetiva. No Windows, os arquivos herdam a ACL do pai; cabe ao app manter o diretório privado. No POSIX, verificam-se os bits de grupo/outros; ACL POSIX adicionais não são inspecionadas.
- A verificação de symlinks é feita antes das operações; um atacante local capaz de trocar componentes do path simultaneamente ainda pode explorar uma corrida de filesystem. PHP não fornece uma solução uniforme de operações relativas a descritor em Windows e POSIX. O diretório deve ser privado.
- A bateria de Chrome não é certificação WCAG, teste físico nem validação com tecnologia assistiva.
- Nenhum pacote foi publicado no Packagist; não houve tag, Release ou alteração de produção, conforme o limite da P2.

## Governança e próximos passos

- O SHA P2 é `f867487f0536888e874e024aa51f82e298ec05c8`. Commit feito com a identidade autorizada; `git-meta` registrou zero achados. Push normal para `main`; sem force push.
- A seção 35 do catálogo ADM registra Profiler como **P2 aprovada para release** no commit `9dcca1f9b15e9d8b4d9ba05f40e90246cdb48ddb`; a seção 34 de Generators permanece intocada e o total é 43 pacotes.
- Próxima fase é P3/P4 de release; esta auditoria não cria tag nem publica pacote.
