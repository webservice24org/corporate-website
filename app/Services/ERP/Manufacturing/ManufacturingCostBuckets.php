<?php
declare(strict_types=1);
namespace App\Services\ERP\Manufacturing;

final class ManufacturingCostBuckets
{
    public const LABELS = [
        'factory_fixed_labour'=>'Fixed production labour (salary)',
        'factory_daily_labour'=>'Daily production labour',
        'factory_packaging'=>'Production packaging',
        'factory_electricity'=>'Factory electricity',
        'factory_gas'=>'Factory gas',
        'factory_rent'=>'Factory rent',
        'factory_overhead'=>'Other manufacturing overhead',
        'office_salary'=>'Office salaries',
        'office_rent'=>'Office rent',
        'office_electricity'=>'Office electricity',
        'office_gas'=>'Office gas',
        'office_other'=>'Other office bills',
        'loan_interest'=>'Loan interest expense',
        'loan_principal'=>'Loan principal liability',
    ];

    public static function factory(string $bucket): bool { return array_key_exists($bucket,self::LABELS) && str_starts_with($bucket,'factory_'); }
}
