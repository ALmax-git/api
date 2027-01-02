<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\JournalEntryType;
use App\Enums\ProductStatus;
use App\Enums\ProductType;
use App\Enums\RoleStatus;
use App\Enums\StockStatus;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\FileSystemItem;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLike;
use App\Models\ProductMedia;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Stock;
use App\Models\StockEntry;
use App\Models\User;
use App\Models\UserClient;
use App\Models\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class OsStoreController extends Controller
{
    private const string ExpenditureSource = 'xstore_expenditure';

    public function bootstrap(Request $request): JsonResponse
    {
        $client = $this->activeClient($request);

        return response()->json([
            'success' => true,
            'store' => [
                'id' => make_uuid($client->id, 'client'),
                'name' => $client->name,
            ],
            'categories' => $this->clientCategories($client),
            'analytics' => $this->analyticsFor($client),
        ]);
    }

    public function analytics(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'analytics' => $this->analyticsFor($this->activeClient($request)),
        ]);
    }

    public function staff(Request $request): JsonResponse
    {
        $client = $this->activeClient($request);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $staffIds = UserClient::query()
            ->where('client_id', $client->id)
            ->where('is_staff', true)
            ->select('user_id');

        $staffQuery = User::query()
            ->whereIn('id', $staffIds)
            ->select(['id', 'name'])
            ->orderBy('name');
        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            if (str_starts_with($search, '@')) {
                $staffId = $this->resolveId(substr($search, 1), 'user');
                $staffQuery->whereKey($staffId ?? 0);
            } else {
                $staffQuery->where(function (Builder $query) use ($search): void {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('username', 'like', '%'.$search.'%');
                });
            }
        }

        $staff = $staffQuery->limit(20)->get()->map(fn (User $user): array => [
            'uuid' => make_uuid($user->id, 'user'),
            'name' => $user->name,
        ])->values();

        return response()->json([
            'success' => true,
            'staff' => $staff,
        ]);
    }

    public function createStaff(Request $request): JsonResponse
    {
        $client = $this->activeClient($request);
        $actor = $request->user();
        abort_unless($actor instanceof User, Response::HTTP_UNAUTHORIZED);
        abort_unless(
            (int) $client->user_id === (int) $actor->id || check_if(user_access($actor->id), 'staff_management'),
            Response::HTTP_FORBIDDEN,
        );

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'phone_number' => ['required', 'string', 'max:50'],
        ]);
        $emailAddress = Str::lower(trim($data['email']));

        [$staffUser, $accountCreated] = DB::transaction(function () use ($actor, $client, $data, $emailAddress): array {
            $staffUser = User::query()
                ->where('email', $emailAddress)
                ->lockForUpdate()
                ->first();
            $accountCreated = $staffUser === null;

            if ($accountCreated) {
                do {
                    $username = 'staff_'.Str::lower(Str::random(20));
                } while (User::query()->where('username', $username)->exists());

                $staffUser = User::query()->create([
                    'name' => trim($data['name']),
                    'username' => $username,
                    'email' => $emailAddress,
                    'phone_number' => trim($data['phone_number']),
                    'password' => Str::random(64),
                    'client_id' => $client->id,
                ]);
            } else {
                $staffUser->forceFill(['client_id' => $client->id])->save();
            }

            $membership = UserClient::query()
                ->where('user_id', $staffUser->id)
                ->where('client_id', $client->id)
                ->lockForUpdate()
                ->first() ?? new UserClient([
                    'user_id' => $staffUser->id,
                    'client_id' => $client->id,
                ]);
            $membership->forceFill([
                'is_staff' => true,
                'staff_number' => trim($data['phone_number']),
                'enroll_by_id' => $actor->id,
                'deleted_at' => null,
            ])->save();

            return [$staffUser, $accountCreated];
        });

        if ($accountCreated) {
            $emailSent = Password::sendResetLink(['email' => $staffUser->email]) === Password::RESET_LINK_SENT;
        } else {
            $staffName = e($staffUser->name);
            $clientName = e($client->name);
            $loginUrl = e(route('login'));
            $content = <<<HTML
                <p>Hello {$staffName},</p>
                <p>{$clientName} has added you as a staff member in Core X.</p>
                <p>Please sign in to your Core X account to access the workspace.</p>
                <p><a href="{$loginUrl}">Sign in to Core X</a></p>
                HTML;

            $emailSent = email($staffUser->email, $content, "Core X staff access: {$client->name}");
        }

        $staffUuid = make_uuid($staffUser->id, 'user');

        return response()->json([
            'success' => true,
            'message' => $emailSent
                ? ($accountCreated ? 'Staff account created. A password reset email has been sent.' : 'Staff access updated. A sign-in email has been sent.')
                : 'Staff access was saved, but the email could not be sent. Please try again.',
            'email_sent' => $emailSent,
            'account_created' => $accountCreated,
            'staff' => [
                'id' => $staffUuid,
                'uuid' => $staffUuid,
                'name' => $staffUser->name,
                'username' => $staffUser->username,
                'email' => $staffUser->email,
                'phone_number' => $staffUser->phone_number,
                'profile_photo_url' => $staffUser->profile_photo_url,
                'access' => user_access($staffUser->id),
            ],
        ], Response::HTTP_CREATED);
    }

    public function workspaceStaff(Request $request): JsonResponse
    {
        $client = $this->activeClient($request);
        $this->authorizeWorkspaceStaffManagement($request, $client);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $staffQuery = UserClient::query()
            ->with('user:id,name,email,phone_number')
            ->whereHas('user')
            ->where('client_id', $client->id)
            ->where('is_staff', true)
            ->whereNull('deleted_at');
        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $staffQuery->whereHas('user', function (Builder $userQuery) use ($search): void {
                $userQuery->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone_number', 'like', "%{$search}%");
            });
        }

        $memberships = $staffQuery->orderBy('id')->paginate($filters['per_page'] ?? 50);
        $userIds = $memberships->getCollection()->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
        $roleIdsByUser = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.client_id', $client->id)
            ->where('roles.status', RoleStatus::ACTIVE->value)
            ->where(function (QueryBuilder $roleQuery) use ($client): void {
                $roleQuery->where('roles.client_id', $client->id)->orWhere('roles.is_universal', true);
            })
            ->whereIn('user_roles.user_id', $userIds)
            ->get(['user_roles.user_id', 'user_roles.role_id'])
            ->groupBy('user_id')
            ->map(fn ($assignments) => $assignments->pluck('role_id')->map(fn ($id): int => (int) $id)->unique()->values()->all());
        $roles = Role::query()
            ->where('status', RoleStatus::ACTIVE->value)
            ->where(function (Builder $roleQuery) use ($client): void {
                $roleQuery->where('client_id', $client->id)->orWhere('is_universal', true);
            })
            ->orderByDesc('is_universal')
            ->orderBy('title')
            ->get(['id', 'title', 'description', 'is_universal']);

        return response()->json([
            'data' => [
                'client' => ['id' => make_uuid((int) $client->id, 'client'), 'name' => $client->name],
                'staff' => $memberships->getCollection()->map(function (UserClient $membership) use ($roleIdsByUser): array {
                    $user = $membership->user;

                    return [
                        'id' => (int) $user->id,
                        'uuid' => make_uuid((int) $user->id, 'user'),
                        'name' => $user->name,
                        'email' => $user->email,
                        'phone_number' => $user->phone_number,
                        'role_ids' => $roleIdsByUser->get($user->id, []),
                    ];
                })->values(),
                'roles' => $roles->map(fn (Role $role): array => [
                    'id' => (int) $role->id,
                    'title' => $role->title,
                    'description' => $role->description,
                    'is_universal' => (bool) $role->is_universal,
                ])->values(),
                'pagination' => [
                    'current_page' => $memberships->currentPage(),
                    'last_page' => $memberships->lastPage(),
                    'per_page' => $memberships->perPage(),
                    'total' => $memberships->total(),
                ],
            ],
        ]);
    }

    public function updateWorkspaceStaffRoles(Request $request, User $staff): JsonResponse
    {
        $client = $this->activeClient($request);
        $this->authorizeWorkspaceStaffManagement($request, $client);
        abort_if((int) $client->user_id === (int) $staff->id, 403, 'The workspace owner cannot be managed as staff.');
        $validated = $request->validate([
            'role_ids' => ['present', 'array', 'max:100'],
            'role_ids.*' => ['integer', 'distinct'],
        ]);
        $roleIds = array_map('intval', $validated['role_ids']);

        DB::transaction(function () use ($client, $staff, $roleIds): void {
            UserClient::query()
                ->where('client_id', $client->id)
                ->where('user_id', $staff->id)
                ->where('is_staff', true)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->firstOrFail();

            $eligibleRoleCount = Role::query()
                ->where('status', RoleStatus::ACTIVE->value)
                ->whereIn('id', $roleIds)
                ->where(function (Builder $roleQuery) use ($client): void {
                    $roleQuery->where('client_id', $client->id)->orWhere('is_universal', true);
                })
                ->lockForUpdate()
                ->count();
            abort_unless($eligibleRoleCount === count($roleIds), 422, 'One or more selected roles are not active or do not belong to this workspace.');

            UserRole::query()
                ->where('client_id', $client->id)
                ->where('user_id', $staff->id)
                ->delete();

            foreach ($roleIds as $roleId) {
                UserRole::query()->create([
                    'user_id' => $staff->id,
                    'role_id' => $roleId,
                    'client_id' => $client->id,
                ]);
            }
        }, attempts: 3);

        return response()->json([
            'message' => 'Staff role assignments saved.',
            'data' => ['user_id' => (int) $staff->id, 'role_ids' => $roleIds],
        ]);
    }

    public function removeWorkspaceStaff(Request $request, User $staff): JsonResponse
    {
        $client = $this->activeClient($request);
        $this->authorizeWorkspaceStaffManagement($request, $client);
        abort_if((int) $client->user_id === (int) $staff->id, 403, 'The workspace owner cannot be removed as staff.');

        DB::transaction(function () use ($client, $staff): void {
            $membership = UserClient::query()
                ->where('client_id', $client->id)
                ->where('user_id', $staff->id)
                ->where('is_staff', true)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->firstOrFail();

            $membership->forceFill(['is_staff' => false, 'deleted_at' => now()])->save();
            UserRole::query()
                ->where('client_id', $client->id)
                ->where('user_id', $staff->id)
                ->delete();
        }, attempts: 3);

        return response()->json(['message' => 'Staff access was removed from this workspace.']);
    }

    public function products(Request $request): JsonResponse
    {
        $client = $this->activeClient($request);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'string', 'max:80'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'is_index_able' => ['nullable', 'boolean'],
            'availability' => ['nullable', Rule::in(['all', 'in_stock', 'out_of_stock'])],
            'sort' => ['nullable', Rule::in(['newest', 'oldest', 'price_asc', 'price_desc', 'name'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = $this->withProductLikeCounts(
            Product::query()->with(['category', 'client', 'variants', 'images']),
            $request,
        )
            ->where('client_id', $client->id);

        $this->applyProductFilters($query, $filters);
        $products = $query->paginate(24);

        return response()->json([
            'success' => true,
            'products' => $products->getCollection()->map(fn (Product $product): array => $this->serializeProduct($product))->values(),
            'categories' => $this->clientCategories($client),
            'meta' => $this->paginationMeta($products),
        ]);
    }

    public function marketplace(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'string', 'max:80'],
            'client_id' => ['nullable', 'string', 'max:80'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'availability' => ['nullable', Rule::in(['all', 'in_stock', 'out_of_stock'])],
            'sort' => ['nullable', Rule::in(['newest', 'oldest', 'price_asc', 'price_desc', 'name'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = $this->withProductLikeCounts(
            Product::query()->with(['category', 'client', 'variants', 'images']),
            $request,
        )
            ->where('status', ProductStatus::ACTIVE->value)
            ->where('is_index_able', true)
            ->whereHas('client', fn (Builder $clientQuery) => $clientQuery->where('status', 'active'));

        if (! empty($filters['client_id'])) {
            $clientId = $this->resolveId($filters['client_id'], 'client');
            $query->where('client_id', $clientId ?? -1);
        }

        $this->applyProductFilters($query, $filters);
        $products = $query->paginate(24);

        $storeOptions = Client::query()
            ->where('status', 'active')
            ->whereHas('products', function (Builder $productQuery): void {
                $productQuery->where('status', ProductStatus::ACTIVE->value)
                    ->where('is_index_able', true);
            })
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Client $client): array => [
                'id' => make_uuid($client->id, 'client'),
                'name' => $client->name,
            ])
            ->values();

        $categories = ProductCategory::query()
            ->where('status', 'active')
            ->whereHas('products', function (Builder $productQuery): void {
                $productQuery->where('status', ProductStatus::ACTIVE->value)
                    ->where('is_index_able', true)
                    ->whereHas('client', fn (Builder $clientQuery) => $clientQuery->where('status', 'active'));
            })
            ->orderBy('title')
            ->get(['id', 'title'])
            ->values();

        return response()->json([
            'success' => true,
            'products' => $products->getCollection()->map(fn (Product $product): array => $this->serializeProduct($product))->values(),
            'categories' => $categories,
            'stores' => $storeOptions,
            'meta' => $this->paginationMeta($products),
        ]);
    }

    public function toggleProductLike(Request $request, string $product): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED);

        $productId = $this->resolveId($product, 'product');
        $model = Product::query()
            ->whereKey($productId)
            ->where('status', ProductStatus::ACTIVE->value)
            ->where('is_index_able', true)
            ->whereHas('client', fn (Builder $client): Builder => $client->where('status', 'active'))
            ->firstOrFail();

        $isLiked = DB::transaction(function () use ($user, $model): bool {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            $existingLikes = ProductLike::query()
                ->where('user_id', $user->id)
                ->where('product_id', $model->id)
                ->whereNull('variant_id')
                ->lockForUpdate()
                ->get();

            if ($existingLikes->isNotEmpty()) {
                ProductLike::query()
                    ->where('user_id', $user->id)
                    ->where('product_id', $model->id)
                    ->whereNull('variant_id')
                    ->delete();

                return false;
            }

            ProductLike::query()->create([
                'user_id' => $user->id,
                'product_id' => $model->id,
                'variant_id' => null,
            ]);

            return true;
        }, attempts: 3);

        return response()->json([
            'success' => true,
            'is_liked' => $isLiked,
            'likes_count' => ProductLike::query()
                ->where('product_id', $model->id)
                ->whereNull('variant_id')
                ->count(),
        ]);
    }

    public function storeProduct(Request $request): JsonResponse
    {
        $client = $this->activeClient($request);
        $data = $request->validate($this->productRules());
        $category = $this->findUsableCategory($client, $data['category_id']);
        $user = $request->user();

        $product = DB::transaction(function () use ($client, $user, $category, $data): Product {
            $product = new Product;
            $product->client_id = $client->id;
            $product->user_id = $user->id;
            $product->category_id = $category->id;
            $product->global_key = (string) Str::uuid();
            $this->fillProduct($product, $data);
            $product->save();

            if (blank($data['sku'] ?? null)) {
                $product->sku = $this->defaultProductSku($client, $product);
                $product->save();
            }

            $this->saveVariants($product, $client, $data['variants'] ?? []);

            return $product->fresh(['category', 'client', 'variants', 'images']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Product created.',
            'product' => $this->serializeProduct($product),
        ], Response::HTTP_CREATED);
    }

    public function showProduct(Request $request, string $product): JsonResponse
    {
        $client = $this->activeClient($request);
        $query = $this->withProductLikeCounts(
            $this->productForClient($client, $product)->with(['category', 'client', 'variants', 'images']),
            $request,
        );
        $product = $query->firstOrFail();

        return response()->json([
            'success' => true,
            'product' => $this->serializeProduct($product),
        ]);
    }

    public function updateProduct(Request $request, string $product): JsonResponse
    {
        $client = $this->activeClient($request);
        $model = $this->productForClient($client, $product)->firstOrFail();
        $data = $request->validate($this->productRules($model));
        $category = $this->findUsableCategory($client, $data['category_id']);

        DB::transaction(function () use ($model, $client, $category, $data): void {
            $lockedProduct = Product::query()
                ->whereKey($model->id)
                ->where('client_id', $client->id)
                ->lockForUpdate()
                ->firstOrFail();
            $lockedProduct->category_id = $category->id;
            $this->fillProduct($lockedProduct, $data);
            $lockedProduct->save();

            if (array_key_exists('variants', $data)) {
                $this->saveVariants($lockedProduct, $client, $data['variants'], true);
            }
        });

        $model->refresh()->load(['category', 'client', 'variants', 'images']);

        return response()->json([
            'success' => true,
            'message' => 'Product updated.',
            'product' => $this->serializeProduct($model),
        ]);
    }

    public function updateProductListing(Request $request): JsonResponse
    {
        $client = $this->activeClient($request);
        $data = $request->validate([
            'products' => ['required', 'array', 'min:1', 'max:500'],
            'products.*' => ['required', 'string', 'max:80', 'distinct'],
            'is_index_able' => ['required', 'boolean'],
        ]);

        $productIds = array_map(
            fn (string $identifier): ?int => $this->resolveId($identifier, 'product'),
            $data['products'],
        );

        if (in_array(null, $productIds, true)) {
            throw ValidationException::withMessages([
                'products' => 'One or more product identifiers are invalid.',
            ]);
        }

        $productIds = array_values(array_unique($productIds));
        if (count($productIds) !== count($data['products'])) {
            throw ValidationException::withMessages([
                'products' => 'Each product can only be listed once per request.',
            ]);
        }

        $updatedCount = DB::transaction(function () use ($client, $data, $productIds): int {
            $products = Product::query()
                ->where('client_id', $client->id)
                ->whereIn('id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            abort_unless(
                $products->count() === count($productIds),
                Response::HTTP_NOT_FOUND,
                'One or more products could not be found.',
            );

            foreach ($products as $product) {
                $product->is_index_able = (bool) $data['is_index_able'];
                $product->save();
            }

            return $products->count();
        });

        return response()->json([
            'success' => true,
            'updated' => $updatedCount,
            'is_index_able' => (bool) $data['is_index_able'],
            'message' => $data['is_index_able']
                ? 'Marketplace indexing enabled for products.'
                : 'Marketplace indexing disabled for products.',
        ]);
    }

    public function destroyProduct(Request $request, string $product): JsonResponse
    {
        $client = $this->activeClient($request);
        $model = $this->productForClient($client, $product)->firstOrFail();
        $model->delete();

        return response()->json(['success' => true, 'message' => 'Product archived.']);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $client = $this->activeClient($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
        ]);

        $category = ProductCategory::query()->firstOrCreate(
            ['client_id' => $client->id, 'title' => trim($data['title'])],
            ['status' => 'active'],
        );

        return response()->json([
            'success' => true,
            'category' => ['id' => $category->id, 'title' => $category->title],
        ], $category->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    public function uploadProductMedia(Request $request, string $product): JsonResponse
    {
        $client = $this->activeClient($request);
        $model = $this->productForClient($client, $product)->firstOrFail();
        $data = $request->validate([
            'files' => ['required', 'array', 'max:12'],
            'files.*' => ['required', 'image', 'max:6144'],
        ]);
        $user = $request->user();
        $storedPaths = [];

        try {
            $media = DB::transaction(function () use ($client, $model, $user, $data, &$storedPaths): array {
                $lockedClient = Client::query()->whereKey($client->id)->lockForUpdate()->firstOrFail();
                $uploadedItems = [];

                foreach ($data['files'] as $upload) {
                    $size = (int) $upload->getSize();
                    if ($lockedClient->disk_size && $lockedClient->used_disk_size + $size > $lockedClient->disk_size) {
                        abort(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'Store media quota exceeded.');
                    }

                    $path = $upload->storePublicly("products/{$client->id}", 'public');
                    if (! $path) {
                        throw new \RuntimeException('The product image could not be stored.');
                    }
                    $storedPaths[] = $path;

                    $file = FileSystemItem::query()->create([
                        'name' => basename($upload->getClientOriginalName()),
                        'path' => "Products/{$client->id}",
                        'type' => 'file',
                        'owner_id' => $user->id,
                        'mime_type' => $upload->getMimeType(),
                        'size' => $size,
                        'disk' => 'public',
                        'storage_path' => Storage::disk('public')->url($path),
                        'hash' => hash_file('sha256', $upload->getRealPath()),
                        'is_public' => true,
                        'is_hidden' => false,
                        'is_favorite' => false,
                    ]);

                    ProductMedia::query()->create([
                        'product_id' => $model->id,
                        'file_system_item_id' => $file->id,
                    ]);

                    $lockedClient->used_disk_size += $size;
                    $uploadedItems[] = [
                        'id' => $file->id,
                        'name' => $file->name,
                        'url' => $file->storage_path,
                    ];
                }

                $lockedClient->save();

                return $uploadedItems;
            });
        } catch (Throwable $exception) {
            Storage::disk('public')->delete($storedPaths);
            throw $exception;
        }

        return response()->json([
            'success' => true,
            'media' => $media,
        ], Response::HTTP_CREATED);
    }

    public function deleteProductMedia(Request $request, string $product, string $media): JsonResponse
    {
        $client = $this->activeClient($request);
        $model = $this->productForClient($client, $product)->firstOrFail();
        $user = $request->user();
        $mediaId = $this->resolveId($media, 'file');
        $attachment = ProductMedia::query()
            ->where('product_id', $model->id)
            ->where('file_system_item_id', $mediaId)
            ->firstOrFail();

        DB::transaction(function () use ($attachment, $client, $user, $mediaId): void {
            $file = FileSystemItem::query()->whereKey($mediaId)->lockForUpdate()->first();
            $otherAttachmentsExist = ProductMedia::query()
                ->where('file_system_item_id', $mediaId)
                ->whereKeyNot($attachment->id)
                ->exists();
            $canDeleteStoredFile = $file
                && $file->owner_id === $user->id
                && $file->disk === 'public'
                && ! $otherAttachmentsExist
                && ! $file->shares()->exists();

            if ($canDeleteStoredFile) {
                $storagePath = parse_url((string) $file->storage_path, PHP_URL_PATH);
                $marker = '/storage/';
                $markerPosition = is_string($storagePath) ? strpos($storagePath, $marker) : false;
                $relativePath = $markerPosition === false
                    ? null
                    : ltrim(substr($storagePath, $markerPosition + strlen($marker)), '/');
                $expectedPrefix = "products/{$client->id}/";

                if ($relativePath && str_starts_with($relativePath, $expectedPrefix)) {
                    if (! Storage::disk('public')->delete($relativePath)) {
                        abort(Response::HTTP_INTERNAL_SERVER_ERROR, 'The product image could not be removed from storage.');
                    }

                    $lockedClient = Client::query()->whereKey($client->id)->lockForUpdate()->firstOrFail();
                    $lockedClient->used_disk_size = max(0, (int) $lockedClient->used_disk_size - (int) $file->size);
                    $lockedClient->save();
                    $file->delete();
                }
            }

            $attachment->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Product image removed. Files that are shared or owned elsewhere remain in Files.',
        ]);
    }

    public function procurements(Request $request): JsonResponse
    {
        $client = $this->activeClient($request);
        $stocks = Stock::query()
            ->where('client_id', $client->id)
            ->with(['supplier', 'creator', 'entries' => fn ($query) => $query->whereIn('movement_type', ['order', 'legacy'])->with(['product', 'variant'])])
            ->latest()
            ->paginate(30);

        return response()->json([
            'success' => true,
            'procurements' => $stocks->getCollection()->map(fn (Stock $stock): array => $this->serializeProcurement($stock))->values(),
            'meta' => $this->paginationMeta($stocks),
        ]);
    }

    public function storeProcurement(Request $request): JsonResponse
    {
        $client = $this->activeClient($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'supplier_id' => ['nullable', 'string', 'max:80'],
            'invoice_number' => ['nullable', 'string', 'max:255', Rule::unique('stocks', 'invoice_number')],
            'note' => ['nullable', 'string', 'max:2000'],
            'expected_date' => ['nullable', 'date'],
            'other_fees' => ['nullable', 'numeric', 'min:0'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'entries' => ['required', 'array', 'min:1', 'max:100'],
            'entries.*.product_id' => ['required', 'string', 'max:80'],
            'entries.*.variant_id' => ['nullable', 'string', 'max:80'],
            'entries.*.quantity' => ['required', 'integer', 'min:1'],
            'entries.*.unit_cost_price' => ['required', 'numeric', 'min:0'],
            'entries.*.sale_price' => ['nullable', 'numeric', 'min:0'],
        ]);
        $user = $request->user();
        $supplierId = blank($data['supplier_id'] ?? null) ? null : $this->resolveId($data['supplier_id'], 'client');
        if ($supplierId && ! Client::query()->whereKey($supplierId)->exists()) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'The selected supplier is not available.');
        }

        $itemsTotal = collect($data['entries'])->sum(fn (array $entry): float => (int) $entry['quantity'] * (float) $entry['unit_cost_price']);
        $totalAmount = round($itemsTotal + (float) ($data['other_fees'] ?? 0), 2);
        if ((float) ($data['paid_amount'] ?? 0) > $totalAmount) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'The paid amount cannot exceed the purchase order total.');
        }

        $stock = DB::transaction(function () use ($client, $user, $supplierId, $data, $totalAmount): Stock {
            $stock = Stock::query()->create([
                'title' => trim($data['title']),
                'label' => trim($data['title']),
                'client_id' => $client->id,
                'created_by_id' => $user->id,
                'supplier_id' => $supplierId,
                'invoice_number' => $data['invoice_number'] ?? null,
                'note' => $data['note'] ?? null,
                'other_fees' => $data['other_fees'] ?? 0,
                'total_amount' => $totalAmount,
                'paid_amount' => $data['paid_amount'] ?? 0,
                'products_count' => count($data['entries']),
                'status' => 'pending',
                'payment_status' => $this->paymentStatus((float) ($data['paid_amount'] ?? 0), $totalAmount),
                'order_date' => now(),
                'expected_date' => $data['expected_date'] ?? null,
            ]);

            foreach ($data['entries'] as $entryData) {
                $productId = $this->resolveId($entryData['product_id'], 'product');
                $product = Product::query()
                    ->where('client_id', $client->id)
                    ->whereKey($productId)
                    ->lockForUpdate()
                    ->firstOrFail();
                $variantId = blank($entryData['variant_id'] ?? null)
                    ? null
                    : $this->resolveId($entryData['variant_id'], 'variant');
                $variant = null;

                if ($variantId) {
                    $variant = ProductVariant::query()
                        ->where('product_id', $product->id)
                        ->whereKey($variantId)
                        ->lockForUpdate()
                        ->firstOrFail();
                }

                $balance = (int) ($variant?->available_stock ?? $product->available_stock ?? 0);
                StockEntry::query()->create([
                    'client_id' => $client->id,
                    'created_by_id' => $user->id,
                    'stock_id' => $stock->id,
                    'product_id' => $product->id,
                    'variant_id' => $variant?->id,
                    'quantity' => (int) $entryData['quantity'],
                    'quantity_recieved' => 0,
                    'quantity_damage' => 0,
                    'available_stock_before' => $balance,
                    'available_stock_after' => $balance,
                    'unit_cost_price' => $entryData['unit_cost_price'],
                    'sale_price' => $entryData['sale_price'] ?? ($variant?->sale_price ?? $product->sale_price),
                    'status' => StockStatus::PENDING->value,
                    'movement_type' => 'order',
                    'note' => 'Purchase order line; inventory changes when received.',
                ]);
            }

            return $stock->fresh(['supplier', 'creator', 'entries.product', 'entries.variant']);
        });

        return response()->json([
            'success' => true,
            'procurement' => $this->serializeProcurement($stock),
        ], Response::HTTP_CREATED);
    }

    public function receiveProcurement(Request $request, string $stock): JsonResponse
    {
        $client = $this->activeClient($request);
        $user = $request->user();
        $stockId = $this->resolveId($stock, 'stock');

        $receivedStock = DB::transaction(function () use ($client, $user, $stockId): Stock {
            $stock = Stock::query()
                ->where('client_id', $client->id)
                ->whereKey($stockId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($stock->status === 'confirmed') {
                abort(Response::HTTP_CONFLICT, 'This purchase order has already been received.');
            }

            $orderLines = $stock->entries()
                ->whereIn('movement_type', ['order', 'legacy'])
                ->where('status', StockStatus::PENDING->value)
                ->lockForUpdate()
                ->get();

            if ($orderLines->isEmpty()) {
                abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'This purchase order has no pending stock lines.');
            }

            foreach ($orderLines as $line) {
                $product = Product::query()
                    ->where('client_id', $client->id)
                    ->whereKey($line->product_id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $variant = $line->variant_id
                    ? ProductVariant::query()->where('product_id', $product->id)->whereKey($line->variant_id)->lockForUpdate()->firstOrFail()
                    : null;

                if (! $product->is_non_stock_item) {
                    $this->recordReceipt($client, $user, $stock, $line, $product, $variant);
                }

                $line->status = StockStatus::CONFIRMED;
                $line->quantity_recieved = $line->quantity;
                $line->confirmed_by_id = $user->id;
                $line->confirmed_at = now();
                $line->save();
            }

            $stock->status = 'confirmed';
            $stock->save();

            return $stock->fresh(['supplier', 'creator', 'entries.product', 'entries.variant']);
        });

        return response()->json([
            'success' => true,
            'procurement' => $this->serializeProcurement($receivedStock),
        ]);
    }

    public function expenditures(Request $request): JsonResponse
    {
        $client = $this->activeClient($request);
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:100'],
            'staff_uuid' => ['nullable', 'string', 'max:100'],
            'supplier' => ['nullable', 'string', 'max:100'],
            'supplier_exact' => ['sometimes', 'boolean'],
            'group_by' => ['nullable', Rule::in(['day', 'month'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $filters['group_by'] ??= 'month';

        $entries = $this->expenditureEntries($client, $filters);
        $journals = Journal::query()
            ->where('client_id', $client->id)
            ->whereIn('id', (clone $entries)->select('journal_id')->distinct())
            ->with([
                'entries' => function (Builder|Relation $query) use ($client, $filters): void {
                    $query->where('client_id', $client->id)
                        ->where('type', JournalEntryType::NEGATIVE->value)
                        ->where('meta->source', self::ExpenditureSource)
                        ->where(function (Builder|Relation $activeQuery): void {
                            $activeQuery->whereNull('has_amendment')->orWhere('has_amendment', false);
                        });
                    $this->applyExpenditureFilters($query, $filters);
                },
                'user',
            ])
            ->latest('date')
            ->paginate(30, ['*'], 'page', (int) ($filters['page'] ?? 1));

        $amendments = JournalEntry::query()
            ->where('client_id', $client->id)
            ->whereIn('journal_id', $journals->getCollection()->modelKeys())
            ->where('meta->source', self::ExpenditureSource)
            ->where('has_amendment', true)
            ->with('amend_by')
            ->orderBy('amendment_at')
            ->get()
            ->groupBy('journal_id');

        return response()->json([
            'success' => true,
            'expenditures' => $journals->getCollection()->map(function (Journal $journal) use ($amendments): array {
                return [
                    'id' => make_uuid($journal->id, 'journal'),
                    'title' => $journal->title,
                    'note' => $journal->note,
                    'date' => $journal->date,
                    'created_at' => $journal->created_at,
                    'entries' => $journal->entries->map(fn (JournalEntry $entry): array => [
                        'id' => make_uuid($entry->id, 'journal_entry'),
                        'label' => $entry->label,
                        'amount' => (float) $entry->amount,
                        'type' => $entry->type?->value ?? $entry->type,
                        'meta' => $entry->meta ?? [],
                    ])->values(),
                    'amendments' => $amendments->get($journal->id, collect())->map(fn (JournalEntry $entry): array => [
                        'id' => make_uuid($entry->id, 'journal_entry'),
                        'label' => $entry->label,
                        'amount' => (float) $entry->amount,
                        'meta' => $entry->meta ?? [],
                        'reason' => $entry->amendment_reason,
                        'amended_at' => $entry->amendment_at,
                        'amended_by' => $entry->amend_by?->name,
                    ])->values(),
                ];
            })->values(),
            'meta' => $this->paginationMeta($journals),
            'summary' => $this->expenditureSummary($entries, $filters['group_by']),
        ]);
    }

    public function storeExpenditure(Request $request): JsonResponse
    {
        $client = $this->activeClient($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
            'date' => ['required', 'date'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.staff_uuid' => ['nullable', 'string', 'max:100'],
            'items.*.item_name' => ['required', 'string', 'max:255'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.total_price' => ['required', 'numeric', 'min:0.01'],
            'items.*.staff' => ['nullable', 'string', 'max:255'],
            'items.*.vendor_name' => ['nullable', 'string', 'max:255'],
            'items.*.supplier_name' => ['nullable', 'string', 'max:255'],
        ]);
        $data['items'] = $this->normalizeExpenditureStaff($client, $data['items']);
        $user = $request->user();

        $journal = DB::transaction(function () use ($client, $user, $data): Journal {
            $journal = Journal::query()->create([
                'client_id' => $client->id,
                'user_id' => $user->id,
                'title' => trim($data['title']),
                'note' => $data['note'] ?? ' ',
                'date' => $data['date'],
            ]);

            foreach ($data['items'] as $item) {
                $meta = [
                    'source' => self::ExpenditureSource,
                    'staff_uuid' => $item['staff_uuid'] ?? null,
                    'item_name' => trim($item['item_name']),
                    'unit_price' => (float) $item['unit_price'],
                    'total_price' => (float) $item['total_price'],
                    'staff' => $item['staff'] ?? null,
                    'vendor_name' => $item['vendor_name'] ?? null,
                    'supplier_name' => $item['supplier_name'] ?? ($item['vendor_name'] ?? null),
                ];

                $journal->entries()->create([
                    'client_id' => $client->id,
                    'user_id' => $user->id,
                    'label' => $meta['item_name'],
                    'currency' => 'NGN',
                    'amount' => $meta['total_price'],
                    'type' => JournalEntryType::NEGATIVE->value,
                    'date' => $data['date'],
                    'is_adjustment' => false,
                    'is_verified' => false,
                    'meta' => $meta,
                ]);
            }

            return $journal->load('entries');
        });

        return response()->json([
            'success' => true,
            'expenditure' => [
                'id' => make_uuid($journal->id, 'journal'),
                'title' => $journal->title,
                'date' => $journal->date,
                'entries' => $journal->entries->map(fn (JournalEntry $entry): array => [
                    'id' => make_uuid($entry->id, 'journal_entry'),
                    'label' => $entry->label,
                    'amount' => (float) $entry->amount,
                    'type' => $entry->type?->value ?? $entry->type,
                    'meta' => $entry->meta ?? [],
                ])->values(),
            ],
        ], Response::HTTP_CREATED);
    }

    public function amendExpenditure(Request $request, string $journal): JsonResponse
    {
        $client = $this->activeClient($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
            'date' => ['required', 'date'],
            'amendment_reason' => ['required', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.staff_uuid' => ['nullable', 'string', 'max:100'],
            'items.*.item_name' => ['required', 'string', 'max:255'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.total_price' => ['required', 'numeric', 'min:0.01'],
            'items.*.staff' => ['nullable', 'string', 'max:255'],
            'items.*.vendor_name' => ['nullable', 'string', 'max:255'],
            'items.*.supplier_name' => ['nullable', 'string', 'max:255'],
        ]);
        $data['items'] = $this->normalizeExpenditureStaff($client, $data['items']);
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED);

        $journalId = $this->resolveId($journal, 'journal');
        abort_unless($journalId, Response::HTTP_NOT_FOUND);

        $amendedJournal = DB::transaction(function () use ($client, $user, $data, $journalId): Journal {
            $journal = Journal::query()
                ->where('client_id', $client->id)
                ->whereKey($journalId)
                ->lockForUpdate()
                ->firstOrFail();

            $currentEntries = JournalEntry::query()
                ->where('journal_id', $journal->id)
                ->where('client_id', $client->id)
                ->where('type', JournalEntryType::NEGATIVE->value)
                ->where('meta->source', self::ExpenditureSource)
                ->where(function (Builder $activeQuery): void {
                    $activeQuery->whereNull('has_amendment')->orWhere('has_amendment', false);
                })
                ->lockForUpdate()
                ->get();

            abort_if($currentEntries->isEmpty(), Response::HTTP_NOT_FOUND, 'The active expenditure journal was not found.');

            $reason = trim($data['amendment_reason']);
            $previousJournal = [
                'title' => $journal->title,
                'note' => $journal->note,
                'date' => $journal->date?->format('Y-m-d'),
            ];
            foreach ($currentEntries as $entry) {
                $entryMeta = $entry->meta ?? [];
                $entryMeta['amendment_snapshot'] = $previousJournal;

                $entry->forceFill([
                    'has_amendment' => true,
                    'amend_by_id' => $user->id,
                    'amendment_at' => now(),
                    'amendment_reason' => $reason,
                    'meta' => $entryMeta,
                ])->save();

                $journal->entries()->create([
                    'client_id' => $client->id,
                    'user_id' => $user->id,
                    'label' => 'Reversal: '.$entry->label,
                    'currency' => $entry->currency ?: 'NGN',
                    'amount' => $entry->amount,
                    'type' => JournalEntryType::POSITIVE->value,
                    'date' => now(),
                    'is_adjustment' => true,
                    'is_verified' => false,
                    'journal_entry_id' => $entry->id,
                    'meta' => [
                        'source' => 'xstore_expenditure_amendment',
                        'reverses_entry_uuid' => make_uuid($entry->id, 'journal_entry'),
                        'amendment_reason' => $reason,
                    ],
                ]);
            }

            $journal->forceFill([
                'title' => trim($data['title']),
                'note' => $data['note'] ?? ' ',
                'date' => $data['date'],
            ])->save();

            foreach ($data['items'] as $item) {
                $meta = [
                    'source' => self::ExpenditureSource,
                    'staff_uuid' => $item['staff_uuid'] ?? null,
                    'item_name' => trim($item['item_name']),
                    'unit_price' => (float) $item['unit_price'],
                    'total_price' => (float) $item['total_price'],
                    'staff' => $item['staff'] ?? null,
                    'vendor_name' => $item['vendor_name'] ?? null,
                    'supplier_name' => $item['supplier_name'] ?? ($item['vendor_name'] ?? null),
                    'amendment_reason' => $reason,
                ];

                $journal->entries()->create([
                    'client_id' => $client->id,
                    'user_id' => $user->id,
                    'label' => $meta['item_name'],
                    'currency' => 'NGN',
                    'amount' => $meta['total_price'],
                    'type' => JournalEntryType::NEGATIVE->value,
                    'date' => $data['date'],
                    'is_adjustment' => false,
                    'is_verified' => false,
                    'meta' => $meta,
                ]);
            }

            return $journal->load(['entries' => function (Builder|Relation $query) use ($client): void {
                $query->where('client_id', $client->id)
                    ->where('type', JournalEntryType::NEGATIVE->value)
                    ->where('meta->source', self::ExpenditureSource)
                    ->where(function (Builder|Relation $activeQuery): void {
                        $activeQuery->whereNull('has_amendment')->orWhere('has_amendment', false);
                    });
            }]);
        });

        return response()->json([
            'success' => true,
            'expenditure' => [
                'id' => make_uuid($amendedJournal->id, 'journal'),
                'title' => $amendedJournal->title,
                'date' => $amendedJournal->date,
                'entries' => $amendedJournal->entries->map(fn (JournalEntry $entry): array => [
                    'id' => make_uuid($entry->id, 'journal_entry'),
                    'label' => $entry->label,
                    'amount' => (float) $entry->amount,
                    'type' => $entry->type?->value ?? $entry->type,
                    'meta' => $entry->meta ?? [],
                ])->values(),
            ],
        ]);
    }

    /** @param array<string, mixed> $filters */
    private function expenditureEntries(Client $client, array $filters): Builder
    {
        $query = JournalEntry::query()
            ->where('journal_entries.client_id', $client->id)
            ->where('journal_entries.type', JournalEntryType::NEGATIVE->value)
            ->where('journal_entries.meta->source', self::ExpenditureSource)
            ->where(function (Builder $activeQuery): void {
                $activeQuery->whereNull('journal_entries.has_amendment')->orWhere('journal_entries.has_amendment', false);
            });

        $this->applyExpenditureFilters($query, $filters);

        return $query;
    }

    /** @param array<string, mixed> $filters */
    private function applyExpenditureFilters(Builder|Relation $query, array $filters): void
    {
        if (filled($filters['from'] ?? null)) {
            $query->whereDate('journal_entries.date', '>=', $filters['from']);
        }

        if (filled($filters['to'] ?? null)) {
            $query->whereDate('journal_entries.date', '<=', $filters['to']);
        }

        if (filled($filters['search'] ?? null)) {
            $search = trim($filters['search']);
            $query->where(function (Builder $searchQuery) use ($search): void {
                $searchQuery->where('journal_entries.meta->item_name', 'like', '%'.$search.'%')
                    ->orWhere('journal_entries.label', 'like', '%'.$search.'%')
                    ->orWhere('journal_entries.meta->staff', 'like', '%'.$search.'%')
                    ->orWhereHas('journal', function (Builder|Relation $journalQuery) use ($search): void {
                        $journalQuery->where('title', 'like', '%'.$search.'%')
                            ->orWhere('note', 'like', '%'.$search.'%');
                    });
            });
        }

        if (filled($filters['staff_uuid'] ?? null)) {
            $staffUuid = trim($filters['staff_uuid']);
            $staffId = $this->resolveId(ltrim($staffUuid, '@'), 'user');
            $normalizedUuid = $staffId ? make_uuid($staffId, 'user') : ltrim($staffUuid, '@');
            $query->where(function (Builder $staffQuery) use ($normalizedUuid): void {
                $staffQuery->where('journal_entries.meta->staff_uuid', $normalizedUuid)
                    ->orWhere('journal_entries.meta->staff_uuid', '@'.$normalizedUuid);
            });
        }

        if (filled($filters['supplier'] ?? null)) {
            $supplier = trim($filters['supplier']);
            if ($filters['supplier_exact'] ?? false) {
                $supplierNameExpression = "COALESCE(NULLIF({$this->analyticsJsonExpression('journal_entries.meta', 'supplier_name')}, ''), NULLIF({$this->analyticsJsonExpression('journal_entries.meta', 'vendor_name')}, ''))";
                $query->whereRaw("{$supplierNameExpression} = ?", [$supplier]);
            } else {
                $query->where(function (Builder $supplierQuery) use ($supplier): void {
                    $supplierQuery->where('journal_entries.meta->supplier_name', 'like', '%'.$supplier.'%')
                        ->orWhere('journal_entries.meta->vendor_name', 'like', '%'.$supplier.'%');
                });
            }
        }
    }

    /** @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function expenditureSummary(Builder $entries, string $groupBy): array
    {
        $totals = (clone $entries)
            ->selectRaw('COUNT(*) as entry_count, COUNT(DISTINCT journal_id) as journal_count, COALESCE(SUM(amount), 0) as total_amount')
            ->first();
        $periodExpression = $groupBy === 'day'
            ? $this->analyticsDayExpression('journal_entries.date')
            : $this->analyticsMonthExpression('journal_entries.date');
        $periods = (clone $entries)
            ->selectRaw("MIN({$periodExpression}) as period, COALESCE(SUM(journal_entries.amount), 0) as total_amount, COUNT(*) as entry_count")
            ->groupByRaw($periodExpression)
            ->orderBy('period')
            ->get()
            ->map(fn (JournalEntry $entry): array => [
                'period' => (string) $entry->period,
                'total_amount' => round((float) $entry->total_amount, 2),
                'entry_count' => (int) $entry->entry_count,
            ])
            ->all();

        $itemNameExpression = "COALESCE(NULLIF({$this->analyticsJsonExpression('journal_entries.meta', 'item_name')}, ''), journal_entries.label)";
        $itemsBySpend = $this->expenditureItemTotals(clone $entries, $itemNameExpression, 'total_spend');
        $itemsByFrequency = $this->expenditureItemTotals(clone $entries, $itemNameExpression, 'entry_count');
        $staffTotals = $this->expenditureStaffTotals(clone $entries);
        $supplierTotals = $this->expenditureSupplierTotals(clone $entries);
        $totalAmount = (float) ($totals?->total_amount ?? 0);
        $entryCount = (int) ($totals?->entry_count ?? 0);

        return [
            'total_amount' => round($totalAmount, 2),
            'entry_count' => $entryCount,
            'journal_count' => (int) ($totals?->journal_count ?? 0),
            'average_entry_amount' => $entryCount > 0 ? round($totalAmount / $entryCount, 2) : 0,
            'group_by' => $groupBy,
            'periods' => $periods,
            'items_by_spend' => $itemsBySpend,
            'items_by_frequency' => $itemsByFrequency,
            'staff_totals' => $staffTotals,
            'supplier_totals' => $supplierTotals,
        ];
    }

    /** @return list<array{item_name: string, total_spend: float, entry_count: int}> */
    private function expenditureItemTotals(Builder $entries, string $itemNameExpression, string $sortBy): array
    {
        return $entries
            ->selectRaw("MIN({$itemNameExpression}) as item_name, COALESCE(SUM(journal_entries.amount), 0) as total_spend, COUNT(*) as entry_count")
            ->groupByRaw($itemNameExpression)
            ->orderByDesc($sortBy)
            ->orderBy('item_name')
            ->limit(8)
            ->get()
            ->map(fn (JournalEntry $entry): array => [
                'item_name' => (string) $entry->item_name,
                'total_spend' => round((float) $entry->total_spend, 2),
                'entry_count' => (int) $entry->entry_count,
            ])
            ->all();
    }

    /** @return list<array{staff_uuid: string, staff_name: string, total_amount: float, entry_count: int}> */
    private function expenditureStaffTotals(Builder $entries): array
    {
        $staffUuidExpression = $this->analyticsJsonExpression('journal_entries.meta', 'staff_uuid');
        $staffNameExpression = $this->analyticsJsonExpression('journal_entries.meta', 'staff');

        return $entries
            ->whereRaw("NULLIF({$staffUuidExpression}, '') IS NOT NULL")
            ->selectRaw("MIN({$staffUuidExpression}) as staff_uuid, MIN({$staffNameExpression}) as staff_name, COALESCE(SUM(journal_entries.amount), 0) as total_amount, COUNT(*) as entry_count")
            ->groupByRaw("{$staffUuidExpression}, {$staffNameExpression}")
            ->orderByDesc('total_amount')
            ->limit(10)
            ->get()
            ->map(fn (JournalEntry $entry): array => [
                'staff_uuid' => ltrim((string) $entry->staff_uuid, '@'),
                'staff_name' => (string) ($entry->staff_name ?? 'Staff member'),
                'total_amount' => round((float) $entry->total_amount, 2),
                'entry_count' => (int) $entry->entry_count,
            ])
            ->all();
    }

    /** @return list<array{supplier_name: string, total_amount: float, entry_count: int}> */
    private function expenditureSupplierTotals(Builder $entries): array
    {
        $supplierNameExpression = "COALESCE(NULLIF({$this->analyticsJsonExpression('journal_entries.meta', 'supplier_name')}, ''), NULLIF({$this->analyticsJsonExpression('journal_entries.meta', 'vendor_name')}, ''))";

        return $entries
            ->whereRaw("NULLIF({$supplierNameExpression}, '') IS NOT NULL")
            ->selectRaw("MIN({$supplierNameExpression}) as supplier_name, COALESCE(SUM(journal_entries.amount), 0) as total_amount, COUNT(*) as entry_count")
            ->groupByRaw($supplierNameExpression)
            ->orderByDesc('total_amount')
            ->limit(10)
            ->get()
            ->map(fn (JournalEntry $entry): array => [
                'supplier_name' => (string) $entry->supplier_name,
                'total_amount' => round((float) $entry->total_amount, 2),
                'entry_count' => (int) $entry->entry_count,
            ])
            ->all();
    }

    /** @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function normalizeExpenditureStaff(Client $client, array $items): array
    {
        $staffIdsByItem = [];
        foreach ($items as $index => $item) {
            $staffUuid = trim((string) ($item['staff_uuid'] ?? ''));
            if ($staffUuid === '') {
                continue;
            }

            $staffId = $this->resolveId(ltrim($staffUuid, '@'), 'user');
            if (! $staffId) {
                throw ValidationException::withMessages([
                    "items.{$index}.staff_uuid" => ['Select a staff member from this business.'],
                ]);
            }

            $staffIdsByItem[$index] = $staffId;
        }

        if ($staffIdsByItem === []) {
            return $items;
        }

        $memberships = UserClient::query()
            ->where('client_id', $client->id)
            ->where('is_staff', true)
            ->whereIn('user_id', array_values(array_unique($staffIdsByItem)))
            ->with('user:id,name')
            ->get()
            ->keyBy('user_id');

        foreach ($staffIdsByItem as $index => $staffId) {
            $membership = $memberships->get($staffId);
            if (! $membership?->user) {
                throw ValidationException::withMessages([
                    "items.{$index}.staff_uuid" => ['Select a staff member from this business.'],
                ]);
            }

            $items[$index]['staff_uuid'] = make_uuid($staffId, 'user');
            $items[$index]['staff'] = $membership->user->name;
        }

        return $items;
    }

    private function analyticsDayExpression(string $column): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => "strftime('%Y-%m-%d', {$column})",
            'pgsql' => "TO_CHAR({$column}, 'YYYY-MM-DD')",
            default => "DATE_FORMAT({$column}, '%Y-%m-%d')",
        };
    }

    private function analyticsJsonExpression(string $column, string $key): string
    {
        $path = '$.'.$key;

        return match (DB::connection()->getDriverName()) {
            'sqlite' => "json_extract({$column}, '{$path}')",
            'pgsql' => "{$column}->>'{$key}'",
            default => "JSON_UNQUOTE(JSON_EXTRACT({$column}, '{$path}'))",
        };
    }

    /** @return array<string, mixed> */
    private function productRules(?Product $product = null): array
    {
        $skuRule = Rule::unique('products', 'sku');
        if ($product) {
            $skuRule->ignore($product->id);
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:64', $skuRule],
            'category_id' => ['required', 'max:80'],
            'brand' => ['nullable', 'string', 'max:255'],
            'sub_title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'sale_price' => ['required', 'numeric', 'min:0'],
            'stock_price' => ['nullable', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'between:0,100'],
            'status' => ['nullable', Rule::in(array_column(ProductStatus::cases(), 'value'))],
            'type' => ['nullable', Rule::in(array_column(ProductType::cases(), 'value'))],
            'min_stock_value' => ['nullable', 'integer', 'min:0'],
            'has_reminder' => ['sometimes', 'boolean'],
            'is_non_stock_item' => ['sometimes', 'boolean'],
            'is_index_able' => ['sometimes', 'boolean'],
            'variants' => ['sometimes', 'array', 'max:100'],
            'variants.*.id' => ['nullable', 'string', 'max:80'],
            'variants.*.sku' => ['nullable', 'string', 'max:64'],
            'variants.*.label' => ['nullable', 'string', 'max:255'],
            'variants.*.size' => ['nullable', 'string', 'max:255'],
            'variants.*.color' => ['nullable', 'string', 'max:255'],
            'variants.*.si_unit' => ['nullable', 'string', 'max:80'],
            'variants.*.weight' => ['nullable', 'numeric', 'min:0'],
            'variants.*.stock_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.sale_price' => ['required_with:variants', 'numeric', 'min:0'],
            'available_stock' => ['prohibited'],
            'sold' => ['prohibited'],
            'variants.*.available_stock' => ['prohibited'],
            'variants.*.sold' => ['prohibited'],
            'client_id' => ['prohibited'],
            'user_id' => ['prohibited'],
        ];
    }

    /** @param array<string, mixed> $data */
    private function fillProduct(Product $product, array $data): void
    {
        $product->name = trim($data['name']);
        $product->sku = filled($data['sku'] ?? null) ? trim($data['sku']) : $product->sku;
        $product->brand = $data['brand'] ?? null;
        $product->sub_title = $data['sub_title'] ?? null;
        $product->description = $data['description'] ?? null;
        $product->sale_price = (float) $data['sale_price'];
        $product->stock_price = (float) ($data['stock_price'] ?? 0);
        $product->real_price = (float) ($data['real_price'] ?? $product->real_price ?? $data['sale_price']);
        $product->discount = (float) ($data['discount'] ?? $product->discount ?? 0);
        $product->status = $data['status'] ?? ($product->exists ? $product->status : ProductStatus::ACTIVE->value);
        $product->type = $data['type'] ?? $product->type ?? ProductType::ITEM->value;
        $product->min_stock_value = (int) ($data['min_stock_value'] ?? $product->min_stock_value ?? 3);
        $product->has_reminder = (bool) ($data['has_reminder'] ?? $product->has_reminder ?? true);
        $product->is_non_stock_item = (bool) ($data['is_non_stock_item'] ?? $product->is_non_stock_item ?? false);
        $product->is_index_able = (bool) ($data['is_index_able'] ?? ($product->exists ? $product->is_index_able : true));
    }

    /** @param array<int, array<string, mixed>> $variants */
    private function saveVariants(Product $product, Client $client, array $variants, bool $syncRemoved = false): void
    {
        $savedVariantIds = [];

        foreach ($variants as $variantData) {
            $variantId = blank($variantData['id'] ?? null)
                ? null
                : $this->resolveId($variantData['id'], 'variant');
            $variant = $variantId
                ? ProductVariant::query()->where('product_id', $product->id)->whereKey($variantId)->firstOrFail()
                : new ProductVariant(['product_id' => $product->id]);

            $sku = trim((string) ($variantData['sku'] ?? ''));
            if ($sku !== '') {
                $duplicateSku = ProductVariant::query()
                    ->where('sku', $sku)
                    ->when($variant->exists, fn (Builder $query) => $query->whereKeyNot($variant->id))
                    ->exists();
                if ($duplicateSku) {
                    abort(Response::HTTP_UNPROCESSABLE_ENTITY, "The variant SKU '{$sku}' is already in use.");
                }
                $variant->sku = $sku;
            }

            foreach (['label', 'size', 'color', 'si_unit'] as $field) {
                $variant->{$field} = $variantData[$field] ?? null;
            }
            $variant->weight = $variantData['weight'] ?? null;
            $variant->stock_price = (float) ($variantData['stock_price'] ?? 0);
            $variant->sale_price = (float) $variantData['sale_price'];
            $variant->product_global_key = $product->global_key;
            $variant->save();

            if (blank($variant->sku)) {
                $variant->sku = $this->defaultVariantSku($client, $variant);
                $variant->save();
            }

            $savedVariantIds[] = $variant->id;
        }

        if (! $syncRemoved) {
            return;
        }

        $removedVariantsQuery = ProductVariant::query()->where('product_id', $product->id);
        if ($savedVariantIds !== []) {
            $removedVariantsQuery->whereNotIn('id', $savedVariantIds);
        }

        $removedVariants = $removedVariantsQuery->lockForUpdate()->get();
        if ($removedVariants->contains(fn (ProductVariant $variant): bool => (int) $variant->available_stock > 0)) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Variants with available stock cannot be removed. Resolve their inventory first.');
        }

        foreach ($removedVariants as $variant) {
            $variant->delete();
        }
    }

    private function findUsableCategory(Client $client, string $categoryIdentifier): ProductCategory
    {
        $categoryId = $this->resolveId($categoryIdentifier, 'product_category');
        $query = ProductCategory::query()->whereKey($categoryId)->where('status', 'active');

        // leave it commented for now
        // if ($client->use_generic_product_categories) {
        //     $query->where(fn(Builder $categoryQuery) => $categoryQuery->where('client_id', $client->id)->orWhereNull('client_id'));
        // } else {
        //     $query->where('client_id', $client->id);
        // }

        return $query->first();
    }

    private function authorizeWorkspaceStaffManagement(Request $request, Client $client): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED);
        $isWorkspaceOwner = (int) $client->user_id === (int) $user->getKey();
        $hasStaffManagementPermission = check_if(user_access($user), 'staff_management');

        abort_unless(
            $isWorkspaceOwner || $hasStaffManagementPermission,
            Response::HTTP_FORBIDDEN,
            'Staff management requires workspace owner access or the staff_management permission.',
        );

        return $user;
    }

    private function activeClient(Request $request): Client
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED);

        $client = Client::query()
            ->whereKey($user->client_id)
            ->where(function (Builder $query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhereHas('users', fn (Builder $users) => $users->whereKey($user->id));
            })
            ->first();

        abort_unless($client, Response::HTTP_CONFLICT, 'Choose a business account before opening XStore.');

        return $client;
    }

    private function productForClient(Client $client, string $identifier): Builder
    {
        return Product::query()
            ->where('client_id', $client->id)
            ->whereKey($this->resolveId($identifier, 'product'));
    }

    private function resolveId(mixed $identifier, string $type): ?int
    {
        if (is_int($identifier) || (is_string($identifier) && ctype_digit($identifier))) {
            return (int) $identifier;
        }

        if (! is_string($identifier) || trim($identifier) === '') {
            return null;
        }

        $identifier = ltrim(trim($identifier), '#');
        $resolvedId = get_id($identifier, $type);

        return $resolvedId > 0 ? (int) $resolvedId : null;
    }

    private function defaultProductSku(Client $client, Product $product): string
    {
        return sprintf('CX-%s-P-%06d', $client->id, $product->id);
    }

    private function defaultVariantSku(Client $client, ProductVariant $variant): string
    {
        return sprintf('CX-%s-V-%06d', $client->id, $variant->id);
    }

    private function applyProductFilters(Builder $query, array $filters): void
    {
        if (filled($filters['search'] ?? null)) {
            $search = trim($filters['search']);
            $query->where(function (Builder $searchQuery) use ($search): void {
                $searchQuery->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")
                    ->orWhere('brand', 'like', "%{$search}%")
                    ->orWhere('sub_title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if (filled($filters['category_id'] ?? null)) {
            $query->where('category_id', $this->resolveId((string) $filters['category_id'], 'product_category') ?? -1);
        }

        if (isset($filters['min_price'])) {
            $query->where('sale_price', '>=', $filters['min_price']);
        }

        if (isset($filters['max_price'])) {
            $query->where('sale_price', '<=', $filters['max_price']);
        }

        if (array_key_exists('is_index_able', $filters) && $filters['is_index_able'] !== null) {
            $query->where('is_index_able', (bool) $filters['is_index_able']);
        }

        if (($filters['availability'] ?? 'all') === 'in_stock') {
            $query->where(function (Builder $stockQuery): void {
                $stockQuery->where('is_non_stock_item', true)
                    ->orWhere('available_stock', '>', 0)
                    ->orWhereHas('variants', fn (Builder $variants) => $variants->where('available_stock', '>', 0));
            });
        } elseif (($filters['availability'] ?? 'all') === 'out_of_stock') {
            $query->where('is_non_stock_item', false)
                ->where('available_stock', '<=', 0)
                ->whereDoesntHave('variants', fn (Builder $variants) => $variants->where('available_stock', '>', 0));
        }

        match ($filters['sort'] ?? 'newest') {
            'oldest' => $query->oldest(),
            'price_asc' => $query->orderBy('sale_price'),
            'price_desc' => $query->orderByDesc('sale_price'),
            'name' => $query->orderBy('name'),
            default => $query->latest(),
        };
    }

    private function withProductLikeCounts(Builder $query, Request $request): Builder
    {
        $userId = $request->user()?->getAuthIdentifier() ?? 0;

        return $query->withCount([
            'likes' => fn (Builder $likes): Builder => $likes->whereNull('variant_id'),
            'likes as liked_by_user_count' => fn (Builder $likes): Builder => $likes
                ->whereNull('variant_id')
                ->where('user_id', $userId),
        ]);
    }

    /** @return array<string, mixed> */
    private function serializeProduct(Product $product): array
    {
        $imageList = $product->images->map(fn (FileSystemItem $image): array => [
            'id' => $image->id,
            'name' => $image->name,
            'url' => $image->storage_path,
        ])->values();

        return [
            'id' => make_uuid($product->id, 'product'),
            'uuid' => '#'.make_uuid($product->id, 'product'),
            'sku' => $product->sku,
            'global_key' => $product->global_key,
            'client_id' => make_uuid($product->client_id, 'client'),
            'user_id' => make_uuid($product->user_id, 'user'),
            'name' => $product->name,
            'brand' => $product->brand,
            'sub_title' => $product->sub_title,
            'description' => $product->description,
            'sale_price' => (float) $product->sale_price,
            'stock_price' => (float) $product->stock_price,
            'discount' => (float) $product->discount,
            'available_stock' => $product->is_non_stock_item ? null : (int) $product->available_stock,
            'sold' => (int) $product->sold,
            'likes_count' => (int) ($product->likes_count ?? 0),
            'is_liked' => (int) ($product->liked_by_user_count ?? 0) > 0,
            'min_stock_value' => (int) $product->min_stock_value,
            'has_reminder' => (bool) $product->has_reminder,
            'is_non_stock_item' => (bool) $product->is_non_stock_item,
            'is_index_able' => (bool) $product->is_index_able,
            'type' => $product->type?->value ?? $product->type,
            'status' => $product->status?->value ?? $product->status,
            'category_id' => $product->category_id,
            'category' => $product->category ? [
                'id' => $product->category->id,
                'title' => $product->category->title,
            ] : null,
            'store' => $product->client ? [
                'id' => make_uuid($product->client->id, 'client'),
                'name' => $product->client->name,
            ] : null,
            'client' => $product->client ? [
                'id' => make_uuid($product->client->id, 'client'),
                'name' => $product->client->name,
            ] : null,
            'image_url' => $imageList->first()['url'] ?? null,
            'images' => $imageList,
            'variants' => $product->variants->map(fn (ProductVariant $variant): array => [
                'id' => make_uuid($variant->id, 'variant'),
                'sku' => $variant->sku,
                'label' => $variant->label,
                'size' => $variant->size,
                'color' => $variant->color,
                'si_unit' => $variant->si_unit,
                'weight' => $variant->weight,
                'stock_price' => (float) $variant->stock_price,
                'sale_price' => (float) $variant->sale_price,
                'available_stock' => (int) $variant->available_stock,
                'sold' => (int) $variant->sold,
            ])->values(),
            'created_at' => $product->created_at,
            'updated_at' => $product->updated_at,
        ];
    }

    /** @return array<int, array{id: int, title: string}> */
    private function clientCategories(Client $client): array
    {
        return ProductCategory::query()
            ->where('status', 'active')
            ->where(function (Builder $query) use ($client): void {
                $query->where('client_id', $client->id);
                if ($client->use_generic_product_categories || $client->id === 1) {
                    $query->orWhereNull('client_id');
                }
            })
            ->orderBy('title')
            ->get(['id', 'title'])
            ->map(fn (ProductCategory $category): array => ['id' => $category->id, 'title' => $category->title])
            ->all();
    }

    /** @return array<string, int> */
    private function paginationMeta(mixed $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    /**
     * @return array{
     *     total_products: int,
     *     units_available: int,
     *     low_stock_count: int,
     *     inventory_value: float,
     *     sales_month: float,
     *     procurement_value: float,
     *     expenditure_month: float,
     *     monthly_trends: list<array{month: string, label: string, sales: float, procurement: float, expenditure: float}>
     * }
     */
    private function analyticsFor(Client $client): array
    {
        $products = Product::query()->where('client_id', $client->id)->where('is_non_stock_item', false);
        $totalProducts = Product::query()->where('client_id', $client->id)->count();
        $baseUnits = (int) (clone $products)->sum('available_stock');
        $variantUnits = (int) ProductVariant::query()
            ->whereHas('product', fn (Builder $query) => $query->where('client_id', $client->id))
            ->sum('available_stock');
        $baseValue = (float) (clone $products)->selectRaw('COALESCE(SUM(available_stock * stock_price), 0) as inventory_value')->value('inventory_value');
        $variantValue = (float) ProductVariant::query()
            ->whereHas('product', fn (Builder $query) => $query->where('client_id', $client->id))
            ->selectRaw('COALESCE(SUM(available_stock * stock_price), 0) as inventory_value')
            ->value('inventory_value');
        $productTable = (new Product)->getTable();
        $variantTable = (new ProductVariant)->getTable();
        $variantStock = ProductVariant::query()
            ->selectRaw("COALESCE(SUM({$variantTable}.available_stock), 0)")
            ->whereColumn("{$variantTable}.product_id", "{$productTable}.id");
        $lowProducts = (clone $products)
            ->whereRaw(
                "{$productTable}.available_stock + ({$variantStock->toSql()}) <= {$productTable}.min_stock_value",
                $variantStock->getBindings(),
            )
            ->count();
        $currentTime = now();
        $monthStart = $currentTime->copy()->startOfMonth();
        $trendStart = $monthStart->copy()->subMonths(5);
        $createdAtMonthExpression = $this->analyticsMonthExpression('created_at');
        $expenditureMonthExpression = $this->analyticsMonthExpression('date');
        $monthlyTrends = [];

        for ($monthOffset = 0; $monthOffset < 6; $monthOffset++) {
            $month = $trendStart->copy()->addMonths($monthOffset);
            $monthKey = $month->format('Y-m');
            $monthlyTrends[$monthKey] = [
                'month' => $monthKey,
                'label' => $month->format('M y'),
                'sales' => 0.0,
                'procurement' => 0.0,
                'expenditure' => 0.0,
            ];
        }

        $monthlySales = Sale::query()
            ->where('client_id', $client->id)
            ->whereBetween('created_at', [$trendStart, $currentTime])
            ->selectRaw("{$createdAtMonthExpression} as month_key, COALESCE(SUM(total), 0) as total")
            ->groupByRaw($createdAtMonthExpression)
            ->get();

        foreach ($monthlySales as $monthlyTotal) {
            $monthKey = (string) $monthlyTotal->month_key;
            if (isset($monthlyTrends[$monthKey])) {
                $monthlyTrends[$monthKey]['sales'] = round((float) $monthlyTotal->total, 2);
            }
        }

        $monthlyProcurements = Stock::query()
            ->where('client_id', $client->id)
            ->whereBetween('created_at', [$trendStart, $currentTime])
            ->selectRaw("{$createdAtMonthExpression} as month_key, COALESCE(SUM(total_amount), 0) as total")
            ->groupByRaw($createdAtMonthExpression)
            ->get();

        foreach ($monthlyProcurements as $monthlyTotal) {
            $monthKey = (string) $monthlyTotal->month_key;
            if (isset($monthlyTrends[$monthKey])) {
                $monthlyTrends[$monthKey]['procurement'] = round((float) $monthlyTotal->total, 2);
            }
        }

        $monthlyExpenditures = JournalEntry::query()
            ->where('client_id', $client->id)
            ->where('type', JournalEntryType::NEGATIVE->value)
            ->where('meta->source', self::ExpenditureSource)
            ->where(function (Builder $activeQuery): void {
                $activeQuery->whereNull('has_amendment')->orWhere('has_amendment', false);
            })
            ->whereBetween('date', [$trendStart, $currentTime])
            ->selectRaw("{$expenditureMonthExpression} as month_key, COALESCE(SUM(amount), 0) as total")
            ->groupByRaw($expenditureMonthExpression)
            ->get();

        foreach ($monthlyExpenditures as $monthlyTotal) {
            $monthKey = (string) $monthlyTotal->month_key;
            if (isset($monthlyTrends[$monthKey])) {
                $monthlyTrends[$monthKey]['expenditure'] = round((float) $monthlyTotal->total, 2);
            }
        }

        return [
            'total_products' => $totalProducts,
            'units_available' => $baseUnits + $variantUnits,
            'low_stock_count' => $lowProducts,
            'inventory_value' => round($baseValue + $variantValue, 2),
            'sales_month' => (float) Sale::query()
                ->where('client_id', $client->id)
                ->whereBetween('created_at', [$monthStart, $currentTime])
                ->sum('total'),
            'procurement_value' => (float) Stock::query()->where('client_id', $client->id)->sum('total_amount'),
            'expenditure_month' => (float) JournalEntry::query()
                ->where('client_id', $client->id)
                ->where('type', JournalEntryType::NEGATIVE->value)
                ->where('meta->source', self::ExpenditureSource)
                ->where(function (Builder $activeQuery): void {
                    $activeQuery->whereNull('has_amendment')->orWhere('has_amendment', false);
                })
                ->whereBetween('date', [$monthStart, $currentTime])
                ->sum('amount'),
            'monthly_trends' => array_values($monthlyTrends),
        ];
    }

    private function analyticsMonthExpression(string $column): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => "strftime('%Y-%m', {$column})",
            'pgsql' => "TO_CHAR({$column}, 'YYYY-MM')",
            default => "DATE_FORMAT({$column}, '%Y-%m')",
        };
    }

    /** @return array<string, mixed> */
    private function serializeProcurement(Stock $stock): array
    {
        return [
            'id' => make_uuid($stock->id, 'stock'),
            'uuid' => '#'.make_uuid($stock->id, 'stock'),
            'title' => $stock->title,
            'invoice_number' => $stock->invoice_number,
            'note' => $stock->note,
            'status' => $stock->status,
            'payment_status' => $stock->payment_status,
            'other_fees' => (float) $stock->other_fees,
            'total_amount' => (float) $stock->total_amount,
            'paid_amount' => (float) $stock->paid_amount,
            'order_date' => $stock->order_date,
            'expected_date' => $stock->expected_date,
            'supplier' => $stock->supplier ? [
                'id' => make_uuid($stock->supplier->id, 'client'),
                'name' => $stock->supplier->name,
            ] : null,
            'entries' => $stock->entries
                ->whereIn('movement_type', ['order', 'legacy'])
                ->map(fn (StockEntry $entry): array => [
                    'id' => make_uuid($entry->id, 'stock_entry'),
                    'product_id' => make_uuid($entry->product_id, 'product'),
                    'variant_id' => $entry->variant_id ? make_uuid($entry->variant_id, 'variant') : null,
                    'quantity' => (int) $entry->quantity,
                    'quantity_recieved' => (int) $entry->quantity_recieved,
                    'unit_cost_price' => (float) $entry->unit_cost_price,
                    'sale_price' => (float) $entry->sale_price,
                    'status' => $entry->status?->value ?? $entry->status,
                    'product' => $entry->product ? [
                        'id' => make_uuid($entry->product->id, 'product'),
                        'name' => $entry->product->name,
                    ] : null,
                    'variant' => $entry->variant ? [
                        'id' => make_uuid($entry->variant->id, 'variant'),
                        'label' => $entry->variant->label,
                        'sku' => $entry->variant->sku,
                    ] : null,
                ])->values(),
        ];
    }

    private function paymentStatus(float $paidAmount, float $totalAmount): string
    {
        if ($paidAmount <= 0) {
            return 'unpaid';
        }

        return $paidAmount >= $totalAmount ? 'paid' : 'partial';
    }

    private function recordReceipt(
        Client $client,
        User $user,
        Stock $stock,
        StockEntry $orderLine,
        Product $product,
        ?ProductVariant $variant,
    ): void {
        $target = $variant
            ? ProductVariant::query()->where('product_id', $product->id)->whereKey($variant->id)->lockForUpdate()->firstOrFail()
            : Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
        $before = (int) $target->available_stock;
        $quantity = (int) $orderLine->quantity;
        $after = $before + $quantity;
        $target->available_stock = $after;
        $target->save();

        StockEntry::query()->create([
            'last_stock_entry_id' => $orderLine->id,
            'client_id' => $client->id,
            'created_by_id' => $user->id,
            'confirmed_by_id' => $user->id,
            'stock_id' => $stock->id,
            'product_id' => $product->id,
            'variant_id' => $variant?->id,
            'quantity' => $quantity,
            'quantity_recieved' => $quantity,
            'quantity_damage' => 0,
            'available_stock_before' => $before,
            'available_stock_after' => $after,
            'unit_cost_price' => $orderLine->unit_cost_price,
            'sale_price' => $orderLine->sale_price,
            'status' => StockStatus::CONFIRMED->value,
            'movement_type' => 'receipt',
            'confirmed_at' => now(),
            'note' => 'Received against purchase order '.$stock->title,
        ]);
    }
}
