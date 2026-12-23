<form class="pc-form-grid" method="get" action="{{ $action }}">
    <label><span>Issuing company</span><select name="company_id" required>@foreach($companies as $c)<option value="{{ $c->id }}" @selected($company?->id===$c->id)>{{ $c->name }}</option>@endforeach</select></label>
    <label><span>Partner type</span><select name="type"><option value="depot" @selected($type==='depot')>Depot</option><option value="dealer" @selected($type==='dealer')>Dealer</option></select></label>
    @if($search)<label><span>Business name or code</span><input name="q" value="{{ $q }}" placeholder="Search approved businesses"></label>@endif
    <button @disabled($companies->isEmpty())>{{ $search ? 'Find partners' : 'Open template' }}</button>
</form>
