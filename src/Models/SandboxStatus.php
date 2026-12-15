<?php

declare(strict_types=1);

namespace Cosmira\Sandbox\Models;

use Cosmira\Sandbox\Database\Factories\SandboxStatusFactory;
use Cosmira\Sandbox\Enums\SandboxOperation;
use Cosmira\Sandbox\Enums\SandboxStatus as SandboxStatusEnum;
use Cosmira\Sandbox\Exceptions\SandboxException;
use Cosmira\Sandbox\Support\SandboxStatusLocker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The persisted status row for the sandbox lifecycle.
 *
 * @property int|string|null       $user_id
 * @property SandboxStatusEnum     $status
 * @property SandboxOperation|null $last_operation
 * @property Carbon                $change_date
 * @property Carbon|null           $send_date
 * @property int                   $change_id
 * @property string|null           $note
 */
class SandboxStatus extends Model
{
    use HasFactory;

    /**
     * Indicates if the model should be timestamped.
     *
     * @var bool
     */
    public $timestamps = false;

    /**
     * Indicates if the IDs are auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = false;

    /**
     * The primary key for the singleton status row.
     *
     * @var string
     */
    protected $primaryKey = 'id';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'status',
        'last_operation',
        'note',
        'change_date',
        'user_id',
        'change_id',
        'send_date',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'status'         => SandboxStatusEnum::class,
        'last_operation' => SandboxOperation::class,
        'change_date'    => 'datetime',
        'send_date'      => 'datetime',
        'change_id'      => 'integer',
    ];

    /**
     * Get the table associated with the model.
     */
    public function getTable(): string
    {
        return config('sandbox.table', 'sandbox_status');
    }

    /**
     * Return the configured status key, or null for a keyless singleton.
     */
    public function getKeyName(): ?string
    {
        return config('sandbox.status_primary_key', $this->primaryKey);
    }

    /**
     * Require an existing row when updating or reloading a persisted status.
     *
     * @param Builder<covariant static>|null $query
     */
    public function singleton(?Builder $query = null): static
    {
        return $this->singletonOrNull($query)
            ?? throw new SandboxException('Sandbox status requires exactly one provisioned row.');
    }

    /**
     * An empty table has no draft. Multiple rows are always ambiguous.
     *
     * @param Builder<covariant static>|null $query
     */
    public function singletonOrNull(?Builder $query = null): ?static
    {
        $rows = ($query ?? $this->newQuery())->get();
        if ($rows->count() > 1) {
            throw new SandboxException('Sandbox status requires exactly one provisioned row.');
        }

        return $rows->first();
    }

    /**
     * Constrain keyed updates or verify and lock the sole keyless status row.
     */
    protected function setKeysForSaveQuery(mixed $query)
    {
        if ($this->getKeyName() !== null) {
            return parent::setKeysForSaveQuery($query);
        }

        $this->singleton((new SandboxStatusLocker())->query($this));

        return $query;
    }

    /**
     * Constrain keyed reads or verify that the keyless status table has one row.
     */
    protected function setKeysForSelectQuery(mixed $query)
    {
        if ($this->getKeyName() !== null) {
            return parent::setKeysForSelectQuery($query);
        }

        $this->singleton();

        return $query;
    }

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory(): SandboxStatusFactory
    {
        return SandboxStatusFactory::new();
    }

    /**
     * Determine if the sandbox is free.
     */
    public function isFree(): bool
    {
        return $this->status === SandboxStatusEnum::Free;
    }

    /**
     * Determine if the sandbox is locked.
     */
    public function isLocked(): bool
    {
        return $this->status === SandboxStatusEnum::Locked;
    }

    /**
     * Determine if the sandbox is saved.
     */
    public function isSaved(): bool
    {
        return $this->status === SandboxStatusEnum::Saved;
    }

    /**
     * Determine if the persisted sandbox row belongs to the given user.
     */
    public function isForUser(int|string $userId): bool
    {
        return (string) $this->user_id === (string) $userId;
    }

    /**
     * Determine if the sandbox is locked by the given user.
     */
    public function isLockedBy(int|string $userId): bool
    {
        return $this->isLocked() && $this->isForUser($userId);
    }

    /**
     * Convert the status to the legacy status array shape.
     *
     * @return array{status: int, user_id: int|string|null}
     */
    public function toStatusArray(): array
    {
        return [
            'status'  => $this->status->value,
            'user_id' => $this->user_id,
        ];
    }
}
