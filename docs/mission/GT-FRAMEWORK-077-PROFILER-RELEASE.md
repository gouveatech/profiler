# GT-FRAMEWORK-077 — Profiler v0.1.0: release e homologação Packagist (P3/P4)

**Retomada**
- Feito e provado: tag `v0.1.0` → `f8839ac`, Release com ZIP+SHA-256, Packagist com webhook único funcional, published.yml 28/28, integridade quádrupla idêntica (54 arquivos).
- Decisões fechadas: o script de inércia em produção do published.yml fica em `.github/published/` (fora da tag); testes, scripts e exemplo vêm da própria tag.
- Bloqueio atual: nenhum.
- Próximo passo: nenhum na biblioteca; catálogo ADM seção 35 atualizado (ver §11).

**Veredito: PROFILER v0.1.0 PUBLICADO E HOMOLOGADO NO PACKAGIST.**

## 1. Entradas

| Item | Valor |
|---|---|
| SHA funcional aprovado na P2 (075, Capivara) | `f867487f0536888e874e024aa51f82e298ec05c8` (CI 51880792923, 29/29) |
| Relatório P2 | `bb30bfb8b70867162033a3a0b639e3db32ab80ea` (CI 51882510946, 29/29) |
| Contrato | PHP `>=8.1 <8.6`, `ext-json`, Core/HTTP/Logging `^0.1.0`, PSR-7/15/17; DataLayer e Events opcionais |

## 2. Preparação documental

Commit `f8839acbdabd4259da7ab17e3b05aca799cc6e21` "chore(release): prepare Profiler 0.1.0". Ele altera somente:
- **README.md:** versão atual e instalação `^0.1`. A frase "one request at a time per profiler instance", desatualizada desde a correção D4 de Fibers, passou a dizer "per execution context". Entraram as limitações obrigatórias: redação de texto livre por padrões, sessão nativa, ACL NTFS, corrida residual de filesystem, proxy público e WCAG.
- **CHANGELOG.md:** seção 0.1.0 com os 13 achados da P2.
- **SECURITY.md:** versões suportadas e limites declarados.
- **docs/RELEASE-NOTES-v0.1.0.md:** arquivo novo.

Diff funcional `f867487..f8839ac` restrito a composer.json, composer.lock, src, resources, examples, tests, scripts,
phpunit.xml.dist, phpstan.neon.dist, .gitattributes e .github: **vazio**. O release.yml reverifica esse diff em CI
antes de publicar. `composer check` local: 106 testes/830 asserções, PHPStan máximo sem erros e audit sem advisories.
CI do commit preparatório: 51941318485, 29/29.

## 3. Tag e GitHub Release

| Item | Valor |
|---|---|
| Tag | `v0.1.0`, anotada, objeto `6f88d562db6de24f9e0e59adf73fb236a1adf99e` → commit `f8839ac` |
| Tagger | Angelo Gouvea (noreply); git-meta `f867487..v0.1.0`: 0 achados |
| Workflow | `.github/workflows/release.yml` (commit `7a20a3f`, CI 51941643870 29/29); run 51941816489 success |
| Release | id 498344067, publicada 2026-12-26T11:34:22Z, draft=false, prerelease=false, única release |
| ZIP | `gouveatech-profiler-v0.1.0.zip`, 120826 bytes, SHA-256 `bff5e62c2634509997bcac4d802b6cc8b087e3592c9e75ae5a2ec0388a54a3c0` (`sha256sum -c` OK) |
| Checksum | `gouveatech-profiler-v0.1.0.zip.sha256`, 97 bytes |

O push seguinte (`a2a023a`) disparou o release.yml outra vez (run 51942775447, success). A release continuou
única e os assets mantiveram o `updated_at` de 11:34, comprovando o caminho idempotente.

## 4. As seis evidências P4

1. **Cadastro público:** https://packagist.org/packages/gouveatech/profiler, enviado pela sessão do proprietário, sem token novo. Os nomes semelhantes são de outros vendors; não é fork.
2. **Versão indexada no SHA correto:** v0.1.0 tem source.reference = dist.reference = `f8839acbdabd4259da7ab17e3b05aca799cc6e21`, dist zipball do GitHub e o `require` idêntico ao composer.json. Só existem `v0.1.0` e `dev-main`.
3. **Auto-update:** a página do pacote mostra "auto-updated", após o GitHub Hook Sync.
4. **Webhook único e sincronização observada:** um único hook, id 730110138, `https://packagist.org/api/github` (push, repository_advisory); a lista informa "Last delivery was successful.". O push normal de `a2a023a16df721cafb8eeff6ee5aad95e34fc8e0` chegou ao dev-main do Packagist em cerca de 20 s, igual a `git ls-remote origin main`, sem atualização manual.
5. **Instalação Composer pública:** consumidor limpo com `composer require gouveatech/profiler:0.1.0`, sem `repositories`, path, VCS, alias ou dev-main. Ver §5.
6. **Integridade:** ver §7.

## 5. Consumidor público (local, Windows, PHP 8.5)

- **Runtime mínimo:**
  - só `gouveatech/profiler` foi pedido, e vieram 12 pacotes: Core, HTTP, Logging, Nyholm PSR-7 e PSR-7-server (dependências do HTTP), PSR e o Profiler;
  - DataLayer, Events e PHPUnit ficaram ausentes;
  - `validate --strict` e `audit --locked` passaram limpos;
  - `scripts/minimal-runtime.php` da tag e `inert-check.php` passaram com autoload padrão e com classmap autoritativo.
- **Runtime completo** (DataLayer, Events, Nyholm, PHPUnit):
  - suíte da tag contra o vendor: **OK (106 testes, 830 asserções)** no autoload padrão e de novo no classmap autoritativo, com fail-on-skipped/warning/risky/deprecation;
  - `examples/basic.php`: local com rota, 3 queries (1 repetida), 1 evento e página 200; produção desabilitada, sem header nem toolbar, `/_profiler` → 404;
  - Chrome real a 390 px: 102 asserções (claro/escuro, teclado, sem JavaScript, produção inerte), com o CSS servido de `vendor/gouveatech/profiler/resources`.

## 6. Segurança verificada no pacote distribuído

`.github/published/inert-check.php` faz 51 asserções contra o pacote instalado do Packagist:
- **Igualdade exata `APP_ENV=local`:** o Profiler fica desabilitado em 8 casos: ausente, `production`, `staging`, vazio, `LOCAL`, ` local`, `local\0` e o nome `app_env`. Em todos não há store, header, toolbar nem diretório criado, e as páginas caem na aplicação (404 da própria aplicação).
- **Acesso externo recusado em local:** cliente externo; proxy loopback com `X-Forwarded-For` ou `Forwarded`; `X-Real-IP` forjado. Nenhum deles recebe header ou painel, nem cria storage.
- **Cliente permitido:** perfil gravado e servido. O nome do parâmetro aparece, mas os valores (`synthetic-secret-value`, `synthetic-token-value`) não constam na página nem no arquivo gravado.

As demais garantias da P2 foram verificadas pela suíte da tag executada contra o vendor:
- SQL e texto sensível: D2, redação SQL e comentários aninhados; T5.
- Entradas longas: D1, D2, D6 e D11/D12.
- JSON hostil: D3.
- Fibers: D4. Cabeçalhos de proxy: D5.
- Paths e tokens: D6. Symlink ancestral: D7, físico só no Linux.
- Permissões POSIX: D8, no Ubuntu.
- Escrita interrompida: D9. Escritores concorrentes: D10.
- Limite de diretório: D11. Enumeração de sessão: D12.
- Revalidação de perfis gravados: D13.

## 7. Integridade da distribuição

| Artefato | Arquivos | Resultado |
|---|---|---|
| `git archive v0.1.0` | 54 | referência |
| ZIP da Release | 54 | idêntico (`diff -r`) |
| Dist do Packagist (zipball, 120982 bytes, SHA-256 `b535e5efa350225ec6a850d7ddb82b9843050d2eef72d1c499ef6d83d7d7e396`) | 54 | idêntico |
| `vendor/gouveatech/profiler` do consumidor | 54 | idêntico |

Hash agregado (sha256 da lista ordenada de hashes por arquivo do archive):
`5910937d1770264f8e2f12b1d74c9e59e17ef8e7a4da65ebee82de33a2c218a9`.

## 8. Regressão publicada e CI

`published.yml` (commit `a2a023a`, run **51942503178**, **28/28 success**, todos os jobs em `a2a023a`):
- **published-suite**, PHP 8.1–8.5 × Ubuntu/Windows (10 jobs):
  - instala 0.1.0 do Packagist; confere o tipo e o alvo da tag e o lock source/dist;
  - compara `diff -r` entre o archive e o vendor;
  - roda a suíte da tag e o exemplo nos dois autoloads; publica o JUnit como artefato.
- **published-browser**, Ubuntu/Windows × 1920/1440/1024/768/430/390/360 (14 jobs): `scripts/browser-check.php` da tag com o pacote do Packagist, sem `src` nem `resources` locais. Inclui o servidor de produção sem toolbar, sem header e com 404 da aplicação.
- **published-minimal**, Ubuntu/Windows × PHP 8.1/8.5 (4 jobs): só o Profiler, com DataLayer, Events e PHPUnit ausentes; `minimal-runtime.php` e `inert-check.php` nos dois autoloads.

CI do mesmo HEAD: 51942503235, 29/29.

## 9. Metadados GitHub (padrão 069)

- Homepage: `https://packagist.org/packages/gouveatech/profiler` (antes vazio; a URL responde 200).
- Preservados: a descrição, os 8 tópicos, a visibilidade pública, o branch `main` e as seções Releases/Packages.

## 10. Limitações reais (documentadas no README e nas release notes)

- A redação de texto livre é baseada em padrões; não se declara proteção absoluta.
- O ambiente local não deve ser exposto por proxy público: um proxy que remove os cabeçalhos é indistinguível do cliente direto.
- `SessionInspector::native()` usa a sessão do processo; ambientes com Fibers precisam fornecer o contexto com `fromKeys()`.
- A ACL NTFS depende da configuração do diretório pai; no POSIX só os bits de grupo/outros são verificados.
- Persiste uma corrida residual de filesystem por atacante local que troque componentes do path.
- Não há certificação WCAG nem testes em aparelho físico ou com leitor de tela.
- Só statements preparados via PDO são cronometrados.

## 11. Auditoria e catálogo

- Code Audit em cada arquivo commitado: 0 achados. git-meta antes de cada push e da tag: 0 achados.
- Sem force push, sem mover tags, sem credenciais novas. Identidade LAB-ADAG\User; nenhuma anomalia de propriedade.
- Catálogo ADM: seção 35 atualizada para v0.1.0 publicado e homologado; total Packagist 44 → **45**.
