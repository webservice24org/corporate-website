<?php
declare(strict_types=1);
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
final class ManufacturingMaterialIssue extends Model {
    protected $guarded=['*'];
    protected function casts(): array {return ['document_date'=>'date:Y-m-d','posted_at'=>'datetime','quantity'=>'decimal:4','material_source_cost'=>'decimal:4','gl_amount'=>'decimal:2','conversion_amount'=>'decimal:2','estimated_amount'=>'decimal:2','actual_amount'=>'decimal:2','reference_revenue'=>'decimal:2'];}
    protected static function booted(): void {
        static::updating(fn()=>throw new \LogicException('Material issues are immutable.'));
        static::deleting(fn()=>throw new \LogicException('Material issues cannot be deleted.'));
    }
}
