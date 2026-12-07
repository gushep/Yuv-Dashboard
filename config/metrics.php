<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Espelho Metrics → Monday
    |--------------------------------------------------------------------------
    |
    | Durante a transição para as tasks próprias do Metrics, as outras áreas
    | ainda olham o Monday. Ligado, cada mudança feita no Metrics (ou pelo
    | formulário) numa task é levada ao card correspondente pela fila: campos
    | alterados, criação do card, arquivamento e comentários. Desligado por
    | padrão.
    |
    */

    'mirror_to_monday' => (bool) env('METRICS_MIRROR_TO_MONDAY', false),

    /*
    |--------------------------------------------------------------------------
    | Fonte das tasks, dos indicadores e da entrada de demandas
    |--------------------------------------------------------------------------
    |
    | "monday" (padrão): os botões Nova Demanda e Novo Ticket criam o card no
    | Monday, como sempre. "metrics": indicadores leem as tasks próprias,
    | Nova Demanda entra no Funil e Novo Ticket em Tarefas/sprint atual
    | (app/Services/TaskIntake.php); com o espelho ligado, ela é levada ao
    | Monday pela fila. As ferramentas do MCP também passam a ler e gravar nas
    | tasks próprias (Funil, Backlog e Tarefas).
    |
    */

    'tasks_source' => env('METRICS_TASKS_SOURCE', 'metrics'),

    /*
    |--------------------------------------------------------------------------
    | Sincronização Monday → Metrics
    |--------------------------------------------------------------------------
    |
    | Na convivência, quem ainda edita no Monday continua alimentando as tasks
    | próprias: ligado, o metrics:pull-monday roda a cada 15 minutos e traz
    | os cards alterados, os arquivados, os comentários e o histórico do log,
    | com eventos de origem "monday" e sem espelhar de volta. Se o campo foi
    | alterado no Metrics depois da última alteração no Monday, fica o valor
    | do Metrics. Desligado por padrão (o agendamento não roda).
    |
    */

    'pull_from_monday' => (bool) env('METRICS_PULL_FROM_MONDAY', false),

];
