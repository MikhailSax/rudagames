<?php

namespace App\Livewire\Admin;

use App\Services\Import\TeamsGamesImportService;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Обмен данными с rudagames.com прямо из админки: руководитель выгружает
 * с сайта xlsx-отчёт по мероприятиям (зарегистрированные команды,
 * послеигровая статистика) и загружает его сюда — без доступа к серверу
 * и консольным командам.
 */
#[Layout('layouts.app')]
class DataImport extends Component
{
    use WithFileUploads;

    public ?TemporaryUploadedFile $file = null;

    #[Url]
    public ?string $batch = null;

    /** @var array<int, bool> */
    public array $selected = [];

    /** @var array<int, bool> */
    public array $confirmed = [];

    public bool $showMatched = false;

    public function preview(TeamsGamesImportService $importer): void
    {
        $this->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:10240'],
        ]);

        try {
            $rows = $importer->preview($this->file->getRealPath());
        } catch (InvalidArgumentException $error) {
            $this->addError('file', $error->getMessage());

            return;
        }

        $this->batch = (string) Str::uuid();
        Cache::store('database')->put($this->batchKey(), [
            'rows' => $rows, 'stats' => $importer->summary($rows), 'applied' => false,
        ], now()->addHours(2));
        $this->reset(['file', 'selected', 'confirmed', 'showMatched']);
        unset($this->review);
    }

    /** @return array{rows: list<array<string, mixed>>, stats: array<string, int>, applied: bool}|null */
    #[Computed]
    public function review(): ?array
    {
        return $this->batch && Str::isUuid($this->batch) ? Cache::store('database')->get($this->batchKey()) : null;
    }

    public function selectNew(): void
    {
        foreach ($this->review['rows'] ?? [] as $row) {
            if ($row['status'] === 'new') {
                $this->selected[$row['row']] = true;
            }
        }
    }

    public function apply(TeamsGamesImportService $importer): void
    {
        abort_unless($this->batch && Str::isUuid($this->batch), 404);
        $this->validate(['selected.*' => 'boolean', 'confirmed.*' => 'boolean']);
        $this->resetErrorBag('apply');
        $cache = Cache::store('database');
        /** @var DatabaseStore $store */
        $store = $cache->getStore();
        $key = $this->batchKey();
        try {
            $store->lock($key.':apply', 1800)->block(10, function () use ($cache, $key, $importer): void {
                $review = $cache->get($key);
                if ($review === null || $review['applied']) {
                    return;
                }

                $rows = $importer->apply($review['rows'], $this->selected, $this->confirmed);
                $cache->put($key, ['rows' => $rows, 'stats' => $importer->summary($rows), 'applied' => true], now()->addHours(2));
            });
        } catch (LockTimeoutException) {
            $this->addError('apply', 'Сейчас выполняется другой импорт. Повторите попытку после его завершения.');
        }
        unset($this->review);
    }

    private function batchKey(): string
    {
        abort_unless(auth('web')->check(), 403);

        return 'teams-games-import:'.auth('web')->id().':'.$this->batch;
    }

    public function resetImport(): void
    {
        $this->reset(['file', 'batch', 'selected', 'confirmed', 'showMatched']);
        $this->resetErrorBag();
        unset($this->review);
    }

    public function render(): View
    {
        return view('livewire.admin.data-import')
            ->layoutData(['title' => 'Обмен данными']);
    }
}
