<?php
declare(strict_types=1);
namespace App\Services\ERP\Manufacturing;

use Illuminate\Validation\ValidationException;

final class PlanningQuantities
{
    public const TERMINAL=['completed','closed_short','cancelled'];
    public const ACTIVE=['draft','released','in_progress'];

    public static function quantity(mixed $value,int $places): string
    {
        if (!is_string($value)||!preg_match('/\A[0-9]{1,14}(?:\.[0-9]{1,4})?\z/',$value)||$places<0||$places>4||bccomp($value,'0',4)<=0||bccomp(bcadd($value,'0',$places),$value,4)!==0) {
            throw ValidationException::withMessages(['quantity'=>'Enter a positive exact quantity respecting the base unit decimal places (maximum four).']);
        }
        return bcadd($value,'0',4);
    }

    public static function available(string $target,string $used): string
    {
        $left=bcsub($target,$used,4);
        if(bccomp($left,'0',4)<0) throw ValidationException::withMessages(['quantity'=>'Plan or order quantities exceed their authorized target. Review linked records.']);
        return $left;
    }

    public static function reserve(string $target,string $posted,string $draft): string
    {
        return self::available($target,bcadd($posted,$draft,4));
    }

    public static function orderCommitment(string $state,string $target,string $posted): string
    {
        self::available($target,$posted);
        if(in_array($state,self::ACTIVE,true))return $target;
        if($state==='completed' && bccomp($target,$posted,4)===0)return $posted;
        if($state==='closed_short' && bccomp($posted,'0',4)>0 && bccomp($posted,$target,4)<0)return $posted;
        if($state==='cancelled' && bccomp($posted,'0',4)===0)return '0.0000';
        throw ValidationException::withMessages(['quantity'=>'Order status and posted quantity do not agree. Review manufacturing history.']);
    }
}
