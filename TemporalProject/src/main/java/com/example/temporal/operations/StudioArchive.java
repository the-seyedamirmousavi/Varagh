package com.example.temporal.operations;

import com.fasterxml.jackson.databind.JsonNode;
import java.io.IOException;
import java.nio.file.*;
import java.util.*;
import org.springframework.core.io.ByteArrayResource;
import org.springframework.util.LinkedMultiValueMap;
import org.springframework.http.MediaType;
import static com.example.temporal.operations.BookMemory.JSON;
import static com.example.temporal.operations.ChunkPlanner.hash;

@lombok.extern.slf4j.Slf4j
final class StudioArchive {
    private final ProductionContext c;
    private final String url;
    private final boolean targetArchive;
    private final Set<String> stored=java.util.concurrent.ConcurrentHashMap.newKeySet();
    StudioArchive(ProductionContext c) {
        this(c, c.task().targetEdition());
    }

    private StudioArchive(ProductionContext c, int edition) {
        this.c=c;
        targetArchive = edition == c.task().targetEdition();
        url=c.bookUrl()+"/editions/"+edition+"/languages/"+c.language()+"/files";
    }

    // Edition locates the signed files. New writes always use the current task's archive.
    static StudioArchive forReceipt(ProductionContext c, JsonNode receipt) {
        int edition = receipt.path("edition").asInt(-1);
        return edition < 0 ? new StudioArchive(c) : new StudioArchive(c, edition);
    }

    private byte[] get(String name,String digest) throws IOException {
        if (!digest.matches("[0-9a-f]{64}")) throw new IOException("Invalid archive digest");
        byte[] data=c.backend().get().uri(url+"/"+name+"/"+digest).retrieve().body(byte[].class);
        if(data==null || data.length==0 || !digest.equals(digest(data))) throw new IOException("Corrupt archive "+name);
        return data;
    }

    private static String digest(byte[] data) {
        try { return HexFormat.of().formatHex(java.security.MessageDigest.getInstance("SHA-256").digest(data)); }
        catch(java.security.NoSuchAlgorithmException e){ throw new AssertionError(e); }
    }

    private void save(Object payload) throws IOException {
        byte[] bytes=JSON.writeValueAsBytes(payload);
        String sha=digest(bytes);
        if(stored.contains(sha)) return;
        var body=new LinkedMultiValueMap<String,Object>();
        body.add("file",new ByteArrayResource(bytes) {
            @Override public String getFilename(){ return "book.json"; }
        });
        var reply=c.backend().post().uri(url+"/book.json/"+sha).contentType(MediaType.MULTIPART_FORM_DATA)
                .body(body).retrieve().body(JsonNode.class);
        if(reply==null || !sha.equals(reply.path("sha256").asText())) throw new IOException("Checkpoint not confirmed");
        stored.add(sha);
    }

    // The existing edition archive accepts book.json. Drafts never appear as published translation.txt.
    void complete() throws IOException {
        if(c.preview()) return;
        var index=JSON.readTree(c.requireFile("segments.json").toFile());
        String text=Files.readString(c.requireFile("translation.txt"));
        if(!hash(text).equals(index.path("translationHash").asText()) ||
                !c.sha256(c.requireFile("source.txt")).equals(index.path("sourceHash").asText()))
            throw new IOException("Translation index mismatch");
        Path marker=c.file("draft-"+hash(text)+".archived");
        if(Files.exists(marker)) return;
        TranslationEngine.retry(()->{
            save(new TreeMap<>(Map.of("kind","varagh-draft-v5","index",index,"text",text)));
            BookMemory.save(marker,hash(text));
            return true;
        });
    }

    private List<JsonNode> list() {
        var res=c.backend().get().uri(url).retrieve().body(JsonNode.class);
        if(res==null || !res.path("files").isArray()) throw new IllegalStateException("Missing studio file list");
        var books=new ArrayList<JsonNode>();
        for(var entry:res.path("files")) if("book.json".equals(entry.path("name").asText())) books.add(entry);
        books.sort(Comparator.comparingLong((JsonNode n)->n.path("bytes").asLong()).reversed());
        return books;
    }

    boolean hasTranslation() throws IOException {
        var res=c.backend().get().uri(url).retrieve().body(JsonNode.class);
        if(res==null || !res.path("files").isArray()) throw new IOException("Missing archive list");
        for(var item:res.path("files")) {
            String name=item.path("name").asText();
            if(Set.of("translation.txt","translation.md","book.md").contains(name)) return true;
            if("book.json".equals(name) && "varagh-draft-v5".equals(JSON.readTree(
                    get(name,item.path("sha256").asText())).path("kind").asText())) return true;
        }
        return false;
    }

    boolean draft(String expected) throws IOException {
        if(c.preview() || !Files.isRegularFile(c.file("source.txt"))) return false;
        String source=Files.readString(c.file("source.txt"));
        String sourceHash=hash(source);
        for(var entry:list()) {

            var data=JSON.readTree(get("book.json",entry.path("sha256").asText()));

            if(!"varagh-draft-v5".equals(data.path("kind").asText())) continue;
            var idx=JSON.treeToValue(data.path("index"),QualityControlOperation.Index.class);
            String text=data.path("text").asText("");
            if(!sourceHash.equals(idx.sourceHash()) || text.isBlank() || !hash(text).equals(idx.translationHash())
                    || (expected!=null && !expected.equals(idx.translationHash()))) continue;
            int a=0,b=0;
            for(var part:idx.boundaries()) {
                if(part.sourceEnd()<=a || part.translationEnd()<=b) throw new IOException("Invalid archived boundaries");
                a=part.sourceEnd();
                b=part.translationEnd();
            }
            if(a!=source.length() || b!=text.length()) throw new IOException("Incomplete archived draft");
            BookMemory.save(c.file("segments.json"),data.path("index").toString());
            BookMemory.save(c.file("translation.txt"),text);
            // A draft recovered from another archive still needs saving in the target archive.
            if (targetArchive)
                BookMemory.save(c.file("draft-"+hash(text)+".archived"),hash(text));
            log.info("Restored server draft task={} segments={}",c.task().id(),idx.boundaries().size());
            return true;
        }
        return false;
    }

    void restore(Path root,String key) throws IOException {
        if(c.preview()) return;
        for(var entry:list()){
            String sha=entry.path("sha256").asText();
            stored.add(sha);
            Path marker=root.resolve(sha+".sent");
            if(Files.isRegularFile(marker)) {
                String local=Files.readString(marker);
                if(local.matches("[0-9]+-[0-9]+-[a-f0-9]{64}\\.txt") && Files.isRegularFile(root.resolve(local))) continue;
            }
            var data=JSON.readTree(get("book.json",sha));
            if(!key.equals(data.path("key").asText())) continue;
            if("varagh-memory-v5".equals(data.path("kind").asText())) {
                String value=data.path("memory").toString();
                BookMemory.parse(value);
                BookMemory.save(root.resolve("shared-memory.json"),value);
                continue;
            }
            if(!"varagh-part-v5".equals(data.path("kind").asText())) continue;
            String name=data.path("name").asText();
            String text=data.path("text").asText("");
            if(!name.matches("[0-9]+-[0-9]+-[a-f0-9]{64}\\.txt") || text.isBlank()) continue;
            BookMemory.save(root.resolve(name),text);
            stored.add(sha);
        }
    }

    void memory(String key,BookMemory memory) throws IOException {
        if(!c.preview()) save(new TreeMap<>(Map.of("kind","varagh-memory-v5","key",key,"memory",memory)));
    }

    void part(Path path,String text) throws IOException {
        if(c.preview()) return;
        var payload=Map.of("kind","varagh-part-v5","key",path.getParent().getFileName().toString(),
                "name",path.getFileName().toString(),"text",text);
        String sha=digest(JSON.writeValueAsBytes(new TreeMap<>(payload)));
        Path marker=path.resolveSibling(sha+".sent");
        if(stored.contains(sha) && Files.exists(marker)) return;
        TranslationEngine.retry(()->{
            save(new TreeMap<>(payload));
            return true;
        });
        BookMemory.save(marker,path.getFileName().toString());
    }

    boolean fetch(String name,String sha) throws IOException {
        String remote=name.equals("reviewed.txt")?"translation.txt":name;
        try {
            byte[] data=get(remote,sha);
            Path tmp=Files.createTempFile(c.workspace(),"restore-",".tmp");
            try {
                Files.write(tmp,data);
                Files.move(tmp,c.file(name),StandardCopyOption.REPLACE_EXISTING);
            } finally { Files.deleteIfExists(tmp); }
            return true;
        } catch(org.springframework.web.client.HttpClientErrorException.NotFound missing){ return false; }
    }
}
