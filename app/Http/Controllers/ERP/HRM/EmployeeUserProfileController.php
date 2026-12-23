<?php

declare(strict_types=1);

namespace App\Http\Controllers\ERP\HRM;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Http\JsonResponse;

final class EmployeeUserProfileController extends Controller
{
    /** GET only; creation permission is enforced by the ERP route. */
    public function forCreate(User $user): JsonResponse
    {
        return $this->profile($user);
    }

    /** GET only; editing permission is enforced by the ERP route. */
    public function forEdit(Employee $employee, User $user): JsonResponse
    {
        return $this->profile($user, $employee);
    }

    private function profile(User $user, ?Employee $employee = null): JsonResponse
    {
        // Match EmployeeController::availableUsers and its unique user_id validation.
        // Refuse access to an account already linked to a different employee.
        $linked = $user->employee()->first(['id', 'employee_number']);
        abort_if($linked && ($employee === null || (int) $linked->id !== (int) $employee->id), 409,
            'This login user is already linked to another employee.');

        // Fetch profile details only for this selected account. Never serialize the
        // User or UserProfile models, credentials, or unrelated data. The existing photo path is shared, not copied.
        $profile = $user->profile()->first([
            'user_id', 'employee_id', 'profile_photo', 'phone', 'date_of_birth', 'gender', 'address', 'city', 'country',
        ]);

        $parts = preg_split('/\s+/u', trim($user->name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $first = array_shift($parts);
        $last = count($parts) ? array_pop($parts) : null;

        $gender = strtolower(trim((string) $profile?->gender));
        $birthDate = $profile?->date_of_birth;
        $number = $linked?->employee_number ?? $this->text($profile?->employee_id, 50);
        if ($number !== null) {
            $number = strtoupper($number);
            if (Employee::query()->where('employee_number', $number)->when($employee, fn ($q) => $q->whereKeyNot($employee->id))->exists()) {
                $number = null;
            }
        }
        $fields = [
            'employee_number' => $number,
            'first_name' => $this->text($first, 255),
            'middle_name' => $this->text(implode(' ', $parts), 255),
            'last_name' => $this->text($last, 255),
            'work_email' => filter_var($user->email, FILTER_VALIDATE_EMAIL) ? $this->text($user->email, 255) : null,
            'personal_phone' => $this->text($profile?->phone, 50),
            'date_of_birth' => $birthDate && $birthDate->lt(today()) ? $birthDate->format('Y-m-d') : null,
            'gender' => in_array($gender, ['male', 'female', 'other', 'prefer_not_to_say'], true) ? $gender : null,
            'present_address' => $this->text($profile?->address, 1000),
            'city' => $this->text($profile?->city, 255),
            'country' => $this->text($profile?->country, 255),
        ];

        // Omit absent or incompatible values instead of inventing data or clearing
        // already-entered employee fields. A one-word name does not invent a surname.
        return response()->json([
            'user_id' => $user->id,
            'fields' => (object) array_filter($fields, static fn ($value) => $value !== null),
            'has_profile' => $profile !== null,
            'profile_photo' => $profile?->profile_photo,
            'needs_last_name' => $fields['last_name'] === null,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function text(?string $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);

        return $value !== '' && mb_strlen($value) <= $max ? $value : null;
    }
}
