<?php

declare(strict_types=1);

namespace App\Services\Storefront;

use App\Models\Dealer;
use App\Models\Depot;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

final class BuyerAccount
{
    public const CUSTOMER = 'general-customer';
    public const PARTNERS = ['depot', 'dealer'];

    public static function publicRole(): Role
    {
        $role = Role::query()->where('guard_name', 'web')->whereRaw('LOWER(name) = ?', [self::CUSTOMER])->first();
        if (! $role || $role->permissions()->exists()) {
            throw ValidationException::withMessages(['email' => 'Customer registration is unavailable. Please contact support.']);
        }

        return $role;
    }

    public static function landing(User $user): string
    {
        if ($user->can('dashboard.view')) {
            return route('admin.dashboard', absolute: false);
        }
        if ($user->can('erp.dashboard.view')) {
            return route('erp.dashboard', absolute: false);
        }

        // An explicitly assigned Employee role selects the employee portal even
        // for a dual buyer account; administrative permissions still take priority.
        if ($user->hasRole('employee') && \App\Services\Attendance\EmployeeSelfAttendance::eligible($user)) {
            return route('employee.attendance.index', absolute: false);
        }
        if (array_intersect(self::roles($user), [...self::PARTNERS, self::CUSTOMER])) {
            return route('buyer.dashboard', absolute: false);
        }
        if (\App\Services\Attendance\EmployeeSelfAttendance::eligible($user)) {
            return route('employee.attendance.index', absolute: false);
        }
        return route('home', absolute: false);
    }

    private static function roles(User $user): array
    {
        return $user->roles->where('guard_name', 'web')->pluck('name')->map(fn (string $name) => strtolower($name))->all();
    }

    public static function checkAssignment(User $actor, array $requested, ?User $target = null): void
    {
        if ($actor->hasRole('super-admin')) {
            return;
        }
        $protected = [...self::PARTNERS, 'super-admin'];
        $before = array_intersect($protected, $target ? self::roles($target) : []);
        $after = array_intersect($protected, array_map('strtolower', $requested));
        if ($before !== $after) {
            throw ValidationException::withMessages(['roles' => 'Only Super Admin can assign or remove Depot, Dealer or Super Admin.']);
        }
    }

    /** Resolve approved businesses from the authenticated user's CRM links, never by email. */
    public function options(User $user, int $company): array
    {
        $roles = self::roles($user);
        if (! array_intersect(self::PARTNERS, $roles)) {
            return in_array(self::CUSTOMER, $roles, true) ? [
                ['key' => 'customer', 'type' => self::CUSTOMER, 'name' => $user->name, 'depot_id' => null, 'dealer_id' => null],
            ] : [];
        }

        $approved = fn ($query) => $query->where('company_id', $company)->where('status', 'approved');
        $activeDepot = fn ($query) => $query->where('company_id', $company)->where('is_active', true)
            ->whereHas('applications', $approved);
        $options = [];
        if (in_array('depot', $roles, true)) {
            $depots = $activeDepot(Depot::query())->where('manager_user_id', $user->id)->orderBy('name')->get();
            foreach ($depots as $depot) {
                $options[] = ['key' => 'depot-'.$depot->id, 'type' => 'depot', 'name' => $depot->name,
                    'depot_id' => $depot->id, 'dealer_id' => null];
            }
        }

        if (in_array('dealer', $roles, true)) {
            $dealers = Dealer::query()->where('manager_user_id', $user->id)->where('company_id', $company)
                ->where('is_active', true)->whereHas('applications', $approved)
                ->whereHas('depot', $activeDepot)->orderBy('business_name')->get();
            foreach ($dealers as $dealer) {
                $options[] = ['key' => 'dealer-'.$dealer->id, 'type' => 'dealer', 'name' => $dealer->business_name,
                    'depot_id' => $dealer->depot_id, 'dealer_id' => $dealer->id];
            }
        }

        return $options;
    }
}
