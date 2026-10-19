package com.mid.varagh.server.user;

import com.fasterxml.jackson.databind.JsonNode;
import com.mid.varagh.server.security.CurrentUser;
import com.mid.varagh.server.user.UserDtos.UserProfile;
import io.swagger.v3.oas.annotations.Operation;
import io.swagger.v3.oas.annotations.security.SecurityRequirements;
import io.swagger.v3.oas.annotations.tags.Tag;
import org.springframework.http.CacheControl;
import org.springframework.http.MediaType;
import org.springframework.http.ResponseEntity;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PatchMapping;
import org.springframework.web.bind.annotation.PathVariable;
import org.springframework.web.bind.annotation.PostMapping;
import org.springframework.web.bind.annotation.RequestBody;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RequestPart;
import org.springframework.web.bind.annotation.RestController;
import org.springframework.web.multipart.MultipartFile;

import java.time.Duration;
import java.util.Map;
import java.util.UUID;

@RestController
@RequestMapping("/v1")
@Tag(name = "me")
public class MeController {
    private final UserService users;

    public MeController(UserService users) {
        this.users = users;
    }

    @Operation(summary = "The signed-in user's profile")
    @GetMapping("/me")
    public UserProfile me() {
        return users.me(CurrentUser.requireId());
    }

    @Operation(summary = "Partially update the profile (only sent fields change)")
    @PatchMapping("/me")
    public UserProfile patch(@RequestBody JsonNode body) {
        return users.patch(CurrentUser.requireId(), body);
    }

    @Operation(summary = "Upload a profile picture (JPEG/PNG, max 2 MB)")
    @PostMapping(value = "/me/avatar", consumes = MediaType.MULTIPART_FORM_DATA_VALUE)
    public Map<String, String> avatar(@RequestPart("avatar") MultipartFile avatar) {
        return Map.of("avatarUrl", users.saveAvatar(CurrentUser.requireId(), avatar));
    }

    @Operation(summary = "Avatar of a public profile")
    @SecurityRequirements
    @GetMapping("/users/{id}/avatar")
    public ResponseEntity<org.springframework.core.io.Resource> publicAvatar(@PathVariable UUID id) {
        UserService.AvatarFile file = users.publicAvatar(id);
        return ResponseEntity.ok()
                .cacheControl(CacheControl.maxAge(Duration.ofHours(1)).cachePublic())
                .lastModified(file.lastModified())
                .contentType(MediaType.IMAGE_JPEG)
                .body(file.resource());
    }
}
