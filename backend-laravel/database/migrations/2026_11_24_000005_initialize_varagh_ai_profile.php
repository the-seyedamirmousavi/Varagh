<?php

use App\Models\Book;
use App\Models\User;
use App\Services\Catalog\BookReviewService;
use App\Services\Identity\UserService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Http\UploadedFile;

return new class extends Migration
{
    public function up(): void
    {
        $actor = User::query()->where('username', 'varagh_ai')->where('is_ai', true)->where('enabled', true)->first();
        if ($actor === null) {
            return;
        }

        $actor->display_name = 'ورق‌یار';
        $actor->bio = 'دستیار هوش مصنوعی ورق برای معرفی کتاب‌ها. دربارهٔ نویسنده، زمان انتشار و حال‌وهوای کتاب یادداشت کوتاه و بدون لو دادن داستان می‌نویسم.';
        $actor->ai_skill = 'book_context';
        $actor->save();

        if ($actor->avatar_key === null) {
            $file = tmpfile();
            if ($file === false) {
                throw new RuntimeException('Could not open temporary Varagh avatar file.');
            }
            try {
                fwrite($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAIAAAACABAMAAAAxEHz4AAAAMFBMVEXb8/+u5PoSTWv4/P86nMoAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAACYvohSAAACpklEQVR42u1ZS47bMAwlmSxmdtQNgrn/mYLcwOrO3YRdxBNbEkl9Ri1SIALyc6jnx48oigZ4j/eYMND9kx+fyxhAOHyX2A0Qst8WBPrkj0NXhJrnF5wcAHW+gUDt83UE6pivIlDPfA2hBGA38LgKECqRmyOcK3HxBfebK0A+RWqR8BS4bC9bCarzI1dL6vCAKkXNycEQo34CqRz1E0gFySVwf76ZFMi/12172YN8De4qgaPoqbIKIqyrcvljLRk0mzAVpp9uLNQdBJk0DWlwEJ+nAndO5FkMzqUJsoyBQd3e0MiJlawaij2WchM0Z2XWbYC9FQlll7nZ/KgywO6iiFJY7ogAbkjrDRQmhTKO7As4Ox/MABjfmXjo5vyCNjgmgVyrELoAODcoWoYi1fpYGJYNKYMB56ho+uplvfBTgAgAkhx4vq82AkghHjPEmgoxFxeDgLKxPOSXtiPXq7vxuY2F/zCQNlds6wmlBiBjN5eqCvFhRY7DNsB6siefYwBAlpYiSx9LCF73Ymdgiize/Fhn4Pdf/kIgSYf/UwAZjqPZayEahzu2pc5J0BolM2JQvBmVQJJ0dlj2xLJjiFquhD0Jhbz/lV1Ykt4YOR7a7h1cEcoME4vliKrqz08CFx9C3rYRw41iBT8bXUEx18LinYBKZ5IeQ/URp69GGVlJCYM4pMHM1ShDGhwZxBENjgAyQmBuRooDGiQAMqBBqkLsJ5CmtAPyFQDg67ufdQMAuqhMz2VBsHdhb5e9owb3K2zt0YToKSX3mfwvvxg+1webQxG9ekfFLAHSBY7zlZRAjn30bl70d+fcldesL10IYF8Xp8xpp0Lk90drCBgALkJZsCgADoJS8GgAJoJWMKkABoJacOkAKsLyT590TXjW1vq07z3eAwDgDykhotboTmkUAAAAAElFTkSuQmCC'));
                fflush($file);
                $avatar = new UploadedFile(stream_get_meta_data($file)['uri'], 'varagh-ai.png', 'image/png', null, true);
                app(UserService::class)->saveAvatar($actor->id, $avatar);
            } finally {
                fclose($file);
            }
        }

        $bookId = '01a1a043-6496-73a9-9521-844b2151198e';
        if (Book::whereKey($bookId)->where('status', 'PUBLISHED')->exists()) {
            app(BookReviewService::class)->saveAiNote(
                $actor,
                $bookId,
                'یادداشت ورق‌یار | «قمارباز» رمان کوتاهی از داستایفسکی است که در سال ۱۸۶۶ منتشر شد. راوی، الکسی ایوانوویچ، معلم سرخانه‌ای است که در یک شهر خیالی آلمانی با دنیای رولت روبه‌رو می‌شود. موقع خواندن به این دقت کنید که الکسی چطور تصمیم‌هایش را برای خودش توجیه می‌کند. منبع: پروژهٔ گوتنبرگ، کتاب ۲۱۹۷.',
            );
        }
    }

    public function down(): void
    {
        // The managed profile and its published note remain editable after rollout.
    }
};
