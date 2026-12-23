<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CmsContent extends Model
{
    protected $table='cms_content';
    protected $fillable=['kind','title','slug','description','excerpt','featured_image','featured_alt','status','published_at','event_start','event_end','venue','created_by','updated_by'];

    // These database timestamps are explicitly stored in UTC.
    public function scopePubliclyVisible(Builder $q): Builder
    {
        return $q->where('status','published')->whereNotNull('published_at')->where('published_at','<=',now('UTC')->format('Y-m-d H:i:s'));
    }

    public static function timezone(): string
    {
        return config('cms-content.timezone','Asia/Dhaka');
    }

    public static function local(?string $timestamp, string $format='d M Y, H:i'): ?string
    {
        return $timestamp ? \Carbon\CarbonImmutable::parse($timestamp,'UTC')->setTimezone(self::timezone())->format($format) : null;
    }

    public function publicUrl(): string
    {
        return '/content/'.$this->kind.'/'.$this->slug;
    }

    public function card(): array
    {
        return [
            'id'=>$this->id,'title'=>$this->title,'url'=>$this->publicUrl(),
            'excerpt'=>$this->excerpt ?: \Illuminate\Support\Str::limit(trim(html_entity_decode(strip_tags($this->description ?? ''),ENT_QUOTES|ENT_HTML5,'UTF-8')),180),
            'image'=>$this->featured_image ? '/storage/'.$this->featured_image : null,
            'alt'=>$this->featured_alt ?: $this->title,
            'date'=>self::local($this->kind==='events'?$this->event_start:$this->published_at, $this->kind==='events'?'d M Y, H:i':'d M Y'),
            'end'=>self::local($this->event_end),
            'venue'=>$this->venue,
        ];
    }
}
