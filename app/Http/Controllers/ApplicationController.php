<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class ApplicationController extends Controller
{
    public function services(string $namespace)
    {
        abort_unless(
            $namespace === 'com.almaxcloud.corex',
            404
        );

        $catalog = config('corex_services');

        $services = collect($catalog['applications'])
            ->merge($catalog['hardware'])
            ->map(function ($service) use ($catalog) {

                $service['price'] = array_merge([
                    'monthly' => null,
                    'yearly' => null,
                    'oneTime' => null,
                    'currency' => $catalog['currency'],
                ], $service['price'] ?? []);

                return $service;
            })
            ->values();

        return response()->json($services);
    }
}
