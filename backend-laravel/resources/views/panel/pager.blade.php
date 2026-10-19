@if($pages > 1)
<div class="pager">
@if($page > 0)<a class="btn ghost sm" href="{{ request()->url() }}?{{ http_build_query(array_merge($query ?? [], ['page' => $page - 1])) }}">قبلی</a>@endif
<span class="muted">صفحه {{ $page + 1 }} از {{ $pages }}</span>
@if($page + 1 < $pages)<a class="btn ghost sm" href="{{ request()->url() }}?{{ http_build_query(array_merge($query ?? [], ['page' => $page + 1])) }}">بعدی</a>@endif
</div>
@endif
