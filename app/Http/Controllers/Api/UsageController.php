<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Accelerator;
use App\Models\AcceleratorRun;
use App\Models\TokenMacBinding;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Accelerator usage reported by the desktop app.
 *
 *  POST /api/usage/runs     - Push a batch of finished runs (idempotent by run_id)
 *  GET  /api/usage/runs     - The signed-in user's run history (paginated)
 *  GET  /api/usage/summary  - The signed-in user's totals, per accelerator
 *
 * All routes run behind auth:api + verify.mac + active.
 */
class UsageController extends Controller
{
    public const MAX_BATCH = 100;

    private const PERIODS = ['today', 'week', 'month', 'all'];

    // ----------------------------------------------------------------
    //  POST /api/usage/runs
    //  Body: { runs: [ { run_id, accelerator: {key, name, category?, version?},
    //                    status, started_at, duration_ms?, files_count?,
    //                    bytes_processed, input_file_name?, output_file_name?,
    //                    app_version? }, ... ] }
    // ----------------------------------------------------------------
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'runs'                      => ['required', 'array', 'min:1', 'max:'.self::MAX_BATCH],
            'runs.*.run_id'             => ['required', 'string', 'max:64', 'distinct'],
            'runs.*.accelerator'        => ['required', 'array'],
            'runs.*.accelerator.key'    => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9._-]*$/'],
            'runs.*.accelerator.name'   => ['required', 'string', 'max:150'],
            'runs.*.accelerator.category' => ['nullable', 'string', 'max:100'],
            'runs.*.accelerator.version'  => ['nullable', 'string', 'max:32'],
            'runs.*.status'             => ['required', Rule::in(AcceleratorRun::STATUSES)],
            'runs.*.started_at'         => ['required', 'date', 'before_or_equal:'.now()->addMinutes(10)->toIso8601String()],
            'runs.*.duration_ms'        => ['nullable', 'integer', 'min:0', 'max:4294967295'],
            'runs.*.files_count'        => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'runs.*.bytes_processed'    => ['required', 'integer', 'min:0'],
            'runs.*.input_file_name'    => ['nullable', 'string', 'max:255'],
            'runs.*.output_file_name'   => ['nullable', 'string', 'max:255'],
            'runs.*.app_version'        => ['nullable', 'string', 'max:32'],
        ], [
            'runs.max'                      => 'A batch may contain at most '.self::MAX_BATCH.' runs.',
            'runs.*.run_id.distinct'        => 'Each run_id may appear only once per batch.',
            'runs.*.accelerator.key.regex'  => 'The accelerator key may contain only lowercase letters, digits, ".", "_" and "-".',
            'runs.*.started_at.before_or_equal' => 'started_at cannot be in the future.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed. No runs were saved.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $user = $request->user();
        $runs = collect($request->input('runs'));
        $mac  = TokenMacBinding::normaliseMac(
            (string) ($request->header('X-Mac-Address') ?? $request->input('mac_address'))
        );

        $result = DB::transaction(function () use ($user, $runs, $mac) {
            $accelerators = $this->syncAccelerators($runs);

            $existing = AcceleratorRun::where('user_id', $user->id)
                ->whereIn('client_run_id', $runs->pluck('run_id'))
                ->pluck('client_run_id')
                ->all();

            $now  = now();
            $rows = $runs
                ->reject(fn ($run) => in_array($run['run_id'], $existing, true))
                ->map(fn ($run) => [
                    'user_id'             => $user->id,
                    'accelerator_id'      => $accelerators[$run['accelerator']['key']],
                    'client_run_id'       => $run['run_id'],
                    'status'              => $run['status'],
                    'started_at'          => Carbon::parse($run['started_at'])->utc(),
                    'duration_ms'         => $run['duration_ms'] ?? null,
                    'files_count'         => $run['files_count'] ?? 1,
                    'bytes_processed'     => $run['bytes_processed'],
                    'input_file_name'     => $run['input_file_name'] ?? null,
                    'output_file_name'    => $run['output_file_name'] ?? null,
                    'accelerator_version' => $run['accelerator']['version'] ?? null,
                    'app_version'         => $run['app_version'] ?? null,
                    'mac_address'         => $mac ?: null,
                    'created_at'          => $now,
                    'updated_at'          => $now,
                ])
                ->values();

            // insertOrIgnore also covers two requests racing with the same run_id.
            foreach ($rows->chunk(50) as $chunk) {
                AcceleratorRun::insertOrIgnore($chunk->all());
            }

            return [
                'created'    => $rows->pluck('client_run_id')->all(),
                'duplicates' => array_values($existing),
            ];
        });

        return response()->json([
            'message'    => 'Usage recorded.',
            'received'   => $runs->count(),
            'created'    => count($result['created']),
            'duplicates' => count($result['duplicates']),
            'run_ids'    => $result,
        ], count($result['created']) > 0 ? 201 : 200);
    }

    // ----------------------------------------------------------------
    //  GET /api/usage/runs?period=month&status=completed&accelerator=key&per_page=20
    // ----------------------------------------------------------------
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'period'      => ['nullable', Rule::in(self::PERIODS)],
            'status'      => ['nullable', Rule::in(AcceleratorRun::STATUSES)],
            'accelerator' => ['nullable', 'string', 'max:64'],
            'per_page'    => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->scopedRuns($request)
            ->with('accelerator:id,key,name,category')
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->when($request->accelerator, fn ($q, $key) =>
                $q->whereHas('accelerator', fn ($a) => $a->where('key', $key)))
            ->orderByDesc('started_at')
            ->paginate((int) $request->input('per_page', 20));

        return response()->json([
            'data' => $page->getCollection()->map(fn (AcceleratorRun $run) => [
                'run_id'           => $run->client_run_id,
                'accelerator'      => [
                    'key'      => $run->accelerator->key,
                    'name'     => $run->accelerator->name,
                    'category' => $run->accelerator->category,
                    'version'  => $run->accelerator_version,
                ],
                'status'           => $run->status,
                'started_at'       => $run->started_at->toIso8601String(),
                'duration_ms'      => $run->duration_ms,
                'files_count'      => $run->files_count,
                'bytes_processed'  => $run->bytes_processed,
                'input_file_name'  => $run->input_file_name,
                'output_file_name' => $run->output_file_name,
            ]),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'per_page'     => $page->perPage(),
                'total'        => $page->total(),
            ],
        ]);
    }

    // ----------------------------------------------------------------
    //  GET /api/usage/summary?period=month
    // ----------------------------------------------------------------
    public function summary(Request $request): JsonResponse
    {
        $request->validate(['period' => ['nullable', Rule::in(self::PERIODS)]]);

        $totals = $this->scopedRuns($request)
            ->selectRaw('COUNT(*) as runs')
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed")
            ->selectRaw('COALESCE(SUM(files_count), 0) as files')
            ->selectRaw('COALESCE(SUM(bytes_processed), 0) as bytes')
            ->selectRaw('COUNT(DISTINCT accelerator_id) as accelerators')
            ->first();

        $perAccelerator = $this->scopedRuns($request)
            ->join('accelerators', 'accelerators.id', '=', 'accelerator_runs.accelerator_id')
            ->groupBy('accelerators.id', 'accelerators.key', 'accelerators.name', 'accelerators.category')
            ->select('accelerators.key', 'accelerators.name', 'accelerators.category')
            ->selectRaw('COUNT(*) as runs')
            ->selectRaw("SUM(CASE WHEN accelerator_runs.status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw('COALESCE(SUM(accelerator_runs.files_count), 0) as files')
            ->selectRaw('COALESCE(SUM(accelerator_runs.bytes_processed), 0) as bytes')
            ->selectRaw('MAX(accelerator_runs.started_at) as last_used_at')
            ->orderByDesc('runs')
            ->get();

        return response()->json([
            'period' => $request->input('period', 'month'),
            'totals' => [
                'runs'              => (int) $totals->runs,
                'completed'         => (int) $totals->completed,
                'failed'            => (int) $totals->failed,
                'files_processed'   => (int) $totals->files,
                'bytes_processed'   => (int) $totals->bytes,
                'accelerators_used' => (int) $totals->accelerators,
            ],
            'accelerators' => $perAccelerator->map(fn ($row) => [
                'key'             => $row->key,
                'name'            => $row->name,
                'category'        => $row->category,
                'runs'            => (int) $row->runs,
                'completed'       => (int) $row->completed,
                'files_processed' => (int) $row->files,
                'bytes_processed' => (int) $row->bytes,
                'last_used_at'    => Carbon::parse($row->last_used_at)->toIso8601String(),
            ]),
        ]);
    }

    // ----------------------------------------------------------------
    //  Helpers
    // ----------------------------------------------------------------

    /** The current user's runs, limited to the requested period (default: this month). */
    private function scopedRuns(Request $request): Builder
    {
        $from = match ($request->input('period', 'month')) {
            'today' => now()->startOfDay(),
            'week'  => now()->startOfWeek(),
            'month' => now()->startOfMonth(),
            default => null,
        };

        return AcceleratorRun::query()
            ->where('accelerator_runs.user_id', $request->user()->id)
            ->when($from, fn ($q) => $q->where('accelerator_runs.started_at', '>=', $from));
    }

    /**
     * Create unknown accelerators and refresh names/categories of known ones.
     * Returns [key => id].
     */
    private function syncAccelerators($runs): array
    {
        $ids = [];

        foreach ($runs->pluck('accelerator')->keyBy('key') as $key => $info) {
            $accelerator = Accelerator::firstOrNew(['key' => $key]);
            $accelerator->name = $info['name'];

            if (! empty($info['category'])) {
                $accelerator->category = $info['category'];
            }

            if ($accelerator->isDirty()) {
                $accelerator->save();
            }

            $ids[$key] = $accelerator->id;
        }

        return $ids;
    }
}
