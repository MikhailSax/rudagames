@if ($phones !== '' || ($showWhenEmpty ?? false))
    <div x-data="{
        status: '',
        async copyPhones() {
            const field = this.$refs.phoneList

            if (field.value === '') {
                this.status = 'Среди отмеченных команд нет номеров для копирования.'
                return
            }

            if (navigator.clipboard?.writeText) {
                try {
                    await navigator.clipboard.writeText(field.value)
                    field.hidden = true
                    this.status = 'Номера скопированы'
                    return
                } catch {
                    // Try copying from a selection if the Clipboard API is blocked.
                }
            }

            field.hidden = false
            field.focus()
            field.select()

            let copied = false
            try {
                copied = document.execCommand('copy')
            } catch {
                // Leave the selected numbers available for manual copying.
            }

            if (copied) {
                field.hidden = true
                this.$refs.copyButton.focus()
                this.status = 'Номера скопированы'
            } else {
                this.status = 'Копирование заблокировано браузером. Номера выделены для копирования вручную.'
            }
        },
    }">
        <flux:button
            type="button"
            size="sm"
            icon="clipboard"
            x-ref="copyButton"
            x-on:click="copyPhones"
            wire:loading.attr="disabled"
        >
            Скопировать все номера
        </flux:button>
        <p class="text-sm" role="status" x-text="status"></p>
        <textarea
            x-ref="phoneList"
            aria-label="Номера для ручного копирования"
            rows="4"
            readonly
            hidden
        >{{ $phones }}</textarea>
    </div>
@endif
