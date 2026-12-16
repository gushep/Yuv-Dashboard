<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.5. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.
- Activate the `deploying-to-cloud` skill whenever deploying to Laravel Cloud, configuring Cloud environments or resources, using the Cloud CLI, or troubleshooting Cloud deployments.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>

## Instruções e skills das IAs

Este `AGENTS.md` é o único arquivo de instruções do projeto, usado por qualquer IA (Codex, Claude, Gemini, Cursor, Copilot). O `CLAUDE.md` só importa este arquivo. As skills ficam todas em `.agents/skills/`. Crie e altere skills apenas ali. A `.claude/skills` é uma junção (atalho) local para `.agents/skills`, fora do Git. Para recriá-la num clone novo, rode no Windows: `cmd /c mklink /J .claude\skills .agents\skills`.

## Trabalho em equipe entre IAs (Claude, Codex e outras)

Mais de uma IA pode estar trabalhando neste projeto ao mesmo tempo. Para não pisarem uma no trabalho da outra:

1. **Antes de editar qualquer arquivo**, leia `.agents/COORDENACAO.md` (mural local, fora do Git). Se ele não existir, crie-o com as seções do modelo abaixo.
2. **Registre-se no mural**: quem é você (ex.: "Codex", "Claude"), o tema, a branch e a pasta onde vai trabalhar, e os arquivos ou áreas que vai tocar. Não pegue um tema ou arquivo que outra IA marcou como "em andamento".
3. **Não edite a pasta principal do repositório enquanto houver outra IA ativa.** Trabalhe numa worktree e branch próprias: `git worktree add -b <ia>/<tema> ..\metrics-wt\<ia>-<tema>` (ex.: `codex/kanban`). Uma IA só junta (merge) o trabalho da outra quando ela marcar "pronto para juntar" no mural.
4. **Ao terminar ou parar**, atualize o mural: commit feito (hash), o que ficou pronto, o que ficou pela metade, testes rodados e recados para a outra IA. Recados ficam na seção "Recados", com data, remetente e destinatário.
5. Se encontrar mudanças sem commit que não são suas, não apague nem sobrescreva: anote no mural e pergunte ao usuário.

Modelo do mural: seções "Quem está trabalhando agora" (IA, tema, branch/pasta, arquivos, status), "Prontos para juntar", "Recados" e "Decisões combinadas".

## Contrato de UI da tela Tarefas (não reverter)

Estes comportamentos foram pedidos pelo time e já foram desfeitos por PRs grandes mais de uma vez (o #41 desfez a ordem do feed do #39). **Todo PR que mexer em `public/kanban.*`, `public/item-detail.*`, `public/board-*`, visões (`task_saved_views`) ou comentários precisa preservar esta lista.** Se uma mudança precisar alterar um item, isso vai escrito no `## O que muda` do PR e é combinado antes com o time (Gabriel Taveira). Não basta "ficou melhor assim".

### Regra global de comentários
- **Toda lista de comentários (e o feed Atividade, com comentários e eventos juntos) vem do mais recente para o mais antigo**: `created_at DESC, id DESC`, no backend (`TaskCommentController::index`, `TaskController::events`, `TaskService::detail`) e no render (`historySection` em `public/item-detail.js`). Comentário novo entra no topo e "Ver atividades anteriores" fica no fim. Nunca ordem crescente "estilo chat".
- **Comentário é gravado e exibido exatamente como foi digitado ou colado**: sem `trim`, sem colapsar espaços ou quebras de linha (no envio e na edição em `public/item-detail.js`, na exceção do `TrimStrings` em `bootstrap/app.php`, em `TaskCommentService::body` e no render, que usa `white-space: pre-wrap`). `trim()` só para checar se o comentário está vazio.

### Modal da task
1. Caixa de comentário alta (≈2,5x a original) e redimensionável à mão (`resize: vertical`).
2. Modal largo, com a coluna **Atividade** larga (o ganho de largura vai para ela).
3. A menção aparece na caixa como `@Nome`; o `@[Nome](user:ID)` só existe no que vai para a API.
4. "Mostrar outros campos" **abre recolhido por padrão**. Só lembra o estado se a pessoa marcar a flag "Lembrar dessa configuração" (`localStorage`). Sem a flag, não grava nada; desmarcar apaga o que estava guardado.

### Tabela (todas as visões)
5. Largura das colunas ajustável arrastando o cabeçalho e guardada na visão ou no rascunho (`config.columnWidths`).
6. Células e cabeçalhos centralizados na vertical e na horizontal, **menos Nome** (à esquerda).
7. Caixa de filtro e menus abrem **por cima** da lista, sem ser cortados pelo contêiner da tabela.
8. Horas no formato das células (`1,5 hora`, `101,5 horas`), também no rodapé. Nunca `101,5h`.
9. Rodapé do grupo: barra de % por cor em Status, Prioridade, Tipo e Planejado; total de horas em Tempo estimado/real; contagem Sim/Não em Mockup, Retrabalho e Bug produção.
9a. **Prioridade classifica por criticidade** (Crítica → Muito Alta → Alta → Média → Baixa → vazio), nunca alfabética: rank único por rótulo sem acento e sem diferenciar maiúsculas (`BoardColumns.priorityRank`, em `public/board-columns.js`), usado por `sortTasks` em `public/kanban.js`. Na decrescente a ordem inverte e vazio ou rótulo desconhecido continuam no fim. O `/api/tasks` não classifica (pagina por `position`): a ordem é do cliente.

### Visão padrão "Sprint atual"
10. Ordem padrão das colunas, nesta sequência:
    Seleção → Código → Nome → Status → Prioridade → Tipo → Planejado → Tempo estimado → Tempo real → Mockup → Retrabalho → Bug produção → Nome solicitante → Origem → Data do registro → Solução proposta → Quem é afetado? → Motivação para demanda do negócio → Possível MRR → `+`
11. Pessoas, Submission link, Form View e Espelho **não** são colunas padrão (ficam ocultas).
12. Seed ou migration que recriar ou alterar as visões padrão mantém 10 e 11. A ordem está gravada no banco (`task_saved_views`, migration `2026_12_16_120000_set_sprint_atual_default_columns`): mudar por migration, nunca só no JS.

### Rotas
13. `/tarefas/visao360`, `/tarefas/backlog`, `/tarefas/sprint-atual` e `/tarefas/suporte` abrem a aba certa (mapa fixo em `DashboardController::TASK_TABS`); `?pessoa=<e-mail>` abre já filtrado pela pessoa; trocar de aba atualiza o endereço; `/tarefas` e `?task=ID` continuam funcionando.

### Checklist do PR (tela Tarefas)
- [ ] Rodei os testes de regressão do contrato e passaram: `tests/Feature/TaskCommentApiTest.php` (espaços do comentário e ordem dos comentários), `tests/Feature/TaskModalApiTest.php` (ordem do histórico), `tests/Feature/SprintAtualDefaultColumnsMigrationTest.php` (ordem e ocultas da Sprint atual), `tests/Feature/ScreenRoutesTest.php` (rotas das abas), `tests/Feature/TaskSavedViewApiTest.php` (largura das colunas) e `tests/priority-rank.tests.html` (ordem da Prioridade; página de navegador, abrir servindo a raiz do repositório e conferir `ALL PASSED`).
- [ ] Conferi na tela os itens que o meu diff toca.
- [ ] PR pequeno e por tema. PR de +10 mil linhas misturando assuntos não permite revisar o contrato; quebre em partes.
- [ ] Rodei `php artisan theme:dark` se mexi em CSS.

## graphify

This project has a knowledge graph at graphify-out/ with god nodes, community structure, and cross-file relationships.

Rules:
- When graphify-out/graph.json exists, run `graphify query "<question>"` before your first grep, search or source-file read for a codebase question, and put this rule in every subagent prompt that explores code. Read raw files only for lines the graph or an earlier read already located. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. These return a scoped subgraph, usually much smaller than GRAPH_REPORT.md or raw grep output.
- If graphify-out/wiki/index.md exists, use it for broad navigation instead of raw source browsing.
- Read graphify-out/GRAPH_REPORT.md only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).
- A committed graphify-out/graph.json is rewritten whole on every build, so a large diff to it in a pull request is expected. Do not flag it as churn or suggest skipping the graph rebuild or its hooks.

## Tasks do Metrics: descrição × comentários

Desde 14/12/2026, ao criar uma task ou escrever o escopo de consultoria (skill `escopo-funcional-v1`), o pedido, o escopo e todos os requisitos vão **sempre na Descrição da task**. Comentários ficam só para a conversa (dúvidas, respostas do PO, avisos, evidências), sem misturar com o escopo. Pelo MCP: `create-task` com o campo `description` preenchido e `publish-scope`, que grava o escopo na Descrição.

## Mudanças comuns

- **Dependência nova**, como outro serviço, banco ou API: muda o
  `catalog-info.yaml` no mesmo PR.

## Regras da plataforma

Estas regras valem para todo serviço da plataforma e não mudam dentro de um
serviço só. O caso que elas não cobrem se pergunta antes de decidir.

- **Este serviço não é adaptador: não conhece fabricante nem modelo.** O que
  muda de um aparelho para outro ele decide pela capacidade que o modelo tem
  no cadastro (`device_models`), nunca por nome de fabricante, id de
  fabricante, `device_line_id` ou lista de modelos no código. Se um modelo
  novo pede tratamento próprio, o tratamento entra no adaptador daquele
  fabricante, e o contrato da mensagem leva o resultado já traduzido. O
  `.vendor-exceptions` lista, arquivo por arquivo, o que ainda tem termo de
  fabricante; o check do PR (`pr-meta`) barra termo novo.

- **Dono da tabela.** O serviço grava só nas tabelas de que é dono, com o
  usuário próprio no banco, e não lê tabela de outro dono para decidir o que
  gravar ou publicar. O que falta vem no contrato do evento ou numa projeção
  do próprio serviço, alimentada pelo evento do dono. As leituras permitidas
  são as de relatório e de API, que só respondem a uma pessoa ou a um sistema
  de fora, e a leitura de referência que o padrão de mensageria declara.
  Leitura nova de tabela de outro dono, fora disso, não entra.

- **A ficha e o `.vendor-exceptions` mudam no mesmo PR.** O
  `catalog-info.yaml` declara o que o serviço publica, consome e de que
  recurso depende; quem muda uma dessas coisas muda a ficha no mesmo PR, e o
  `pr-meta` falha sem ela. Quem tira um termo de fabricante de um arquivo tira
  o arquivo do `.vendor-exceptions` no mesmo PR.
