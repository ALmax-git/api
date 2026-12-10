<?php

namespace App\Livewire\Licenses;

use App\Models\License;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

class ActivateLicense extends Component
{
    public License $license;

    public $clients = [];

    public $client_id = '';

    public function mount(License $license)
    {
        abort_if($license->activated_at, 403, 'License already activated.');

        $this->license = $license;

        $this->clients = $this->license->owner->clients;
    }

    public function activate()
    {
        $this->validate([
            'client_id' => ['required', 'exists:clients,id'],
        ]);

        $client = $this->license->owner->clients
            ->where('id', $this->client_id)
            ->firstOrFail();

        DB::transaction(function () use ($client) {
            $license = License::whereKey($this->license->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if($license->activated_at, 403, 'License already activated.');

            $license->update([
                'client_id' => $client->id,
                'activated_at' => now(),
            ]);
        });

        return redirect('/');
    }

    public function render()
    {
        return view('livewire.licenses.activate-license');
    }
}
