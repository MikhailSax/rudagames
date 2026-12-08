<?php

namespace App\Livewire\Admin;

use App\Models\Venue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class VenuesCrud extends Component
{
    #[Locked]
    public ?int $editingId = null;

    public string $name = '';

    public string $address = '';

    /** @return Collection<int, Venue> */
    #[Computed]
    public function venues(): Collection
    {
        return Venue::withCount('games')->orderBy('name')->orderBy('id')->get();
    }

    public function openForm(?int $id = null): void
    {
        $venue = $id === null ? null : Venue::findOrFail($id);
        $this->editingId = $venue?->id;
        $this->name = $venue->name ?? '';
        $this->address = $venue->address ?? '';
        $this->resetErrorBag();
        $this->modal('venue-form')->show();
    }

    public function save(): void
    {
        $this->name = trim($this->name);
        $this->address = trim($this->address);
        $this->validate([
            'name' => 'required|string|max:255',
            'address' => 'nullable|string|max:255',
        ], [
            'name.required' => 'Укажите название площадки.',
            'name.max' => 'Название должно быть не длиннее 255 символов.',
            'address.max' => 'Адрес должен быть не длиннее 255 символов.',
        ]);

        $venue = $this->editingId === null ? new Venue : Venue::findOrFail($this->editingId);
        $venue->fill([
            'name' => $this->name,
            'address' => $this->address === '' ? null : $this->address,
        ])->save();

        $this->modal('venue-form')->close();
    }

    public function delete(int $id): void
    {
        $this->resetErrorBag('delete');
        $venue = Venue::withCount('games')->findOrFail($id);

        try {
            if ($venue->games_count === 0) {
                $venue->deleteOrFail();

                return;
            }
        } catch (QueryException $exception) {
            // Игру могли привязать между проверкой и удалением.
            if (! $venue->games()->exists()) {
                throw $exception;
            }
        }

        $this->addError('delete', 'Площадку нельзя удалить, пока к ней привязаны игры.');
    }

    public function render(): View
    {
        return view('livewire.admin.venues-crud')->layoutData(['title' => 'Площадки']);
    }
}
