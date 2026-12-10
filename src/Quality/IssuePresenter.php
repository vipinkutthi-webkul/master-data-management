<?php

namespace Webkul\MasterDataManagement\Quality;

use Illuminate\Support\Facades\Gate;
use Webkul\MasterDataManagement\Enums\QualityIssueStatus;
use Webkul\MasterDataManagement\Models\Record;
use Webkul\MasterDataManagement\Models\RecordProxy;

/**
 * Turns a stored issue's rule and details into translated text for the admin pages.
 */
class IssuePresenter
{
    /**
     * The translated name of a rule, or its code when no translation exists.
     */
    public function ruleLabel(string $rule): string
    {
        $key = 'masterdata::app.quality.rules.'.$rule;

        return trans()->has($key) ? trans($key) : $rule;
    }

    /**
     * The translated message of an issue; a pair issue names the record other than the one being viewed, unless
     * that record is hidden from the admin.
     *
     * @param  array<string, mixed>|string|null  $details  The stored details, decoded or as JSON.
     */
    public function message(string $rule, array|string|null $details, ?string $otherRecordCode = null, bool $otherHidden = false): string
    {
        $details = is_string($details) ? (array) json_decode($details, true) : (array) $details;

        $kind = is_string($details['kind'] ?? null) ? $details['kind'] : null;

        $key = 'masterdata::app.quality.messages.'.$rule.($kind === null ? '' : '.'.$kind);

        if ($otherHidden && trans()->has($key.'-hidden')) {
            $key .= '-hidden';
        }

        if (! trans()->has($key)) {
            return $this->ruleLabel($rule);
        }

        if (isset($details['status']) && is_string($details['status']) && trans()->has('masterdata::app.records.statuses.'.$details['status'])) {
            $details['status'] = trans('masterdata::app.records.statuses.'.$details['status']);
        }

        if ($otherRecordCode !== null) {
            $details['record'] = $otherRecordCode;
        }

        $replace = array_map(fn (mixed $value): string => is_scalar($value) ? (string) $value : '', array_diff_key($details, ['kind' => true]));

        return trans($key, $replace);
    }

    /**
     * The issues involving the record as page rows, with their translated rule and message; a pair issue names and
     * links the other record when the admin may see it. An issue is decidable only when the admin may edit the
     * record it was raised on.
     *
     * @param  list<object>  $issues  Rows of `QualityIssueRepository::involvingRecord()`.
     * @return list<array{id: int, rule: string, severity: string, status: string, message: string, detected_at: ?string, other_uuid: ?string, open: bool, decidable: bool}>
     */
    public function forRecord(Record $record, array $issues): array
    {
        $editable = $this->editableOwnerIds($record, $issues);

        return array_map(function (object $issue) use ($record, $editable): array {
            $owned = (int) $issue->record_id === (int) $record->id;

            $paired = $issue->related_record_id !== null;

            $otherUuid = $paired ? ($owned ? $issue->related_uuid : $issue->owner_uuid) : null;

            $otherHidden = $paired && $otherUuid === null;

            $open = $issue->status === QualityIssueStatus::Open->value;

            return [
                'id'          => (int) $issue->id,
                'rule'        => $this->ruleLabel($issue->rule),
                'severity'    => (string) $issue->severity,
                'status'      => (string) $issue->status,
                'message'     => $this->message($issue->rule, $issue->details, $paired ? ($owned ? $issue->related_code : $issue->owner_code) : null, $otherHidden),
                'detected_at' => $issue->detected_at,
                'other_uuid'  => $otherUuid,
                'open'        => $open,
                'decidable'   => $open && ($owned || isset($editable[(int) $issue->record_id])),
            ];
        }, $issues);
    }

    /**
     * The other records raising these issues that the admin may edit, as an id keyed set.
     *
     * @param  list<object>  $issues
     * @return array<int, true>
     */
    protected function editableOwnerIds(Record $record, array $issues): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(fn (object $issue): int => (int) $issue->record_id, $issues),
            fn (int $id): bool => $id !== (int) $record->id,
        )));

        if ($ids === []) {
            return [];
        }

        return RecordProxy::query()->whereKey($ids)->get()
            ->filter(fn (Record $owner): bool => Gate::allows('update', $owner))
            ->mapWithKeys(fn (Record $owner): array => [(int) $owner->id => true])
            ->all();
    }
}
