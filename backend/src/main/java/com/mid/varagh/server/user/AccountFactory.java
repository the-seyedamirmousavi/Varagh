package com.mid.varagh.server.user;

import org.springframework.stereotype.Component;

import java.security.SecureRandom;
import java.time.Clock;
import java.time.Instant;
import java.util.EnumSet;

/** Creates accounts for readers who sign in without choosing a username or password. */
@Component
public class AccountFactory {
    private static final String ALPHABET = "abcdefghjkmnpqrstuvwxyz23456789";
    private static final SecureRandom RANDOM = new SecureRandom();

    private final UserRepository users;
    private final Clock clock;

    public AccountFactory(UserRepository users, Clock clock) {
        this.users = users;
        this.clock = clock;
    }

    /** A new, enabled reader with a generated username ("reader-k3m9xa"); they can change it in their profile. */
    public User create(String phone, String email, String displayName) {
        Instant now = Instant.now(clock);
        User user = new User();
        user.setPhone(phone);
        user.setEmail(email);
        user.setUsername(uniqueUsername());
        user.setDisplayName(displayName == null ? "" : displayName.trim().substring(0, Math.min(displayName.trim().length(), 40)));
        user.setRoles(EnumSet.of(Role.USER));
        user.setCreatedAt(now);
        user.setUpdatedAt(now);
        return users.saveAndFlush(user);
    }

    private String uniqueUsername() {
        for (int attempt = 0; attempt < 20; attempt++) {
            StringBuilder name = new StringBuilder("reader.");
            for (int i = 0; i < 6; i++) {
                name.append(ALPHABET.charAt(RANDOM.nextInt(ALPHABET.length())));
            }
            if (!users.existsByUsername(name.toString())) {
                return name.toString();
            }
        }
        throw new IllegalStateException("Could not generate a free username");
    }
}
