<?php

namespace App\Services\ParticipantAuth;

enum Provider: string
{
    case Telegram = 'telegram';
    case VK = 'vk';

    public function label(): string
    {
        return match ($this) {
            self::Telegram => 'Telegram',
            self::VK => 'ВКонтакте',
        };
    }

    public function loginLabel(): string
    {
        return 'Войти через '.$this->label();
    }

    public function isConfigured(): bool
    {
        return $this->clientId() !== ''
            && str_starts_with($this->redirectUri(), 'https://')
            && ($this !== self::Telegram || $this->clientSecret() !== '');
    }

    public function clientId(): string
    {
        return (string) config("services.participant_oauth.{$this->value}.client_id");
    }

    public function clientSecret(): string
    {
        return (string) config("services.participant_oauth.{$this->value}.client_secret");
    }

    public function redirectUri(): string
    {
        return (string) config("services.participant_oauth.{$this->value}.redirect_uri");
    }
}
