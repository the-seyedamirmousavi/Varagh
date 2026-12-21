package com.example.temporal.operations;

import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.regex.Pattern;
import java.awt.image.BufferedImage;
import java.io.ByteArrayOutputStream;
import java.util.Base64;
import javax.imageio.ImageIO;
import com.google.zxing.BarcodeFormat;
import com.google.zxing.EncodeHintType;
import com.google.zxing.qrcode.QRCodeWriter;

final class BookLayout {
    private static final Pattern NOTES = Pattern.compile(
            "(?imu)^[\\h*_#]*(?:transcriber(?:['’]s|s['’]?)?\\h+notes?|یادداشت(?:‌ها|‌های| های|‌هایِ|ِ)?\\h+(?:رونویس|رونویسی|نسخه‌بردار|رونویسنده))[\\h*_:：.]*$");
    private static final Pattern EVIDENCE = Pattern.compile(
            "(?iu)transcribed from|typesetting|this ebook|typographical|project gutenberg|رونویسی‌شده|حروف‌چینی|گوتنبرگ|کتاب الکترونیکی");
    private static final Pattern SPEECH = Pattern.compile("^([\\p{IsArabic}‌ .]{1,28}?)(?:\\h*(\\([^()]+\\)))?\\h*—\\h*(.+)$");
    private static final Pattern HEADING = Pattern.compile("^(?:#{1,4}\\s+.+|(?:فصل|بخش|گفتار|پرده)\\h+.{1,55}|شخصیت‌ها|پیشگفتار|مقدمه)$");

    static String clean(String raw) {
        String text=raw.replace("\r\n","\n").replace('\r','\n').strip();
        var marker=NOTES.matcher(text);
        while (marker.find()) {
            String tail=text.substring(marker.end());
            if (marker.start()>text.length()/2 && tail.length()<12000 && EVIDENCE.matcher(tail).find()
                    && !Pattern.compile("(?im)^\\h*(?:chapter |فصل |#{1,4} )").matcher(tail).find())
                return text.substring(0,marker.start()).stripTrailing();
        }
        return text;
    }

    static String escape(String text) {
        return text.replace("&","&amp;").replace("<","&lt;").replace(">","&gt;").replace("\"","&quot;");
    }

    static String paragraphs(String text) {
        var out=new StringBuilder();
        boolean cast=false;
        for (String part:clean(text).split("\\n\\h*\\n+")) {
            String block=part.strip().replaceAll("\\h+"," ").replaceAll(" *\\n *","\n")
                    .replaceAll(" +([،؛؟!])","$1");
            if (block.isEmpty()) continue;
            if (HEADING.matcher(block).matches() || BookContents.heading(block)) {
                cast=block.endsWith("شخصیت‌ها");
                out.append("<h2>").append(escape(block.replaceFirst("^#+ ",""))).append("</h2>");
                continue;
            }
            if (block.startsWith("زمان:")||block.startsWith("صحنه:")) cast=false;
            var speech=SPEECH.matcher(block);
            if (!cast && speech.matches()) {
                out.append("<p class='speech'><b>").append(escape(speech.group(1).strip())).append("</b>");
                if(speech.group(2)!=null) out.append(" <span>").append(escape(speech.group(2))).append("</span>");
                out.append("&#160;— ").append(escape(speech.group(3)).replaceAll(" *— *"," — ")).append("</p>");
            } else {
                String style=cast?"cast":block.startsWith("(")&&block.endsWith(")")?"direction":
                        block.startsWith("زمان:")||block.startsWith("صحنه:")?"scene":"";
                out.append("<p class='").append(style).append("'>")
                        .append(escape(block).replace("\n","<br>")).append("</p>");
            }
        }
        return out.toString();
    }

    static String persian(Path workspace,String title,String author,String source,String edition,String text) throws IOException {
        return persian(workspace,title,author,source,edition,text,false,false);
    }

    static String persian(Path workspace,String title,String author,String source,String edition,String text,
                          boolean original,boolean poetryCategory) throws IOException {
        return persian(workspace,title,author,edition,text,original,poetryCategory,java.util.Map.of());
    }

    private static boolean present(String value) {
        if (value == null || value.isBlank()) return false;
        String v = value.strip().replace('‌',' ');
        return !v.matches("(?i)(?:[-–—.]+|n/?a|unknown|null|نامشخص|نامعلوم|ندارد|ناموجود|.*(?:ثبت نشده|در دسترس نیست|موجود نیست|تعیین نشده|مشخص نیست).*)");
    }

    private static String plainHeh(String value) {
        return value.replace("هٔ","ه").replace("ۀ","ه").replace("ۀ","ه");
    }

    static String persian(Path workspace,String title,String author,String edition,String text,
                          boolean original,boolean poetryCategory,java.util.Map<String,String> info) throws IOException {
        title=present(title)?plainHeh(title):"";
        author=present(author)?plainHeh(author):"";
        text=plainHeh(text);
        String font="B-NAZANIN.TTF";
        try(var in=BookLayout.class.getResourceAsStream("/fonts/"+font)) {
            if(in==null) throw new IOException("Missing Persian font: "+font);
            Files.copy(in,workspace.resolve(font),java.nio.file.StandardCopyOption.REPLACE_EXISTING);
        }
        String qr=qrDataUri();
        byte[] logoBytes;
        try(var in=BookLayout.class.getResourceAsStream("/branding/varagh-logo.png")) {
            if(in==null) throw new IOException("Missing Varagh logo");
            logoBytes=in.readAllBytes();
        }
        String logo="data:image/png;base64,"+Base64.getEncoder().encodeToString(logoBytes);
        String body=clean(text);
        int cast=body.indexOf("\nشخصیت‌ها\n");
        boolean drama=cast>0 && cast<500 && body.startsWith(title.split("[:؛]",2)[0].strip()+"\n");
        String credits="";
        if(drama) {
            String header=body.substring(body.indexOf('\n'),cast).strip();
            int by=header.indexOf(author.split(" \\(")[0]);
            if(by>=0 && by<100) header=header.substring(by).replaceFirst("^[^\\n]+\\n","");
            credits=escape(header).replaceAll("\\n+","<br>");
        }
        if(drama) body=body.substring(cast);
        boolean poetry=!drama && PersianPoetry.matches(title,body,poetryCategory);
        var rows=new java.util.LinkedHashMap<String,String>();
        rows.put("عنوان",title);

        rows.put("عنوان اصلی",info.get("originalTitle"));
        rows.put("نویسنده",info.getOrDefault("heading",author));
        if (!original) rows.put("مترجم",info.getOrDefault("translator","Astra 6.3"));
        rows.put("ویرایش",edition);
        rows.put("مشخصات نشر",info.getOrDefault("publication","ورق، نسخه الکترونیکی"));
        rows.put("مشخصات ظاهری",info.getOrDefault("extent","یک فایل الکترونیکی PDF"));
        rows.put("زبان",info.getOrDefault("languages","فارسی"));
        rows.put("موضوع",info.containsKey("subject")?info.get("subject"):(poetry?"شعر":null));
        rows.put("شابک",info.get("isbn"));
        rows.put("وضعیت فهرست‌نویسی",info.get("cataloguing"));
        rows.put("رده‌بندی کنگره",info.get("lcc"));
        rows.put("رده‌بندی دیویی",info.get("ddc"));
        rows.put("شماره کتابشناسی ملی",info.get("nationalId"));
        rows.put("صفحه‌آرایی", "ورق استودیو");
        var table=new StringBuilder();
        rows.forEach((key,val)->{
            if(present(val)) table.append("<tr><th>").append(key)
                .append("</th><td><bdi>").append(escape(plainHeh(val))).append("</bdi></td></tr>");
        });
        body=BookContents.organize(body,title,author);
        return BookContents.insert("""
                <!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title>%s</title><style>
                @font-face{font-family:Nazanin;src:url(B-NAZANIN.TTF);font-weight:100 900}
                @page{size:145mm 210mm;margin:17mm 16mm 19mm;
                  @bottom-center{content:counter(page,persian);font:10pt Nazanin;color:#555}}
                @page:left{margin-right:19mm}
                @page:right{margin-left:19mm}
                @page cover{size:145mm 210mm;margin:0;@bottom-center{content:none}}
                @page imprint{margin:17mm;@bottom-center{content:none}}
                body{margin:0;color:#171717;font:12pt/1.94 Nazanin;direction:rtl}
                body>img{page:cover;display:block;width:100%%;height:210mm;
                    object-fit:fill;break-after:page}
                .imprint{page:imprint;break-before:page;break-after:page;padding-top:10mm;
                    display:flex;flex-direction:column;min-height:166mm;box-sizing:border-box}
                .imprint table{width:100%%;border-collapse:collapse;text-align:right;font-size:11.5pt;
                    line-height:1.55;border-block:0.35mm solid #222}
                .imprint th,.imprint td{vertical-align:baseline;padding:1.15mm 0;font-weight:normal}
                .imprint th{width:30mm;white-space:nowrap;color:#444}
                .imprint td{overflow-wrap:anywhere}
                .imprint th:after{content:":";float:left;margin-left:4mm}
                .imprint bdi[dir=ltr]{font:9.5pt Arial}
                .imprint caption{border-top:0.65mm solid #222;padding:3mm 0;line-height:10mm;
                    display:table-caption;text-align:right;font-size:16pt;font-weight:bold}
                .imprint .portal{margin-top:auto;padding-top:8mm;display:flex;align-items:center;
                    gap:5mm;break-inside:avoid;color:#222;text-decoration:none}
                .portal img{width:17mm;height:17mm}
                .portal .code{width:25mm;height:25mm;margin-left:-2mm}
                .portal .guide{flex:1;border-right:0.25mm solid #bbb;padding-right:5mm;
                    font:11pt/1.65 Nazanin;text-align:right}
                .guide strong{display:block;font-size:14pt}
                .guide bdi{display:block;font:9pt/1.7 Arial;color:#444}
                .imprint tr:last-child>*{padding-bottom:3mm}
                .imprint tr:first-child>*{padding-top:3mm}
                article h2{font-size:17pt;margin:7mm 0 0;line-height:1.5}
                p{margin:0;text-align:justify;orphans:2;widows:2;overflow-wrap:break-word}
                p+p{text-indent:5mm}p.speech,p.scene,p.cast,p.direction{margin:0 0 2mm;text-indent:0}
                .direction{color:#454545;font-size:11pt;padding:0 4mm}
                .speech span{color:#454545;font-size:11pt}
                .speech,.direction{break-inside:avoid}
                .cast{line-height:2.2;text-align:right}.scene{margin-top:4mm}
                %s</style><img src="cover.jpg" alt=""><section class="imprint">
                <table><caption>شناسنامه کتاب</caption>%s%s</table>
                <a class="portal" href="https://varagh.m-id.ir">
                <img src="%s" alt="ورق"><span class="guide"><strong>کتابخانه ورق</strong>
                برای دیدن کتاب‌های بیشتر، کد را اسکن کنید.
                <bdi dir="ltr">varagh.m-id.ir</bdi></span>
                <img class="code" src="%s" alt="کد ورود به وب‌سایت ورق"></a></section>
                <article>%s</article></html>
                """.formatted(escape(title),poetry?PersianPoetry.CSS:"",table,
                        credits.isBlank()?"":"<tr><th>سایر پدیدآوران</th><td>"+credits+"</td></tr>",
                        logo,qr,poetry?PersianPoetry.render(title,body):paragraphs(body)),true);
    }

    private static String qrDataUri() throws IOException {
        try {
            var matrix=new QRCodeWriter().encode("https://varagh.m-id.ir",BarcodeFormat.QR_CODE,240,240,
                    java.util.Map.of(EncodeHintType.MARGIN,2));
            var image=new BufferedImage(matrix.getWidth(),matrix.getHeight(),BufferedImage.TYPE_BYTE_BINARY);
            for(int y=0;y<matrix.getHeight();y++) for(int x=0;x<matrix.getWidth();x++)
                image.setRGB(x,y,matrix.get(x,y)?0xff000000:0xffffffff);
            var output=new ByteArrayOutputStream();
            ImageIO.write(image,"png",output);
            return "data:image/png;base64,"+Base64.getEncoder().encodeToString(output.toByteArray());
        } catch(com.google.zxing.WriterException error) {
            throw new IOException("Could not create the colophon QR code",error);
        }
    }
}
