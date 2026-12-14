<?php

namespace App\Livewire\Admin;

use App\Models\TeamSegmentationRule;
use App\Services\TeamSegmentation\Profiles;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

#[Layout('layouts.app')]
class TeamSegmentation extends Component
{
    public const LIFECYCLE_FIELDS = [
        'developing_games' => 'Сколько игр нужно для стадии «Развивающаяся»',
        'regular_games' => 'Сколько игр нужно для стадии «Постоянная»',
        'core_games' => 'Сколько игр нужно для стадии «Ядро сообщества»',
    ];

    public const ACTIVITY_FIELDS = [
        'cooling_days' => 'Остывающая после (суток)',
        'dormant_days' => 'Спящая после (суток)',
        'lost_days' => 'Потерянная после (суток)',
    ];

    public array $thresholds = [];

    #[Locked]
    public int $version;

    #[Locked]
    public ?array $preview = null;

    #[Locked]
    public ?string $previewKey = null;

    #[Locked]
    public ?string $notice = null;

    public function mount(): void
    {
        $this->cancel();
    }

    public function cancel(): void
    {
        abort_unless(auth('web')->check(), 403);
        $this->loadRules(TeamSegmentationRule::current());
        $this->updatedThresholds();
    }

    public function restoreDefaults(): void
    {
        abort_unless(auth('web')->check(), 403);
        $this->thresholds = TeamSegmentationRule::DEFAULTS;
        $this->updatedThresholds();
    }

    public function updatedThresholds(): void
    {
        $this->resetErrorBag();
        $this->reset('preview', 'previewKey', 'notice');
    }

    public function calculatePreview(Profiles $profiles): void
    {
        abort_unless(auth('web')->check(), 403);
        $this->updatedThresholds();
        $rules = $this->validatedRules();
        $this->preview = $profiles->preview($rules, $this->version);
        $this->previewKey = json_encode($rules->thresholds(), JSON_THROW_ON_ERROR);
    }

    public function save(Profiles $profiles): void
    {
        $staffId = auth('web')->id();
        abort_unless($staffId, 403);
        $rules = $this->validatedRules();
        $this->resetErrorBag();
        if ($this->previewKey !== json_encode($rules->thresholds(), JSON_THROW_ON_ERROR)) {
            $this->addError('preview', 'Обновите предпросмотр перед сохранением.');

            return;
        }

        try {
            $result = $profiles->apply($rules, $this->version, (int) $staffId);
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            $this->addError('save', 'Пересчёт не завершился. Сохранены прежние правила и сегменты. Попробуйте ещё раз.');

            return;
        }

        $this->updatedThresholds();
        $this->loadRules($result['rules']);
        $time = $result['rules']->changed_at->timezone(config('games.timezone'))->format('d.m.Y H:i:s');
        $this->notice = 'Пересчёт завершён '.$time.' (Улан-Удэ). Команд с изменившимся сегментом — '.$result['changed'].'.';
    }

    public function render()
    {
        return view('livewire.admin.team-segmentation', [
            'lifecycle' => $this->orderedValues(self::LIFECYCLE_FIELDS),
            'activity' => $this->orderedValues(self::ACTIVITY_FIELDS),
        ])->layoutData(['title' => 'Сегментация команд']);
    }

    private function loadRules(TeamSegmentationRule $rules): void
    {
        $this->thresholds = $rules->thresholds();
        $this->version = $rules->version;
    }

    private function validatedRules(): TeamSegmentationRule
    {
        $fields = array_keys(TeamSegmentationRule::DEFAULTS);
        $this->validate(
            array_fill_keys(array_map(fn ($field) => 'thresholds.'.$field, $fields), 'bail|required|integer|min:1'),
            [
                'thresholds.*.required' => 'Укажите порог.',
                'thresholds.*.integer' => 'Введите положительное целое число.',
                'thresholds.*.min' => 'Введите положительное целое число.',
            ],
        );
        $messages = [
            'regular_games' => 'Стадия «Постоянная» должна начинаться после стадии «Развивающаяся».',
            'core_games' => 'Ядро должно начинаться позже стадии «Постоянная».',
            'dormant_days' => 'Порог сна должен быть больше порога остывания.',
            'lost_days' => 'Порог потери должен быть больше порога сна.',
        ];
        $errors = [];
        foreach ([self::LIFECYCLE_FIELDS, self::ACTIVITY_FIELDS] as $group) {
            $keys = array_keys($group);
            for ($i = 1; $i < count($keys); $i++) {
                if ($this->thresholds[$keys[$i]] <= $this->thresholds[$keys[$i - 1]]) {
                    $errors['thresholds.'.$keys[$i]] = $messages[$keys[$i]];
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return new TeamSegmentationRule(array_intersect_key($this->thresholds, TeamSegmentationRule::DEFAULTS));
    }

    private function orderedValues(array $fields): ?array
    {
        $values = array_map(fn ($key) => filter_var($this->thresholds[$key] ?? null, FILTER_VALIDATE_INT), array_keys($fields));
        [$first, $second, $third] = $values;

        return $first > 0 && $second > $first && $third > $second ? $values : null;
    }
}
