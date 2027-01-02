<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\VehicleStatus;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\CollectorExpense;
use App\Models\CollectorRemittance;
use App\Models\CollectorVehicleAssignment;
use App\Models\User;
use App\Models\UserClient;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class OsCollectorController extends Controller
{
    private const array ExpenseCategories = ['maintenance', 'repair', 'spare_parts', 'fuel', 'other'];

    private const array VehicleTypes = ['car', 'bike', 'three_wheeler', 'bus', 'van', 'pickup', 'truck', 'suv'];

    public function bootstrap(Request $request): JsonResponse
    {
        $client = $this->managerClient($request);
        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);
        $date = $filters['date'] ?? now()->toDateString();
        $month = $filters['month'] ?? now()->format('Y-m');
        $report = $this->buildMonthlyReport($client, $month);
        $daily = $this->dailyRows($client, $date);
        $todayExpected = array_sum(array_column($daily, 'expected_minor'));
        $todayReceived = array_sum(array_column($daily, 'received_minor'));

        return response()->json([
            'success' => true,
            'date' => $date,
            'month' => $month,
            'summary' => [
                'today_expected' => $this->minorToAmount($todayExpected),
                'today_collected' => $this->minorToAmount($todayReceived),
                'today_shortfall' => $this->minorToAmount(array_sum(array_column($daily, 'shortfall_minor'))),
                'today_overpayment' => $this->minorToAmount(array_sum(array_column($daily, 'overpayment_minor'))),
                'month_expected' => $report['summary']['expected'],
                'month_collected' => $report['summary']['collected'],
                'month_shortfall' => $report['summary']['shortfall'],
                'month_overpayment' => $report['summary']['overpayment'],
                'month_expenses' => $report['summary']['expenses'],
                'month_net' => $report['summary']['net'],
                'outstanding_arrears' => $this->minorToAmount($this->outstandingArrears($client)),
                'active_vehicles' => Vehicle::query()->where('client_id', $client->id)->where('status', VehicleStatus::AVAILABLE->value)->count(),
                'assigned_vehicles' => CollectorVehicleAssignment::query()
                    ->where('client_id', $client->id)
                    ->whereDate('effective_from', '<=', now()->toDateString())
                    ->where(fn (Builder $query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', now()->toDateString()))
                    ->count(),
            ],
            'vehicles' => $this->vehicleRows($client),
            'drivers' => $this->driverRows($client),
            'daily' => $daily,
            'recent_expenses' => $this->expenseRows($client, now()->format('Y-m'), 8),
        ]);
    }

    public function storeVehicle(Request $request): JsonResponse
    {
        $client = $this->managerClient($request);
        $data = $request->validate($this->vehicleRules());
        $vehicle = Vehicle::query()->create([
            'client_id' => $client->id,
            'driver_id' => null,
            'name' => trim($data['name']),
            'model' => $this->nullableTrim($data['model'] ?? null),
            'model_year' => $data['model_year'] ?? null,
            'vehicle_condition' => $data['vehicle_condition'] ?? 'good',
            'condition_notes' => $this->nullableTrim($data['condition_notes'] ?? null),
            'plate_number' => Str::upper(trim($data['plate_number'])),
            'type' => $data['type'],
            'capacity' => 1,
            'max_weight' => 0,
            'max_volume' => null,
            'cost_modifier' => 1,
            'status' => $data['status'] ?? VehicleStatus::AVAILABLE->value,
        ]);

        return response()->json([
            'success' => true,
            'vehicle' => $this->serializeVehicle($vehicle),
        ], Response::HTTP_CREATED);
    }

    public function updateVehicle(Request $request, string $vehicle): JsonResponse
    {
        $client = $this->managerClient($request);
        $model = $this->vehicleForClient($client, $vehicle);
        $data = $request->validate($this->vehicleRules($model));

        $model->fill([
            'name' => trim($data['name'] ?? $model->name),
            'model' => array_key_exists('model', $data) ? $this->nullableTrim($data['model']) : $model->model,
            'model_year' => $data['model_year'] ?? $model->model_year,
            'vehicle_condition' => $data['vehicle_condition'] ?? $model->vehicle_condition ?? 'good',
            'condition_notes' => array_key_exists('condition_notes', $data) ? $this->nullableTrim($data['condition_notes']) : $model->condition_notes,
            'plate_number' => Str::upper(trim($data['plate_number'] ?? $model->plate_number)),
            'type' => $data['type'] ?? $model->type?->value,
            'status' => $data['status'] ?? $model->status?->value,
        ])->save();

        return response()->json([
            'success' => true,
            'vehicle' => $this->serializeVehicle($model->refresh()),
        ]);
    }

    public function createDriver(Request $request): JsonResponse
    {
        $client = $this->managerClient($request);
        $actor = $request->user();
        abort_unless($actor instanceof User, Response::HTTP_UNAUTHORIZED);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone_number' => ['required', 'string', 'max:50'],
        ]);
        $email = Str::lower(trim($data['email']));

        [$driver, $created] = DB::transaction(function () use ($actor, $client, $data, $email): array {
            $driver = User::query()->where('email', $email)->lockForUpdate()->first();
            $created = $driver === null;

            if ($created) {
                do {
                    $username = 'driver_'.Str::lower(Str::random(20));
                } while (User::query()->where('username', $username)->exists());

                $driver = User::query()->create([
                    'name' => trim($data['name']),
                    'username' => $username,
                    'email' => $email,
                    'phone_number' => trim($data['phone_number']),
                    'password' => Str::random(64),
                    'client_id' => $client->id,
                ]);
            } else {
                $driver->forceFill(['client_id' => $client->id])->save();
            }

            UserClient::query()->updateOrCreate(
                ['user_id' => $driver->id, 'client_id' => $client->id],
                [
                    'is_staff' => true,
                    'staff_number' => trim($data['phone_number']),
                    'enroll_by_id' => $actor->id,
                ],
            );

            return [$driver, $created];
        });

        $emailSent = $created
            ? Password::sendResetLink(['email' => $driver->email]) === Password::RESET_LINK_SENT
            : (bool) email(
                $driver->email,
                '<p>Hello '.e($driver->name).',</p><p>'.e($client->name).' added you as a driver in Core X Collector.</p><p><a href="'.e(route('login')).'">Sign in to Core X</a></p>',
                'Driver access: '.$client->name,
            );

        return response()->json([
            'success' => true,
            'account_created' => $created,
            'email_sent' => $emailSent,
            'message' => $emailSent
                ? ($created ? 'Driver account created. A password reset email has been sent.' : 'Driver workspace access has been saved.')
                : 'Driver access was saved, but the email could not be sent.',
            'driver' => $this->serializeDriver($driver),
        ], Response::HTTP_CREATED);
    }

    public function assignDriver(Request $request, string $vehicle): JsonResponse
    {
        $client = $this->managerClient($request);
        $actor = $request->user();
        abort_unless($actor instanceof User, Response::HTTP_UNAUTHORIZED);
        $vehicleModel = $this->vehicleForClient($client, $vehicle);
        $data = $request->validate([
            'driver_uuid' => ['required', 'string', 'max:80'],
            'daily_target' => ['required', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/'],
            'effective_from' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);
        $driver = $this->driverForClient($client, $data['driver_uuid']);
        $startsOn = $data['effective_from'] ?? now()->toDateString();
        $targetMinor = $this->amountToMinor($data['daily_target']);
        abort_if($targetMinor <= 0, Response::HTTP_UNPROCESSABLE_ENTITY, 'The daily remittance target must be greater than zero.');

        $assignment = DB::transaction(function () use ($client, $actor, $vehicleModel, $driver, $startsOn, $targetMinor): CollectorVehicleAssignment {
            $lockedVehicle = Vehicle::query()->whereKey($vehicleModel->id)->lockForUpdate()->firstOrFail();
            User::query()->whereKey($driver->id)->lockForUpdate()->firstOrFail();
            $current = CollectorVehicleAssignment::query()
                ->where('client_id', $client->id)
                ->where('vehicle_id', $lockedVehicle->id)
                ->whereNull('effective_until')
                ->lockForUpdate()
                ->first();

            if ($current && $current->effective_from->toDateString() >= $startsOn) {
                $hasRemittance = $current->remittances()->exists();
                abort_if($hasRemittance, Response::HTTP_CONFLICT, 'This assignment already has remittance records. Set the new assignment to start after its current start date.');

                $current->fill([
                    'driver_id' => $driver->id,
                    'assigned_by_id' => $actor->id,
                    'daily_target_minor' => $targetMinor,
                ])->save();
                $lockedVehicle->driver_id = $driver->id;
                $lockedVehicle->save();

                return $current;
            }

            if ($current) {
                $current->effective_until = CarbonImmutable::parse($startsOn)->subDay()->toDateString();
                $current->save();
            }

            $driverHasVehicle = CollectorVehicleAssignment::query()
                ->where('client_id', $client->id)
                ->where('driver_id', $driver->id)
                ->whereDate('effective_from', '<=', $startsOn)
                ->where(fn (Builder $query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $startsOn))
                ->exists();
            abort_if($driverHasVehicle, Response::HTTP_CONFLICT, 'This driver is already assigned to another vehicle on that date.');

            $assignment = CollectorVehicleAssignment::query()->create([
                'client_id' => $client->id,
                'vehicle_id' => $lockedVehicle->id,
                'driver_id' => $driver->id,
                'assigned_by_id' => $actor->id,
                'daily_target_minor' => $targetMinor,
                'effective_from' => $startsOn,
            ]);

            if ($startsOn <= now()->toDateString()) {
                $lockedVehicle->driver_id = $driver->id;
                $lockedVehicle->save();
            }

            return $assignment;
        });

        return response()->json([
            'success' => true,
            'assignment' => $this->serializeAssignment($assignment->load(['vehicle', 'driver'])),
        ], Response::HTTP_CREATED);
    }

    public function unassignDriver(Request $request, string $vehicle): JsonResponse
    {
        $client = $this->managerClient($request);
        $vehicleModel = $this->vehicleForClient($client, $vehicle);
        DB::transaction(function () use ($client, $vehicleModel): void {
            $lockedVehicle = Vehicle::query()->whereKey($vehicleModel->id)->lockForUpdate()->firstOrFail();
            $assignment = CollectorVehicleAssignment::query()
                ->where('client_id', $client->id)
                ->where('vehicle_id', $lockedVehicle->id)
                ->whereNull('effective_until')
                ->lockForUpdate()
                ->first();
            if (! $assignment) {
                return;
            }

            $today = now()->toDateString();
            if ($assignment->effective_from->toDateString() > $today) {
                abort_if($assignment->remittances()->exists(), Response::HTTP_CONFLICT, 'An assignment with remittance history cannot be cancelled.');
                $assignment->delete();
            } else {
                $hasTodayRemittance = $assignment->remittances()->whereDate('service_date', $today)->exists();
                if (! $hasTodayRemittance && $assignment->effective_from->toDateString() === $today) {
                    $assignment->delete();
                } else {
                    $assignment->effective_until = $hasTodayRemittance
                        ? $today
                        : CarbonImmutable::parse($today)->subDay()->toDateString();
                    $assignment->save();
                }
            }

            $activeAssignment = CollectorVehicleAssignment::query()
                ->where('client_id', $client->id)
                ->where('vehicle_id', $lockedVehicle->id)
                ->whereDate('effective_from', '<=', $today)
                ->where(fn (Builder $query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $today))
                ->latest('effective_from')
                ->first();
            $lockedVehicle->driver_id = $activeAssignment?->driver_id;
            $lockedVehicle->save();
        });

        return response()->json(['success' => true, 'message' => 'The vehicle assignment was ended.']);
    }

    public function daily(Request $request): JsonResponse
    {
        $client = $this->managerClient($request);
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $data['date'] ?? now()->toDateString();

        return response()->json(['success' => true, 'date' => $date, 'entries' => $this->dailyRows($client, $date)]);
    }

    public function saveDaily(Request $request): JsonResponse
    {
        $client = $this->managerClient($request);
        $actor = $request->user();
        abort_unless($actor instanceof User, Response::HTTP_UNAUTHORIZED);
        $data = $request->validate([
            'assignment_uuid' => ['required', 'string', 'max:80'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'received' => ['required', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $assignment = $this->assignmentForClient($client, $data['assignment_uuid']);
        abort_unless(
            $assignment->effective_from->toDateString() <= $data['date']
                && (! $assignment->effective_until || $assignment->effective_until->toDateString() >= $data['date']),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'The selected driver was not assigned to this vehicle on that date.',
        );

        $receivedMinor = $this->amountToMinor($data['received']);
        $entry = DB::transaction(function () use ($client, $actor, $assignment, $data, $receivedMinor): CollectorRemittance {
            $lockedAssignment = CollectorVehicleAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $record = CollectorRemittance::query()
                ->where('assignment_id', $lockedAssignment->id)
                ->where('service_date', $data['date'])
                ->lockForUpdate()
                ->first();
            $attributes = [
                'client_id' => $client->id,
                'vehicle_id' => $lockedAssignment->vehicle_id,
                'driver_id' => $lockedAssignment->driver_id,
                'recorded_by_id' => $actor->id,
                'expected_minor' => $lockedAssignment->daily_target_minor,
                'received_minor' => $receivedMinor,
                'notes' => $this->nullableTrim($data['notes'] ?? null),
            ];

            if (! $record) {
                return CollectorRemittance::query()->create($attributes + [
                    'assignment_id' => $lockedAssignment->id,
                    'service_date' => $data['date'],
                ]);
            }

            $amendments = $record->amendments ?? [];
            $amendments[] = [
                'changed_by_uuid' => make_uuid($actor->id, 'user'),
                'changed_at' => now()->toISOString(),
                'previous_expected_minor' => (int) $record->expected_minor,
                'previous_received_minor' => (int) $record->received_minor,
                'previous_notes' => $record->notes,
            ];
            $record->fill($attributes + ['amendments' => $amendments])->save();

            return $record;
        });

        return response()->json(['success' => true, 'entry' => $this->serializeRemittance($entry->load(['vehicle', 'driver']))]);
    }

    public function expenses(Request $request): JsonResponse
    {
        $client = $this->managerClient($request);
        $filters = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $month = $filters['month'] ?? now()->format('Y-m');

        return response()->json([
            'success' => true,
            'month' => $month,
            'expenses' => $this->expenseRows($client, $month, (int) ($filters['per_page'] ?? 50)),
        ]);
    }

    public function storeExpense(Request $request): JsonResponse
    {
        $client = $this->managerClient($request);
        $actor = $request->user();
        abort_unless($actor instanceof User, Response::HTTP_UNAUTHORIZED);
        $data = $request->validate([
            'vehicle_uuid' => ['required', 'string', 'max:80'],
            'driver_uuid' => ['nullable', 'string', 'max:80'],
            'category' => ['required', Rule::in(self::ExpenseCategories)],
            'expense_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['required', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'receipt' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ]);
        $vehicle = $this->vehicleForClient($client, $data['vehicle_uuid']);
        $driver = filled($data['driver_uuid'] ?? null) ? $this->driverForClient($client, $data['driver_uuid']) : null;
        $amountMinor = $this->amountToMinor($data['amount']);
        abort_if($amountMinor <= 0, Response::HTTP_UNPROCESSABLE_ENTITY, 'The expense amount must be greater than zero.');
        $receiptFile = $request->file('receipt');
        $receiptPath = $receiptFile?->store('collector/receipts', 'local');
        abort_if($receiptFile && ! $receiptPath, Response::HTTP_INTERNAL_SERVER_ERROR, 'The receipt could not be stored. Try again.');

        try {
            $expense = CollectorExpense::query()->create([
                'client_id' => $client->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver?->id,
                'recorded_by_id' => $actor->id,
                'category' => $data['category'],
                'expense_date' => $data['expense_date'],
                'amount_minor' => $amountMinor,
                'notes' => $this->nullableTrim($data['notes'] ?? null),
                'receipt_path' => $receiptPath,
                'receipt_original_name' => $receiptFile ? Str::limit(basename($receiptFile->getClientOriginalName()), 180, '') : null,
            ]);
        } catch (\Throwable $exception) {
            if ($receiptPath) {
                Storage::disk('local')->delete($receiptPath);
            }

            throw $exception;
        }

        return response()->json(['success' => true, 'expense' => $this->serializeExpense($expense->load(['vehicle', 'driver']))], Response::HTTP_CREATED);
    }

    public function downloadReceipt(Request $request, int $expense): Response
    {
        $client = $this->managerClient($request);
        $record = CollectorExpense::query()->where('client_id', $client->id)->whereKey($expense)->firstOrFail();
        abort_unless($record->receipt_path && Storage::disk('local')->exists($record->receipt_path), Response::HTTP_NOT_FOUND, 'This expense has no available receipt.');

        return Storage::disk('local')->download($record->receipt_path, $record->receipt_original_name ?: 'collector-receipt');
    }

    public function monthlyReport(Request $request): JsonResponse
    {
        $client = $this->managerClient($request);
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = $data['month'] ?? now()->format('Y-m');

        return response()->json(['success' => true, 'report' => $this->buildMonthlyReport($client, $month)]);
    }

    public function exportMonthlyReport(Request $request): Response
    {
        $client = $this->managerClient($request);
        $data = $request->validate(['month' => ['required', 'date_format:Y-m']]);
        $report = $this->buildMonthlyReport($client, $data['month']);
        $filename = 'collector-'.$data['month'].'-report.csv';

        return response()->streamDownload(function () use ($report): void {
            $stream = fopen('php://output', 'wb');
            $writeRow = static function (array $row) use ($stream): void {
                fputcsv($stream, $row, ',', '"', '');
            };
            $writeRow(['Vehicle monthly summary']);
            $writeRow(['Vehicle', 'Plate number', 'Driver(s)', 'Expected (NGN)', 'Collected (NGN)', 'Shortfall (NGN)', 'Overpayment (NGN)', 'Expenses (NGN)', 'Net (NGN)']);
            foreach ($report['vehicles'] as $row) {
                $writeRow([$row['name'], $row['plate_number'], $row['drivers'], $row['expected'], $row['collected'], $row['shortfall'], $row['overpayment'], $row['expenses'], $row['net']]);
            }
            $writeRow([]);
            $writeRow(['Driver monthly summary']);
            $writeRow(['Driver', 'Email', 'Expected (NGN)', 'Collected (NGN)', 'Shortfall (NGN)', 'Overpayment (NGN)', 'Assigned expenses (NGN)', 'Net (NGN)']);
            foreach ($report['drivers'] as $row) {
                $writeRow([$row['name'], $row['email'], $row['expected'], $row['collected'], $row['shortfall'], $row['overpayment'], $row['expenses'], $row['net']]);
            }
            fclose($stream);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function managerClient(Request $request): Client
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED);
        $client = Client::query()
            ->whereKey($user->client_id)
            ->where(fn (Builder $query) => $query->where('user_id', $user->id)->orWhereHas('users', fn (Builder $users) => $users->whereKey($user->id)))
            ->first();
        abort_unless($client, Response::HTTP_CONFLICT, 'Choose an active workspace before using Collector.');
        abort_unless(
            $user->is_staff(),
            Response::HTTP_FORBIDDEN,
            'Collector is available to active workspace staff only.',
        );
        abort_unless(
            (int) $client->user_id === (int) $user->id || can_access('staff_management'),
            Response::HTTP_FORBIDDEN,
            'Workspace management access is required to use Collector.',
        );

        return $client;
    }

    private function vehicleRules(?Vehicle $vehicle = null): array
    {
        $plateRule = Rule::unique('vehicles', 'plate_number');
        if ($vehicle) {
            $plateRule->ignore($vehicle->id);
        }

        return [
            'name' => [$vehicle ? 'sometimes' : 'required', 'string', 'max:120'],
            'model' => ['sometimes', 'nullable', 'string', 'max:255'],
            'model_year' => ['sometimes', 'nullable', 'integer', 'min:1950', 'max:'.(now()->year + 1)],
            'vehicle_condition' => ['sometimes', 'required', Rule::in(['excellent', 'good', 'fair', 'poor'])],
            'condition_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'plate_number' => [$vehicle ? 'sometimes' : 'required', 'string', 'max:255', $plateRule],
            'type' => [$vehicle ? 'sometimes' : 'required', Rule::in(self::VehicleTypes)],
            'status' => ['sometimes', Rule::in([VehicleStatus::AVAILABLE->value, VehicleStatus::MAINTENANCE->value, VehicleStatus::UNAVAILABLE->value, VehicleStatus::BROKEN_DOWN->value])],
        ];
    }

    private function activeAssignmentQuery(Client $client, string $date): Builder
    {
        return CollectorVehicleAssignment::query()
            ->where('client_id', $client->id)
            ->whereDate('effective_from', '<=', $date)
            ->where(fn (Builder $query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $date));
    }

    private function dailyRows(Client $client, string $date): array
    {
        $assignments = $this->activeAssignmentQuery($client, $date)
            ->with(['vehicle', 'driver'])
            ->orderBy('vehicle_id')
            ->get();
        $records = CollectorRemittance::query()
            ->where('client_id', $client->id)
            ->where('service_date', $date)
            ->whereIn('assignment_id', $assignments->modelKeys())
            ->get()
            ->keyBy('assignment_id');

        return $assignments->map(function (CollectorVehicleAssignment $assignment) use ($records): array {
            $record = $records->get($assignment->id);
            $expected = (int) $assignment->daily_target_minor;
            $received = (int) ($record?->received_minor ?? 0);

            return [
                'assignment_uuid' => make_uuid($assignment->id, 'collector_assignment'),
                'vehicle_uuid' => make_uuid($assignment->vehicle_id, 'vehicle'),
                'driver_uuid' => make_uuid($assignment->driver_id, 'user'),
                'vehicle_name' => $assignment->vehicle?->name,
                'plate_number' => $assignment->vehicle?->plate_number,
                'driver_name' => $assignment->driver?->name ?? 'Former driver',
                'expected' => $this->minorToAmount($expected),
                'expected_minor' => $expected,
                'received' => $this->minorToAmount($received),
                'received_minor' => $received,
                'shortfall' => $this->minorToAmount(max(0, $expected - $received)),
                'shortfall_minor' => max(0, $expected - $received),
                'overpayment' => $this->minorToAmount(max(0, $received - $expected)),
                'overpayment_minor' => max(0, $received - $expected),
                'notes' => $record?->notes,
                'is_saved' => $record !== null,
            ];
        })->values()->all();
    }

    private function vehicleRows(Client $client): array
    {
        $today = now()->toDateString();

        return Vehicle::query()
            ->where('client_id', $client->id)
            ->with(['collectorAssignments' => fn ($query) => $query
                ->where(fn (Builder $active) => $active->whereNull('effective_until')->orWhereDate('effective_until', '>=', $today))
                ->orderByDesc('effective_from')
                ->with('driver')])
            ->orderBy('name')
            ->get()
            ->map(fn (Vehicle $vehicle): array => $this->serializeVehicle($vehicle, $vehicle->collectorAssignments->first()))
            ->values()
            ->all();
    }

    private function driverRows(Client $client): array
    {
        $staffIds = UserClient::query()
            ->where('client_id', $client->id)
            ->where('is_staff', true)
            ->whereNull('deleted_at')
            ->select('user_id');
        $today = now()->toDateString();
        $assignments = $this->activeAssignmentQuery($client, $today)->with('vehicle')->get()->keyBy('driver_id');

        return User::query()->whereIn('id', $staffIds)->orderBy('name')->get(['id', 'name', 'email', 'phone_number'])
            ->map(function (User $driver) use ($assignments): array {
                $row = $this->serializeDriver($driver);
                $assignment = $assignments->get($driver->id);
                $row['vehicle'] = $assignment ? [
                    'uuid' => make_uuid($assignment->vehicle_id, 'vehicle'),
                    'name' => $assignment->vehicle?->name,
                    'plate_number' => $assignment->vehicle?->plate_number,
                ] : null;
                $row['daily_target'] = $assignment ? $this->minorToAmount($assignment->daily_target_minor) : null;

                return $row;
            })
            ->values()
            ->all();
    }

    private function buildMonthlyReport(Client $client, string $month): array
    {
        $start = CarbonImmutable::createFromFormat('Y-m', $month)->startOfMonth();
        abort_if($start->isAfter(now()->startOfMonth()), Response::HTTP_UNPROCESSABLE_ENTITY, 'Reports are available for the current month and earlier.');
        $end = $start->isSameMonth(now()) ? CarbonImmutable::today() : $start->endOfMonth();
        $assignments = CollectorVehicleAssignment::query()
            ->where('client_id', $client->id)
            ->whereDate('effective_from', '<=', $end->toDateString())
            ->where(fn (Builder $query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $start->toDateString()))
            ->with(['vehicle', 'driver'])
            ->get();
        $remittanceTotals = CollectorRemittance::query()
            ->where('client_id', $client->id)
            ->whereBetween('service_date', [$start->toDateString(), $end->toDateString()])
            ->selectRaw('assignment_id, SUM(received_minor) as total_received, SUM(CASE WHEN expected_minor > received_minor THEN expected_minor - received_minor ELSE 0 END) as total_shortfall, SUM(CASE WHEN received_minor > expected_minor THEN received_minor - expected_minor ELSE 0 END) as total_overpayment, COUNT(*) as logged_days')
            ->groupBy('assignment_id')
            ->get()
            ->keyBy('assignment_id');
        $vehicles = [];
        $drivers = [];

        foreach ($assignments as $assignment) {
            $activeStart = CarbonImmutable::parse($assignment->effective_from)->max($start);
            $activeEnd = $assignment->effective_until
                ? CarbonImmutable::parse($assignment->effective_until)->min($end)
                : $end;
            if ($activeEnd->isBefore($activeStart)) {
                continue;
            }
            $expected = (int) $assignment->daily_target_minor * ($activeStart->diffInDays($activeEnd) + 1);
            $assignmentRemittances = $remittanceTotals->get($assignment->id);
            $collected = (int) ($assignmentRemittances?->total_received ?? 0);
            $missingDays = max(0, (int) ($activeStart->diffInDays($activeEnd) + 1) - (int) ($assignmentRemittances?->logged_days ?? 0));
            $shortfall = (int) ($assignmentRemittances?->total_shortfall ?? 0) + ((int) $assignment->daily_target_minor * $missingDays);
            $overpayment = (int) ($assignmentRemittances?->total_overpayment ?? 0);
            $vehicleId = $assignment->vehicle_id;
            $driverId = $assignment->driver_id;
            $vehicles[$vehicleId] ??= [
                'vehicle' => $assignment->vehicle,
                'drivers' => [],
                'expected_minor' => 0,
                'collected_minor' => 0,
                'shortfall_minor' => 0,
                'overpayment_minor' => 0,
                'expenses_minor' => 0,
            ];
            $vehicles[$vehicleId]['expected_minor'] += $expected;
            $vehicles[$vehicleId]['collected_minor'] += $collected;
            $vehicles[$vehicleId]['shortfall_minor'] += $shortfall;
            $vehicles[$vehicleId]['overpayment_minor'] += $overpayment;
            $vehicles[$vehicleId]['drivers'][$driverId] = $assignment->driver?->name ?? 'Unknown driver';
            $drivers[$driverId] ??= [
                'driver' => $assignment->driver,
                'driver_id' => $driverId,
                'driver_name' => $assignment->driver?->name ?? 'Former driver',
                'email' => $assignment->driver?->email ?? '',
                'expected_minor' => 0,
                'collected_minor' => 0,
                'shortfall_minor' => 0,
                'overpayment_minor' => 0,
                'expenses_minor' => 0,
            ];
            $drivers[$driverId]['expected_minor'] += $expected;
            $drivers[$driverId]['collected_minor'] += $collected;
            $drivers[$driverId]['shortfall_minor'] += $shortfall;
            $drivers[$driverId]['overpayment_minor'] += $overpayment;
        }

        $expenses = CollectorExpense::query()
            ->where('client_id', $client->id)
            ->whereBetween('expense_date', [$start->toDateString(), $end->toDateString()])
            ->with(['vehicle', 'driver'])
            ->get(['vehicle_id', 'driver_id', 'amount_minor']);
        foreach ($expenses as $expense) {
            if ($expense->vehicle) {
                $vehicles[$expense->vehicle_id] ??= [
                    'vehicle' => $expense->vehicle,
                    'drivers' => [],
                    'expected_minor' => 0,
                    'collected_minor' => 0,
                    'shortfall_minor' => 0,
                    'overpayment_minor' => 0,
                    'expenses_minor' => 0,
                ];
                $vehicles[$expense->vehicle_id]['expenses_minor'] += (int) $expense->amount_minor;
            }
            if ($expense->driver_id) {
                $drivers[$expense->driver_id] ??= [
                    'driver' => $expense->driver,
                    'driver_id' => $expense->driver_id,
                    'driver_name' => $expense->driver?->name ?? 'Former driver',
                    'email' => $expense->driver?->email ?? '',
                    'expected_minor' => 0,
                    'collected_minor' => 0,
                    'shortfall_minor' => 0,
                    'overpayment_minor' => 0,
                    'expenses_minor' => 0,
                ];
                $drivers[$expense->driver_id]['expenses_minor'] += (int) $expense->amount_minor;
            }
        }

        $vehicleRows = array_values(array_map(fn (array $row): array => $this->reportRow($row, true), $vehicles));
        $driverRows = array_values(array_map(fn (array $row): array => $this->reportRow($row, false), $drivers));
        $summary = [
            'expected' => $this->minorToAmount(array_sum(array_column($vehicleRows, 'expected_minor'))),
            'collected' => $this->minorToAmount(array_sum(array_column($vehicleRows, 'collected_minor'))),
            'shortfall' => $this->minorToAmount(array_sum(array_column($vehicleRows, 'shortfall_minor'))),
            'overpayment' => $this->minorToAmount(array_sum(array_column($vehicleRows, 'overpayment_minor'))),
            'expenses' => $this->minorToAmount(array_sum(array_column($vehicleRows, 'expenses_minor'))),
            'net' => $this->minorToAmount(array_sum(array_column($vehicleRows, 'collected_minor')) - array_sum(array_column($vehicleRows, 'expenses_minor'))),
        ];

        return ['month' => $month, 'summary' => $summary, 'vehicles' => $vehicleRows, 'drivers' => $driverRows];
    }

    private function reportRow(array $data, bool $vehicle): array
    {
        $expected = (int) $data['expected_minor'];
        $collected = (int) $data['collected_minor'];
        $shortfall = (int) $data['shortfall_minor'];
        $overpayment = (int) $data['overpayment_minor'];
        $expenses = (int) $data['expenses_minor'];
        $model = $vehicle ? $data['vehicle'] : $data['driver'];
        $row = [
            'expected_minor' => $expected,
            'collected_minor' => $collected,
            'shortfall_minor' => $shortfall,
            'overpayment_minor' => $overpayment,
            'expenses_minor' => $expenses,
            'net_minor' => $collected - $expenses,
            'expected' => $this->minorToAmount($expected),
            'collected' => $this->minorToAmount($collected),
            'shortfall' => $this->minorToAmount($shortfall),
            'overpayment' => $this->minorToAmount($overpayment),
            'expenses' => $this->minorToAmount($expenses),
            'net' => $this->minorToAmount($collected - $expenses),
        ];

        if ($vehicle) {
            return $row + [
                'uuid' => make_uuid($model->id, 'vehicle'),
                'name' => $model->name,
                'plate_number' => $model->plate_number,
                'drivers' => implode(', ', array_values($data['drivers'])),
            ];
        }

        return $row + [
            'uuid' => make_uuid($model?->id ?? $data['driver_id'], 'user'),
            'name' => $model?->name ?? $data['driver_name'],
            'email' => $model?->email ?? $data['email'],
        ];
    }

    private function outstandingArrears(Client $client): int
    {
        $today = CarbonImmutable::today();
        $assignments = CollectorVehicleAssignment::query()
            ->where('client_id', $client->id)
            ->whereDate('effective_from', '<=', $today->toDateString())
            ->withSum('remittances as received_total_minor', 'received_minor')
            ->get();
        $arrears = 0;
        foreach ($assignments as $assignment) {
            $start = CarbonImmutable::parse($assignment->effective_from);
            $end = $assignment->effective_until ? CarbonImmutable::parse($assignment->effective_until)->min($today) : $today;
            $expected = (int) $assignment->daily_target_minor * ($start->diffInDays($end) + 1);
            $arrears += max(0, $expected - (int) ($assignment->received_total_minor ?? 0));
        }

        return $arrears;
    }

    private function expenseRows(Client $client, string $month, int $limit): array
    {
        $start = CarbonImmutable::createFromFormat('Y-m', $month)->startOfMonth();
        $end = $start->isSameMonth(now()) ? CarbonImmutable::today() : $start->endOfMonth();

        return CollectorExpense::query()
            ->where('client_id', $client->id)
            ->whereBetween('expense_date', [$start->toDateString(), $end->toDateString()])
            ->with(['vehicle', 'driver'])
            ->latest('expense_date')
            ->limit($limit)
            ->get()
            ->map(fn (CollectorExpense $expense): array => $this->serializeExpense($expense))
            ->values()
            ->all();
    }

    private function serializeVehicle(Vehicle $vehicle, ?CollectorVehicleAssignment $assignment = null): array
    {
        $assignment ??= $vehicle->collectorAssignments->first() ?? null;

        return [
            'uuid' => make_uuid($vehicle->id, 'vehicle'),
            'name' => $vehicle->name,
            'model' => $vehicle->model,
            'model_year' => $vehicle->model_year,
            'vehicle_condition' => $vehicle->vehicle_condition ?? 'good',
            'condition_notes' => $vehicle->condition_notes,
            'plate_number' => $vehicle->plate_number,
            'type' => $vehicle->type?->value ?? (string) $vehicle->type,
            'status' => $vehicle->status?->value ?? (string) $vehicle->status,
            'assignment' => $assignment ? $this->serializeAssignment($assignment) : null,
        ];
    }

    private function serializeAssignment(CollectorVehicleAssignment $assignment): array
    {
        $isScheduled = $assignment->effective_from->isAfter(now()->startOfDay());

        return [
            'uuid' => make_uuid($assignment->id, 'collector_assignment'),
            'driver_uuid' => make_uuid($assignment->driver_id, 'user'),
            'driver_name' => $assignment->driver?->name ?? 'Former driver',
            'daily_target' => $this->minorToAmount($assignment->daily_target_minor),
            'effective_from' => $assignment->effective_from?->toDateString(),
            'effective_until' => $assignment->effective_until?->toDateString(),
            'is_scheduled' => $isScheduled,
        ];
    }

    private function serializeDriver(User $driver): array
    {
        return [
            'uuid' => make_uuid($driver->id, 'user'),
            'name' => $driver->name,
            'email' => $driver->email,
            'phone_number' => $driver->phone_number,
            'profile_photo_url' => $driver->profile_photo_url,
        ];
    }

    private function serializeRemittance(CollectorRemittance $entry): array
    {
        $expected = (int) $entry->expected_minor;
        $received = (int) $entry->received_minor;

        return [
            'uuid' => make_uuid($entry->id, 'collector_remittance'),
            'assignment_uuid' => make_uuid($entry->assignment_id, 'collector_assignment'),
            'vehicle_name' => $entry->vehicle?->name,
            'plate_number' => $entry->vehicle?->plate_number,
            'driver_name' => $entry->driver?->name ?? 'Former driver',
            'date' => $entry->service_date?->toDateString(),
            'expected' => $this->minorToAmount($expected),
            'received' => $this->minorToAmount($received),
            'shortfall' => $this->minorToAmount(max(0, $expected - $received)),
            'overpayment' => $this->minorToAmount(max(0, $received - $expected)),
            'notes' => $entry->notes,
            'amendment_count' => count($entry->amendments ?? []),
        ];
    }

    private function serializeExpense(CollectorExpense $expense): array
    {
        return [
            'uuid' => make_uuid($expense->id, 'collector_expense'),
            'vehicle_uuid' => make_uuid($expense->vehicle_id, 'vehicle'),
            'vehicle_name' => $expense->vehicle?->name,
            'plate_number' => $expense->vehicle?->plate_number,
            'driver_name' => $expense->driver?->name ?? 'Former driver',
            'category' => $expense->category,
            'date' => $expense->expense_date?->toDateString(),
            'amount' => $this->minorToAmount($expense->amount_minor),
            'notes' => $expense->notes,
            'receipt_name' => $expense->receipt_original_name,
            'receipt_url' => $expense->receipt_path ? '/api/v1/os/collector/expenses/'.$expense->id.'/receipt' : null,
        ];
    }

    private function vehicleForClient(Client $client, string $identifier): Vehicle
    {
        return Vehicle::query()->where('client_id', $client->id)->whereKey($this->resolveId($identifier, 'vehicle'))->firstOrFail();
    }

    private function driverForClient(Client $client, string $identifier): User
    {
        $userId = $this->resolveId($identifier, 'user');
        $isStaff = UserClient::query()
            ->where('client_id', $client->id)
            ->where('user_id', $userId)
            ->where('is_staff', true)
            ->whereNull('deleted_at')
            ->exists();
        abort_unless($isStaff, Response::HTTP_UNPROCESSABLE_ENTITY, 'Choose an active staff member of this workspace as the driver.');

        return User::query()->whereKey($userId)->firstOrFail();
    }

    private function assignmentForClient(Client $client, string $identifier): CollectorVehicleAssignment
    {
        return CollectorVehicleAssignment::query()
            ->where('client_id', $client->id)
            ->whereKey($this->resolveId($identifier, 'collector_assignment'))
            ->firstOrFail();
    }

    private function resolveId(string $identifier, string $type): ?int
    {
        if (ctype_digit($identifier)) {
            return (int) $identifier;
        }
        $resolved = get_id(ltrim(trim($identifier), '#@'), $type);

        return $resolved > 0 ? (int) $resolved : null;
    }

    private function amountToMinor(string|int|float $amount): int
    {
        $value = trim((string) $amount);
        if (! preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/', $value, $matches)) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Enter a valid NGN amount with no more than two decimal places.');
        }
        $fraction = str_pad($matches[2] ?? '', 2, '0');

        return ((int) $matches[1] * 100) + (int) $fraction;
    }

    private function minorToAmount(int|string|null $minor): float
    {
        return round(((int) $minor) / 100, 2);
    }

    private function nullableTrim(?string $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
