<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use App\Models\Approval\ApprovalConfigurationEvent;
use App\Models\Approval\ApprovalDefinition;
use App\Models\Approval\ApprovalVersion;
use App\Models\User;
use Carbon\CarbonImmutable;

final class ApprovalConfigurationHistory
{
    public function __construct(private readonly ApprovalPayload $hash, private readonly ApprovalWorkflowPolicy $policy) {}

    public function verify(ApprovalDefinition $definition): void
    {
        $events = ApprovalConfigurationEvent::query()->where('company_id', $definition->getAttribute('company_id'))->where('definition_id', $definition->getKey())->orderBy('revision')->limit(1001)->get();
        if ($events->isEmpty()) {
            // Existing 7.2/7.3 definitions require explicit adoption instead of invented history.
            $this->policy->fail('This definition has no configuration history. Create a managed definition; legacy adoption is not automatic.');
        }
        if ($events->count() > 1000 || $events->count() !== (int) $definition->getAttribute('revision')) {
            $this->policy->fail('Configuration history is incomplete.');
        }
        $previous = null;
        $versions = [];
        foreach ($events as $index => $event) {
            if ((int) $event->getAttribute('revision') !== $index + 1 || $event->getAttribute('previous_hash') !== $previous
                || ! hash_equals((string) $event->getAttribute('payload_hash'), $this->hash->hash($this->data($event)))) {
                $this->policy->fail('Configuration history changed.');
            }
            $previous = (string) $event->getAttribute('payload_hash');
            $eventPayload = $event->getAttribute('payload');
            if (is_array($eventPayload) && is_array($eventPayload['version'] ?? null)) {
                $versions[(int) $eventPayload['version']['id']] = $eventPayload['version'];
            }
        }
        $last = $events->last();
        $payload = $last->getAttribute('payload');
        if (! is_array($payload) || ! is_array($payload['definition'] ?? null) || $this->hash->hash($payload['definition']) !== $this->hash->hash($this->definition($definition))) {
            $this->policy->fail('Definition metadata differs from its history.');
        }
        $rows = ApprovalVersion::query()->where('company_id', $definition->getAttribute('company_id'))->where('definition_id', $definition->getKey())->get();
        if ($rows->count() !== count($versions)) {
            $this->policy->fail('Configuration version membership changed.');
        }
        foreach ($rows as $version) {
            $expected = $versions[(int) $version->getKey()] ?? null;
            if (! is_array($expected) || $this->hash->hash($expected) !== $this->hash->hash($this->version($version))) {
                $this->policy->fail('Version metadata differs from configuration history.');
            }
        }
    }

    public function record(User $actor, ApprovalDefinition $definition, string $action, string $reason, ?int $versionId, ?string $versionHash): void
    {
        if ((int) $definition->getAttribute('revision') > 1000) {
            $this->policy->fail('Configuration history requires archival planning before further changes.');
        }
        $version = $versionId === null ? null : ApprovalVersion::query()->where('company_id', $definition->getAttribute('company_id'))->where('definition_id', $definition->getKey())->findOrFail($versionId);
        $previous = ApprovalConfigurationEvent::query()->where('company_id', $definition->getAttribute('company_id'))->where('definition_id', $definition->getKey())->orderByDesc('revision')->first();
        $row = new ApprovalConfigurationEvent(['company_id' => $definition->getAttribute('company_id'), 'definition_id' => $definition->getKey(), 'revision' => $definition->getAttribute('revision'), 'actor_id' => $actor->getKey(), 'action' => $action, 'reason' => $reason, 'payload' => ['definition' => $this->definition($definition), 'version_id' => $versionId, 'version_hash' => $versionHash, 'version' => $version === null ? null : $this->version($version)], 'previous_hash' => $previous?->getAttribute('payload_hash'), 'occurred_at' => CarbonImmutable::now('UTC')]);
        $row->setAttribute('payload_hash', $this->hash->hash($this->data($row)));
        $row->save();
    }

    /** @return array<string, mixed> */
    private function definition(ApprovalDefinition $row): array
    {
        return ['id' => (int) $row->getKey(), 'company_id' => (int) $row->getAttribute('company_id'), 'code' => (string) $row->getAttribute('code'), 'name' => (string) $row->getAttribute('name'), 'source_type' => (string) $row->getAttribute('source_type'), 'enabled' => (bool) $row->getAttribute('enabled'), 'revision' => (int) $row->getAttribute('revision')];
    }

    /** @return array<string, mixed> */
    private function version(ApprovalVersion $row): array
    {
        return ['id' => (int) $row->getKey(), 'state' => $row->getAttribute('state'), 'payload_hash' => $row->getAttribute('payload_hash'), 'published_by' => $row->getAttribute('published_by') === null ? null : (int) $row->getAttribute('published_by'), 'published_at' => $row->getRawOriginal('published_at')];
    }

    /** @return array<string, mixed> */
    private function data(ApprovalConfigurationEvent $row): array
    {
        $time = $row->getAttribute('occurred_at');
        if (! $time instanceof \DateTimeInterface) {
            $this->policy->fail('Configuration event time missing.');
        }

        return ['company_id' => (int) $row->getAttribute('company_id'), 'definition_id' => (int) $row->getAttribute('definition_id'), 'revision' => (int) $row->getAttribute('revision'), 'actor_id' => (int) $row->getAttribute('actor_id'), 'action' => $row->getAttribute('action'), 'reason' => $row->getAttribute('reason'), 'payload' => $row->getAttribute('payload'), 'previous_hash' => $row->getAttribute('previous_hash'), 'occurred_at' => $time->format('Y-m-d H:i:s')];
    }
}
