package com.example.temporal.dashboard;

import org.springframework.beans.factory.annotation.Value;
import org.springframework.core.io.FileSystemResource;
import org.springframework.http.MediaType;
import org.springframework.web.bind.annotation.*;
import org.springframework.web.client.*;
import org.springframework.web.multipart.MultipartFile;
import java.nio.file.*;
import java.security.*;
import java.security.spec.PKCS8EncodedKeySpec;
import java.util.*;
import java.util.concurrent.TimeUnit;
import java.util.regex.Pattern;

@RestController
@RequestMapping(value="/studio/android", headers="X-Studio-Action=release")
public class AndroidReleaseController {
    private static final String CERT = "3f7d8d3911b832b05276bec6815266313eafe4940927bce27a0b2abb60161ca7";
    private final Path home = Path.of(System.getProperty("user.home"));
    private final RestClient client;
    private final String token;

    public AndroidReleaseController(@Value("${worker.api.base-url}") String url,
                                    @Value("${worker.api.token}") String token) {
        this.token = token;
        var http = new org.springframework.http.client.SimpleClientHttpRequestFactory();
        http.setConnectTimeout(15000);
        http.setReadTimeout(180000);
        client = RestClient.builder().requestFactory(http).baseUrl(url).build();
    }

    @GetMapping
    public String current() {
        return client.get().uri("/download/varagh.json").retrieve().body(String.class);
    }

    @PostMapping
    public Map<String,String> publish(@RequestParam("apk") MultipartFile upload) throws Exception {
        Path apk = Files.createTempFile("varagh-", ".apk");
        try {
            upload.transferTo(apk);
            Path sdk = Path.of(System.getenv().getOrDefault("ANDROID_HOME",home.resolve("AppData/Local/Android/Sdk").toString()));
            Path tools;
            try (var dirs = Files.list(sdk.resolve("build-tools"))) {
                tools = dirs.filter(p -> Files.exists(p.resolve("aapt.exe")) && Files.exists(p.resolve("lib/apksigner.jar")))
                        .max(Comparator.naturalOrder()).orElseThrow();
            }
            String certs = run(Path.of(System.getProperty("java.home"),"bin/java.exe").toString(), "-jar",
                    tools.resolve("lib/apksigner.jar").toString(),"verify","--print-certs",apk.toString());
            if (!certs.contains("Signer #1 certificate SHA-256 digest: "+CERT) || certs.contains("Signer #2 "))
                return Map.of("error","امضای فایل با نسخهٔ رسمی ورق یکسان نیست.");
            String info = run(tools.resolve("aapt.exe").toString(),"dump","badging",apk.toString());
            var match = Pattern.compile("^package: name='com\\.mid\\.varagh' versionCode='(\\d+)' versionName='([0-9.]+)'").matcher(info);
            if (!match.find() || info.contains("application-debuggable"))
                return Map.of("error","فایل باید نسخهٔ انتشار ورق باشد.");
            String code = match.group(1), version = match.group(2);
            String hash = HexFormat.of().formatHex(MessageDigest.getInstance("SHA-256").digest(Files.readAllBytes(apk)));
            String pem = Files.readString(home.resolve(".varagh-studio/deployment/deploy-private.pem"))
                    .replaceAll("-----[^-]+-----|\\s", "");
            Signature signer = Signature.getInstance("SHA256withRSA");
            signer.initSign(KeyFactory.getInstance("RSA").generatePrivate(new PKCS8EncodedKeySpec(Base64.getDecoder().decode(pem))));
            signer.update(("varagh-apk:"+code+":"+version+":"+hash).getBytes(java.nio.charset.StandardCharsets.UTF_8));
            var form = new org.springframework.util.LinkedMultiValueMap<String,Object>();
            form.add("apk",new FileSystemResource(apk));
            form.add("code",code);
            form.add("version",version);
            String result = client.post().uri("/v1/publish/android-release")
                    .headers(h -> h.setBearerAuth(token))
                    .header("X-Apk-Signature",Base64.getEncoder().encodeToString(signer.sign()))
                    .contentType(MediaType.MULTIPART_FORM_DATA).body(form).retrieve().body(String.class);
            if (result == null || !result.contains(hash)) return Map.of("error","سرور فایل را تأیید نکرد.");
            return Map.of("version",version);
        } catch (RestClientResponseException e) {
            return Map.of("error",e.getStatusCode().value()==409 ? "کد نسخه باید از نسخهٔ فعلی بیشتر باشد." : "خطای سرور " + e.getStatusCode().value());
        } finally {
            Files.deleteIfExists(apk);
        }
    }

    private String run(String... command) throws Exception {
        Path log = Files.createTempFile("apk-check-", ".txt");
        try {
            var process = new ProcessBuilder(command).redirectErrorStream(true).redirectOutput(log.toFile()).start();
            if (!process.waitFor(60, TimeUnit.SECONDS)) process.destroyForcibly().waitFor();
            return process.exitValue()==0 ? Files.readString(log) : "";
        } finally {
            Files.deleteIfExists(log);
        }
    }
}
