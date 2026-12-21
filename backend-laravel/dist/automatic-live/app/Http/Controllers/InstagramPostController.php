<?php

namespace App\Http\Controllers;

use App\Models\Book;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;

class InstagramPostController
{
    public function show(string $id)
    {
        $book = Book::findOrFail($id);
        $dir = storage_path("app/instagram/$id");
        return response()->json([
            'title' => $book->titles['fa'] ?? $book->title,
            'original' => $book->title, 'author' => $book->author,
            'description' => $book->localized_descriptions['fa'] ?? $book->description ?? '',
            'latest' => is_file("$dir/latest.json") ? File::json("$dir/latest.json") : null,
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $id)
    {
        Book::findOrFail($id);
        $data = $request->validate([
            'image' => 'required|file|mimes:jpg,jpeg|dimensions:width=1080,height=1350|max:1500',
            'caption' => 'required|string|max:700',
            'version' => 'required|integer|min:1',
            'language' => 'required|in:fa',
        ]);
        $dir = storage_path("app/instagram/$id");
        File::ensureDirectoryExists($dir);
        $hash = hash_file('sha256', $data['image']->getRealPath());
        $receipt = ['stage'=>'BUILD_INSTAGRAM_POST','bookId'=>$id,'language'=>'fa',
            'version'=>(int)$data['version'],'sha256'=>$hash,'caption'=>$data['caption']];
        $receipt['signature'] = hash_hmac('sha256',json_encode($receipt,JSON_THROW_ON_ERROR),config('app.key'));
        $receipt['createdAt'] = now()->toIso8601String();
        if (!is_file("$dir/$hash.jpg")) $data['image']->move($dir, "$hash.jpg");
        abort_unless(hash_file('sha256', "$dir/$hash.jpg") === $hash, 500);
        $json = json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        File::replace("$dir/$hash.json",$json);
        File::replace("$dir/latest.json",$json);
        return response()->json($receipt);
    }

    public function image(string $id, string $hash)
    {
        Book::findOrFail($id);
        $path = storage_path("app/instagram/$id/$hash.jpg");
        abort_unless(is_file($path),404);
        return response()->file($path,['Cache-Control'=>'private, no-store']);
    }
}
