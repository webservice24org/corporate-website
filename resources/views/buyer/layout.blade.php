<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Buyer portal</title><style>
*{box-sizing:border-box}body{margin:0;background:#f1f5f9;color:#0f172a;font:15px system-ui}aside{position:fixed;inset:0 auto 0 0;width:260px;background:#020617;color:#cbd5e1;padding:18px 12px;overflow:auto}aside a,aside button{display:block;width:100%;text-align:left;padding:12px 14px;margin:5px 0;color:#cbd5e1;text-decoration:none;border-radius:8px;background:none}aside a:hover,aside a.active{background:#4f46e5;color:white}.brand{font-size:20px;font-weight:700;color:white;padding:8px 12px 24px}.brand small{display:block;font-size:10px;letter-spacing:2px;color:#94a3b8}.shell{margin-left:260px;min-width:0}header{position:sticky;top:0;background:white;border-bottom:1px solid #e2e8f0;padding:14px 28px;display:flex;align-items:center;justify-content:space-between;z-index:2}header small{display:block;color:#64748b}main{padding:24px 28px;max-width:1500px;margin:auto}section{background:white;border:1px solid #e2e8f0;border-radius:14px;padding:20px;margin:16px 0;scroll-margin-top:90px}a{color:#4f46e5}label{display:block;margin:12px 0}input,textarea,select{width:100%;padding:10px;border:1px solid #cbd5e1;border-radius:8px;font:inherit}button{background:#4f46e5;color:white;border:0;padding:10px 18px;border-radius:8px;cursor:pointer;font:inherit}table{width:100%;border-collapse:collapse}td,th{text-align:left;padding:10px;border-bottom:1px solid #e2e8f0;overflow-wrap:anywhere}.scroll{overflow:auto}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:15px}.grid section{margin:0}.mobile{display:none}h1{font-size:28px}h2{font-size:20px}@media(max-width:800px){aside{display:none;z-index:5;width:250px}aside.open{display:block}.shell{margin:0}.mobile{display:inline-block}main{padding:16px}header{padding:12px}}@media print{aside,header,button,.no-print{display:none}.shell{margin:0}body{background:white}}
.document-heading,.document-row,.document-actions{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}.document-group{border:1px solid #e2e8f0;border-radius:12px;padding:14px;margin-top:12px}.document-group h3{margin:0 0 10px}.document-row{padding:10px 0;border-bottom:1px solid #e2e8f0}.document-row:last-child{border-bottom:0}.document-row small,.upload-box small{display:block;color:#64748b;margin-top:5px}.muted{color:#64748b}.document-dialog{width:min(720px,calc(100% - 32px));max-height:90vh;overflow:auto;border:0;border-radius:18px;padding:28px;color:#0f172a;box-shadow:0 24px 80px #0003}.document-dialog::backdrop{background:#0008}.document-dialog h2{margin-top:0}.document-dialog input,.document-dialog select,.document-dialog textarea{margin-top:6px}.upload-box{display:block;border:1px dashed #cbd5e1;border-radius:12px;padding:24px;text-align:center;margin-top:6px}.document-actions{justify-content:flex-end;margin-top:20px}.secondary{background:#fff;border:1px solid #cbd5e1;color:#334155}.document-dialog button:not(.secondary){background:#0f172a}
.topbar-actions{display:flex;align-items:center;gap:12px}.topbar-profile{display:flex;align-items:center;gap:10px;text-decoration:none;color:#0f172a;border-radius:8px;padding:4px}.topbar-profile:hover{background:#f1f5f9}.topbar-avatar{width:40px;height:40px;border:1px solid #e2e8f0;border-radius:50%;object-fit:cover;background:#eef2ff;display:grid;place-items:center;font-weight:600;color:#4338ca}.topbar-alert{position:relative;padding:9px;border:1px solid #e2e8f0;border-radius:8px;text-decoration:none;color:#334155}.topbar-alert small{position:absolute;right:-4px;top:-6px;min-width:18px;text-align:center;background:#dc2626;border-radius:20px;color:white;padding:2px}.topbar-alert small[hidden],.topbar-avatar[hidden]{display:none}@media(max-width:600px){.topbar-profile div{display:none}}
</style></head><body><aside id="sidebar"><div class="brand">Corporate<small>BUYER PORTAL</small></div>
@if(request()->is('erp/*'))<a href="/erp/dashboard">ERP dashboard</a><a class="{{ request()->is('erp/buyer-approvals*') ? 'active' : '' }}" href="/erp/buyer-approvals">Buyer approvals</a>
@if(auth()->user()->hasRole('super-admin'))<a class="{{ request()->is('erp/partner-certificates*') ? 'active' : '' }}" href="{{ route('erp.partner-certificates.index') }}">Partner certificates</a>@endif
@else

<a class="{{ request()->is('account/dashboard*') ? 'active' : '' }}" href="/account/dashboard">▦ &nbsp; Dashboard</a>
@if(\App\Services\Attendance\EmployeeSelfAttendance::eligible(auth()->user()))<a href="/employee/attendance">◷ &nbsp; My attendance</a>@endif
@if(auth()->user()->hasAnyRole(['depot','dealer']))<a href="/account/dashboard#partners">My business & documents</a><a class="{{ request()->is('account/certificates*') ? 'active' : '' }}" href="{{ route('buyer.partner-certificates.index') }}">My certificates</a><a class="{{ request()->is('account/agreements*') ? 'active' : '' }}" href="{{ route('buyer.partner-agreements.index') }}">My agreements</a>
@else

<a href="/account/dashboard#profile">My profile</a>
@endif

<a href="/account/dashboard#orders">My orders</a><a href="/account/orders">Order tracking</a><a href="/account/dashboard#invoices">Invoices</a><a href="/account/dashboard#requests">Change requests</a><a href="/basket">Basket</a><a href="/">Website</a>
@endif

<form method="post" action="/logout">@csrf
<button>Logout</button></form></aside><div class="shell"><header><div><button class="mobile" type="button" onclick="document.getElementById('sidebar').classList.toggle('open')" aria-label="Toggle menu">☰</button> <strong>Corporate {{request()->is('erp/*')?'ERP':'Buyer Portal'}}</strong><small>Account management</small></div>@php
$topbarUser=auth()->user();
$topbarAdmin=request()->is('erp/*');
$topbarPhoto=$topbarUser->profile?->profile_photo;
$topbarLink=$topbarAdmin?'/profile?panel=erp':($topbarUser->hasAnyRole(['depot','dealer'])?'/account/dashboard#partners':'/account/dashboard#profile');
@endphp
<div class="topbar-actions">
@if($topbarAdmin)
<a href="/erp/notifications" class="topbar-alert" aria-label="Notifications"><span aria-hidden="true">🔔</span><small id="buyer-admin-unread" hidden></small></a>
@endif
<a class="topbar-profile" href="{{ $topbarLink }}" aria-label="My profile"><div><strong>{{ $topbarUser->name }}</strong><small>{{ $topbarUser->email }}</small></div>
@if($topbarPhoto)<img class="topbar-avatar" src="{{ asset('storage/'.$topbarPhoto) }}" alt="" onerror="this.hidden=true;this.nextElementSibling.hidden=false"><span class="topbar-avatar" hidden>{{ mb_strtoupper(mb_substr($topbarUser->name,0,1)) }}</span>
@else <span class="topbar-avatar">{{ mb_strtoupper(mb_substr($topbarUser->name,0,1)) }}</span>
@endif
</a></div></header><main>
@if(session('success'))<section>{{session('success')}}</section>
@endif
 
@foreach($errors->all() as $error)<p style="color:#b91c1c">{{$error}}</p>
@endforeach
 @yield('content')
</main></div><script>document.querySelectorAll('aside a').forEach(a=>a.addEventListener('click',()=>document.getElementById('sidebar').classList.remove('open')));</script>@if($topbarAdmin)<script>
const badge=document.getElementById('buyer-admin-unread');let busy=false;
async function pollAdminAlerts(){if(busy||document.hidden)return;busy=true;try{const response=await fetch('/erp/notifications/feed',{headers:{Accept:'application/json'},cache:'no-store',credentials:'same-origin'});if(response.ok){const data=await response.json();badge.textContent=data.unread_count>99?'99+':data.unread_count;badge.hidden=!data.unread_count;}}catch{}finally{busy=false;}}
pollAdminAlerts();setInterval(pollAdminAlerts,15000);document.addEventListener('visibilitychange',pollAdminAlerts);
</script>@endif</body></html>
