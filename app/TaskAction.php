<?php

namespace App;

/**
 * Ações sobre as tasks que a administração libera para cada pessoa (um conjunto único, sem quadro).
 */
enum TaskAction: string
{
    case View = 'view';
    case Create = 'create';
    case Edit = 'edit';
    case Move = 'move';
    case Archive = 'archive';
    case Delete = 'delete';
    case Comment = 'comment';

    public function label(): string
    {
        return match ($this) {
            self::View => 'Ver',
            self::Create => 'Criar',
            self::Edit => 'Editar',
            self::Move => 'Reordenar',
            self::Archive => 'Arquivar',
            self::Delete => 'Excluir',
            self::Comment => 'Comentar',
        };
    }

    /**
     * Ações de quem não tem "Atualizar cards" e não recebeu permissões próprias nas tasks: só ver e comentar.
     *
     * @return list<self>
     */
    public static function readOnlyDefaults(): array
    {
        return [self::View, self::Comment];
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $action): array => ['value' => $action->value, 'label' => $action->label()], self::cases());
    }
}
