package com.example.temporal.dashboard;

import com.example.temporal.models.Book;
import com.example.temporal.models.Task;
import com.example.temporal.operations.BuildInstagramPostOperation;
import com.example.temporal.operations.ProductionContext;
import com.example.temporal.services.ModelRouter;
import com.example.temporal.services.TaskReceiver;
import com.fasterxml.jackson.databind.JsonNode;
import org.springframework.web.bind.annotation.*;

import java.nio.file.*;
import java.util.*;
import java.util.concurrent.atomic.AtomicBoolean;

@RestController
@RequestMapping("/studio/instagram")
public class InstagramController {
    private final TaskReceiver receiver;
    private final ModelRouter models;
    private final AtomicBoolean busy = new AtomicBoolean();
    private final Path root=Path.of(System.getProperty("user.home"),".varagh-worker","instagram");

    public InstagramController(TaskReceiver receiver, ModelRouter models) {
        this.receiver=receiver;
        this.models=models;
    }

    private ProductionContext context(UUID book, UUID run) {
        var item=new Book(book.toString(),"",null,Map.of(),List.of("fa"),0,0);
        var task=new Task(run.toString(),"INSTAGRAM",null,null,false,List.of(BuildInstagramPostOperation.STAGE),
                0,null,null,"fa",null,false,null,null,null,item);
        return receiver.context(task,root.resolve(run.toString()),"fa",models.plan("WRITE_STORE_DESCRIPTION"),"",s->{},null);
    }

    @PostMapping(value="/{book}",headers="X-Studio-Action=instagram")
    public Map<String,Object> generate(@PathVariable UUID book,@RequestParam(defaultValue="") String character) throws Exception {
        if(character.length()>80) throw new IllegalArgumentException();
        if(!busy.compareAndSet(false,true)) return Map.of("error","ساخت پست دیگری در حال اجراست.");
        try {
            var run=UUID.randomUUID();
            var ctx=context(book,run);
            var info=ctx.backend().get().uri(ctx.bookUrl()+"/instagram").retrieve().body(JsonNode.class);
            if(info==null || info.path("title").asText("").isBlank()) throw new IllegalStateException("Missing book");
            Files.createDirectories(ctx.workspace());
            new BuildInstagramPostOperation(ctx,ctx.withTarget(models.plan("BUILD_POSTER")),info,character.strip()).process();
            return Map.of("run",run,"caption",Files.readString(ctx.file("caption.txt")),"preview",ctx.preview());
        } finally {busy.set(false);}
    }

    @GetMapping(value="/{run}/image",produces="image/jpeg")
    public byte[] image(@PathVariable UUID run) throws Exception {
        return Files.readAllBytes(root.resolve(run.toString()).resolve("instagram.jpg"));
    }
}
