<?php
namespace App\Services\PageBuilder;

use App\Models\CmsContent;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class CmsContentLibrary
{
    public const TYPES=['blogs','events','certificates'];

    /** Public, published card metadata only. Builder previews use the same dataset. */
    public function feed(): array
    {
        $base=CmsContent::query()->publiclyVisible();
        $now=now('UTC')->format('Y-m-d H:i:s');
        $cards=fn($q)=>$q->limit(24)->get()->map(fn(CmsContent $p)=>$p->card())->values()->all();
        return [
            'blogs'=>$cards((clone $base)->where('kind','blogs')->orderByDesc('published_at')->orderByDesc('id')),
            'upcoming'=>$cards((clone $base)->where('kind','events')->where(fn($q)=>$q->where('event_start','>=',$now)->orWhere('event_end','>=',$now))->orderBy('event_start')->orderBy('id')),
            'past'=>$cards((clone $base)->where('kind','events')->where('event_start','<',$now)->where(fn($q)=>$q->whereNull('event_end')->orWhere('event_end','<',$now))->orderByDesc('event_start')->orderByDesc('id')),
        ];
    }

    private function localImage(mixed $value): string
    {
        if (!$value) return '';
        $path=parse_url((string)$value,PHP_URL_PATH);
        if (!is_string($path) || !preg_match('~^/storage/page-builder/[a-zA-Z0-9_-]+\.(?:jpg|jpeg|png|webp)$~i',$path)) {
            throw ValidationException::withMessages(['settings'=>'Select an image using the existing Page Builder uploader.']);
        }
        return $path;
    }

    public function validateSettings(string $type,string $variant,array $settings): array
    {
        if (!in_array($type,self::TYPES,true)) return $settings;
        if ($variant!==$type.'-01') throw ValidationException::withMessages(['variant'=>'Unsupported section design.']);
        $rules=[
            'title'=>'nullable|string|max:150','description'=>'nullable|string|max:500',
            'columns'=>'required|in:2,3,4','background_type'=>'nullable|in:color,image',
            'background_color'=>'nullable|regex:/^#[a-fA-F0-9]{6}$/','background_image'=>'nullable|string|max:1000',
            'title_font_size'=>'nullable|numeric|min:16|max:80','text_font_size'=>'nullable|numeric|min:12|max:28',
            'title_color'=>'nullable|regex:/^#[a-fA-F0-9]{6}$/','text_color'=>'nullable|regex:/^#[a-fA-F0-9]{6}$/','accent_color'=>'nullable|regex:/^#[a-fA-F0-9]{6}$/',
            'card_color'=>'nullable|regex:/^#[a-fA-F0-9]{6}$/','card_radius'=>'nullable|numeric|min:0|max:40',
            'text_alignment'=>'nullable|in:left,center,right','margin_top'=>'nullable|numeric|min:0|max:500','margin_bottom'=>'nullable|numeric|min:0|max:500',
            'padding_top'=>'nullable|numeric|min:0|max:500','padding_bottom'=>'nullable|numeric|min:0|max:500','padding_horizontal'=>'nullable|numeric|min:0|max:150',
            'container_width'=>'nullable|in:small,medium,large,xl,full','hide_desktop'=>'nullable|boolean','hide_tablet'=>'nullable|boolean','hide_mobile'=>'nullable|boolean',
            'section_id'=>'nullable|string|max:100','custom_class'=>'nullable|string|max:200',
        ];
        if ($type==='certificates') {
            $rules += ['items'=>'nullable|array|max:30','items.*'=>'array:image,caption,issuer,year,alt',
                'items.*.image'=>'nullable|string|max:1000','items.*.caption'=>'nullable|string|max:160','items.*.issuer'=>'nullable|string|max:160',
                'items.*.year'=>'nullable|string|max:30','items.*.alt'=>'nullable|string|max:200','image_height'=>'nullable|numeric|min:150|max:500'];
        } else {
            $rules += ['limit'=>'required|integer|min:1|max:12','show_excerpt'=>'nullable|boolean','show_date'=>'nullable|boolean','show_all'=>'nullable|boolean','link_label'=>'nullable|string|max:60'];
            if ($type==='events') $rules['event_filter']='required|in:upcoming,past,all';
        }
        $clean=Validator::make($settings,$rules)->validate();
        $clean['background_image']=$this->localImage($clean['background_image']??'');
        foreach (['show_excerpt','show_date','show_all','hide_desktop','hide_tablet','hide_mobile'] as $field) {
            if (array_key_exists($field,$clean)) $clean[$field]=filter_var($clean[$field],FILTER_VALIDATE_BOOLEAN);
        }
        if ($type==='certificates') {
            $clean['items']=array_values(array_map(function($item){
                $item['image']=$this->localImage($item['image']??'');
                return $item;
            },$clean['items']??[]));
        }
        return $clean;
    }
}
