<?php

namespace App\Livewire\Admin;

use App\Models\MessageScenario;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class MessageScenarios extends Component
{
    #[Locked]
    public ?int $scenarioId = null;

    public string $name = '';

    public string $event = MessageScenario::CONFIRMATION;

    public string $timing = 'immediate';

    public string $offset = '1';

    public string $localTime = '12:00';

    public string $template = '';

    public bool $enabled = true;

    public bool $editing = false;

    #[Computed]
    public function scenarios()
    {
        return MessageScenario::query()->orderBy('id')->get();
    }

    #[Computed]
    public function allowedPlaceholders(): array
    {
        $values = ['team', 'game', 'date', 'time', 'venue'];

        return $this->event === MessageScenario::AFTER_GAME ? [...$values, 'feedback_url'] : [...$values, 'players', 'url'];
    }

    public function create(): void
    {
        $this->reset(['scenarioId', 'name', 'event', 'timing', 'offset', 'localTime', 'template', 'enabled']);
        $this->resetErrorBag();
        $this->editing = true;
    }

    public function edit(int $id): void
    {
        $scenario = MessageScenario::findOrFail($id);
        $this->scenarioId = $scenario->id;
        $this->name = $scenario->name;
        $this->event = $scenario->event;
        $this->timing = $scenario->timing;
        $this->offset = (string) abs($scenario->offset);
        $this->localTime = $scenario->local_time ?? '12:00';
        $this->template = $scenario->template;
        $this->enabled = $scenario->enabled;
        $this->resetErrorBag();
        $this->editing = true;
    }

    public function updatedEvent(): void
    {
        $this->timing = $this->event === MessageScenario::CONFIRMATION ? 'immediate' : 'calendar';
        $this->offset = '1';
    }

    public function toggle(int $id): void
    {
        $scenario = MessageScenario::findOrFail($id);
        $scenario->update(['enabled' => ! $scenario->enabled]);
        if ($this->scenarioId === $id) {
            $this->enabled = $scenario->enabled;
        }
        unset($this->scenarios);
    }

    public function save(): void
    {
        $scenario = $this->scenarioId === null ? new MessageScenario : MessageScenario::findOrFail($this->scenarioId);
        if ($scenario->isStandardReminder()) {
            $this->timing = $scenario->timing;
            $this->offset = (string) abs($scenario->offset);
            $this->localTime = $scenario->local_time;
        }
        $timings = match ($this->event) {
            MessageScenario::REMINDER => ['minutes', 'calendar'],
            MessageScenario::AFTER_GAME => ['immediate', 'minutes', 'calendar'],
            default => ['immediate'],
        };
        $this->name = trim($this->name);
        $this->template = trim($this->template);
        $this->validate([
            'name' => 'required|string|max:255',
            'event' => ['required', Rule::in($scenario->default_key ? [$scenario->event] : array_keys(MessageScenario::EVENTS))],
            'timing' => ['required', Rule::in($timings)],
            'offset' => $this->timing === 'minutes' ? 'required|integer|between:1,43200' : 'required|integer|between:0,30',
            'localTime' => 'required_if:timing,calendar|date_format:H:i',
            'template' => 'required|string|max:2500',
        ]);
        preg_match_all('/\{([^{}]+)\}/u', $this->template, $variables);
        if (array_diff($variables[1], $this->allowedPlaceholders()) !== []) {
            $this->addError('template', 'В тексте есть подстановки, недоступные для этого события.');

            return;
        }

        $scenario->fill([
            'name' => $this->name, 'event' => $this->event, 'audience' => MessageScenario::AUDIENCES[$this->event],
            'timing' => $this->timing, 'offset' => $this->timing === 'immediate' ? 0 : (int) $this->offset * ($this->event === MessageScenario::REMINDER ? -1 : 1),
            'local_time' => $this->timing === 'calendar' ? $this->localTime : null, 'template' => $this->template,
            'enabled' => $this->enabled,
        ])->save();
        $this->editing = false;
        unset($this->scenarios);
    }

    public function render()
    {
        return view('livewire.admin.message-scenarios')->layoutData(['title' => 'Автоматические сообщения']);
    }
}
