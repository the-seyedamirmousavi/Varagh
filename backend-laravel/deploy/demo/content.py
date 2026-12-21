# -*- coding: utf-8 -*-
"""The text of the sample books (see build_demo.py).

The Rubaiyat: Persian quatrains of Omar Khayyam and Edward FitzGerald's English version (1859), both in the
public domain. "The Moon's Little Garden" and "The Art of Slow Reading" were written for Varagh's sample pack.
"""

RUBAIYAT = {
    "slug": "rubaiyat",
    "price": 0,
    "featured": True,
    # banner posters: title and one line, in the languages of the countries the store shows them to
    "posters": {
        "fa": ("رباعیات خیام", "رباعی‌های جاودانه دربارهٔ زمان، عشق و شادی"),
        "en": ("Rubáiyát of Omar Khayyám", "Timeless quatrains on time, love and joy"),
        "ru": ("Рубаи Омара Хайяма", "Вечные четверостишия о времени, любви и радости"),
    },
    "fa": {
        "title": "رباعیات خیام",
        "author": "عمر خیام نیشابوری",
        "description": "گزیده‌ای از رباعیات خیام دربارهٔ گذر عمر و غنیمت دانستن دم؛ همراه با ترجمهٔ انگلیسی ادوارد فیتزجرالد و نسخهٔ صوتی انگلیسی. (کتاب نمونهٔ ورق)",
        "sections": [
            ("یک", "این قافلهٔ عمر عجب می‌گذرد\nدریاب دمی که با طرب می‌گذرد\nساقی غم فردای حریفان چه خوری\nپیش آر پیاله را که شب می‌گذرد"),
            ("دو", "از دی که گذشت هیچ از او یاد مکن\nفردا که نیامده‌ست فریاد مکن\nبر نامده و گذشته بنیاد مکن\nحالی خوش باش و عمر بر باد مکن"),
            ("سه", "این کوزه چو من عاشق زاری بوده‌ست\nدر بند سر زلف نگاری بوده‌ست\nاین دسته که بر گردن او می‌بینی\nدستی‌ست که بر گردن یاری بوده‌ست"),
            ("چهار", "ای دل چو زمانه می‌کند غمناکت\nناگه برود ز تن روان پاکت\nبر سبزه نشین و خوش بزی روزی چند\nزان پیش که سبزه بردمد از خاکت"),
            ("پنج", "هر یک چندی یکی برآید که منم\nبا نعمت و با سیم و زر آید که منم\nچون کارک او نظام گیرد روزی\nناگه اجل از کمین برآید که منم"),
        ],
    },
    "editions": {
        "en": {
            "title": "Rubáiyát of Omar Khayyám",
            "author": "Translated by Edward FitzGerald",
            "sections": [
                ("I", "Awake! for Morning in the Bowl of Night\nHas flung the Stone that puts the Stars to Flight:\nAnd Lo! the Hunter of the East has caught\nThe Sultán's Turret in a Noose of Light."),
                ("II", "Come, fill the Cup, and in the Fire of Spring\nThe Winter Garment of Repentance fling:\nThe Bird of Time has but a little way\nTo fly—and Lo! the Bird is on the Wing."),
                ("III", "A Book of Verses underneath the Bough,\nA Jug of Wine, a Loaf of Bread—and Thou\nBeside me singing in the Wilderness—\nOh, Wilderness were Paradise enow!"),
                ("IV", "The Moving Finger writes; and, having writ,\nMoves on: nor all your Piety nor Wit\nShall lure it back to cancel half a Line,\nNor all your Tears wash out a Word of it."),
                ("V", "Ah, Love! could thou and I with Fate conspire\nTo grasp this sorry Scheme of Things entire,\nWould not we shatter it to bits—and then\nRe-mould it nearer to the Heart's Desire!"),
            ],
        },
    },
    # English recitation: two parts; the second has a chapter mark per quatrain.
    "audio": {
        "voice": "Microsoft David Desktop",
        "tracks": [
            {"title": "Part one: Morning", "pieces": [("Quatrain one", "en", 0), ("Quatrain two", "en", 1), ("Quatrain three", "en", 2)], "marks": False},
            {"title": "Part two: The Moving Finger", "pieces": [("The Moving Finger", "en", 3), ("Ah, Love", "en", 4)], "marks": True},
        ],
    },
    "cover": "rubaiyat",
}

MOON_GARDEN = {
    "slug": "moon-garden",
    "price": 0,
    "featured": True,
    "posters": {
        "fa": ("باغ کوچکِ ماه", "قصهٔ شب؛ هم بخوانید، هم بشنوید"),
        "en": ("The Moon's Little Garden", "A bedtime story to read and to hear"),
        "ru": ("Маленький сад Луны", "Сказка на ночь: читайте и слушайте"),
    },
    "fa": {
        "title": "باغ کوچکِ ماه",
        "author": "قصه‌ای از ورق",
        "description": "قصهٔ دختری به نام نیلوفر که هر شب برای ماه کتاب می‌خواند، و گلدانی که در نور ماه به باغ تبدیل شد. به فارسی، انگلیسی و عربی، با روایت صوتی انگلیسی. (کتاب نمونهٔ ورق)",
        "sections": [
            ("دانه", "هر شب، وقتی شهر به خواب می‌رفت، ماه از پشت کوه بیرون می‌آمد و نگاهی به پشت‌بام‌ها می‌انداخت. روی یکی از بام‌ها، دختری به نام نیلوفر گلدانی خالی گذاشته بود. ماه کنجکاو شد. نیلوفر هر شب با گلدان حرف می‌زد: «امشب هم چیزی نکاشتم، چون نمی‌دانم چه چیزی در نور تو می‌روید.» ماه لبخند زد و دانه‌ای کوچک و نقره‌ای از دامن آسمان در گلدان انداخت."),
            ("جوانهٔ نقره‌ای", "صبح روز بعد، نیلوفر جوانه‌ای دید که مثل نخی از نور می‌درخشید. هر شب که ماه کامل‌تر می‌شد، جوانه هم بلندتر می‌شد. نیلوفر برایش آب می‌آورد و از کتاب‌هایی که می‌خواند برایش قصه می‌گفت. جوانه برگ داد؛ برگ‌هایی نازک مثل ورق‌های یک کتاب، که با نسیم ورق می‌خوردند."),
            ("باغ", "یک شب که ماه کامل بود، گلدان پر از گل‌های سفید شد. هر گل، وقتی نیلوفر به آن نگاه می‌کرد، یک کلمه را آرام زمزمه می‌کرد. کلمه‌ها کنار هم نشستند و قصه‌ای ساختند: قصهٔ دختری که هر شب برای ماه کتاب می‌خواند. از آن شب، روی آن پشت‌بام همیشه باغی کوچک بود؛ باغی که فقط در نور ماه شکوفه می‌داد و هر کس کنارش می‌نشست، دلش می‌خواست کتابی باز کند."),
        ],
    },
    "editions": {
        "en": {
            "title": "The Moon's Little Garden",
            "author": "A Varagh story",
            "sections": [
                ("The Seed", "Every night, when the city fell asleep, the Moon rose from behind the mountain and looked over the rooftops. On one of them, a girl named Niloufar had left an empty flowerpot. The Moon grew curious. Each night Niloufar spoke to the pot: \"I haven't planted anything again tonight, because I don't know what grows in your light.\" The Moon smiled and dropped a tiny silver seed from the hem of the sky into the pot."),
                ("A Silver Sprout", "The next morning, Niloufar found a sprout that shone like a thread of light. Each night, as the Moon grew fuller, the sprout grew taller. Niloufar brought it water and told it stories from the books she was reading. The sprout grew leaves, leaves as thin as the pages of a book, turning softly in the breeze."),
                ("The Garden", "One night, under a full Moon, the pot filled with white flowers. Whenever Niloufar looked at one, it softly whispered a single word. The words sat side by side and became a story: the story of a girl who read to the Moon every night. From then on, there was always a little garden on that rooftop, a garden that bloomed only in moonlight, and whoever sat beside it felt like opening a book."),
            ],
        },
        "ar": {
            "title": "حديقة القمر الصغيرة",
            "author": "حكاية من ورق",
            "sections": [
                ("البذرة", "كل ليلة، حين تنام المدينة، كان القمر يطلع من خلف الجبل وينظر إلى أسطح البيوت. على أحد الأسطح تركت فتاة اسمها نيلوفر أصيصاً فارغاً، فتملّك القمرَ الفضول. كانت نيلوفر تحدّث الأصيص كل ليلة: «لم أزرع شيئاً الليلة أيضاً، لأنني لا أعرف ما الذي ينمو في ضوئك.» فابتسم القمر وأسقط في الأصيص بذرةً فضية صغيرة من طرف ثوب السماء."),
                ("برعم فضي", "في صباح اليوم التالي وجدت نيلوفر برعماً يلمع كخيطٍ من نور. وكلما اكتمل القمر ليلةً بعد ليلة، ازداد البرعم طولاً. كانت نيلوفر تسقيه الماء وتحكي له حكايات من الكتب التي تقرؤها. ثم أورق البرعم أوراقاً رقيقة كصفحات كتاب، تتقلّب برفق مع النسيم."),
                ("الحديقة", "في ليلةٍ اكتمل فيها القمر، امتلأ الأصيص بأزهار بيضاء. وكلما نظرت نيلوفر إلى زهرة، همست لها بكلمة واحدة. اجتمعت الكلمات جنباً إلى جنب وصنعت حكاية: حكاية فتاة كانت تقرأ للقمر كل ليلة. ومنذ تلك الليلة صارت على ذلك السطح حديقة صغيرة لا تزهر إلا في ضوء القمر، ومن يجلس بجانبها يشتهي أن يفتح كتاباً."),
            ],
        },
    },
    "audio": {
        "voice": "Microsoft Zira Desktop",
        "tracks": [
            {"title": "Chapter one: The Seed", "pieces": [("The Seed", "en", 0)], "marks": False},
            {"title": "Chapter two: A Silver Sprout", "pieces": [("A Silver Sprout", "en", 1)], "marks": False},
            {"title": "Chapter three: The Garden", "pieces": [("The Garden", "en", 2)], "marks": False},
        ],
    },
    "cover": "moon",
}

SLOW_READING = {
    "slug": "slow-reading",
    "price": 450000,
    "featured": True,
    "posters": {
        "fa": ("هنر آهسته خواندن", "کمتر بخوانید، بیشتر بفهمید"),
        "en": ("The Art of Slow Reading", "Read less, understand more"),
        "ru": ("Искусство медленного чтения", "Читайте меньше, понимайте больше"),
    },
    "fa": {
        "title": "هنر آهسته خواندن",
        "author": "یادداشتی از ورق",
        "description": "چهار یادداشت کوتاه دربارهٔ اینکه چطور آرام‌تر، عمیق‌تر و با لذت بیشتر بخوانیم. به فارسی و انگلیسی. (کتاب نمونهٔ ورق)",
        "sections": [
            ("چرا آهسته؟", "ما در روزگار سرعت زندگی می‌کنیم: خبرها را مرور می‌کنیم، پیام‌ها را تند می‌خوانیم و از صفحه‌ها می‌گذریم. اما کتاب برای آهسته خواندن ساخته شده است. آهسته خواندن یعنی به جمله فرصت بدهی تا در ذهنت جا بیفتد."),
            ("یک صفحه، یک مکث", "بعد از هر صفحه، یک نفس عمیق بکش و از خودت بپرس: چه چیزی در این صفحه تازه بود؟ همین مکث کوتاه، خواندن را به فکر کردن تبدیل می‌کند."),
            ("با مداد بخوان", "زیر جمله‌هایی که دوستشان داری خط بکش و در حاشیه یادداشت بنویس. کتابی که با مداد خوانده شود، کتابِ خودِ تو می‌شود."),
            ("هر روز، کمی", "لازم نیست هر روز ساعت‌ها بخوانی. ده دقیقهٔ آرام و پیوسته، در یک سال ده‌ها کتاب می‌شود. مهم این است که زنجیره را نگه داری."),
        ],
    },
    "editions": {
        "en": {
            "title": "The Art of Slow Reading",
            "author": "A note from Varagh",
            "sections": [
                ("Why slowly?", "We live in an age of speed: we skim the news, read messages in a hurry and scroll past pages. But a book is made to be read slowly. Reading slowly means giving each sentence the time to settle in your mind."),
                ("One page, one pause", "After every page, take a deep breath and ask yourself: what was new on this page? That short pause turns reading into thinking."),
                ("Read with a pencil", "Underline the sentences you love and write in the margins. A book read with a pencil becomes your very own."),
                ("A little, every day", "You don't need to read for hours every day. Ten calm minutes, day after day, add up to dozens of books in a year. What matters is keeping the streak."),
            ],
        },
    },
    "audio": None,
    "cover": "slow",
}

BOOKS = [RUBAIYAT, MOON_GARDEN, SLOW_READING]
