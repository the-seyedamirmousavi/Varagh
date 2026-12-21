package com.example.temporal.services;

import java.io.IOException;
import java.nio.charset.StandardCharsets;
import java.nio.file.Path;
import java.util.Base64;
import java.util.concurrent.TimeUnit;

/** Windows DPAPI, bound to the current user. Secrets travel on stdin, never the command line. */
final class LocalSecret {
    private LocalSecret() {}

    static String protect(String value) {
        return transform("Protect", Base64.getEncoder().encodeToString(value.getBytes(StandardCharsets.UTF_8)));
    }

    static String reveal(String protectedValue) {
        return new String(Base64.getDecoder().decode(transform("Unprotect", protectedValue)), StandardCharsets.UTF_8);
    }

    private static String transform(String operation, String input) {
        var shell = Path.of(System.getenv().getOrDefault("SystemRoot", "C:/Windows"),
                "System32/WindowsPowerShell/v1.0/powershell.exe");
        var command = "$ErrorActionPreference='Stop'; Add-Type -AssemblyName System.Security; "
                + "$bytes=[Convert]::FromBase64String([Console]::In.ReadToEnd())"
                + "; [Console]::Write([Convert]::ToBase64String([Security.Cryptography.ProtectedData]::"
                + operation + "($bytes,$null,[Security.Cryptography.DataProtectionScope]::CurrentUser)))";
        Process process = null;
        try {
            process = new ProcessBuilder(shell.toString(), "-NoProfile", "-NonInteractive", "-Command", command)
                    .redirectError(ProcessBuilder.Redirect.DISCARD).start();
            try (var stream = process.getOutputStream()) {
                stream.write(input.getBytes(StandardCharsets.US_ASCII));
            }
            if (!process.waitFor(12, TimeUnit.SECONDS) || process.exitValue() != 0)
                throw new IllegalStateException("Windows credential protection failed");
            String result = new String(process.getInputStream().readAllBytes(), StandardCharsets.US_ASCII).strip();
            if (result.isEmpty()) throw new IllegalStateException("Empty credential result");
            return result;
        } catch (IOException e) {
            throw new IllegalStateException("Windows credential protection unavailable", e);
        } catch (InterruptedException e) {
            Thread.currentThread().interrupt();
            throw new IllegalStateException("Credential operation interrupted", e);
        } finally {
            if (process != null && process.isAlive()) process.destroyForcibly();
        }
    }
}
