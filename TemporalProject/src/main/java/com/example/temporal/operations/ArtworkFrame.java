package com.example.temporal.operations;

import java.util.Locale;
import java.util.regex.Pattern;

/** Use one repeatable visual direction for both formats, even after a worker restart. */
final class ArtworkFrame {
    private ArtworkFrame() {}

    private record Theme(Pattern titles, String design) {
        Theme(String words, String design) {
            this(Pattern.compile("(?U)\\b(?:" + words + ")\\b"), design);
        }
    }

    private static final Theme[] THEMES = {
        new Theme("مادام بوو?اری|madame bovary",
                "delicate scalloped Alençon needle lace inspired by a Normandy gown cuff"),
        new Theme("هاکلبری فین|huckleberry finn",
                "a slim twisted Mississippi riverboat rope with two authentic raft lashings"),
        new Theme("خسرو و شیرین|khosrow and shirin",
                "a Sasanian pearl roundel textile with paired birds from Persian silk weaving"),
        new Theme("شاه ?نامه|shahnameh|shahnama",
                "two stylized Simorgh feathers at the upper corners and stepped Persian battlements along the sides, like carved stone"),
        new Theme("دریا|اقیانوس|کشتی|جزیره|نهنگ|sea|ocean|island|whale|moby dick",
                "rhythmic wave crests near the base and fine compass ticks along the sides"),
        new Theme("نجوم|ستاره|ماه|فضا|کیهان|moon|stars|astronomy|space",
                "fine orbital arcs and sparse constellations concentrated at opposite corners"),
        new Theme("قلعه|کاخ|دژ|castle|palace|cathedral",
                "a shallow architectural arch above and chiseled masonry blocks at the sides"),
        new Theme("سفر|سفرنامه|جهانگرد|journey|voyage|travels",
                "broken cartographic contour lines and tiny dotted routes without labels"),
        new Theme("جنایت|قتل|کارآگاه|شرلوک|crime|murder|detective|sherlock",
                "angular slivers of light crossing deep architectural shadows, with gaps at the corners"),
        new Theme("مثنوی|نی نامه|masnavi",
                "concentric whirling ink strokes and restrained parallel lines inspired by the reed flute"),
        new Theme("منطق الطیر|conference of the birds",
                "a sequence of tiny flying bird silhouettes ascending along the sides")
    };

    static String brief(String title) {
        String key = title.toLowerCase(Locale.ROOT).replace('ي','ی').replace('ك','ک')
                .replaceAll("\\p{M}+", "").replaceAll("[^\\p{L}\\p{N}]+", " ").strip();
        for (Theme theme : THEMES) {
            if (theme.titles.matcher(key).find()) return instruction(theme.design);
        }
        return instruction("a unique motif from this work, based on a specific craft, object or material of its setting. "
                + "Let the genre determine the rhythm and silhouette. Avoid generic rectangular outlines and repetitive notches");
    }

    private static String instruction(String design) {
        return "Frame: use " + design + ". "
                + "Keep the entire border free of flowers, vines, leaves and botanical scrollwork. "
                + "Adapt the details to the book’s era and culture.";
    }
}
