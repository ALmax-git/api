<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Follower;
use App\Models\Project;
use App\Models\User;
use App\Models\UserClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OsintController extends Controller
{
    public function xsearch_index_data(Request $request): JsonResponse
    {

        Log::info('test', $request->all());
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User not authenticated.',
            ], 401);
        }
        if (check_if(user_access($user->id), 'xsearch')) {
            $clients =  Client::where('is_pfa', false)->get();
            $users = User::where('visibility', 'public')->get();
            return response()->json(
                [
                    'success' => true,
                    'clients' => $clients->map(
                        function ($client) {
                            return [
                                'id'                        => make_uuid($client->id, 'client'),
                                'uuid'                      => '~' . make_uuid($client->id, 'client'),
                                'name'                      => $client->name,
                                'logo'                      => $client->logo,
                                'email'                     => $client->email,
                                'tagline'                   => $client->tagline,
                                'telephone'                 => $client->telephone,
                                'country'                   => $client->country,
                                'state'                     => $client->state,
                                'city'                      => $client->city,
                                'vision'                    => $client->vision,
                                'mission'                   => $client->mission,
                                'description'               => $client->description,
                                'is_registered'             => $client->is_registered,
                                'is_verified'               => $client->is_verified,
                                'status'                    => $client->status,
                                'owner'                     => $client->owner,
                                'category'                  => $client->category,
                                'domain'                    => $client->domain,
                                'short_name'                => $client->short_name,
                                'registered_business_name'  => $client->registered_business_name,
                                'trading_name'              => $client->trading_name,
                                'phone_number'              => $client->phone_number,
                                'rc_number'                 => $client->rc_number,
                                'bn_number'                 => $client->bn_number,
                                'legal_entity_type'         => $client->legal_entity_type,
                                'industry_sector'           => $client->industry_sector,
                                'is_supplier'               => $client->is_supplier,
                                'is_pfa'                    => $client->is_pfa,
                                'users'                     => UserClient::where('client_id', $client->id)->get()?->map(function ($user_client) {
                                    return [
                                        'uuid'              => '@' . make_uuid($user_client->user_id, 'user')
                                    ];
                                }),
                                'projects'                  => $client->projects?->map(function ($project) {
                                    return [
                                        'id'                => make_uuid($project->id, 'project'),
                                        'uuid'              => '$' . make_uuid($project->id, 'project'),
                                        'title'             => $project->title,
                                    ];
                                })
                            ];
                        }
                    ),

                    'people' => $users->map(

                        function ($user) {

                            return [
                                'id'            => make_uuid($user->id, 'user'),
                                'uuid'          => '@' . make_uuid($user->id, 'user'),
                                'name'          => $user->name,
                                'username'      => $user->username,
                                'email'         => $user->email,
                                'first_name'    => $user->first_name,
                                'surname'       => $user->surname,
                                'last_name'     => $user->last_name,
                                'phone_number'  => $user->phone_number,
                                'country'       => $user->country?->name,
                                'state'         => $user->state?->name,
                                'city'          => $user->city?->name,
                                'bio'           => $user->bio,
                                'profile_photo_url' => $user->profile_photo_url ?? 'default.png',
                                'language'      => $user->language,
                                'gender'        => $user->gender,
                                'address'       => $user->address,
                                'status'        => $user->status,
                                'trust_score'   => $user->trust_score ?? 0,
                                'connections'   => Follower::where('user_id', $user->id)->orWhere('target_id', $user->id)->count() ?? 0,
                                'network'       => UserClient::where('user_id', $user->id)->where('is_staff', true)->get()?->map(function ($user_client) {
                                    return [
                                        'uuid' => '~' . make_uuid($user_client->client_id, 'client')
                                    ];
                                }),
                            ];
                        }
                    ),
                ],
                200
            );
        } else {
            return response()->json([
                'success' => false,
                'message' => 'User not authenticated.',
            ], 401);
        }
    }
    public function search_cac(Request $request)
    {
        $request->validate([
            'query' => ['required', 'string', 'min:2'],
        ]);

        $searchTerm = $request->input('query');

        // 2. Forward the request to the CAC public search endpoint
        // Note: Adjust the payload array structure ('searchKey', 'searchTerm', etc.) 
        // if the CAC endpoint expects a specific key name.
        $searchTerm = $request->input('query');

        try {
            // Target FastCAC's Livewire tool endpoint
            $response = Http::timeout(10)
                ->withHeaders([
                    'Accept' => 'application/json, text/javascript, */*; q=0.01',
                    'Content-Type' => 'application/json',
                    // 'X-Livewire' => 'true',
                    'Referer' => 'https://fastcac.com/tools/cac-name-checker',
                    'Origin' => 'https://fastcac.com',
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                ])
                ->post('https://fastcac.com/tools/cac-name-checker', [
                    $searchTerm,
                    'ALL'
                ]);

            if ($response->failed()) {
                Log::error('cac error', [$response]);
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to reach verification gateway.',
                ], 502);
            }
            Log::error('Core-X CAC Proxy Error', [$response]);
            $resJson = $response->json();

            // Livewire responses return an array map. 
            // We look inside the response nodes to find the structured payload containing 'success' and 'data'
            $companyData = [];
            foreach ($resJson as $node) {
                if (is_array($node) && isset($node['success']) && $node['success'] === true) {
                    $companyData = $node['data'] ?? [];
                    break;
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Data retrieved successfully.',
                'data' => $companyData,
            ]);
        } catch (\Exception $e) {
            Log::error('Core-X CAC Proxy Error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while validating the business registration.',
            ], 500);
        }
    }
}
