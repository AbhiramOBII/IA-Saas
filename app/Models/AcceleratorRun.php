<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AcceleratorRun extends Model
{
    public const STATUSES = ['completed', 'failed', 'cancelled'];

    protected $fillable = [
        'user_id',
        'accelerator_id',
        'client_run_id',
        'status',
        'started_at',
        'duration_ms',
        'files_count',
        'bytes_processed',
        'input_file_name',
        'output_file_name',
        'accelerator_version',
        'app_version',
        'mac_address',
    ];

    protected function casts(): array
    {
        return [
            'started_at'      => 'datetime',
            'duration_ms'     => 'integer',
            'files_count'     => 'integer',
            'bytes_processed' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function accelerator(): BelongsTo
    {
        return $this->belongsTo(Accelerator::class);
    }

    /** Human-readable size, e.g. 18.4 MB. */
    public static function formatBytes(int|float|null $bytes): string
    {
        $bytes = (float) ($bytes ?? 0);
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;

        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return ($i === 0 ? (string) (int) $bytes : number_format($bytes, 1)).' '.$units[$i];
    }
}
