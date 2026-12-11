<?php

namespace Aedart\Audit\Concerns;

use Aedart\Audit\Events\ModelHasChanged;
use Aedart\Audit\Helpers\Callback;
use Aedart\Audit\Models\AuditTrail;
use Aedart\Audit\Observers\ModelObserver;
use Aedart\Contracts\Audit\Formatter;
use Aedart\Contracts\Audit\Types;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;

/**
 * Concerns Model Change Recoding
 *
 * Intended to be used by models that must keep an audit trail of their changes.
 *
 * @property-read Collection<array-key, AuditTrail> $recordedChanges Audit trail entries for this model
 *
 * @author Alin Eugen Deac <aedart@gmail.com>
 * @package Aedart\Audit\Concerns
 */
trait ChangeRecording
{
    use AuditTrailConfig;

    /**
     * The attributes that should be hidden for Audit Trail Entries
     *
     * @see attributesToHideForAudit
     * @see makeHiddenForAudit
     * @see getHiddenForAudit
     *
     * @var string[]
     *
     * @deprecated Since v10.x, use {@see auditTrailRecordFormatter()} instead
     */
    protected array|null $hiddenInAuditTrail = null;

    /**
     * State whether "model has changed" events should
     * be skipped (e.g. skip recording changes)
     *
     * @var bool
     */
    protected bool $skipNextRecording = false;

    /*****************************************************************
     * Setup
     ****************************************************************/

    /**
     * Boots has audit trail functionality for this model
     *
     * @return void
     */
    public static function bootChangeRecording(): void
    {
        static::whenBooted(function () {
            static::observe(
                Config::get('audit-trail.observer', ModelObserver::class)
            );
        });
    }

    /*****************************************************************
     * Recording
     ****************************************************************/

    /**
     * Record a new change for this model
     *
     * @param string $type Name of "event" or "action" type that is recorded.
     * @param array|null $original [optional] Original data (attributes) before change occurred. Defaults to model's original data.
     * @param array|null $changed [optional] Changed data (attributes) after change occurred. Defaults to model's changed data.
     * @param string|null $message [optional]
     * @param Authenticatable|Model|null $user [optional] Defaults to current authenticated user.
     * @param DateTimeInterface|string|null $performedAt [optional] Defaults to "now".
     *
     * @return self
     */
    public function recordNewChange(
        string $type,
        array|null $original = null,
        array|null $changed = null,
        string|null $message = null,
        Authenticatable|Model|null $user = null,
        DateTimeInterface|string|null $performedAt = null
    ): static {
        $user = $user ?? Auth::user();

        ModelHasChanged::dispatch($this, $user, $type, $original, $changed, $message, $performedAt);

        return $this;
    }

    /**
     * Perform changes on this model using a callback, with a custom message
     *
     * @param  callable  $callback Callback that performs a change on the given model
     * @param  string|null  $reason  [optional] Custom message to be used in the resulting audit trail entry
     *
     * @return mixed
     */
    public function performChange(callable $callback, string|null $reason = null): mixed
    {
        return Callback::perform($callback)
            ->with($this)
            ->because($reason)
            ->execute();
    }

    /**
     * Determine if this model must use slugs as an identifier
     * for when recording audit trail entries
     *
     * @return bool
     */
    public function useSlugAsIdentifier(): bool
    {
        return isSluggable($this);
    }

    /*****************************************************************
     * Audit Trail Record Formatting
     ****************************************************************/

    /**
     * Returns an audit trail record formatter for this model
     *
     * @return class-string<Formatter>|Formatter|null
     */
    public function auditTrailRecordFormatter(): string|Formatter|null
    {
        return null;
    }

    /*****************************************************************
     * Original & Changed data
     ****************************************************************/

    /**
     * Returns the original data (attributes) to be saved
     * in Audit Trail Entry
     *
     * @param string $type Event type
     *
     * @return array|null
     *
     * @deprecated Since v10.x, use {@see auditTrailRecordFormatter()} instead
     */
    #[\Deprecated(message: "use auditTrailRecordFormatter() instead", since: "10.x")]
    public function originalData(string $type): array|null
    {
        if ($this->shouldOmitDataFor($type)) {
            return null;
        }

        return $this->formatOriginalData(
            $this->filterAuditData($this->getOriginal()),
            $type
        );
    }

    /**
     * Formats the original data (attributes) to be saved in
     * Audit Trail Entry
     *
     * @param array|null $filtered The filtered original data (if any)
     * @param string $type Event type
     *
     * @return array|null
     *
     * @see originalData
     *
     * @deprecated Since v10.x, use {@see auditTrailRecordFormatter()} instead
     */
    #[\Deprecated(message: "use auditTrailRecordFormatter() instead", since: "10.x")]
    public function formatOriginalData(array|null $filtered, string $type): array|null
    {
        return $filtered;
    }

    /**
     * Returns the changed data (attributes) to be saved
     * in Audit Trail Entry
     *
     * @param string $type Event type
     *
     * @return array|null
     *
     * @deprecated Since v10.x, use {@see auditTrailRecordFormatter()} instead
     */
    #[\Deprecated(message: "use auditTrailRecordFormatter() instead", since: "10.x")]
    public function changedData(string $type): array|null
    {
        if ($this->shouldOmitDataFor($type)) {
            return null;
        }

        // Tip: You can use "getAttributes()", if you wish to store all
        // attributes into the Audit Trail entry.
        // @see \Illuminate\Database\Eloquent\Concerns\HasAttributes::getAttributes
        //
        // By default, we only save the changed (dirty) attributes.

        return $this->formatChangedData(
            $this->filterAuditData($this->getDirty()),
            $type
        );
    }

    /**
     * Formats the changed data (attributes) to be saved in
     * Audit Trail Entry
     *
     * @param array|null $filtered The filtered changed data (if any)
     * @param string $type Event type
     *
     * @return array|null
     *
     * @see changedData
     *
     * @deprecated Since v10.x, use {@see auditTrailRecordFormatter()} instead
     */
    #[\Deprecated(message: "use auditTrailRecordFormatter() instead", since: "10.x")]
    public function formatChangedData(array|null $filtered, string $type): array|null
    {
        return $filtered;
    }

    /**
     * Filters Audit Trail data
     *
     * Method removes any attribute that are not intended to be
     * part of an Audit Trail Entry.
     *
     * @param array|null $attributes [optional]
     *
     * @return array|null
     *
     * @see getHiddenForAudit
     * @see \Illuminate\Database\Eloquent\Concerns\HidesAttributes::getHidden
     *
     * @deprecated Since v10.x, use {@see auditTrailRecordFormatter()} instead
     */
    #[\Deprecated(message: "use auditTrailRecordFormatter() instead", since: "10.x")]
    public function filterAuditData(array|null $attributes = null): array|null
    {
        if (empty($attributes)) {
            return null;
        }

        return collect($attributes)

            // Filter off attributes not to be included in
            // Audit Trail Entry
            ->except($this->getHiddenForAudit())

            // Filter off regular hidden attributes
            ->except($this->getHidden())

            ->toArray();
    }

    /**
     * Get attributes that are hidden for Audit Trail Entries
     *
     * @return string[]
     *
     * @deprecated Since v10.x, use {@see auditTrailRecordFormatter()} instead
     */
    #[\Deprecated(message: "use auditTrailRecordFormatter() instead", since: "10.x")]
    public function getHiddenForAudit(): array
    {
        if (!isset($this->hiddenInAuditTrail)) {
            $this->makeHiddenForAudit(
                $this->attributesToHideForAudit()
            );
        }

        return $this->hiddenInAuditTrail;
    }

    /**
     * Mark given attributes hidden for Audit Trail Entries
     *
     * @param  string|string[]|null  $attributes
     *
     * @return self
     *
     * @deprecated Since v10.x, use {@see auditTrailRecordFormatter()} instead
     */
    #[\Deprecated(message: "use auditTrailRecordFormatter() instead", since: "10.x")]
    public function makeHiddenForAudit(array|string|null $attributes): static
    {
        $attributes = is_array($attributes)
            ? $attributes
            : func_get_args();

        $this->hiddenInAuditTrail = array_merge(
            $this->hiddenInAuditTrail ?? [],
            $attributes
        );

        return $this;
    }

    /**
     * Returns list of attribute names that are NOT to be included
     * in Audit Trail Entries
     *
     * @return string[]
     *
     * @see makeHiddenForAudit
     *
     * @deprecated Since v10.x, use {@see auditTrailRecordFormatter()} instead
     */
    #[\Deprecated(message: "use auditTrailRecordFormatter() instead", since: "10.x")]
    public function attributesToHideForAudit(): array
    {
        // Use this method to hide attributes from Audit Trail entry
        return $this->auditTimestampAttributes();
    }

    /**
     * Returns the model timestamp attribute names
     *
     * @return string[]
     *
     * @deprecated Since v10.x, use {@see auditTrailRecordFormatter()} instead
     */
    #[\Deprecated(message: "use auditTrailRecordFormatter() instead", since: "10.x")]
    public function auditTimestampAttributes(): array
    {
        $attributes = [
            $this->getCreatedAtColumn(),
            $this->getUpdatedAtColumn(),
        ];

        if (method_exists($this, 'getDeletedAtColumn')) {
            $attributes[] = $this->getDeletedAtColumn();
        }

        return $attributes;
    }

    /**
     * Determine whether data (attributes) should be omitted for
     * the given event type or not
     *
     * @param string $type
     *
     * @return bool
     *
     * @deprecated Since v10.x, use {@see auditTrailRecordFormatter()} instead
     */
    #[\Deprecated(message: "use auditTrailRecordFormatter() instead", since: "10.x")]
    public function shouldOmitDataFor(string $type): bool
    {
        $skipOn = [
            Types::DELETED,
            Types::FORCE_DELETED,
            Types::RESTORED
        ];

        return in_array($type, $skipOn);
    }

    /*****************************************************************
     * Audit Trail Message
     ****************************************************************/

    /**
     * Returns evt. message to be stored in Audit Trail Entry, for
     * the given entry type
     *
     * NOTE: This method is invoked BEFORE "model has changed" event is
     * dispatched. You can therefore use this method to access resources
     * that are NOT necessarily available during event listener processing.
     *
     * @param string $type Audit Trail Entry type, e.g. created, updated, deleted... etc
     *
     * @return string|null
     *
     * @deprecated Since v10.x, use {@see auditTrailRecordFormatter()} to customise audit trail message
     */
    #[\Deprecated(message: "use auditTrailRecordFormatter() instead", since: "10.x")]
    public function getAuditTrailMessage(string $type): string|null
    {
        return null;
    }

    /*****************************************************************
     * Skip Audit Trail Recording
     ****************************************************************/

    /**
     * Perform an operation on this model without recording it
     *
     * @param  callable  $callback
     *
     * @return mixed
     */
    public function withoutRecording(callable $callback): mixed
    {
        $this->skipRecordingNextChange();

        $result = $callback($this);

        $this->recordNextChange();

        return $result;
    }

    /**
     * Skip recording next change
     *
     * @param bool $skip [optional]
     *
     * @return self
     */
    public function skipRecordingNextChange(bool $skip = true): static
    {
        $this->skipNextRecording = $skip;

        return $this;
    }

    /**
     * Opposite of skip recording next change
     *
     * @see skipRecordingNextChange
     *
     * @param bool $record [optional]
     *
     * @return self
     */
    public function recordNextChange(bool $record = true): static
    {
        return $this->skipRecordingNextChange(!$record);
    }

    /**
     * Determine whether next change should be recorded or not
     *
     * @return bool
     */
    public function mustRecordNextChange(): bool
    {
        return !$this->skipNextRecording;
    }

    /*****************************************************************
     * Relations
     ****************************************************************/

    /**
     * Returns of recorded audit trail entries for this model
     *
     * @return MorphMany
     */
    public function recordedChanges(): MorphMany
    {
        return $this->morphMany($this->auditTrailModel(), 'auditable');
    }
}
