<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class SelfAttendanceWorkList
{
    public const MAX_ITEMS = 20;
    public const MAX_DESCRIPTION = 1000;
    public const TABLE = 'employee_self_attendance_work_items';

    public static function rules(): array
    {
        return [
            'work_items' => ['bail', 'required_if:direction,check_out', 'prohibited_unless:direction,check_out',
                'array', 'list', 'min:1', 'max:'.self::MAX_ITEMS],
            'work_items.*' => ['required', 'array:description,status'],
            'work_items.*.description' => ['bail', 'required', 'string', 'max:'.self::MAX_DESCRIPTION, 'regex:/[^\s\p{Z}\p{C}]/u'],
            'work_items.*.status' => ['required', 'in:completed,pending'],
        ];
    }

    public static function messages(): array
    {
        return [
            'work_items.required_if' => 'Add at least one daily work entry before checkout.',
            'work_items.prohibited_unless' => 'Daily work entries are submitted only at checkout.',
            'work_items.min' => 'Add at least one daily work entry before checkout.',
            'work_items.max' => 'A checkout can contain at most '.self::MAX_ITEMS.' work entries.',
            'work_items.*.description.required' => 'Describe the work for every entry.',
            'work_items.*.description.regex' => 'Work descriptions cannot contain only whitespace or invisible characters.',
            'work_items.*.description.max' => 'Each work description must be at most '.self::MAX_DESCRIPTION.' characters.',
            'work_items.*.status.in' => 'Select Completed or Pending for every work entry.',
        ];
    }

    /** Enforce the contract inside the punch service too, not only the UI/controller. */
    public static function normalized(array $input): array
    {
        $validated = Validator::make($input, [
            'direction' => ['required', 'in:check_in,check_out'],
            ...self::rules(),
        ], self::messages())->validate();

        if ($validated['direction'] !== 'check_out') {
            return [];
        }

        return array_map(fn ($item) => [
            'description' => trim($item['description']),
            'status' => $item['status'],
        ], $validated['work_items']);
    }

    /** Call from the same DB transaction that inserts the checkout. */
    public static function insertForCheckout(int $punchId, array $items): void
    {
        DB::table(self::TABLE)->insert(array_map(
            fn ($item, $index) => [
                'punch_id' => $punchId,
                'position' => $index + 1,
                'description' => $item['description'],
                'status' => $item['status'],
            ],
            $items, array_keys($items),
        ));
    }

    /** Callers scope the parent punches to the authorized employee or administrator. */
    public static function forPunches(array $ids): Collection
    {
        if (!$ids) {
            return collect();
        }
        return DB::table(self::TABLE)->whereIn('punch_id', $ids)
            ->orderBy('punch_id')->orderBy('position')
            ->get(['punch_id', 'position', 'description', 'status'])->groupBy('punch_id');
    }

    public static function display(Collection $grouped, int $punchId): array
    {
        return $grouped->get($punchId, collect())->map(fn ($item) => [
            'position' => (int) $item->position,
            'description' => $item->description,
            'status' => $item->status,
        ])->values()->all();
    }
}
