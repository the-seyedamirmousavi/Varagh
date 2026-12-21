@extends('panel.layout')
@section('title', 'لاگ درخواست‌ها')
@section('heading', 'لاگ درخواست‌ها')
@section('subheading', 'درخواست‌های اپ به سرور، نتیجه و دلیل خطا؛ برای پیدا کردن مشکل روی هاست (رمز، توکن و محتوای درخواست ثبت نمی‌شود)')
@section('content')
<div class="card"><h3>محدودیت‌های آپلود PHP این هاست</h3>
<p style="margin:0" class="ltr">upload_max_filesize={{ $php['upload_max_filesize'] }} · post_max_size={{ $php['post_max_size'] }} · memory_limit={{ $php['memory_limit'] }} · max_execution_time={{ $php['max_execution_time'] }}</p>
<p style="margin:6px 0 0">پوشهٔ موقت آپلود: <span class="ltr">{{ $php['upload_tmp_dir'] }}</span> —
@if($php['tmp_writable'])<b style="color:#1d7a3a">قابل نوشتن</b>@else<b style="color:#b3261e">قابل نوشتن نیست؛ هیچ فایلی آپلود نمی‌شود</b>@endif</p>
<p style="margin:6px 0 0">ساختن فایل موقت به دست PHP:
@if($php['temp_file_ok'])<b style="color:#1d7a3a">کار می‌کند</b>@else<b style="color:#b3261e">کار نمی‌کند؛ درخواست‌های بزرگ‌تر از ۱۶ کیلوبایت (آپلود صدا، عکس، کاور) خالی می‌رسند. از پشتیبانی هاست بخواهید پوشهٔ موقت PHP (upload_tmp_dir / sys_temp_dir) را درست کنند.</b>@endif
@if($php['temp_error'])<br><span class="ltr muted">{{ $php['temp_error'] }}</span>@endif</p>
<p class="hint ltr">sapi={{ $php['sapi'] }} · sys_temp_dir={{ $php['sys_temp_dir'] ?? '-' }} · TMPDIR={{ $php['env_TMPDIR'] ?? '-' }} · open_basedir={{ $php['open_basedir'] ?? '-' }} · free={{ $php['tmp_free_mb'] ?? '?' }} MB</p>
<p class="hint">ثبت لاگ: <span class="ltr">VARAGH_API_LOG={{ $mode }}</span> (all همه، errors فقط خطاها، off خاموش) · نگه‌داری {{ \App\Support\Fa::num($days) }} روز</p></div>

<form method="get" action="{{ route('panel.logs') }}" class="card"><div class="row">
<input type="text" name="path" value="{{ $path }}" class="ltr" placeholder="/v1/voices" style="max-width:260px">
<label style="display:flex;gap:6px;align-items:center"><input type="hidden" name="errors" value="0"><input type="checkbox" name="errors" value="1" @checked($errorsOnly)> فقط خطاها</label>
<label style="display:flex;gap:6px;align-items:center" title="اپ هر ۱۵ دقیقه نشست را تمدید می‌کند: اولین درخواست با توکن کهنه ۴۰۱ می‌گیرد و بلافاصله با توکن تازه تکرار می‌شود. این خطا نیست."><input type="hidden" name="renewals" value="0"><input type="checkbox" name="renewals" value="1" @checked($renewals)> نشان دادن تمدید عادی نشست (TOKEN_EXPIRED)</label>
<button class="btn">نمایش</button></div></form>

<div class="card"><h3>آخرین درخواست‌ها</h3>
<div class="tablewrap"><table><thead><tr><th>زمان</th><th>درخواست</th><th>نتیجه</th><th>دلیل</th><th>جزئیات</th></tr></thead><tbody>
@forelse($rows as $r)
@php $d = $r->detail ? json_decode($r->detail, true) : []; @endphp
<tr>
<td class="ltr muted" style="white-space:nowrap">{{ \Carbon\Carbon::parse($r->created_at)->setTimezone(\App\Support\LocalTime::zone())->format('m-d H:i:s') }}<br>{{ \App\Support\Fa::num($r->duration_ms) }} ms</td>
<td class="ltr"><b>{{ $r->method }}</b> {{ $r->path }}<br><span class="muted">{{ $r->client }}</span>@if($r->user_id)<br><span class="muted">user {{ substr($r->user_id, 0, 8) }}</span>@endif</td>
<td><b style="color:{{ $r->status >= 500 ? '#b3261e' : ($r->status >= 400 ? '#a15c00' : '#1d7a3a') }}">{{ $r->status }}</b></td>
<td class="ltr">@if($r->error_code)<b>{{ $r->error_code }}</b><br>@endif{{ $r->error_message }}</td>
<td class="ltr" style="font-size:12px;max-width:420px">
@if(isset($d['bodyDropped']))<b style="color:#b3261e">{{ $d['bodyDropped'] }}</b><br>@endif
@foreach($d['files'] ?? [] as $f)file {{ $f['field'] }}: {{ $f['name'] }} · {{ number_format($f['size']) }} B · error {{ $f['error'] }}@if($f['errorText']) <b style="color:#b3261e">{{ $f['errorText'] }}</b>@endif<br>@endforeach
@if(isset($d['contentType'])){{ $d['contentType'] }}@endif @if(isset($d['contentLength'])) · {{ number_format($d['contentLength']) }} B @endif
@if(!empty($d['fields']))<br>fields: {{ implode(', ', $d['fields']) }}@endif
@if(!empty($d['query']))<br>query: {{ implode(', ', $d['query']) }}@endif
@if(isset($d['php']))<br>tmp {{ $d['php']['upload_tmp_dir'] }} {{ $d['php']['tmp_writable'] ? 'writable' : 'NOT writable' }} · max {{ $d['php']['upload_max_filesize'] }}/{{ $d['php']['post_max_size'] }}@endif
</td></tr>
@empty<tr><td colspan="5" class="empty">هنوز درخواستی ثبت نشده.</td></tr>@endforelse
</tbody></table></div></div>
@endsection
