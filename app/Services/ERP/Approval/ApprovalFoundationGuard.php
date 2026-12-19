<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Persistence validation only. Does not authorize actors or execute workflows. */
final class ApprovalFoundationGuard
{
    private const APPEND_ONLY = ['approval_assignments', 'approval_actions', 'approval_commands'];

    public function saving(Model $row): void
    {
        $table = $row->getTable();
        if ($row->exists && in_array($table, self::APPEND_ONLY, true)) {
            throw new LogicException('Approval evidence is append-only.');
        }
        if ($row->exists && $row->isDirty('company_id')) {
            throw new LogicException('Approval company ownership cannot change.');
        }
        if ($table === 'approval_versions' && $row->exists && $row->getRawOriginal('state') === 'published') {
            throw new LogicException('Published approval versions are immutable.');
        }
        if ($table === 'approval_version_steps') {
            $this->draftParent($row);
        }
        $company = $row->getAttribute('company_id');
        if (! is_numeric($company) || (int) $company < 1) {
            throw new LogicException('A company is required.');
        }
        foreach (['revision', 'version_number', 'sequence', 'submission_cycle', 'source_revision', 'source_id', 'request_revision'] as $field) {
            $value = $row->getAttribute($field);
            if ($value !== null && (! preg_match('/\A[1-9][0-9]*\z/', (string) $value))) {
                throw new LogicException('Approval '.$field.' must be a positive integer.');
            }
        }
        foreach (['payload_hash', 'policy_hash', 'source_hash', 'command_key_hash', 'command_hash', 'previous_hash', 'key_hash'] as $field) {
            $value = $row->getAttribute($field);
            if ($value !== null && ! preg_match('/\A[a-f0-9]{64}\z/', (string) $value)) {
                throw new LogicException('Invalid approval evidence hash.');
            }
        }
        $state = $row->getAttribute('state');
        if ($state !== null) {
            $allowed = match ($table) {
                'approval_versions' => ['draft', 'published'],
                'approval_requests' => ['pending', 'approved', 'rejected', 'returned', 'cancelled'],
                'approval_request_steps' => ['waiting', 'pending', 'approved', 'rejected', 'returned', 'cancelled'],
                default => [],
            };
            if (! in_array($state, $allowed, true)) {
                throw new LogicException('Unsupported approval state.');
            }
        }
        if ($table === 'approval_definitions') {
            if ($row->exists && $row->isDirty(['code', 'source_type'])) {
                throw new LogicException('Definition identity cannot change.');
            }
            foreach (['code', 'source_type'] as $field) {
                if (! preg_match('/\A[a-z][a-z0-9_.-]{0,63}\z/', (string) $row->getAttribute($field))) {
                    throw new LogicException('Use a stable lowercase approval identity.');
                }
            }
        }
        if ($table === 'approval_versions') {
            if ($row->exists && ($row->isDirty('definition_id') || $row->isDirty('version_number'))) {
                throw new LogicException('Approval version identity cannot change.');
            }
            if ($state === 'published') {
                if ($row->getAttribute('published_by') === null || $row->getAttribute('published_at') === null) {
                    throw new LogicException('Published versions require publication evidence.');
                }
                $steps = DB::table('approval_version_steps')->where('company_id', $company)->where('version_id', $row->getKey())->count();
                if (! $row->exists || $steps === 0) {
                    throw new LogicException('Create a draft and its steps before publication.');
                }
            } elseif ($row->getAttribute('published_by') !== null || $row->getAttribute('published_at') !== null) {
                throw new LogicException('Draft versions cannot carry publication evidence.');
            }
            $end = $row->getAttribute('effective_until');
            if ($end !== null && $end->format('Y-m-d') < $row->getAttribute('effective_from')->format('Y-m-d')) {
                throw new LogicException('Approval effective dates are reversed.');
            }
        }
        if ($table === 'approval_requests') {
            if ($row->exists && $row->isDirty(['version_id', 'source_type', 'source_id', 'submission_cycle', 'source_revision', 'source_hash', 'policy_snapshot', 'policy_hash', 'maker_id', 'last_editor_id', 'submitted_by', 'submitted_at'])) {
                throw new LogicException('Approval submission snapshots are immutable.');
            }
            $version = DB::table('approval_versions')->where('company_id', $company)->where('id', $row->getAttribute('version_id'))->first();
            if ($version === null || $version->state !== 'published') {
                throw new LogicException('Requests require a published version in the same company.');
            }
            $definition = DB::table('approval_definitions')->where('company_id', $company)->where('id', $version->definition_id)->first();
            if ($definition === null || $definition->source_type !== $row->getAttribute('source_type')) {
                throw new LogicException('Request source type must match its definition.');
            }
            if (($state === 'pending') !== ($row->getAttribute('completed_at') === null)) {
                throw new LogicException('Terminal requests require completion time; pending requests cannot have one.');
            }
        }
        if ($table === 'approval_request_steps' && $row->exists && $row->isDirty(['request_id', 'sequence', 'policy_snapshot'])) {
            throw new LogicException('Resolved step identity and policy are immutable.');
        }
        if ($table === 'approval_active_claims' && $row->exists) {
            throw new LogicException('Release and reacquire an active claim; never retarget it.');
        }
        if ($table === 'approval_actions' && ! in_array($row->getAttribute('action'), ['submit', 'approve', 'reject', 'return', 'cancel', 'reassign'], true)) {
            throw new LogicException('Unsupported approval action.');
        }
    }

    public function deleting(Model $row): void
    {
        if (in_array($row->getTable(), self::APPEND_ONLY, true) || $row->getTable() === 'approval_requests' || $row->getTable() === 'approval_request_steps') {
            throw new LogicException('Approval history cannot be deleted through models.');
        }
        if ($row->getTable() === 'approval_versions' && $row->getRawOriginal('state') === 'published') {
            throw new LogicException('Published versions cannot be deleted.');
        }
        if ($row->getTable() === 'approval_version_steps') {
            $this->draftParent($row);
        }
    }

    private function draftParent(Model $row): void
    {
        if ($row->exists && $row->isDirty(['version_id', 'sequence'])) {
            throw new LogicException('Version step identity cannot change.');
        }
        $state = DB::table('approval_versions')->where('company_id', $row->getAttribute('company_id'))->where('id', $row->getAttribute('version_id'))->value('state');
        if ($state !== 'draft') {
            throw new LogicException('Steps can change only under a draft version in the same company.');
        }
    }
}
