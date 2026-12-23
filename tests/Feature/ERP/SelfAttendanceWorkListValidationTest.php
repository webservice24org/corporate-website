<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Services\Attendance\SelfAttendanceWorkList;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class SelfAttendanceWorkListValidationTest extends TestCase
{
    public function test_allows_bangla_work_and_ordered_statuses(): void
    {
        $data = SelfAttendanceWorkList::normalized([
            'direction' => 'check_out',
            'work_items' => [
                ['description' => '  Visited depot  ', 'status' => 'completed'],
                ['description' => 'গ্রাহক ফলোআপ', 'status' => 'pending'],
            ],
        ]);
        $this->assertSame([
            ['description' => 'Visited depot', 'status' => 'completed'],
            ['description' => 'গ্রাহক ফলোআপ', 'status' => 'pending'],
        ], $data);
        $this->assertSame([], SelfAttendanceWorkList::normalized(['direction' => 'check_in']));
    }

    public function test_requires_a_nonblank_ordered_list_of_valid_work_entries(): void
    {
        $good = ['description' => 'Customer visit', 'status' => 'completed'];
        $invalid = [
            ['direction' => 'check_out'],
            ['direction' => 'check_out', 'work_items' => []],
            ['direction' => 'check_out', 'work_items' => [2 => $good]],
            ['direction' => 'check_out', 'work_items' => [['description' => " \n\t\u{200B}", 'status' => 'completed']]],
            ['direction' => 'check_out', 'work_items' => [['description' => 'Task', 'status' => 'invalid']]],
            ['direction' => 'check_out', 'work_items' => [['description' => str_repeat('x', 1001), 'status' => 'completed']]],
            ['direction' => 'check_out', 'work_items' => [array_merge($good, ['employee_id' => 5])]],
            ['direction' => 'check_out', 'work_items' => array_fill(0, 21, $good)],
            ['direction' => 'check_in', 'work_items' => [$good]],
        ];
        foreach ($invalid as $input) {
            try {
                SelfAttendanceWorkList::normalized($input);
                $this->fail('Invalid work submission was accepted.');
            } catch (ValidationException $error) {
                $this->assertNotEmpty($error->errors());
            }
        }
    }
}
