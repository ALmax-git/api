<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Blog;
use App\Models\Client;
use App\Models\FileShare;
use App\Models\JournalEntry;
use App\Models\LeaveRequestTask;
use App\Models\PosCart;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Project;
use App\Models\Stock;
use App\Models\StockEntry;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserClient;
use BackedEnum;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class OsReferenceController extends Controller
{
    private const array ReferenceTypes = [
        'blog',
        'client',
        'product',
        'product_variant',
        'user',
        'pos_cart',
        'ticket',
        'journal_entry',
        'stock',
        'stock_entry',
        'file_share',
        'project',
        'task',
    ];

    public function resolve(Request $request): JsonResponse
    {
        /** @var User $requester */
        $requester = $request->user();
        $validated = $request->validate([
            'type' => ['required', 'string', Rule::in(self::ReferenceTypes)],
            'uuid' => ['required', 'string', 'regex:/\A[A-Fa-f0-9]{4,8}\z/'],
        ]);
        $type = $validated['type'];
        $uuid = strtolower($validated['uuid']);
        $id = $this->decodeIdentifier($uuid, $type);

        if (! $id) {
            abort(Response::HTTP_NOT_FOUND);
        }

        $reference = match ($type) {
            'blog' => $this->resolveBlog($id, $uuid),
            'client' => $this->resolveClient($requester, $id, $uuid),
            'product' => $this->resolveProduct($id, $uuid),
            'product_variant' => $this->resolveProductVariant($id, $uuid),
            'user' => $this->resolveUser($requester, $id, $uuid),
            'pos_cart' => $this->resolveCart($requester, $id, $uuid),
            'ticket' => $this->resolveTicket($requester, $id, $uuid),
            'journal_entry' => $this->resolveJournalEntry($requester, $id, $uuid),
            'stock' => $this->resolveStock($requester, $id, $uuid),
            'stock_entry' => $this->resolveStockEntry($requester, $id, $uuid),
            'file_share' => $this->resolveFileShare($requester, $id, $uuid),
            'project' => $this->resolveProject($requester, $id, $uuid),
            'task' => $this->resolveTask($requester, $id, $uuid),
            default => null,
        };

        if ($reference === null) {
            abort(Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'success' => true,
            'reference' => $reference,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function resolveBlog(int $id, string $uuid): ?array
    {
        $blog = Blog::query()
            ->published()
            ->whereKey($id)
            ->first();

        if (! $blog) {
            return null;
        }

        $summary = $blog->excerpt ?: $blog->sub_title ?: $blog->content;

        return $this->makeReference(
            'blog',
            $uuid,
            (string) $blog->title,
            'Published article',
            $this->plainText($summary),
            ['Published' => $blog->publish_at?->toFormattedDateString() ?? $blog->created_at?->toFormattedDateString() ?? ''],
        );
    }

    /** @return array<string, mixed>|null */
    private function resolveClient(User $requester, int $id, string $uuid): ?array
    {
        $client = Client::query()->whereKey($id)->first();

        if (! $client || ! $this->canAccessClient($requester, $client->id)) {
            return null;
        }

        return $this->makeReference(
            'client',
            $uuid,
            (string) $client->name,
            'Business workspace',
            $this->plainText($client->tagline ?: $client->overview ?: $client->description),
            [],
        );
    }

    /** @return array<string, mixed>|null */
    private function resolveProduct(int $id, string $uuid): ?array
    {
        $product = Product::query()->with('client')->whereKey($id)->first();

        if (! $product) {
            return null;
        }

        $chatAction = $this->storeChatAction($product->client);
        $details = [];
        if ($product->client?->show_pricing) {
            $details['Price'] = '₦'.number_format((float) $product->sale_price, 2);
        }

        return $this->makeReference(
            'product',
            $uuid,
            (string) $product->name,
            $product->sub_title ?: $product->brand ?: 'Product',
            $this->plainText($product->description),
            $details + ['Store' => (string) ($product->client?->name ?? 'Core X store')],
            $chatAction,
        );
    }

    /** @return array<string, mixed>|null */
    private function resolveProductVariant(int $id, string $uuid): ?array
    {
        $variant = ProductVariant::query()->with('product.client')->whereKey($id)->first();

        if (! $variant || ! $variant->product) {
            return null;
        }

        $product = $variant->product;
        $details = [];
        if ($product->client?->show_pricing) {
            $details['Price'] = '₦'.number_format((float) $variant->sale_price, 2);
        }
        if ($variant->sku) {
            $details['SKU'] = (string) $variant->sku;
        }

        return $this->makeReference(
            'product_variant',
            $uuid,
            (string) ($variant->label ?: $product->name),
            'Variant of '.(string) $product->name,
            $this->plainText($product->description),
            $details + ['Store' => (string) ($product->client?->name ?? 'Core X store')],
            $this->storeChatAction($product->client),
        );
    }

    /** @return array<string, mixed>|null */
    private function resolveUser(User $requester, int $id, string $uuid): ?array
    {
        $user = User::query()->whereKey($id)->first();

        if (! $user) {
            return null;
        }

        if ($user->visibility === 'public') {
            return $this->makeReference(
                'user',
                $uuid,
                (string) $user->name,
                '@'.$uuid,
                $this->plainText($user->bio),
                [],
            );
        }

        $activeClientId = (int) ($requester->client_id ?? 0);
        $isClientAdmin = $activeClientId > 0
            && Client::query()->whereKey($activeClientId)->where('user_id', $requester->id)->exists();
        $isTargetStaff = $activeClientId > 0
            && (int) $user->client_id === $activeClientId
            && UserClient::query()
                ->where('client_id', $activeClientId)
                ->where('user_id', $user->id)
                ->where('is_staff', true)
                ->exists();

        if ($isClientAdmin && $isTargetStaff) {
            return $this->makeReference(
                'user',
                $uuid,
                (string) $user->name,
                'Private staff profile',
                'This private profile is only visible to its business admin.',
                [],
            );
        }

        return $this->makeReference(
            'user',
            $uuid,
            'Private user',
            'Profile details are private',
            'This person has chosen to keep their profile private.',
            [],
        );
    }

    /** @return array<string, mixed>|null */
    private function resolveCart(User $requester, int $id, string $uuid): ?array
    {
        $cart = PosCart::query()->whereKey($id)->where('user_id', $requester->id)->first();

        if (! $cart) {
            return null;
        }

        return $this->makeReference(
            'pos_cart',
            $uuid,
            (string) ($cart->customer_name ?: 'Shopping cart'),
            'Your cart',
            'This cart is visible only to its owner.',
            ['Items' => (string) count($cart->items ?? [])],
        );
    }

    /** @return array<string, mixed>|null */
    private function resolveTicket(User $requester, int $id, string $uuid): ?array
    {
        $ticket = Ticket::query()->with(['event', 'type'])->whereKey($id)->where('user_id', $requester->id)->first();

        if (! $ticket) {
            return null;
        }

        $eventName = (string) (data_get($ticket, 'event.title') ?: data_get($ticket, 'event.name') ?: 'Event ticket');

        return $this->makeReference(
            'ticket',
            $uuid,
            $eventName,
            'Ticket owned by you',
            'Ticket and seat details are visible only to the ticket owner.',
            array_filter([
                'Section' => $ticket->section,
                'Row' => $ticket->row,
                'Seat' => $ticket->seat_number,
                'Type' => data_get($ticket, 'type.name'),
            ]),
        );
    }

    /** @return array<string, mixed>|null */
    private function resolveJournalEntry(User $requester, int $id, string $uuid): ?array
    {
        $entry = JournalEntry::query()->with('journal')->whereKey($id)->first();

        if (! $entry
            || ($entry->client_id
                ? ! $this->canAccessClient($requester, (int) $entry->client_id)
                : (int) $entry->user_id !== (int) $requester->id)) {
            return null;
        }

        return $this->makeReference(
            'journal_entry',
            $uuid,
            (string) ($entry->label ?: $entry->journal?->title ?: 'Journal entry'),
            'Business journal entry',
            (string) ($entry->journal?->title ?? ''),
            [
                'Amount' => number_format((float) $entry->amount, 2).' '.(string) $entry->currency,
                'Date' => $entry->date?->toFormattedDateString() ?? '',
            ],
        );
    }

    /** @return array<string, mixed>|null */
    private function resolveStock(User $requester, int $id, string $uuid): ?array
    {
        $stock = Stock::query()->whereKey($id)->first();

        if (! $stock || ! $this->canAccessClient($requester, (int) $stock->client_id)) {
            return null;
        }

        return $this->makeReference(
            'stock',
            $uuid,
            (string) ($stock->title ?: $stock->label ?: 'Stock receipt'),
            'Business stock record',
            $this->plainText($stock->note),
            array_filter([
                'Status' => $this->stringValue($stock->status),
                'Date' => $stock->order_date?->toFormattedDateString(),
            ]),
        );
    }

    /** @return array<string, mixed>|null */
    private function resolveStockEntry(User $requester, int $id, string $uuid): ?array
    {
        $entry = StockEntry::query()->with(['stock', 'product', 'variant'])->whereKey($id)->first();

        if (! $entry) {
            return null;
        }

        $clientId = (int) ($entry->client_id ?: ($entry->stock?->client_id ?? 0));
        if (! $this->canAccessClient($requester, $clientId)) {
            return null;
        }

        return $this->makeReference(
            'stock_entry',
            $uuid,
            (string) ($entry->product?->name ?: $entry->variant?->label ?: 'Stock entry'),
            (string) ($entry->stock?->title ?: 'Business stock record'),
            $this->plainText($entry->note),
            array_filter([
                'Quantity received' => $entry->quantity_recieved === null ? null : (string) $entry->quantity_recieved,
                'Status' => $this->stringValue($entry->status),
            ]),
        );
    }

    /** @return array<string, mixed>|null */
    private function resolveFileShare(User $requester, int $id, string $uuid): ?array
    {
        $share = FileShare::query()->with('item')->whereKey($id)->where('user_id', $requester->id)->first();

        if (! $share || $share->isExpired()) {
            return null;
        }

        return $this->makeReference(
            'file_share',
            $uuid,
            (string) (data_get($share, 'item.name') ?: 'Shared file'),
            'File share owned by you',
            'The share token and file contents are never included in this preview.',
            array_filter([
                'Permission' => (string) $share->permission,
                'Expires' => $share->expires_at?->toFormattedDateString(),
            ]),
        );
    }

    /** @return array<string, mixed>|null */
    private function resolveProject(User $requester, int $id, string $uuid): ?array
    {
        $project = Project::query()->whereKey($id)->first();

        if (! $project
            || ! $this->canAccessClient($requester, (int) $project->client_id)
            || ! ((int) $project->created_by_id === (int) $requester->id
                || (int) $project->approved_by_id === (int) $requester->id
                || $project->participants()->where('users.id', $requester->id)->exists())) {
            return null;
        }

        return $this->makeReference(
            'project',
            $uuid,
            (string) $project->title,
            'Workspace project',
            $this->plainText($project->description),
            array_filter([
                'Status' => $this->stringValue($project->status),
                'Progress' => $project->progress === null ? null : (string) $project->progress.'%',
                'Due' => $project->due_date?->toFormattedDateString(),
            ]),
        );
    }

    /** @return array<string, mixed>|null */
    private function resolveTask(User $requester, int $id, string $uuid): ?array
    {
        $task = LeaveRequestTask::query()->whereKey($id)
            ->where(function ($query) use ($requester): void {
                $query->where('user_id', $requester->id)->orWhere('staff_id', $requester->id);
            })
            ->first();

        if (! $task) {
            return null;
        }

        return $this->makeReference(
            'task',
            $uuid,
            'Leave request task',
            'Assigned to you or created by you',
            $this->plainText($task->comment),
            array_filter([
                'Status' => (string) $task->status,
                'Order' => (string) $task->order,
            ]),
        );
    }

    /** @return array<string, mixed>|null */
    private function storeChatAction(?Client $client): ?array
    {
        $owner = $client?->owner;

        if (! $owner || $owner->visibility !== 'public') {
            return null;
        }

        return [
            'chat_user_uuid' => make_uuid((int) $owner->id, 'user'),
            'chat_user_name' => (string) $owner->name,
            'chat_label' => 'Chat with store',
        ];
    }

    private function canAccessClient(User $requester, int $clientId): bool
    {
        if ($clientId <= 0 || (int) ($requester->client_id ?? 0) !== $clientId) {
            return false;
        }

        return Client::query()->whereKey($clientId)->where('user_id', $requester->id)->exists()
            || UserClient::query()->where('client_id', $clientId)->where('user_id', $requester->id)->exists();
    }

    private function decodeIdentifier(string $uuid, string $type): ?int
    {
        $identifierTypes = $type === 'product_variant'
            ? ['product_variant', 'variant']
            : [$type];

        foreach ($identifierTypes as $identifierType) {
            $id = get_id($uuid, $identifierType);
            if ($id > 0 && strtolower(make_uuid($id, $identifierType)) === strtolower($uuid)) {
                return $id;
            }
        }

        return null;
    }

    /** @param array<string, string> $details
     * @param  array<string, string>|null  $chatAction
     * @return array<string, mixed>
     */
    private function makeReference(
        string $type,
        string $uuid,
        string $title,
        string $subtitle,
        string $description,
        array $details = [],
        ?array $chatAction = null,
    ): array {
        return [
            'type' => $type,
            'uuid' => $uuid,
            'title' => $title,
            'subtitle' => $subtitle,
            'description' => $description,
            'details' => $details,
            'action' => $chatAction,
        ];
    }

    private function plainText(?string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', strip_tags($value ?? '')) ?? '');
    }

    private function stringValue(mixed $value): ?string
    {
        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        return is_scalar($value) ? (string) $value : null;
    }
}
