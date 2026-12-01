<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Preferências de notificação de uma pessoa, guardadas em users.notification_settings. Sem nada salvo, as notificações
 * ficam desligadas. O sininho (Plataforma) traz as tasks em que a pessoa está envolvida; o e-mail pode trazer só essas
 * ou todas as tasks do quadro Tarefas, a cada alteração ou num resumo diário.
 */
final class NotificationPreferences
{
    public const CHANNEL_PLATFORM = 'platform';

    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_BOTH = 'both';

    public const SCOPE_INVOLVED = 'involved';

    public const SCOPE_ALL = 'all';

    public const FREQUENCY_EACH = 'each';

    public const FREQUENCY_DAILY = 'daily';

    /** Horários do resumo diário, no fuso de São Paulo. */
    public const DIGEST_HOURS = [8, 12, 18];

    /** Tipos de aviso que a pessoa liga e desliga. */
    public const EVENTS = ['status', 'changes', 'comments', 'assigned', 'ceremonies'];

    public const TIMEZONE = 'America/Sao_Paulo';

    /**
     * @param  array<string, bool>  $events
     */
    public function __construct(
        public readonly bool $enabled = false,
        public readonly string $channel = self::CHANNEL_PLATFORM,
        public readonly array $events = ['status' => true, 'changes' => true, 'comments' => true, 'assigned' => true, 'ceremonies' => true],
        public readonly string $emailScope = self::SCOPE_INVOLVED,
        public readonly string $emailFrequency = self::FREQUENCY_EACH,
        public readonly int $digestHour = 8,
        public readonly bool $emailComments = true,
        public readonly ?Carbon $enabledAt = null,
        public readonly ?Carbon $lastDigestAt = null,
    ) {}

    /**
     * @param  array<string, mixed>|null  $settings
     */
    public static function fromArray(?array $settings): self
    {
        $settings ??= [];
        $digestHour = (int) ($settings['digest_hour'] ?? 8);
        $events = [];
        foreach (self::EVENTS as $event) {
            $events[$event] = (bool) ($settings['events'][$event] ?? true);
        }

        return new self(
            enabled: (bool) ($settings['enabled'] ?? false),
            channel: in_array($settings['channel'] ?? null, [self::CHANNEL_PLATFORM, self::CHANNEL_EMAIL, self::CHANNEL_BOTH], true) ? $settings['channel'] : self::CHANNEL_PLATFORM,
            events: $events,
            emailScope: ($settings['email_scope'] ?? null) === self::SCOPE_ALL ? self::SCOPE_ALL : self::SCOPE_INVOLVED,
            emailFrequency: ($settings['email_frequency'] ?? null) === self::FREQUENCY_DAILY ? self::FREQUENCY_DAILY : self::FREQUENCY_EACH,
            digestHour: in_array($digestHour, self::DIGEST_HOURS, true) ? $digestHour : 8,
            emailComments: (bool) ($settings['email_comments'] ?? true),
            enabledAt: isset($settings['enabled_at']) ? Carbon::parse($settings['enabled_at']) : null,
            lastDigestAt: isset($settings['last_digest_at']) ? Carbon::parse($settings['last_digest_at']) : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'channel' => $this->channel,
            'events' => $this->events,
            'email_scope' => $this->emailScope,
            'email_frequency' => $this->emailFrequency,
            'digest_hour' => $this->digestHour,
            'email_comments' => $this->emailComments,
            'enabled_at' => $this->enabledAt?->toIso8601String(),
            'last_digest_at' => $this->lastDigestAt?->toIso8601String(),
        ];
    }

    /**
     * Nova versão das preferências, preservando a data em que foram ligadas (só as mudanças a partir dela são avisadas).
     *
     * @param  array<string, mixed>  $changes
     */
    public function with(array $changes): self
    {
        $merged = self::fromArray([...$this->toArray(), ...$changes]);
        $enabledAt = $merged->enabled ? ($this->enabled && $this->enabledAt ? $this->enabledAt : now()) : null;

        return self::fromArray([...$merged->toArray(), 'enabled_at' => $enabledAt?->toIso8601String()]);
    }

    public function wantsPlatform(): bool
    {
        return $this->enabled && $this->channel !== self::CHANNEL_EMAIL;
    }

    public function wantsEmail(): bool
    {
        return $this->enabled && $this->channel !== self::CHANNEL_PLATFORM;
    }

    public function wantsImmediateEmail(): bool
    {
        return $this->wantsEmail() && $this->emailFrequency === self::FREQUENCY_EACH;
    }

    public function wantsDigest(): bool
    {
        return $this->wantsEmail() && $this->emailFrequency === self::FREQUENCY_DAILY;
    }

    public function wantsEvent(string $event): bool
    {
        return $this->enabled && ($this->events[$event] ?? false);
    }

    public function emailsAllTasks(): bool
    {
        return $this->emailScope === self::SCOPE_ALL;
    }

    /** Mudança anterior ao momento em que a pessoa ligou as notificações não é avisada. */
    public function covers(Carbon $occurredAt): bool
    {
        return $this->enabled && ($this->enabledAt === null || $occurredAt->greaterThanOrEqualTo($this->enabledAt));
    }
}
