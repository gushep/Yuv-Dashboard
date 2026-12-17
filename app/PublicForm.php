<?php

namespace App;

use App\Services\TaskIntake;
use App\Support\TaskStatuses;

/**
 * Formulários públicos (sem login) que substituem os formulários do Monday. Criam a task no Funil de Demandas com
 * status "Novo" (o chamado de suporte, com as tasks no Metrics, vai a Tarefas como o Novo Ticket: "A fazer" na sprint
 * atual); o tipo da task diz de qual formulário ela veio. O Roadmap, que no Monday tinha um quadro próprio
 * alimentado por formulário, entra no Funil com o tipo "Roadmap", para passar pela mesma triagem das demais demandas.
 *
 * As perguntas e as opções espelham as colunas dos quadros Funil de Demandas e Roadmap do Monday. Os campos com coluna
 * na task (título, solicitante, cliente, prioridade, descrição e requisitos) vão para ela; os demais entram no fim da
 * descrição, como "Respostas do formulário".
 *
 * @phpstan-type FormField array{key: string, label: string, kind: string, required: bool, hint?: string, options?: list<string>, max?: int}
 */
enum PublicForm: string
{
    case Demand = 'demanda';
    case Support = 'suporte';
    case Roadmap = 'roadmap';

    /** Status com que toda task de formulário nasce no Funil (a Triagem); o chamado de suporte nasce "A fazer". */
    public const STATUS = TaskStatuses::NEW;

    /** Quantidade máxima de anexos por envio (cada um até TaskAttachment::PUBLIC_MAX_KILOBYTES). */
    public const MAX_ATTACHMENTS = 5;

    /** Extensões aceitas nos anexos: imagens, vídeos curtos, PDF, planilhas, documentos e texto. */
    public const ATTACHMENT_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'pdf', 'txt', 'csv', 'log', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'mp4', 'mov', 'webm', 'zip'];

    private const MODULES = ['Vídeo', 'Rastreamento', 'Telemetria', 'Cadastro', 'Comandos', 'Relatórios', 'App', 'Outro'];

    /**
     * Quadro em que a task nasce: o Funil, menos o chamado de suporte com `metrics.tasks_source` = "metrics", que vai
     * a Tarefas como o botão Novo Ticket (TaskIntake::submitSupportForm).
     */
    public function board(): TaskBoard
    {
        return $this === self::Support && TaskIntake::usesMetrics() ? TaskBoard::Tasks : TaskBoard::Funnel;
    }

    /** Tipo gravado na task, que identifica o formulário de origem. */
    public function taskType(): string
    {
        return match ($this) {
            self::Demand => 'Demanda',
            self::Support => 'Suporte',
            self::Roadmap => 'Roadmap',
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::Demand => 'Nova demanda',
            self::Support => 'Chamado de suporte',
            self::Roadmap => 'Sugestão para o Roadmap',
        };
    }

    public function intro(): string
    {
        return match ($this) {
            self::Demand => 'Peça uma funcionalidade nova, uma melhoria ou um relatório. O time de produto analisa cada pedido e responde pelo e-mail informado.',
            self::Support => 'Algo não está funcionando como deveria? Conte o que aconteceu com o máximo de detalhes. O time de suporte acompanha cada chamado.',
            self::Roadmap => 'Sugira uma iniciativa para o Roadmap do produto. Explique o objetivo e o problema que ela resolve.',
        };
    }

    /** Título do aviso no sininho de quem acompanha o Funil. */
    public function noticeTitle(): string
    {
        return match ($this) {
            self::Demand => 'Nova demanda pelo formulário',
            self::Support => 'Novo chamado de suporte pelo formulário',
            self::Roadmap => 'Nova sugestão de Roadmap pelo formulário',
        };
    }

    /**
     * Perguntas do formulário, na ordem da tela.
     *
     * @return list<FormField>
     */
    public function fields(): array
    {
        $requester = [
            ['key' => 'requester_name', 'label' => 'Seu nome', 'kind' => 'text', 'required' => true, 'max' => 120],
            ['key' => 'requester_email', 'label' => 'Seu e-mail', 'kind' => 'email', 'required' => true, 'max' => 255, 'hint' => 'Usado para dar retorno sobre o pedido.'],
        ];

        return match ($this) {
            self::Demand => [
                ['key' => 'title', 'label' => 'Título', 'kind' => 'text', 'required' => true, 'max' => 255, 'hint' => 'Um resumo em poucas palavras.'],
                ...$requester,
                ['key' => 'client', 'label' => 'Cliente', 'kind' => 'text', 'required' => true, 'max' => 255, 'hint' => 'Quem pediu ou quem ganha com a demanda. Use "Interno" se for da própria Yuv.'],
                ['key' => 'origin', 'label' => 'Origem', 'kind' => 'select', 'required' => true, 'options' => ['Cliente', 'CS', 'Suporte', 'Produto', 'Negócio', 'Comercial', 'Interno']],
                ['key' => 'category', 'label' => 'Tipo', 'kind' => 'select', 'required' => true, 'options' => ['Feature', 'Melhoria', 'Relatório', 'Ideia', 'Homologação'], 'hint' => 'Erro no sistema? Abra um chamado de suporte.'],
                ['key' => 'module', 'label' => 'Módulo', 'kind' => 'select', 'required' => true, 'options' => self::MODULES],
                ['key' => 'priority', 'label' => 'Impacto', 'kind' => 'select', 'required' => true, 'options' => ['Baixa', 'Média', 'Alta', 'Muito Alta', 'Crítico']],
                ['key' => 'affected', 'label' => 'Quem é afetado?', 'kind' => 'checkboxes', 'required' => true, 'options' => ['Base Toda', 'Revendedores', 'Clientes', 'Motoristas', 'Acesso de Gestor', 'Filiais', 'Apenas o cliente em questão']],
                ['key' => 'motivation', 'label' => 'Motivação da demanda para o negócio', 'kind' => 'select', 'required' => true, 'options' => ['Novos Clientes', 'Expansão', 'Retenção', 'Eficiência de produto', 'Obrigação legal ou contratual', 'Nenhum impacto direto']],
                ['key' => 'mrr', 'label' => 'Possível MRR', 'kind' => 'select', 'required' => false, 'options' => ['Até R$1K', 'R$1K - R$5K', 'R$5K - R$15K', 'Acima de R$15K', 'Sem receita direta']],
                ['key' => 'description', 'label' => 'Descrição da demanda', 'kind' => 'textarea', 'required' => true, 'max' => 5000, 'hint' => 'O que precisa ser feito e por quê.'],
                ['key' => 'solution', 'label' => 'Solução proposta', 'kind' => 'textarea', 'required' => false, 'max' => 5000],
                ['key' => 'requirements', 'label' => 'Requisitos', 'kind' => 'textarea', 'required' => false, 'max' => 5000],
            ],
            self::Support => [
                ['key' => 'title', 'label' => 'Assunto', 'kind' => 'text', 'required' => true, 'max' => 255, 'hint' => 'Ex.: "Relatório de viagens não carrega".'],
                ...$requester,
                ['key' => 'client', 'label' => 'Cliente', 'kind' => 'text', 'required' => true, 'max' => 255],
                ['key' => 'module', 'label' => 'Módulo', 'kind' => 'select', 'required' => true, 'options' => self::MODULES],
                ['key' => 'priority', 'label' => 'Urgência', 'kind' => 'select', 'required' => true, 'options' => ['Baixa', 'Média', 'Alta', 'Crítica'], 'hint' => 'Crítica: a operação do cliente está parada.'],
                ['key' => 'description', 'label' => 'O que aconteceu?', 'kind' => 'textarea', 'required' => true, 'max' => 5000, 'hint' => 'Passo a passo para reproduzir, desde quando acontece e quem é afetado.'],
            ],
            self::Roadmap => [
                ['key' => 'title', 'label' => 'Iniciativa', 'kind' => 'text', 'required' => true, 'max' => 255],
                ...$requester,
                ['key' => 'client', 'label' => 'Cliente', 'kind' => 'text', 'required' => false, 'max' => 255, 'hint' => 'Se a iniciativa atende um cliente específico.'],
                ['key' => 'priority', 'label' => 'Prioridade', 'kind' => 'select', 'required' => true, 'options' => ['Baixa', 'Média', 'Alta', 'Crítica']],
                ['key' => 'desired_date', 'label' => 'Data desejada', 'kind' => 'date', 'required' => false],
                ['key' => 'description', 'label' => 'Objetivo e problema que resolve', 'kind' => 'textarea', 'required' => true, 'max' => 5000],
                ['key' => 'requirements', 'label' => 'Requisitos', 'kind' => 'textarea', 'required' => false, 'max' => 5000],
            ],
        };
    }
}
