<?php

namespace App;

/**
 * Tipos das colunas dos quadros. As personalizadas usam os tipos do Monday que o Metrics edita; Sprint, Epic e Demand
 * existem só nas colunas fixas (relações da própria task).
 */
enum BoardColumnType: string
{
    case Text = 'text';
    case LongText = 'long_text';
    case Number = 'number';
    case Date = 'date';
    case Status = 'status';
    case People = 'people';
    case Checkbox = 'checkbox';
    case Link = 'link';
    case Email = 'email';
    case Phone = 'phone';
    case Timeline = 'timeline';
    case Tags = 'tags';
    case Sprint = 'sprint';
    case Epic = 'epic';
    case Demand = 'demand';

    public function label(): string
    {
        return match ($this) {
            self::Text => 'Texto',
            self::LongText => 'Texto longo',
            self::Number => 'Número',
            self::Date => 'Data',
            self::Status => 'Status (uma opção)',
            self::People => 'Pessoas',
            self::Checkbox => 'Caixa de seleção',
            self::Link => 'Link',
            self::Email => 'E-mail',
            self::Phone => 'Telefone',
            self::Timeline => 'Período',
            self::Tags => 'Etiquetas (várias opções)',
            self::Sprint => 'Sprint',
            self::Epic => 'Épico',
            self::Demand => 'Demanda',
        };
    }

    /** Status e etiquetas guardam rótulos de uma lista de opções com cores. */
    public function hasOptions(): bool
    {
        return in_array($this, [self::Status, self::Tags], true);
    }

    /** Valor guardado como lista (etiquetas e pessoas). */
    public function isList(): bool
    {
        return in_array($this, [self::Tags, self::People], true);
    }

    public function isSystemOnly(): bool
    {
        return in_array($this, [self::Sprint, self::Epic, self::Demand], true);
    }

    /**
     * Tipos disponíveis para as colunas personalizadas.
     *
     * @return list<self>
     */
    public static function custom(): array
    {
        return array_values(array_filter(self::cases(), fn (self $type): bool => ! $type->isSystemOnly()));
    }

    /**
     * Mudança de tipo que preserva os valores já preenchidos: qualquer valor simples vira texto, texto e texto longo se
     * trocam, e status vira etiquetas (o rótulo vira uma lista de um item). As demais só valem com a coluna vazia.
     */
    public function convertsTo(self $target): bool
    {
        if ($this === $target) {
            return true;
        }
        $scalar = [self::Text, self::LongText, self::Number, self::Date, self::Status, self::Link, self::Email, self::Phone];

        return (in_array($target, [self::Text, self::LongText], true) && in_array($this, $scalar, true))
            || ($this === self::Status && $target === self::Tags);
    }
}
