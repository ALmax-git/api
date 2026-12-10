<div class="mx-auto max-w-xl p-6">

    <div class="rounded-2xl bg-white p-6 shadow-xl dark:bg-gray-900">

        <div class="mb-6">
            <h2 class="text-2xl font-bold">Activate Your License</h2>

            <p class="mt-2 text-gray-500">
                Your license is ready. Select the business or client
                you want to associate it with.
            </p>
        </div>

        <div class="mb-5">
            <label class="mb-2 block text-sm font-semibold">
                License Key
            </label>

            <input class="w-full rounded-xl border-0 bg-gray-100 dark:bg-gray-800" type="text" value="{{ $license->key }}" readonly />
        </div>

        <div class="mb-6">
            <label class="mb-2 block text-sm font-semibold">
                Select Client
            </label>

            <select class="w-full rounded-xl border-gray-300 dark:border-gray-700 dark:bg-gray-800" wire:model="client_id">
                <option value="">Choose a client</option>

                @foreach ($clients as $client)
                    <option value="{{ $client->id }}">
                        {{ $client->name }}
                    </option>
                @endforeach
            </select>

            @error('client_id')
                <p class="mt-2 text-sm text-red-500">{{ $message }}</p>
            @enderror
        </div>

        <button class="w-full rounded-xl py-3 font-semibold text-white hover:bg-cyan-700" style="background-color: black;" wire:click="activate" wire:loading.attr="disabled">
            <span wire:loading.remove>Activate License</span>
            <span wire:loading>Activating...</span>
        </button>

    </div>

</div>
