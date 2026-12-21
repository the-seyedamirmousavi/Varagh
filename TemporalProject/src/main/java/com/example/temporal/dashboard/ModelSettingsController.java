package com.example.temporal.dashboard;

import com.example.temporal.services.ModelRouter;
import org.springframework.http.CacheControl;
import org.springframework.http.ResponseEntity;
import org.springframework.web.bind.annotation.*;

import java.io.IOException;
import java.util.List;

@RestController
@RequestMapping(value = "/settings/models", headers = "X-Studio-Action=models")
public class ModelSettingsController {
    private final ModelRouter router;
    public ModelSettingsController(ModelRouter router) { this.router = router; }

    @GetMapping
    public ResponseEntity<ModelRouter.View> settings() {
        return ResponseEntity.ok().cacheControl(CacheControl.noStore()).body(router.view());
    }

    @PostMapping
    public ModelRouter.View save(@RequestBody ModelRouter.Update update) throws IOException {
        return router.save(update);
    }

    public record Discovery(String id, ModelRouter.Provider profile, String key) {}

    @PostMapping("/discover")
    public List<String> discover(@RequestBody Discovery query) {
        return router.models(query.id(), query.profile(), query.key());
    }

    @ExceptionHandler(IllegalArgumentException.class)
    public ResponseEntity<Void> invalid() { return ResponseEntity.badRequest().build(); }

    @ExceptionHandler({RuntimeException.class, IOException.class})
    public ResponseEntity<Void> unavailable() { return ResponseEntity.status(502).build(); }
}
