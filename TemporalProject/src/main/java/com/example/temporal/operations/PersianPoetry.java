package com.example.temporal.operations;

import com.fasterxml.jackson.databind.JsonNode;
import java.util.*;
import java.util.regex.Pattern;

/** Persian verse markup used by Varagh's Markdown library and plain-text sources. */
final class PersianPoetry {
    private static final Pattern MARKED=Pattern.compile("(?m)^\\h*\\|\\h+");
    private static final Pattern CLASSIC=Pattern.compile("(?<![\\p{L}])(?:دیوان|بوستان(?: سعدی)?|شاهنامه|غزل(?:یات)?|رباعی(?:ات)?|مثنوی|قصیده|قصاید|دوبیتی|ترجیع‌بند)(?![\\p{L}])");
    private static final Pattern MODERN=Pattern.compile("شعر (?:نو|سپید|آزاد|نیمایی)|اشعار نو");
    private static final Pattern HEADING=Pattern.compile("^(?:#{1,4}\\h+.+|(?:غزل|رباعی|قصیده|دوبیتی|بخش|باب|قطعه)\\h+(?:شمارهٔ?\\h+)?(?:[\\p{N}]+|اول|دوم|سوم|چهارم)(?:\\h+.*)?|غزلیات|رباعیات|قصاید|مقدمه|پیشگفتار)$");
    private static final Pattern HALVES=Pattern.compile("\\h*(?:\\t+|\\|| / | {4,})\\h*");
    private PersianPoetry() {}

    static boolean category(JsonNode metadata) {
        if (metadata==null) return false;
        for(var item:metadata.path("assignedCategories"))
            if(Set.of("persian-poetry","poetry","poems","classic-poetry").contains(item.asText())) return true;
        return false;
    }

    static boolean matches(String title,String text,boolean category) {
        return category || MARKED.matcher(text).find() || text.contains("::: verse")
                || CLASSIC.matcher(title).find() || MODERN.matcher(title).find()
                || title.contains("اشعار") || title.contains("مجموعه شعر");
    }

    private static String esc(String s) { return BookLayout.escape(s); }

    static String render(String title,String text) {
        String body=text.replaceFirst("(?s)^\\uFEFF?---\\n(?=[^\\n]+:).*?\\n---\\n","");
        boolean marked=MARKED.matcher(body).find() || body.contains("::: verse");
        boolean classic=CLASSIC.matcher(title).find();
        boolean modern=MODERN.matcher(title).find();
        boolean verse=false;
        var out=new StringBuilder("<div class='poetry'>");
        var lines=new ArrayList<String>();
        var headings=new ArrayList<String>();
        for(String raw:body.split("\\n",-1)) {
            String line=raw.strip();
            boolean heading=HEADING.matcher(line).matches();
            boolean fence=line.equals("::: verse") || (verse && line.equals(":::"));
            if(line.isEmpty() || heading || fence) {
                block(out,lines,classic,modern,marked,verse);
                lines.clear();
                if(fence) verse=!verse;
                if(heading) {
                    String label=line.replaceFirst("^#+\\h*","").replaceFirst("^([\\p{N}]+)\\h*\\|\\h*(.+)$","$2 $1");
                    if(CLASSIC.matcher(label).find()) { classic=true; modern=false; }
                    if(MODERN.matcher(label).find()) { modern=true; classic=false; }
                    headings.add(label);
                }
                continue;
            }
            if(!headings.isEmpty()) {
                heading(out,headings);
                headings.clear();
            }
            lines.add(raw);
        }
        block(out,lines,classic,modern,marked,verse);
        if(!headings.isEmpty()) heading(out,headings);
        return out.append("</div>").toString();
    }

    private static void heading(StringBuilder out,List<String> headings) {
        out.append("<header class='poem-title'>");
        if(headings.size()>1) out.append("<small>").append(esc(String.join(" · ",headings.subList(0,headings.size()-1)))).append("</small>");
        out.append("<h2>").append(esc(headings.getLast())).append("</h2><i></i></header>");
    }

    private static void block(StringBuilder out,List<String> lines,boolean classic,boolean modern,boolean marked,boolean fence) {
        if(lines.isEmpty()) return;
        boolean pipes=lines.stream().allMatch(l->MARKED.matcher(l).find());
        var clean=lines.stream().map(l->l.replaceFirst("^\\h*\\|\\h?","").stripTrailing()).toList();
        boolean pairs=clean.stream().allMatch(l->HALVES.split(l.strip()).length==2);
        if(!pipes && !fence && !pairs && (marked || clean.stream().anyMatch(l->l.length()>105))) {
            out.append(BookLayout.paragraphs(String.join("\n",lines)));
            return;
        }
        boolean couplets=!modern && (pairs || classic || (pipes && clean.size()==2));
        if(!couplets) {
            out.append("<div class='stanza'>");
            for(String l:clean) out.append("<div>").append(esc(l)).append("</div>");
            out.append("</div>");
            return;
        }
        var halves=new ArrayList<String>();
        for(String l:clean) {
            if(pairs) halves.addAll(Arrays.asList(HALVES.split(l.strip())));
            else halves.add(l.strip());
        }
        boolean shortGroup=halves.size()<=4 && halves.size()>2;
        if(shortGroup) out.append("<div class='quatrain'>");
        for(int i=0;i<halves.size();i+=2) {
            out.append("<div class='bayt'><span>").append(esc(halves.get(i))).append("</span>");
            if(i+1<halves.size()) out.append("<span>").append(esc(halves.get(i+1))).append("</span>");
            out.append("</div>");
        }
        if(shortGroup) out.append("</div>");
    }

    static final String CSS="""
            .poetry{direction:rtl;font:13pt/2.05 Nazanin;color:#192526;padding-top:3mm}
            .poem-title{text-align:center;break-after:avoid;break-inside:avoid;margin:9mm auto 7mm}
            .poem-title:first-child{margin-top:4mm}
            .poem-title small{font-size:10.5pt;color:#796442}
            .poem-title h2{color:#184849;font-size:19pt;line-height:1.55;margin:1mm 0 3mm}
            .poem-title i{display:block;width:32mm;height:0;border-top:.5pt solid #aa8959;margin:auto}
            .poem-title i:after{content:'';display:block;width:1.8mm;height:1.8mm;background:#94703b;
                border:1mm solid white;transform:rotate(45deg);margin:-1.95mm auto 0;print-color-adjust:exact}
            .bayt{display:flex;flex-flow:row wrap;column-gap:7mm;align-items:baseline;
                break-inside:avoid;margin:0 auto 1.7mm;text-align:center;line-height:1.85}
            .bayt span{flex:1 0 max-content;min-width:calc((100% - 7mm)/2);max-width:100%;
                overflow-wrap:anywhere;unicode-bidi:isolate}
            .poem-title+.bayt,.bayt:has(+.bayt:last-child){break-after:avoid}
            .bayt:has(+.poem-title){break-before:avoid}
            .quatrain{break-inside:avoid;margin:0 0 5mm}
            .stanza{margin:0 7mm 6mm 2mm;white-space:pre-wrap;text-align:right;break-inside:avoid}
            .stanza div{padding-inline-start:5mm;text-indent:-5mm;overflow-wrap:anywhere;break-inside:avoid}
            .poetry p{font-size:12pt;line-height:1.94}
            .poetry p+.bayt,.poetry .bayt+p{margin-top:5mm}
            """;
}
