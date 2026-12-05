@if ($phones !== '')
    <div x-data="{ status: '' }">
        <flux:button
            type="button"
            size="sm"
            icon="clipboard"
            x-on:click="try {
                await navigator.clipboard.writeText(@js($phones))
                status = 'Номера скопированы'
            } catch {
                status = 'Не удалось скопировать номера'
            }"
        >
            Скопировать все номера
        </flux:button>
        <p class="text-sm" role="status" x-text="status"></p>
    </div>
@endif
