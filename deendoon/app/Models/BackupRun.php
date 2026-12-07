<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One backup / retention / trash-purge run and how it ended. Operational
 * metadata only — see the migration for what it deliberately does not hold.
 */
#[Fillable(['type', 'status', 'started_at', 'finished_at', 'summary', 'error'])]
class BackupRun extends Model
{
    use HasUlids;

    public const TYPE_FILES = 'files';

    public const TYPE_DATABASE = 'database';

    public const TYPE_PRUNE = 'prune';

    public const TYPE_TRASH = 'trash';

    public const STATUS_RUNNING = 'running';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    protected function casts(): array
    {
        return [
            'summary' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public static function begin(string $type): self
    {
        return self::create([
            'type' => $type,
            'status' => self::STATUS_RUNNING,
            'started_at' => Carbon::now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    public function succeed(array $summary = []): self
    {
        $this->update([
            'status' => self::STATUS_SUCCESS,
            'finished_at' => Carbon::now(),
            'summary' => $summary,
            'error' => null,
        ]);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    public function fail(string $error, array $summary = []): self
    {
        $this->update([
            'status' => self::STATUS_FAILED,
            'finished_at' => Carbon::now(),
            'summary' => $summary,
            'error' => mb_substr($error, 0, 2000),
        ]);

        return $this;
    }
}
