<div class="pc-image-input">
    <label><span>{{ $label }} image</span><input type="file" name="{{ $key }}_file" accept="image/png,image/jpeg,image/webp"></label>
    <label @if(empty($design[$key])) hidden @endif><input type="checkbox" name="remove_{{ $key }}" value="1" @checked(old('remove_'.$key))> Remove saved image</label>
    @if(!empty($design[$key]))<small class="pc-muted">Saved image will be retained unless replaced or removed.</small>@endif
</div>
