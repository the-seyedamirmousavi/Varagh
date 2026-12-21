@extends('dashboard.layout')
@section('title', 'کتاب‌های من')
@section('content')
<h1>کتاب‌های من</h1>
@if(count($royalties))
<div class="card"><h3>درآمد ماهانهٔ کتاب‌ها</h3>
<div class="tablewrap"><table><thead><tr><th>ماه</th><th>کتاب</th><th>فروش خالص (تومان)</th><th>سهم شما (تومان)</th></tr></thead><tbody>
@foreach($royalties as $sale)
<tr><td>{{ $sale->month }}</td><td>{{ $sale->title }}</td><td>{{ $toman($sale->gross) }}</td><td>{{ $toman($sale->royalty) }}</td></tr>
@endforeach
</tbody></table></div>
<a href="{{ route('dashboard.payouts') }}">واریزها و رسیدها</a>
</div>
@endif
@forelse($books as $book)
<div class="card">
<h3>{{ $book->title }}</h3>
<form method="post" action="{{ route('dashboard.books.update', $book->id) }}">@csrf
<label>عنوان<input name="title" value="{{ $book->title }}" maxlength="300" required></label>
<label>توضیحات<textarea name="description" rows="4" maxlength="5000" required>{{ $book->description }}</textarea></label>
<label>قیمت (تومان)<input name="priceToman" type="number" min="1000" max="10000000" value="{{ $book->price_amount > 0 ? intdiv($book->price_amount, 10) : '' }}" required></label>
<label>ژانر<select name="genre" required>
<option value="">انتخاب ژانر</option>
@foreach($categories as $category)
<option value="{{ $category->slug }}" @selected($book->categories->contains('id', $category->id))>{{ $category->name_fa }}</option>
@endforeach
</select></label>
<button class="btn gold-b">ذخیرهٔ اطلاعات</button>
</form></div>
@empty
<p>هنوز کتابی منتشر نکرده‌اید.</p>
@endforelse
{{ $books->links() }}
@endsection
