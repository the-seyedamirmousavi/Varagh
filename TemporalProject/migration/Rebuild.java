package com.example.temporal.operations;

import com.fasterxml.jackson.databind.*;
import java.util.*;
import java.nio.file.*;
import java.io.*;
import java.util.regex.*;

public class Rebuild {
 static final Path root=Path.of("target/uniform").toAbsolutePath();
 static final ObjectMapper json=new ObjectMapper();
 static final String browser="C:/Program Files/Google/Chrome/Application/chrome.exe";
 static String digits(int n){String s=""+n;for(int i=0;i<10;i++)s=s.replace((char)(48+i),(char)('۰'+i));return s;}
 static String clean(String s){return s.replace("هٔ","ه").replace("ۀ","ه").replace("ۀ","ه").strip();}
 static String esc(String s){return BookLayout.escape(clean(s));}
 static String shortLabel(String full,int n,Set<String> seen) {
    String t=full.replaceAll("\\s+"," ").replaceFirst("^([۰-۹0-9]+) *\\| *(.+)$","$2 $1");
    if(t.length()>36) {
       t=t.split(" \\| |، |؛ | ـ ")[0];
       if(t.length()>28) t=t.substring(0,28).replaceFirst(" +[^ ]*$","").strip();
       t=digits(n)+" ـ "+t;
    }
    if(!seen.add(t)) t=digits(n)+" ـ "+t;
    return esc(t);
 }
 static void run(int index, JsonNode row)throws Exception{
    Path dir=root.resolve(""+index);
    if(Files.exists(dir.resolve("ready.json")))return;
    if(!Files.isRegularFile(dir.resolve("fa.pdf")) || !Files.isRegularFile(dir.resolve("cover.jpg")))throw new IOException("Missing backup");
    var ctx=new ProductionContext(null,dir,"fa",null,null,null,null,browser,true,null,null);
    String hash=ctx.sha256(dir.resolve("fa.pdf"));
    if(!hash.equals(row.at("/faPdf/sha256").asText()))throw new IOException("Backup mismatch");
    boolean original=Standardize.nativeText(row);
    Path file=dir.resolve(original?"original.json":"reviewed.json");
    if(!Files.exists(file) && original && row.hasNonNull("local")) {
       var data=json.readTree(Path.of(row.get("local").asText()).getParent().getParent().resolve("book.json").toFile());
       if(!data.path("title").asText().equals(row.path("title").asText()))throw new IOException("Check title");
       Files.writeString(file,data.at("/editions/fa/chapters").toString());
    }
    if(!original && !Files.exists(dir.resolve("qc.json")))throw new IOException("Review incomplete");
    var chapters=json.readTree(file.toFile());
    String title=row.at("/faPdf/title").asText(row.get("title").asText());
    String author=row.path("author").asText("");
    var out=new StringBuilder();
    var labels=new ArrayList<String>();
    Set<String> seen=new HashSet<>();
    boolean poetry=false;
    int count=0;
    for(var chapter:chapters){
       int n=labels.size()+1;
       String heading=chapter.path("title").asText("").strip();
       if(heading.isBlank()) heading=chapters.size()==1?"متن کتاب":"بخش "+digits(n);
       heading=heading.replaceFirst("^([۰-۹0-9]+) *\\| *(.+)$","$2 $1");
       labels.add(shortLabel(heading,n,seen));
       out.append("<h2>").append(esc(heading)).append("</h2>");
       for(var b:chapter.get("blocks")){
          String s=b.path("text").asText("");
          switch(b.path("type").asText()){
           case "verse" -> {
             poetry=true;
             String verse=PersianPoetry.render(title,"| "+clean(s).replace("\n","\n| "));
             out.append(verse,verse.indexOf(">")+1,verse.length()-6);
           }
           case "p" -> out.append("<p>").append(esc(s).replace("\n","<br>")).append("</p>");
           case "break" -> out.append("<div style='text-align:center'>⁂</div>");
           default -> throw new IOException("Unknown block "+b.path("type"));
          }
          count+=s.length();
       }
    }
    if(count<100 || labels.isEmpty())throw new IOException("Incomplete text");
    var info=new HashMap<String,String>();
    info.put("publication","ورق، نسخه الکترونیکی");
    if(!original) info.put("translator","ورق");
    if(poetry) info.put("subject","شعر فارسی");
    String template=BookLayout.persian(dir,title,author,digits(row.path("editionNumber").asInt()),"متن کتاب",original,poetry,info);
    int body=template.indexOf("<nav class='contents'>");
    String html=BookContents.insert(template.substring(0,body)+"<article>"+(poetry?"<div class=poetry>"+out+"</div>":out.toString())+"</article></html>",true);
    var m=Pattern.compile("<span class='label'>[^<]*</span>").matcher(html);
    var updated=new StringBuilder();int k=0;
    while(m.find())m.appendReplacement(updated,Matcher.quoteReplacement("<span class='label'>"+labels.get(k++)+"</span>"));
    if(k!=chapters.size())throw new IOException("Chapter count mismatch");
    html=m.appendTail(updated).toString();
    ctx.renderPdf(html);
    var manifest=json.readTree(dir.resolve("contents.json").toFile());
    if(manifest.path("entries").size()!=k || !manifest.path("pdf").asText().equals(ctx.sha256(dir.resolve("book.pdf"))))throw new IOException("Verification failed");
    Files.writeString(dir.resolve("ready.json"),json.writeValueAsString(Map.of("old",hash,"book",row.path("id"),"original",original,"characters",count,"entries",k,"pdf",manifest.path("pdf"),"pages",manifest.path("pages"))));
    System.out.println("READY "+index+" "+k+" entries");
 }
 public static void main(String[] args)throws Exception{
   var data=json.readTree(root.resolve("inventory.json").toFile());
   for(String arg:args)try{int n=Integer.parseInt(arg);run(n,data.get(n));}catch(Exception e){System.err.println("FAILED "+arg+" "+e);}
 }
}


