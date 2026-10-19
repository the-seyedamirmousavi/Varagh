package com.mid.varagh.server.user;

import com.mid.varagh.server.config.VaraghProperties;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.boot.ApplicationArguments;
import org.springframework.boot.ApplicationRunner;
import com.mid.varagh.server.security.PasswordService;
import org.springframework.stereotype.Component;
import org.springframework.transaction.annotation.Transactional;

import java.time.Clock;
import java.time.Instant;
import java.util.EnumSet;

/**
 * Creates the first administrator from VARAGH_ADMIN_EMAIL / VARAGH_ADMIN_PASSWORD when no account
 * with that e-mail exists. Existing accounts are never modified, so removing the variables after
 * the first start is enough.
 */
@Component
public class AdminBootstrap implements ApplicationRunner {
    private static final Logger log = LoggerFactory.getLogger(AdminBootstrap.class);

    private final VaraghProperties props;
    private final UserRepository users;
    private final PasswordService passwords;
    private final Clock clock;

    public AdminBootstrap(VaraghProperties props, UserRepository users, PasswordService passwords, Clock clock) {
        this.props = props;
        this.users = users;
        this.passwords = passwords;
        this.clock = clock;
    }

    @Override
    @Transactional
    public void run(ApplicationArguments args) throws Exception {
        VaraghProperties.Admin admin = props.admin();
        if (admin.bootstrapEmail().isBlank() || admin.bootstrapPassword().isBlank()) {
            return;
        }
        if (users.existsByEmail(admin.bootstrapEmail())) {
            return;
        }
        String username = admin.bootstrapUsername();
        if (users.existsByUsername(username)) {
            username = username + "_" + Long.toString(System.nanoTime() % 100000, 36);
        }
        Instant now = Instant.now(clock);
        User user = new User();
        user.setEmail(admin.bootstrapEmail().trim());
        user.setUsername(username);
        user.setPasswordHash(passwords.hash(admin.bootstrapPassword()));
        user.setRoles(EnumSet.of(Role.USER, Role.ADMIN));
        user.setCreatedAt(now);
        user.setUpdatedAt(now);
        users.save(user);
        log.info("Created bootstrap administrator account for {}", admin.bootstrapEmail());
    }
}
