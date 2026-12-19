<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

/** Construct only from a locked domain source inside an adapter. No HTTP hydration. */
final readonly class ApprovalSourceSnapshot
{
    /** @param array<string, mixed> $content
     * @param  array<string, mixed>  $facts
     */
    public function __construct(
        public int $companyId,
        public string $sourceType,
        public int $sourceId,
        public int $revision,
        public string $businessDate,
        public int $makerId,
        public int $lastEditorId,
        public array $content,
        public array $facts,
    ) {}

    public function hash(ApprovalPayload $payload): string
    {
        return $payload->hash(['schema' => 'approval-source.v1', 'company_id' => $this->companyId, 'source_type' => $this->sourceType, 'source_id' => $this->sourceId, 'revision' => $this->revision, 'business_date' => $this->businessDate, 'maker_id' => $this->makerId, 'last_editor_id' => $this->lastEditorId, 'content' => $this->content, 'facts' => $this->facts]);
    }
}
