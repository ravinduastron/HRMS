{{-- Place once in each layout. Drives window.confirmDialog() (resources/js/app.js), the styled replacement for the native confirm().
     For a button that submits to a route, <x-confirm-action> is simpler. --}}
<template x-teleport="body">
    <div x-data x-show="$store.confirm.open" x-cloak
        @keydown.escape.window="$store.confirm.open && $store.confirm.answer(false)"
        role="alertdialog" aria-modal="true" aria-labelledby="confirm-dialog-title"
        class="fixed inset-0 z-[80] grid place-items-center p-4">
        <div class="absolute inset-0 bg-slate-900/50" @click="$store.confirm.answer(false)"></div>
        <div class="relative w-full max-w-md rounded-xl bg-white p-6 shadow-xl ring-1 ring-slate-900/10">
            <h3 id="confirm-dialog-title" class="text-base font-semibold text-slate-900" x-text="$store.confirm.title"></h3>
            <p class="mt-2 text-sm text-slate-600" x-show="$store.confirm.message" x-text="$store.confirm.message"></p>
            <div class="mt-5 flex justify-end gap-2">
                <x-button variant="secondary" @click="$store.confirm.answer(false)" x-text="$store.confirm.cancel">Cancel</x-button>
                <x-button variant="danger" x-show="$store.confirm.variant === 'danger'" @click="$store.confirm.answer(true)" x-text="$store.confirm.confirm">Confirm</x-button>
                <x-button variant="primary" x-show="$store.confirm.variant !== 'danger'" @click="$store.confirm.answer(true)" x-text="$store.confirm.confirm">Confirm</x-button>
            </div>
        </div>
    </div>
</template>
