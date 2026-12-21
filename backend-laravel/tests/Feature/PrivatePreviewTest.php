<?php

namespace Tests\Feature;

use App\Models\Book;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PrivatePreviewTest extends TestCase
{
    public function test_private_draft_remains_hidden_from_guests_and_other_accounts(): void
    {
        $allowed = $this->register();
        $other = $this->register();
        DB::table('users')->where('id', $allowed->userId)->update(['phone' => '+989932085831']);
        $book = Book::create(['title'=>'Private preview fixture','origin'=>'CATALOG','status'=>'DRAFT','language'=>'en',
            'normalized_key'=>'private-preview','edition_number'=>0,'gutenberg_id'=>1234]);
        foreach ([[], ['Authorization'=>$other->bearer()], ['X-Varagh-Version'=>'1.4.5','X-Phone'=>'+989932085831']] as $headers) {
            $this->getJson('/v1/books?q=Private%20preview', $headers)->assertOk()->assertJsonCount(0,'items');
            $this->getJson('/v1/books/'.$book->id, $headers)->assertNotFound();
        }
        $this->getJson('/v1/books?q=Private%20preview',['Authorization'=>$allowed->bearer()])->assertOk()->assertJsonPath('items.0.id',$book->id);
        $this->getJson('/v1/books/'.$book->id,['Authorization'=>$allowed->bearer()])->assertOk();
    }
}
