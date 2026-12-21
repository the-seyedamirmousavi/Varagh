package com.example.temporal.operations;

import java.util.Locale;

/** Apply the same readability standard even when the server supplies a stage prompt. */
final class PersianProse {
    private PersianProse() {}

    private static boolean applies(ProductionContext context) {
        return "fa".equals(Locale.forLanguageTag(context.language().replace('_', '-')).getLanguage());
    }

    private static final String STYLE = """

            نثر فارسی را طوری بنویس که خواننده در همان بار اول بفهمد چه کسی چه کرد و چرا.
            اول معنای جمله و حس صحنه را بگیر، بعد جمله را با ترتیب طبیعی فارسی بساز. فعل‌های روشن و رایج به کار ببر.
            نمونهٔ سبک، فقط برای راهنما: «با شنیدن این خبر، اقدام به ترک اتاق کرد» می‌شود «تا خبر را شنید، از اتاق بیرون رفت».
            اگر جمله‌ای با چند بند تو‌در‌تو نفس خواننده را می‌گیرد، در مکث طبیعی و در همان بند آن را بشکن.
            ترتیب اتفاق‌ها، رابطهٔ علت و نتیجه و ضرباهنگ عمدی نویسنده را نگه دار. اگر مرجع ضمیر در اصل روشن است،
            در فارسی هم روشنش کن. ابهام عمدی را توضیح نده و چیزی از خودت اضافه نکن.
            روایت را روان و خوش‌خوان بنویس. گفت‌وگو باید به زبان همان شخصیت، متناسب با دوره، جایگاه و صمیمیتش با مخاطب باشد.
            شوخی، کنایه و تصویر را با تعبیری زنده در فارسی منتقل کن. از گرته‌برداری، لحن اداری و شکسته‌نویسی بی‌جا بپرهیز.
            """;

    static String translation(ProductionContext context) {
        return applies(context) ? STYLE + """
                پیش از پاسخ، متن را یک بار در ذهن بلند بخوان. هر جا زبان می‌گیرد یا خواننده مجبور است به عقب برگردد،
                جمله را روان‌تر کن و با اصل بسنج تا هیچ جزئیاتی جا نیفتد.
                عنوان هر فصل، شماره، ترتیب و فاصله آن از متن را حفظ کن. هر عنوان را در بندی مستقل بنویس.
                تعبیرهای لفظی را به معادل رایج فارسی برگردان. نام گوینده، نفی، شرط و ترتیب رخدادها را دوباره بررسی کن. فقط ترجمهٔ نهایی را بده.
                """ : "";
    }

    static String review(ProductionContext context, boolean recheck) {
        if (!applies(context)) return "";
        return recheck ? """

                Read the Persian alone first. Check that the speaker, action, pronouns and cause are clear on first reading.
                Reject new machine-like calques, tangled clauses, missing headings and broken dialogue.
                Also verify previously reported readability problems. Accept any faithful, clear phrasing.
                Only repeat a readability finding if the same obstacle remains. Quote it and explain the confusion.
                """ : """

                Read each Persian sentence without consulting the source first. If it requires rereading to
                understand who did what, check the source and flag avoidable ambiguity. Check chapter numbers,
                speakers, negation, dialogue and missing lines. For Persian, also flag a literal idiom, tangled syntax, ambiguous pronoun or bureaucratic wording
                when it makes an otherwise clear passage hard to follow. Quote the phrase, explain what is unclear
                and suggest a natural Persian replacement. Preserve intentional difficulty, irony and character voice.
                Accept faithful sentence splitting and reordering. Never flag a mere preference between fluent alternatives.
                """;
    }

    static String repair(ProductionContext context) {
        return applies(context) ? STYLE + """
                این راهنما را فقط در جمله‌های ایراددار به کار ببر. اگر ایراد از ساختار جمله است،
                کل همان جمله را از نو بساز. بقیهٔ متن را عیناً نگه دار.
                ترتیب، تعداد، شماره و مرز عنوان‌ها را حفظ کن. اگر ایراد در خود عنوان یا فهرست است، عبارت نارسا را همان‌جا روان کن. پیشنهاد منتقد را با اصل بسنج. اگر جمله درست و روان است همان را حفظ کن.
                مثلاً «او اقدام به گشودن در کرد» را به «در را باز کرد» برگردان. لحن شخصیت را حفظ کن.
                """ : "";
    }
}
